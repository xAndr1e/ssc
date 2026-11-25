<?php
/**
 * DocumentModel
 *
 * All database operations for the SSC Document Management module.
 * Files themselves are never stored in MySQL; only metadata and relative paths.
 *
 * ADAPT-HERE (same assumptions as TaskModel):
 *   - Names come from em_employees (first_name, last_name) or enr_applicants
 *     (first_name, surname) through ssc_users -> ssc_officers.
 *   - Users with no officer record fall back to their role name (ssc_roles.role_name).
 *
 * Visibility ("viewer" array: user_id, is_super, is_admin, is_officer)
 *   superadmin : every document
 *   admin      : Public, SSC Officers, Admin Only, plus anything they uploaded
 *   officer    : Public, SSC Officers, plus anything they uploaded
 *   other      : Public, plus anything they uploaded
 *   Private documents are visible only to the uploader and superadmins.
 *
 * Versioning
 *   When a file is replaced, the OLD file is kept in ssc_document_versions with its own
 *   version number. uploaded_by / change_notes on that row record who replaced it and why.
 *   The current version number is therefore (number of version rows) + 1.
 */
class DocumentModel
{
    public const STATUS_ACTIVE   = 'Active';
    public const STATUS_ARCHIVED = 'Archived';
    public const ACCESS_LEVELS   = ['Public', 'SSC Officers', 'Admin Only', 'Private'];

    private const SORTS = [
        'newest' => 'd.created_at DESC, d.document_id DESC',
        'oldest' => 'd.created_at ASC, d.document_id ASC',
        'az'     => 'd.title ASC, d.document_id ASC',
        'za'     => 'd.title DESC, d.document_id DESC',
    ];

    /** Joins that resolve a user's display name. %s is the user id column (e.g. d.uploaded_by). */
    private const NAME_JOINS = "
        LEFT JOIN ssc_users u ON u.user_id = %s
        LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id
        LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
        LEFT JOIN enr_students stu ON stu.student_number = o.student_number
        LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id
        LEFT JOIN ssc_roles rl ON rl.role_id = u.role_id";

