<?php
/**
 * PermitModel
 *
 * Database operations for permit requests, their attachments and the activity log.
 * Approval records live in PermitApprovalModel (models/PermitApproval.php).
 *
 * ADAPT-HERE: officer names are resolved the same way as TaskModel
 * (ssc_users.officer_id -> ssc_officers -> em_employees / enr_students -> enr_applicants).
 * Edit OFFICER_JOINS / OFFICER_NAME if those columns differ.
 *
 * Status flow
 *   draft -> pending -> under_review -> approved | rejected
 *   A request returned for correction goes back to "draft" and is flagged
 *   needs_correction until it is resubmitted (which opens a new review round).
 *   draft / pending / under_review -> cancelled (see cancel()).
 */

require_once __DIR__ . '/PermitApproval.php';

class PermitModel
{
    public const OFFICER_JOINS = "
        LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
        LEFT JOIN enr_students stu ON stu.student_number = o.student_number
        LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id";

    public const OFFICER_NAME = "COALESCE(
        NULLIF(TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)), ''),
        NULLIF(TRIM(CONCAT_WS(' ', app.first_name, app.surname)), ''),
        'Unknown')";

    /** Joins the requester (alias p = permit) to a displayable name. */
    public const REQUESTER_JOINS = "
        LEFT JOIN ssc_users ru ON ru.user_id = p.requester_id
        LEFT JOIN ssc_officers o ON o.officer_id = ru.officer_id" . self::OFFICER_JOINS;

    /** Draft that was returned by a reviewer in its latest review round. */
    public const NEEDS_CORRECTION = "(p.status = 'draft' AND EXISTS (
        SELECT 1 FROM ssc_permit_approvals r
        WHERE r.permit_id = p.permit_id AND r.action = 'returned'
          AND r.review_round = (SELECT MAX(r2.review_round) FROM ssc_permit_approvals r2 WHERE r2.permit_id = p.permit_id)))";

    public const STATUSES = ['draft', 'pending', 'under_review', 'approved', 'rejected', 'cancelled'];

    private const SAVE_COLUMNS = [
        'activity_title', 'activity_description', 'organization_name', 'activity_type', 'event_id',
        'venue', 'activity_date', 'start_time', 'end_time', 'expected_participants',
        'purpose', 'special_requirements',
    ];

    private const REQUIRED_TO_SUBMIT = [
        'activity_title', 'activity_description', 'organization_name', 'activity_type', 'venue',
        'activity_date', 'start_time', 'end_time', 'expected_participants', 'purpose',
    ];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ------------------------------------------------------------------
     * Lookups
     * ---------------------------------------------------------------- */

    /** Events a permit can be linked to (published or completed). */
    public function getEvents(): array
    {
        return $this->db->query(
            "SELECT event_id, event_title, start_date FROM ssc_events
             WHERE event_status IN ('published','completed')
             ORDER BY start_date DESC LIMIT 200"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function eventExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM ssc_events WHERE event_id = :id");
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Visibility
     *   scope = ['all' => bool, 'user_id' => int]
     *   Reviewers (all = true) see every request except other people's drafts.
     *   Everyone else sees only their own requests.
     * ---------------------------------------------------------------- */

    private function scopeClause(array $scope, array &$params): string
    {
        $params[':scope_user'] = (int) $scope['user_id'];
        if (!empty($scope['all'])) {
            return "(p.status <> 'draft' OR p.requester_id = :scope_user)";
        }
        return 'p.requester_id = :scope_user';
    }

    public function isVisible(int $permitId, array $scope): bool
    {
        $params = [':pid' => $permitId];
        $stmt   = $this->db->prepare(
            "SELECT 1 FROM ssc_permit_requests p WHERE p.permit_id = :pid AND " . $this->scopeClause($scope, $params)
        );
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Listing and statistics
     * ---------------------------------------------------------------- */

    private function buildWhere(array $f, array $scope): array
    {
        $params = [];
        $where  = [$this->scopeClause($scope, $params)];

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(p.permit_reference LIKE :s1 OR p.activity_title LIKE :s2
                         OR p.organization_name LIKE :s3 OR ' . self::OFFICER_NAME . ' LIKE :s4)';
            $params[':s1'] = $like;
            $params[':s2'] = $like;
            $params[':s3'] = $like;
            $params[':s4'] = $like;
        }

        $status = (string) ($f['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'p.status = :status';
            $params[':status'] = $status;
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $op) {
            $value = (string) ($f[$key] ?? '');
            $d     = DateTime::createFromFormat('Y-m-d', $value);
            if ($d && $d->format('Y-m-d') === $value) {
                $where[] = "p.activity_date $op :$key";
                $params[":$key"] = $value;
            }
        }

        return [implode(' AND ', $where), $params];
    }

    public function listPermits(array $filters, int $page, int $perPage, array $scope): array
    {
        [$where, $params] = $this->buildWhere($filters, $scope);
        $from = "FROM ssc_permit_requests p " . self::REQUESTER_JOINS . " WHERE $where";

        $countStmt = $this->db->prepare("SELECT COUNT(*) $from");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;

        $stmt = $this->db->prepare(
            "SELECT p.permit_id, p.permit_reference, p.requester_id, p.activity_title, p.organization_name,
                    p.activity_date, p.status, p.submitted_at,
                    " . self::OFFICER_NAME . " AS requester_name,
                    " . self::NEEDS_CORRECTION . " AS needs_correction
             $from
             ORDER BY p.updated_at DESC, p.permit_id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'permits'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    public function getStats(array $scope): array
    {
        [$where, $params] = $this->buildWhere([], $scope);
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(p.status = 'pending')      AS pending,
                    SUM(p.status = 'under_review') AS under_review,
                    SUM(p.status = 'approved')     AS approved,
                    SUM(p.status = 'rejected')     AS rejected
             FROM ssc_permit_requests p WHERE $where"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total'        => (int) ($row['total'] ?? 0),
            'pending'      => (int) ($row['pending'] ?? 0),
            'under_review' => (int) ($row['under_review'] ?? 0),
            'approved'     => (int) ($row['approved'] ?? 0),
            'rejected'     => (int) ($row['rejected'] ?? 0),
        ];
    }

    /** Full permit record with attachments and logs (null when not visible). Approvals: PermitApprovalModel. */
    public function getPermit(int $id, array $scope): ?array
    {
        $params   = [':id' => $id];
        $scopeSql = $this->scopeClause($scope, $params);

        $stmt = $this->db->prepare(
            "SELECT p.*, " . self::OFFICER_NAME . " AS requester_name, pos.position_name, ev.event_title,
                    " . self::NEEDS_CORRECTION . " AS needs_correction
             FROM ssc_permit_requests p " . self::REQUESTER_JOINS . "
             LEFT JOIN ssc_positions pos ON pos.position_id = o.position_id
             LEFT JOIN ssc_events ev ON ev.event_id = p.event_id
             WHERE p.permit_id = :id AND $scopeSql"
        );
        $stmt->execute($params);
        $permit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$permit) {
            return null;
        }

        $permit['attachments'] = $this->getAttachments($id);
        $permit['logs']        = $this->getLogs($id);
        return $permit;
    }

    /* ------------------------------------------------------------------
     * Create / update draft
     * ---------------------------------------------------------------- */

    /**
     * Creates a draft (id null) or updates the owner's draft.
     * @throws RuntimeException with a user-safe message for business-rule failures
     */
    public function save(?int $id, array $d, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $values = [];
            foreach (self::SAVE_COLUMNS as $col) {
                $values[":$col"] = $d[$col] ?? null;
            }

            if ($id === null) {
                $cols = implode(', ', self::SAVE_COLUMNS);
                $marks = implode(', ', array_keys($values));
                $stmt = $this->db->prepare(
                    "INSERT INTO ssc_permit_requests (permit_reference, requester_id, $cols, status)
                     VALUES (:ref, :requester, $marks, 'draft')"
                );
                $stmt->execute($values + [':ref' => 'TMP-' . bin2hex(random_bytes(10)), ':requester' => $userId]);
                $id = (int) $this->db->lastInsertId();

                $this->db->prepare("UPDATE ssc_permit_requests SET permit_reference = :ref WHERE permit_id = :id")
                    ->execute([':ref' => sprintf('PRM-%s-%05d', date('Y'), $id), ':id' => $id]);

                $this->log($id, $userId, 'created', 'Permit request created: ' . $d['activity_title']);
            } else {
                $row = $this->lockRow($id);
                if (!$row || (int) $row['requester_id'] !== $userId) {
                    throw new RuntimeException('Permit request not found.');
                }
                if ($row['status'] !== 'draft') {
                    throw new RuntimeException('Only drafts can be edited. Submitted requests are locked.');
                }

                $sets = [];
                foreach (self::SAVE_COLUMNS as $col) {
                    $sets[] = "$col = :$col";
                }
                $stmt = $this->db->prepare("UPDATE ssc_permit_requests SET " . implode(', ', $sets) . " WHERE permit_id = :id");
                $stmt->execute($values + [':id' => $id]);

                $this->log($id, $userId, 'updated', 'Permit request details updated.');
            }

            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Submits the owner's draft: status -> pending and a fresh approval round is opened. */
    public function submit(int $id, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $row = $this->lockRow($id);
            if (!$row || (int) $row['requester_id'] !== $userId) {
                return $this->abort('Permit request not found.');
            }
            if ($row['status'] !== 'draft') {
                return $this->abort('Only drafts can be submitted.');
            }
            foreach (self::REQUIRED_TO_SUBMIT as $col) {
                if ($row[$col] === null || trim((string) $row[$col]) === '') {
                    return $this->abort('Complete all required fields before submitting.');
                }
            }
            if ($row['activity_date'] < date('Y-m-d')) {
                return $this->abort('The activity date has already passed. Update the date before submitting.');
            }
            if ($row['end_time'] <= $row['start_time']) {
                return $this->abort('End time must be later than the start time.');
            }

            $this->db->prepare(
                "UPDATE ssc_permit_requests SET status = 'pending', submitted_at = NOW(), reviewed_at = NULL
                 WHERE permit_id = :id"
            )->execute([':id' => $id]);

            $round = (new PermitApprovalModel($this->db))->createRound($id);
            $this->log($id, $userId, 'submitted',
                $round > 1 ? 'Corrected request resubmitted for review.' : 'Permit request submitted for review.');

            $this->db->commit();
            return [true, $round > 1 ? 'Request resubmitted for review.' : 'Request submitted for review.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Owner may cancel draft/pending requests; a super admin may also cancel one under review. */
    public function cancel(int $id, int $userId, bool $isSuperAdmin): array
    {
        $this->db->beginTransaction();
        try {
            $row = $this->lockRow($id);
            if (!$row) {
                return $this->abort('Permit request not found.');
            }
            $owner   = (int) $row['requester_id'] === $userId;
            $allowed = $isSuperAdmin ? ['draft', 'pending', 'under_review'] : ['draft', 'pending'];

            if (!$owner && !$isSuperAdmin) {
                return $this->abort('You cannot cancel this request.');
            }
            if (!in_array($row['status'], $allowed, true)) {
                return $this->abort('This request can no longer be cancelled.');
            }

            $this->db->prepare("UPDATE ssc_permit_requests SET status = 'cancelled' WHERE permit_id = :id")
                ->execute([':id' => $id]);
            $this->log($id, $userId, 'cancelled', 'Permit request cancelled.');

            $this->db->commit();
            return [true, 'Request cancelled.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function lockRow(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_permit_requests WHERE permit_id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function abort(string $message): array
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        return [false, $message];
    }

    /* ------------------------------------------------------------------
     * Attachments
     * ---------------------------------------------------------------- */

    public function getAttachments(int $permitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT x.attachment_id, x.original_filename, x.file_type, x.file_size, x.uploaded_by, x.uploaded_at,
                    " . self::OFFICER_NAME . " AS uploader_name
             FROM ssc_permit_attachments x
             LEFT JOIN ssc_users u ON u.user_id = x.uploaded_by
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE x.permit_id = :id ORDER BY x.uploaded_at ASC, x.attachment_id ASC"
        );
        $stmt->execute([':id' => $permitId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countAttachments(int $permitId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_permit_attachments WHERE permit_id = :id");
        $stmt->execute([':id' => $permitId]);
        return (int) $stmt->fetchColumn();
    }

    public function addAttachment(int $permitId, int $userId, string $original, string $stored, string $path, string $type, int $size): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "INSERT INTO ssc_permit_attachments
                    (permit_id, uploaded_by, original_filename, stored_filename, file_path, file_type, file_size)
                 VALUES (:permit, :user, :original, :stored, :path, :type, :size)"
            )->execute([
                ':permit' => $permitId, ':user' => $userId, ':original' => $original,
                ':stored' => $stored, ':path' => $path, ':type' => $type, ':size' => $size,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->log($permitId, $userId, 'attachment_uploaded', 'Uploaded supporting document: ' . $original);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function getAttachment(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT x.*, p.status AS permit_status, p.requester_id
             FROM ssc_permit_attachments x
             JOIN ssc_permit_requests p ON p.permit_id = x.permit_id
             WHERE x.attachment_id = :id"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Removes the record and returns the stored relative path (null when not found). */
    public function deleteAttachment(int $id, int $userId): ?string
    {
        $att = $this->getAttachment($id);
        if (!$att) {
            return null;
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare("DELETE FROM ssc_permit_attachments WHERE attachment_id = :id")->execute([':id' => $id]);
            $this->log((int) $att['permit_id'], $userId, 'attachment_deleted', 'Removed supporting document: ' . $att['original_filename']);
            $this->db->commit();
            return $att['file_path'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /* ------------------------------------------------------------------
     * Activity log (append-only: there is intentionally no update/delete method)
     * ---------------------------------------------------------------- */

    public function log(int $permitId, int $userId, string $type, string $description): void
    {
        $this->db->prepare(
            "INSERT INTO ssc_permit_activity_logs (permit_id, user_id, action_type, action_description)
             VALUES (:permit, :user, :type, :description)"
        )->execute([':permit' => $permitId, ':user' => $userId, ':type' => $type, ':description' => $description]);
    }

    public function getLogs(int $permitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT l.log_id, l.action_type, l.action_description, l.created_at,
                    " . self::OFFICER_NAME . " AS user_name
             FROM ssc_permit_activity_logs l
             LEFT JOIN ssc_users u ON u.user_id = l.user_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE l.permit_id = :id ORDER BY l.created_at DESC, l.log_id DESC"
        );
        $stmt->execute([':id' => $permitId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}