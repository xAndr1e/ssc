<?php
/**
 * EventModel
 *
 * All database operations and business rules for the SSC Event Management module.
 *
 * ADAPT-HERE (values I could not verify against your schema):
 *   - Officer names are read from em_employees / enr_students through ssc_officers.
 *     Edit OFFICER_JOINS and OFFICER_NAME below if your name columns differ
 *     (assumed: first_name, last_name; employee_id and student_number as join keys).
 *   - ssc_positions.position_name is assumed for the position label.
 *   - ssc_users.officer_id is used to resolve the "created by" name.
 */
class EventModel
{
    private PDO $db;

    /** Joins required wherever an officer name is needed (alias "o" = ssc_officers). */
    private const OFFICER_JOINS = "
        LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
        LEFT JOIN enr_students stu ON stu.student_number = o.student_number
        LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id";

    /** SQL expression that resolves an officer's full name. */
    private const OFFICER_NAME = "COALESCE(
        NULLIF(TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)), ''),
        NULLIF(TRIM(CONCAT_WS(' ', app.first_name, app.surname)), ''),
        'Unknown')";

    /** Derived status: Upcoming / Ongoing come from the schedule, the rest from event_status. */
    private const DISPLAY_STATUS = "CASE
        WHEN e.event_status = 'published' AND NOW() < TIMESTAMP(e.start_date, e.start_time) THEN 'upcoming'
        WHEN e.event_status = 'published' AND NOW() BETWEEN TIMESTAMP(e.start_date, e.start_time) AND TIMESTAMP(e.end_date, e.end_time) THEN 'ongoing'
        ELSE e.event_status
    END";

    /** Allowed manual status transitions. */
    private const TRANSITIONS = [
        'publish'  => ['from' => ['draft'],              'to' => 'published'],
        'cancel'   => ['from' => ['draft', 'published'], 'to' => 'cancelled'],
        'complete' => ['from' => ['published'],          'to' => 'completed'],
    ];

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
        $stmt = $this->db->query(
            "SELECT category_id, category_name FROM ssc_event_categories
             WHERE status = 'active' ORDER BY category_name ASC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getTerms(): array
    {
        $stmt = $this->db->query(
            "SELECT term_id, term_name, status FROM ssc_terms ORDER BY start_date DESC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Existing SSC officers (reuses the Officer Directory records). */
    public function getOfficers(): array
    {
        $sql = "SELECT o.officer_id, " . self::OFFICER_NAME . " AS full_name, p.position_name
                FROM ssc_officers o " . self::OFFICER_JOINS . "
                LEFT JOIN ssc_positions p ON p.position_id = o.position_id
                ORDER BY full_name ASC";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function categoryExists(int $id): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM ssc_event_categories WHERE category_id = :id AND status = 'active'"
        );
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    public function termExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM ssc_terms WHERE term_id = :id");
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /** Returns how many of the given officer IDs exist. */
    public function countExistingOfficers(array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt  = $this->db->prepare("SELECT COUNT(*) FROM ssc_officers WHERE officer_id IN ($marks)");
        $stmt->execute(array_values($ids));
        return (int) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Listing, statistics and details
     * ---------------------------------------------------------------- */

    private function buildWhere(array $f, bool $publishedOnly): array
    {
        $where  = ['1 = 1'];
        $params = [];

        if ($publishedOnly) {
            $where[] = "e.event_status = 'published'";
        } elseif (!empty($f['public_only'])) {
            // Public website: published and completed events (never drafts or cancelled ones).
            $where[] = "e.event_status IN ('published','completed')";
        }

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = "(e.event_title LIKE :s1 OR EXISTS (
                SELECT 1 FROM ssc_event_organizers eo
                JOIN ssc_officers o ON o.officer_id = eo.officer_id " . self::OFFICER_JOINS . "
                WHERE eo.event_id = e.event_id AND " . self::OFFICER_NAME . " LIKE :s2))";
            $params[':s1'] = $like;
            $params[':s2'] = $like;
        }

        $status = (string) ($f['status'] ?? '');
        if (in_array($status, ['draft', 'published', 'upcoming', 'ongoing', 'completed', 'cancelled'], true)) {
            $where[] = '(' . self::DISPLAY_STATUS . ') = :status';
            $params[':status'] = $status;
        }

        if (!empty($f['category_id'])) {
            $where[] = 'e.category_id = :category_id';
            $params[':category_id'] = (int) $f['category_id'];
        }

        if (!empty($f['term_id'])) {
            $where[] = 'e.term_id = :term_id';
            $params[':term_id'] = (int) $f['term_id'];
        }

        switch ((string) ($f['date_filter'] ?? '')) {
            case 'upcoming':
                $where[] = 'e.start_date >= CURDATE()';
                break;
            case 'current':   // not finished yet: upcoming and ongoing
                $where[] = 'e.end_date >= CURDATE()';
                break;
            case 'past':
                $where[] = 'e.end_date < CURDATE()';
                break;
            case 'range':
                if (!empty($f['date_from'])) {
                    $where[] = 'e.end_date >= :date_from';
                    $params[':date_from'] = $f['date_from'];
                }
                if (!empty($f['date_to'])) {
                    $where[] = 'e.start_date <= :date_to';
                    $params[':date_to'] = $f['date_to'];
                }
                break;
        }

        return [implode(' AND ', $where), $params];
    }

    public function listEvents(array $filters, int $page, int $perPage, bool $publishedOnly): array
    {
        [$where, $params] = $this->buildWhere($filters, $publishedOnly);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_events e WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;

        $dir = ((string) ($filters['sort'] ?? '') === 'asc') ? 'ASC' : 'DESC';   // 'asc' = soonest first

        $sql = "SELECT e.event_id, e.event_title, e.event_description, e.category_id, e.term_id,
                       e.venue, e.start_date, e.start_time, e.end_date, e.end_time,
                       e.poster_path, e.event_status, e.created_by,
                       c.category_name, t.term_name,
                       (" . self::DISPLAY_STATUS . ") AS display_status
                FROM ssc_events e
                LEFT JOIN ssc_event_categories c ON c.category_id = e.category_id
                LEFT JOIN ssc_terms t ON t.term_id = e.term_id
                WHERE $where
                ORDER BY e.start_date $dir, e.start_time $dir, e.event_id $dir
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'events'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'       => $page,
            'per_page'   => $perPage,
            'total'      => $total,
            'total_pages' => $totalPages,
        ];
    }

    public function getStats(bool $publishedOnly): array
    {
        $where = $publishedOnly ? "WHERE e.event_status = 'published'" : '';
        $disp  = self::DISPLAY_STATUS;

        $sql = "SELECT COUNT(*) AS total,
                       SUM(($disp) = 'upcoming')  AS upcoming,
                       SUM(($disp) = 'ongoing')   AS ongoing,
                       SUM(($disp) = 'completed') AS completed,
                       SUM(e.event_status = 'draft') AS draft
                FROM ssc_events e $where";
        $row = $this->db->query($sql)->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total'     => (int) ($row['total'] ?? 0),
            'upcoming'  => (int) ($row['upcoming'] ?? 0),
            'ongoing'   => (int) ($row['ongoing'] ?? 0),
            'completed' => (int) ($row['completed'] ?? 0),
            'draft'     => (int) ($row['draft'] ?? 0),
        ];
    }

    public function getEvent(int $id): ?array
    {
        $sql = "SELECT e.*, c.category_name, t.term_name,
                       (" . self::DISPLAY_STATUS . ") AS display_status,
                       " . self::OFFICER_NAME . " AS creator_name
                FROM ssc_events e
                LEFT JOIN ssc_event_categories c ON c.category_id = e.category_id
                LEFT JOIN ssc_terms t ON t.term_id = e.term_id
                LEFT JOIN ssc_users u ON u.user_id = e.created_by
                LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
                WHERE e.event_id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            return null;
        }

        $orgSql = "SELECT eo.organizer_id, eo.officer_id, eo.assignment_role,
                          " . self::OFFICER_NAME . " AS full_name, p.position_name
                   FROM ssc_event_organizers eo
                   JOIN ssc_officers o ON o.officer_id = eo.officer_id " . self::OFFICER_JOINS . "
                   LEFT JOIN ssc_positions p ON p.position_id = o.position_id
                   WHERE eo.event_id = :id
                   ORDER BY full_name ASC";
        $stmt = $this->db->prepare($orgSql);
        $stmt->execute([':id' => $id]);
        $event['organizers'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT schedule_id, activity_title, activity_description, start_time, end_time,
                    assigned_person, display_order
             FROM ssc_event_schedules WHERE event_id = :id
             ORDER BY display_order ASC, start_time ASC"
        );
        $stmt->execute([':id' => $id]);
        $event['schedules'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT attachment_id, file_name, file_type, uploaded_at
             FROM ssc_event_attachments WHERE event_id = :id ORDER BY uploaded_at DESC"
        );
        $stmt->execute([':id' => $id]);
        $event['attachments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $event;
    }

    /* ------------------------------------------------------------------
     * Create / update (with organizers and schedules) in one transaction
     * ---------------------------------------------------------------- */

    /**
     * @param int|null $id           null to create
     * @param array    $d            validated event fields
     * @param array    $organizers   [['officer_id' => int, 'assignment_role' => ?string], ...]
     * @param array    $schedules    ordered list of schedule items
     * @param string   $targetStatus 'draft' or 'published' (ignored for edits of published events)
     * @return int event_id
     */
    public function saveEvent(?int $id, array $d, array $organizers, array $schedules, int $userId, string $targetStatus): int
    {
        $this->db->beginTransaction();
        try {
            $fields = [
                ':title'      => $d['event_title'],
                ':description' => $d['event_description'],
                ':category'   => $d['category_id'],
                ':term'       => $d['term_id'],
                ':venue'      => $d['venue'],
                ':start_date' => $d['start_date'],
                ':start_time' => $d['start_time'],
                ':end_date'   => $d['end_date'],
                ':end_time'   => $d['end_time'],
                ':poster'     => $d['poster_path'],
                ':max'        => $d['max_participants'],
                ':deadline'   => $d['registration_deadline'],
                ':notes'      => $d['additional_notes'],
            ];
            $now = date('Y-m-d H:i:s');

            if ($id === null) {
                $publish = $targetStatus === 'published';
                $stmt = $this->db->prepare(
                    "INSERT INTO ssc_events
                        (event_title, event_description, category_id, term_id, venue,
                         start_date, start_time, end_date, end_time, poster_path,
                         max_participants, registration_deadline, additional_notes,
                         event_status, created_by, published_by, published_at)
                     VALUES
                        (:title, :description, :category, :term, :venue,
                         :start_date, :start_time, :end_date, :end_time, :poster,
                         :max, :deadline, :notes,
                         :status, :created_by, :published_by, :published_at)"
                );
                $stmt->execute($fields + [
                    ':status'       => $publish ? 'published' : 'draft',
                    ':created_by'   => $userId,
                    ':published_by' => $publish ? $userId : null,
                    ':published_at' => $publish ? $now : null,
                ]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $lock = $this->db->prepare("SELECT event_status FROM ssc_events WHERE event_id = :id FOR UPDATE");
                $lock->execute([':id' => $id]);
                $current = $lock->fetchColumn();
                if ($current === false) {
                    throw new RuntimeException('Event not found.');
                }
                if (!in_array($current, ['draft', 'published'], true)) {
                    throw new RuntimeException('Completed or cancelled events can no longer be edited.');
                }

                $stmt = $this->db->prepare(
                    "UPDATE ssc_events SET
                        event_title = :title, event_description = :description,
                        category_id = :category, term_id = :term, venue = :venue,
                        start_date = :start_date, start_time = :start_time,
                        end_date = :end_date, end_time = :end_time,
                        poster_path = COALESCE(:poster, poster_path),
                        max_participants = :max, registration_deadline = :deadline,
                        additional_notes = :notes, updated_at = NOW()
                     WHERE event_id = :id"
                );
                $stmt->execute($fields + [':id' => $id]);

                if ($current === 'draft' && $targetStatus === 'published') {
                    $pub = $this->db->prepare(
                        "UPDATE ssc_events SET event_status = 'published',
                                published_by = :by, published_at = :at
                         WHERE event_id = :id"
                    );
                    $pub->execute([':by' => $userId, ':at' => $now, ':id' => $id]);
                }
            }

            $this->syncOrganizers($id, $organizers);
            $this->syncSchedules($id, $schedules);

            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function syncOrganizers(int $eventId, array $organizers): void
    {
        $del = $this->db->prepare("DELETE FROM ssc_event_organizers WHERE event_id = :id");
        $del->execute([':id' => $eventId]);

        $ins = $this->db->prepare(
            "INSERT INTO ssc_event_organizers (event_id, officer_id, assignment_role)
             VALUES (:event_id, :officer_id, :role)"
        );
        foreach ($organizers as $org) {
            $ins->execute([
                ':event_id'   => $eventId,
                ':officer_id' => $org['officer_id'],
                ':role'       => $org['assignment_role'],
            ]);
        }
    }

    private function syncSchedules(int $eventId, array $schedules): void
    {
        $del = $this->db->prepare("DELETE FROM ssc_event_schedules WHERE event_id = :id");
        $del->execute([':id' => $eventId]);

        $ins = $this->db->prepare(
            "INSERT INTO ssc_event_schedules
                (event_id, activity_title, activity_description, start_time, end_time, assigned_person, display_order)
             VALUES (:event_id, :title, :description, :start_time, :end_time, :person, :ord)"
        );
        foreach (array_values($schedules) as $i => $item) {
            $ins->execute([
                ':event_id'    => $eventId,
                ':title'       => $item['activity_title'],
                ':description' => $item['activity_description'],
                ':start_time'  => $item['start_time'],
                ':end_time'    => $item['end_time'],
                ':person'      => $item['assigned_person'],
                ':ord'         => $i + 1,
            ]);
        }
    }

    /* ------------------------------------------------------------------
     * Status changes and deletion
     * ---------------------------------------------------------------- */

    /** Applies publish / cancel / complete. Returns [ok, message]. */
    public function applyTransition(int $id, string $action, int $userId): array
    {
        if (!isset(self::TRANSITIONS[$action])) {
            return [false, 'Unknown status action.'];
        }
        $rule = self::TRANSITIONS[$action];

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT event_status FROM ssc_events WHERE event_id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $current = $stmt->fetchColumn();

            if ($current === false) {
                $this->db->rollBack();
                return [false, 'Event not found.'];
            }
            if (!in_array($current, $rule['from'], true)) {
                $this->db->rollBack();
                return [false, "This event cannot be {$rule['to']} from its current status ($current)."];
            }

            if ($action === 'publish') {
                $upd = $this->db->prepare(
                    "UPDATE ssc_events SET event_status = 'published', published_by = :by,
                            published_at = :at, updated_at = NOW() WHERE event_id = :id"
                );
                $upd->execute([':by' => $userId, ':at' => date('Y-m-d H:i:s'), ':id' => $id]);
            } else {
                $upd = $this->db->prepare(
                    "UPDATE ssc_events SET event_status = :status, updated_at = NOW() WHERE event_id = :id"
                );
                $upd->execute([':status' => $rule['to'], ':id' => $id]);
            }

            $this->db->commit();
            return [true, 'Event ' . $rule['to'] . '.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Deletes a draft event (organizers, schedules and attachments cascade).
     * Returns [ok, message, filePathsToRemove].
     */
    public function deleteDraft(int $id, ?int $onlyOwnedBy): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT event_status, created_by, poster_path FROM ssc_events WHERE event_id = :id FOR UPDATE"
            );
            $stmt->execute([':id' => $id]);
            $event = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$event) {
                $this->db->rollBack();
                return [false, 'Event not found.', []];
            }
            if ($event['event_status'] !== 'draft') {
                $this->db->rollBack();
                return [false, 'Only draft events can be deleted.', []];
            }
            if ($onlyOwnedBy !== null && (int) $event['created_by'] !== $onlyOwnedBy) {
                $this->db->rollBack();
                return [false, 'You can only delete drafts that you created.', []];
            }

            $files = [];
            if (!empty($event['poster_path'])) {
                $files[] = $event['poster_path'];
            }
            $att = $this->db->prepare("SELECT file_path FROM ssc_event_attachments WHERE event_id = :id");
            $att->execute([':id' => $id]);
            foreach ($att->fetchAll(PDO::FETCH_COLUMN) as $path) {
                $files[] = $path;
            }

            $del = $this->db->prepare("DELETE FROM ssc_events WHERE event_id = :id");
            $del->execute([':id' => $id]);

            $this->db->commit();
            return [true, 'Draft event deleted.', $files];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Status-based action rules (the controller intersects these with permissions). */
    public function statusActions(string $status): array
    {
        switch ($status) {
            case 'draft':
                return ['edit', 'publish', 'cancel', 'delete'];
            case 'published':
                return ['edit', 'complete', 'cancel'];
            default:
                return [];
        }
    }

    /* ------------------------------------------------------------------
     * Attachments
     * ---------------------------------------------------------------- */

    public function addAttachment(int $eventId, string $name, string $path, string $type, int $userId): array
    {
        $stmt = $this->db->prepare(
            "INSERT INTO ssc_event_attachments (event_id, file_name, file_path, file_type, uploaded_by)
             VALUES (:event_id, :name, :path, :type, :user)"
        );
        $stmt->execute([
            ':event_id' => $eventId,
            ':name'     => $name,
            ':path'     => $path,
            ':type'     => $type,
            ':user'     => $userId,
        ]);
        $id = (int) $this->db->lastInsertId();

        $row = $this->db->prepare(
            "SELECT attachment_id, file_name, file_type, uploaded_at
             FROM ssc_event_attachments WHERE attachment_id = :id"
        );
        $row->execute([':id' => $id]);
        return $row->fetch(PDO::FETCH_ASSOC);
    }

    public function getAttachment(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT a.*, e.event_status
             FROM ssc_event_attachments a
             JOIN ssc_events e ON e.event_id = a.event_id
             WHERE a.attachment_id = :id"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Removes the record and returns the stored file path (or null when not found). */
    public function deleteAttachment(int $id): ?string
    {
        $att = $this->getAttachment($id);
        if (!$att) {
            return null;
        }
        $stmt = $this->db->prepare("DELETE FROM ssc_event_attachments WHERE attachment_id = :id");
        $stmt->execute([':id' => $id]);
        return $att['file_path'];
    }
}