    private const NAME_EXPR = "COALESCE(
        NULLIF(TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)), ''),
        NULLIF(TRIM(CONCAT_WS(' ', app.first_name, app.surname)), ''),
        rl.role_name,
        'Unknown')";

    /** Columns safe to send to the browser (no stored names or paths). */
    private const PUBLIC_COLUMNS = "d.document_id, d.category_id, d.uploaded_by, d.title, d.description,
        d.original_file_name, d.file_extension, d.mime_type, d.file_size, d.access_level,
        d.status, d.created_at, d.updated_at, d.archived_at";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ------------------------------------------------------------------
     * Lookups
     * ---------------------------------------------------------------- */

    public function getCategories(): array
    {
        return $this->db->query(
            "SELECT category_id, category_name FROM ssc_document_categories
             WHERE is_active = 1 ORDER BY category_id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function categoryExists(int $id): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM ssc_document_categories WHERE category_id = :id AND is_active = 1"
        );
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /** The officer record linked to a portal user (null when the user has none). */
    public function getOfficerIdForUser(int $userId): ?int
    {
        $stmt = $this->db->prepare("SELECT officer_id FROM ssc_users WHERE user_id = :id");
        $stmt->execute([':id' => $userId]);
        $value = $stmt->fetchColumn();
        return $value ? (int) $value : null;
    }

    /* ------------------------------------------------------------------
     * Visibility and filters
     * ---------------------------------------------------------------- */

    private function visibleClause(array $viewer, array &$params): string
    {
        if (!empty($viewer['is_super'])) {
            return '1 = 1';
        }
        $params[':viewer_uid'] = (int) $viewer['user_id'];

        if (!empty($viewer['is_admin'])) {
            return "(d.access_level IN ('Public','SSC Officers','Admin Only') OR d.uploaded_by = :viewer_uid)";
        }
        if (!empty($viewer['is_officer'])) {
            return "(d.access_level IN ('Public','SSC Officers') OR d.uploaded_by = :viewer_uid)";
        }
        return "(d.access_level = 'Public' OR d.uploaded_by = :viewer_uid)";
    }

    private function validDate(string $value): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value;
    }

    private function buildWhere(array $f, array $viewer, bool $archived, bool $withCategory = true): array
    {
        $params = [];
        $where  = [$this->visibleClause($viewer, $params)];

        $where[]           = 'd.status = :status';
        $params[':status'] = $archived ? self::STATUS_ARCHIVED : self::STATUS_ACTIVE;

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[]       = '(d.title LIKE :s1 OR d.description LIKE :s2)';
            $params[':s1'] = $like;
            $params[':s2'] = $like;
        }

        if ($withCategory && !empty($f['category_id'])) {
            $where[]               = 'd.category_id = :category_id';
            $params[':category_id'] = (int) $f['category_id'];
        }

        $access = (string) ($f['access_level'] ?? '');
        if (in_array($access, self::ACCESS_LEVELS, true)) {
            $where[]         = 'd.access_level = :access_level';
            $params[':access_level'] = $access;
        }

        $from = (string) ($f['date_from'] ?? '');
        if ($from !== '' && $this->validDate($from)) {
            $where[]          = 'DATE(d.created_at) >= :date_from';
            $params[':date_from'] = $from;
        }

        $to = (string) ($f['date_to'] ?? '');
        if ($to !== '' && $this->validDate($to)) {
            $where[]        = 'DATE(d.created_at) <= :date_to';
            $params[':date_to'] = $to;
        }

        return [implode(' AND ', $where), $params];
    }

    /* ------------------------------------------------------------------
     * Listing, counts and details
     * ---------------------------------------------------------------- */

    public function listDocuments(array $filters, array $viewer, bool $archived, int $page, int $perPage): array
    {
        [$where, $params] = $this->buildWhere($filters, $viewer, $archived);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_documents d WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;
        $order      = self::SORTS[(string) ($filters['sort'] ?? '')] ?? self::SORTS['newest'];

        $sql = "SELECT " . self::PUBLIC_COLUMNS . ",
                       c.category_name,
                       " . self::NAME_EXPR . " AS uploader_name,
                       (SELECT COUNT(*) FROM ssc_document_versions v
                         WHERE v.document_id = d.document_id) AS version_count
                FROM ssc_documents d
                LEFT JOIN ssc_document_categories c ON c.category_id = d.category_id
                " . sprintf(self::NAME_JOINS, 'd.uploaded_by') . "
                WHERE $where
                ORDER BY $order
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'documents'   => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Document counts per category for the tabs, honouring every filter except the category.
     * @return array [category_id => count]
     */
    public function getCategoryCounts(array $filters, array $viewer, bool $archived): array
    {
        [$where, $params] = $this->buildWhere($filters, $viewer, $archived, false);
        $stmt = $this->db->prepare(
            "SELECT d.category_id, COUNT(*) AS total FROM ssc_documents d WHERE $where GROUP BY d.category_id"
        );
        $stmt->execute($params);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['category_id']] = (int) $row['total'];
        }
        return $counts;
    }

    public function countArchived(array $viewer): int
    {
        [$where, $params] = $this->buildWhere([], $viewer, true);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_documents d WHERE $where");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * One document the viewer may see. Returns the internal row (including stored paths),
     * so callers must strip file_path and stored_file_name before sending it to the browser.
     */
    public function getDocument(int $id, array $viewer, bool $includeArchived): ?array
    {
        $params = [':id' => $id];
        $scope  = $this->visibleClause($viewer, $params);
        $status = $includeArchived ? '' : " AND d.status = 'Active'";

        $sql = "SELECT d.*, c.category_name,
                       " . self::NAME_EXPR . " AS uploader_name,
                       (SELECT COUNT(*) FROM ssc_document_versions v
                         WHERE v.document_id = d.document_id) AS version_count
                FROM ssc_documents d
                LEFT JOIN ssc_document_categories c ON c.category_id = d.category_id
                " . sprintf(self::NAME_JOINS, 'd.uploaded_by') . "
                WHERE d.document_id = :id AND $scope$status";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getVersions(int $documentId): array
    {
        $sql = "SELECT v.version_id, v.version_number, v.original_file_name, v.file_size,
                       v.change_notes, v.created_at,
                       " . self::NAME_EXPR . " AS uploader_name
                FROM ssc_document_versions v
                " . sprintf(self::NAME_JOINS, 'v.uploaded_by') . "
                WHERE v.document_id = :id
                ORDER BY v.version_number DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $documentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Internal version row (with stored paths) for a document the caller already authorised. */
    public function getVersion(int $documentId, int $versionId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM ssc_document_versions WHERE version_id = :v AND document_id = :d"
        );
        $stmt->execute([':v' => $versionId, ':d' => $documentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ------------------------------------------------------------------
     * Activity log
     * ---------------------------------------------------------------- */

    public function log(int $documentId, int $userId, string $type, string $description): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO ssc_document_activity_logs (document_id, user_id, action_type, action_description)
             VALUES (:doc, :user, :type, :description)"
        );
        $stmt->execute([
            ':doc'         => $documentId,
            ':user'        => $userId > 0 ? $userId : null,
            ':type'        => $type,
            ':description' => $description,
        ]);
    }

    /* ------------------------------------------------------------------
     * Create / update / archive
     * ---------------------------------------------------------------- */

    /**
     * @param array $d    title, description, category_id, access_level
     * @param array $file original_name, stored_name, path, extension, mime, size
     * @return int document_id
     */
    public function createDocument(array $d, array $file, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO ssc_documents
                    (category_id, uploaded_by, title, description, original_file_name, stored_file_name,
                     file_path, file_extension, mime_type, file_size, access_level, status)
                 VALUES
                    (:category, :user, :title, :description, :original, :stored,
                     :path, :ext, :mime, :size, :access, 'Active')"
            );
            $stmt->execute([
                ':category'    => $d['category_id'],
                ':user'        => $userId,
                ':title'       => $d['title'],
                ':description' => $d['description'],
                ':original'    => $file['original_name'],
                ':stored'      => $file['stored_name'],
                ':path'        => $file['path'],
                ':ext'         => $file['extension'],
                ':mime'        => $file['mime'],
                ':size'        => $file['size'],
                ':access'      => $d['access_level'],
            ]);
            $id = (int) $this->db->lastInsertId();

            $this->log($id, $userId, 'Upload', 'Uploaded "' . $d['title'] . '" (' . $file['original_name'] . ').');

            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Updates metadata and, when $newFile is given, replaces the file while preserving the old one.
     * @throws RuntimeException with a user-safe message
     */
    public function updateDocument(int $id, array $d, ?array $newFile, ?string $notes, int $userId): void
    {
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare("SELECT * FROM ssc_documents WHERE document_id = :id FOR UPDATE");
            $lock->execute([':id' => $id]);
            $old = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$old) {
                throw new RuntimeException('Document not found.');
            }
            if ($old['status'] !== self::STATUS_ACTIVE) {
                throw new RuntimeException('Archived documents cannot be edited. Restore the document first.');
            }

            $changed = [];
            if ($old['title'] !== $d['title']) {
                $changed[] = 'title';
            }
            if ((string) $old['description'] !== (string) $d['description']) {
                $changed[] = 'description';
            }
            if ((int) $old['category_id'] !== (int) $d['category_id']) {
                $changed[] = 'category';
            }
            if ($old['access_level'] !== $d['access_level']) {
                $changed[] = 'access level';
            }

            $stmt = $this->db->prepare(
                "UPDATE ssc_documents
                 SET title = :title, description = :description,
                     category_id = :category, access_level = :access
                 WHERE document_id = :id"
            );
            $stmt->execute([
                ':title'       => $d['title'],
                ':description' => $d['description'],
                ':category'    => $d['category_id'],
                ':access'      => $d['access_level'],
                ':id'          => $id,
            ]);

            if ($changed) {
                $this->log($id, $userId, 'Update', 'Updated ' . implode(', ', $changed) . '.');
            }

            if ($newFile !== null) {
                $count = $this->db->prepare("SELECT COUNT(*) FROM ssc_document_versions WHERE document_id = :id");
                $count->execute([':id' => $id]);
                $replacedNumber = (int) $count->fetchColumn() + 1;

                $this->db->prepare(
                    "INSERT INTO ssc_document_versions
                        (document_id, version_number, original_file_name, stored_file_name,
                         file_path, file_size, uploaded_by, change_notes)
                     VALUES (:doc, :num, :original, :stored, :path, :size, :user, :notes)"
                )->execute([
                    ':doc'      => $id,
                    ':num'      => $replacedNumber,
                    ':original' => $old['original_file_name'],
                    ':stored'   => $old['stored_file_name'],
                    ':path'     => $old['file_path'],
                    ':size'     => $old['file_size'],
                    ':user'     => $userId,
                    ':notes'    => $notes,
                ]);

                $this->db->prepare(
                    "UPDATE ssc_documents
                     SET original_file_name = :original, stored_file_name = :stored, file_path = :path,
                         file_extension = :ext, mime_type = :mime, file_size = :size
                     WHERE document_id = :id"
                )->execute([
                    ':original' => $newFile['original_name'],
                    ':stored'   => $newFile['stored_name'],
                    ':path'     => $newFile['path'],
                    ':ext'      => $newFile['extension'],
                    ':mime'     => $newFile['mime'],
                    ':size'     => $newFile['size'],
                    ':id'       => $id,
                ]);

                $this->log($id, $userId, 'Update',
                    'Replaced file with ' . $newFile['original_name'] . ' (version ' . $replacedNumber . ' preserved).');
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Archives or restores. Files are never removed. Returns [ok, message]. */
    public function setArchived(int $id, bool $archive, int $userId): array
    {
        $from = $archive ? self::STATUS_ACTIVE : self::STATUS_ARCHIVED;
        $to   = $archive ? self::STATUS_ARCHIVED : self::STATUS_ACTIVE;

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT title, status FROM ssc_documents WHERE document_id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $this->db->rollBack();
                return [false, 'Document not found.'];
            }
            if ($row['status'] !== $from) {
                $this->db->rollBack();
                return [false, $archive ? 'The document is already archived.' : 'The document is not archived.'];
            }

            $this->db->prepare(
                "UPDATE ssc_documents SET status = :status, archived_at = :archived WHERE document_id = :id"
            )->execute([
                ':status'   => $to,
                ':archived' => $archive ? date('Y-m-d H:i:s') : null,
                ':id'       => $id,
            ]);

            $this->log($id, $userId, $archive ? 'Archive' : 'Restore',
                ($archive ? 'Archived "' : 'Restored "') . $row['title'] . '".');

            $this->db->commit();
            return [true, $archive ? 'Document archived.' : 'Document restored.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}