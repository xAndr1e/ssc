<?php
/**
 * ConcernModel
 *
 * All database operations for the SSC Student Concern & Grievance Ticketing module.
 * Uploaded files are never stored in MySQL; only metadata and relative paths.
 *
 * ADAPT-HERE (same assumptions as DocumentModel)
 *   - Names come from em_employees (first_name, last_name) or enr_applicants
 *     (first_name, surname) through ssc_users -> ssc_officers -> enr_students.
 *   - Users with no officer record fall back to their role name (ssc_roles.role_name).
 *   - CATEGORIES, DEFAULT_PRIORITY and DUE_DAYS are plain constants (there is no
 *     category-management module). Students never choose a priority.
 *
 * Visibility (viewer array: user_id, is_super, is_admin)
 *   superadmin : every ticket
 *   admin      : every NON-confidential ticket, plus tickets they filed or are assigned to
 *   staff      : tickets they filed or are assigned to
 *   Confidential tickets are therefore visible only to the requester, the assignee and
 *   superadmins. A ticket the viewer may not see is reported as "not found".
 *
 * Views
 *   'mine'   : tickets the viewer filed (the "My Submitted Tickets" list and its stats)
 *   'manage' : the staff/admin queue (assigned tickets for staff; the wider scope above for
 *              admins; every ticket for superadmins). Own tickets are left out of the queue
 *              for everyone except superadmins.
 *
 * Overdue = due_at has passed and the ticket is open, in progress or reopened.
 * (Awaiting Response is not counted: the ball is with the requester.)
 *
 * Every write that touches more than one table runs inside a transaction, and the ticket
 * row is locked (FOR UPDATE) so two people cannot move the same ticket at once.
 */

/** A business-rule failure with a user-safe message. getCode() is the HTTP status (404, 409, 422). */
class ConcernException extends RuntimeException
{
}

class ConcernModel
{
    public const CATEGORIES = [
        'Academic Concerns',
        'Student Organization Concerns',
        'Event and Activity Concerns',
        'Facilities and Campus Concerns',
        'Student Welfare',
        'Complaints and Grievances',
        'Other Concerns',
    ];

    public const PRIORITIES      = ['low', 'normal', 'high', 'urgent'];
    public const STATUSES        = ['open', 'in_progress', 'awaiting_response', 'resolved', 'closed', 'reopened'];
    public const ACTIVE_STATUSES = ['open', 'in_progress', 'awaiting_response', 'reopened'];

    public const STATUS_LABELS = [
        'open'              => 'Open',
        'in_progress'       => 'In Progress',
        'awaiting_response' => 'Awaiting Response',
        'resolved'          => 'Resolved',
        'closed'            => 'Closed',
        'reopened'          => 'Reopened',
    ];

    public const PRIORITY_LABELS = [
        'low'    => 'Low',
        'normal' => 'Normal',
        'high'   => 'High',
        'urgent' => 'Urgent',
    ];

    /** Priority given by the system when a concern is submitted (default: normal). */
    private const DEFAULT_PRIORITY = [
        'Student Welfare'           => 'high',
        'Complaints and Grievances' => 'high',
    ];

    /** Days allowed before a ticket of this priority is overdue. */
    private const DUE_DAYS = ['urgent' => 1, 'high' => 3, 'normal' => 7, 'low' => 14];

    /** Activity types a requester may see in the status timeline. Everything else is staff-only. */
    private const STUDENT_LOG_TYPES = [
        'ticket_submitted', 'status_changed', 'ticket_resolved',
        'ticket_closed', 'ticket_reopened', 'reopen_requested',
    ];

    private const SORTS = [
        'newest'   => 't.submitted_at DESC, t.ticket_id DESC',
        'oldest'   => 't.submitted_at ASC, t.ticket_id ASC',
        'updated'  => 't.updated_at DESC, t.ticket_id DESC',
        'priority' => "FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.submitted_at ASC",
    ];

    private const OVERDUE_SQL = "(t.due_at IS NOT NULL AND t.due_at < NOW()
        AND t.status IN ('open', 'in_progress', 'reopened'))";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ------------------------------------------------------------------
     * Workflow rules
     * ---------------------------------------------------------------- */

    /**
     * Statuses a ticket may move to from $from.
     * $level: 'staff' (assignee), 'admin' (admin), 'super' (superadmin).
     */
    public static function allowedTransitions(string $from, string $level): array
    {
        $map = [
            'open'              => ['in_progress'],
            'reopened'          => ['in_progress'],
            'in_progress'       => ['awaiting_response', 'resolved'],
            'awaiting_response' => ['in_progress', 'resolved'],
            'resolved'          => ['reopened'],
            'closed'            => [],
        ];
        $allowed = $map[$from] ?? [];

        if ($level === 'admin' || $level === 'super') {
            if ($from === 'resolved') {
                $allowed[] = 'closed';
            }
            if ($from === 'closed') {
                $allowed[] = 'reopened';
            }
        }
        // Administrative closure: a superadmin may close any ticket that is still active.
        if ($level === 'super' && in_array($from, self::ACTIVE_STATUSES, true)) {
            $allowed[] = 'closed';
        }
        return $allowed;
    }

    /* ------------------------------------------------------------------
     * Name resolution (aliases are fixed strings chosen in this file, never user input)
     * ---------------------------------------------------------------- */

    private function nameJoins(string $a, string $userColumn): string
    {
        return "
        LEFT JOIN ssc_users u_$a ON u_$a.user_id = $userColumn
        LEFT JOIN ssc_officers o_$a ON o_$a.officer_id = u_$a.officer_id
        LEFT JOIN em_employees emp_$a ON emp_$a.employee_id = o_$a.employee_id
        LEFT JOIN enr_students stu_$a ON stu_$a.student_number = o_$a.student_number
        LEFT JOIN enr_applicants app_$a ON app_$a.applicant_id = stu_$a.applicant_id
        LEFT JOIN ssc_roles rl_$a ON rl_$a.role_id = u_$a.role_id";
    }

    private function nameExpr(string $a): string
    {
        return "COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', emp_$a.first_name, emp_$a.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', app_$a.first_name, app_$a.surname)), ''),
            rl_$a.role_name,
            'Unknown')";
    }

    /* ------------------------------------------------------------------
     * Users
     * ---------------------------------------------------------------- */

    /** Account still active in the database (a suspended user loses access mid-session). */
    public function isActiveUser(int $userId): bool
    {
        $stmt = $this->db->prepare("SELECT status FROM ssc_users WHERE user_id = :id");
        $stmt->execute([':id' => $userId]);
        return $stmt->fetchColumn() === 'active';
    }

    public function getUserName(int $userId): string
    {
        $stmt = $this->db->prepare(
            "SELECT " . $this->nameExpr('n') . " FROM ssc_users au "
            . $this->nameJoins('n', 'au.user_id') . " WHERE au.user_id = :id"
        );
        $stmt->execute([':id' => $userId]);
        return (string) ($stmt->fetchColumn() ?: 'Unknown');
    }

    /** Active users whose role is superadmin, admin or staff. */
    private function assignableWhere(): string
    {
        $roleKey = "LOWER(REPLACE(REPLACE(REPLACE(TRIM(rl_p.role_name), ' ', ''), '_', ''), '-', ''))";
        return "au.status = 'active' AND $roleKey IN ('superadmin', 'admin', 'staff')";
    }

    public function getAssignableUsers(): array
    {
        $sql = "SELECT au.user_id, " . $this->nameExpr('p') . " AS name, rl_p.role_name AS role_name
                FROM ssc_users au " . $this->nameJoins('p', 'au.user_id') . "
                WHERE " . $this->assignableWhere() . "
                ORDER BY name ASC";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function isAssignableUser(int $userId, int $requesterId): bool
    {
        $sql = "SELECT 1 FROM ssc_users au " . $this->nameJoins('p', 'au.user_id') . "
                WHERE " . $this->assignableWhere() . "
                  AND au.user_id = :id AND au.user_id <> :requester";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $userId, ':requester' => $requesterId]);
        return (bool) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Visibility and filters
     * ---------------------------------------------------------------- */

    /** Tickets this viewer may open at all. */
    private function visibleClause(array $viewer, array &$params): string
    {
        if (!empty($viewer['is_super'])) {
            return '1 = 1';
        }
        $params[':vis_uid_a'] = (int) $viewer['user_id'];
        $params[':vis_uid_b'] = (int) $viewer['user_id'];

        $parts = ['t.requester_id = :vis_uid_a', 't.assigned_to = :vis_uid_b'];
        if (!empty($viewer['is_admin'])) {
            $parts[] = 't.is_confidential = 0';
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    /** Scope of a list or the stat cards. */
    private function scopeClause(array $viewer, string $view, array &$params): string
    {
        if ($view !== 'manage') {
            $params[':mine_uid'] = (int) $viewer['user_id'];
            return 't.requester_id = :mine_uid';
        }
        if (!empty($viewer['is_super'])) {
            return '1 = 1';
        }

        $params[':man_uid_a'] = (int) $viewer['user_id'];
        if (!empty($viewer['is_admin'])) {
            $params[':man_uid_b'] = (int) $viewer['user_id'];
            return '((t.is_confidential = 0 OR t.assigned_to = :man_uid_a) AND t.requester_id <> :man_uid_b)';
        }
        return 't.assigned_to = :man_uid_a';
    }

    private function validDate(string $value): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value;
    }

    /** Returns extra " AND ..." conditions for the user-chosen filters. */
    private function filterSql(array $f, array $viewer, string $view, array &$params): string
    {
        $sql = '';

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $sql .= ' AND (t.ticket_reference LIKE :s1 OR t.subject LIKE :s2)';
            $params[':s1'] = $like;
            $params[':s2'] = $like;
        }

        $category = (string) ($f['category'] ?? '');
        if (in_array($category, self::CATEGORIES, true)) {
            $sql .= ' AND t.category = :category';
            $params[':category'] = $category;
        }

        $status = (string) ($f['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $sql .= ' AND t.status = :status';
            $params[':status'] = $status;
        }

        $priority = (string) ($f['priority'] ?? '');
        if (in_array($priority, self::PRIORITIES, true)) {
            $sql .= ' AND t.priority = :priority';
            $params[':priority'] = $priority;
        }

        $from = (string) ($f['date_from'] ?? '');
        if ($from !== '' && $this->validDate($from)) {
            $sql .= ' AND DATE(t.submitted_at) >= :date_from';
            $params[':date_from'] = $from;
        }

        $to = (string) ($f['date_to'] ?? '');
        if ($to !== '' && $this->validDate($to)) {
            $sql .= ' AND DATE(t.submitted_at) <= :date_to';
            $params[':date_to'] = $to;
        }

        // Assignment and overdue filters only exist in the staff/admin queue.
        if ($view === 'manage') {
            $assigned = (string) ($f['assigned_to'] ?? '');
            if ($assigned === 'me') {
                $sql .= ' AND t.assigned_to = :f_assigned';
                $params[':f_assigned'] = (int) $viewer['user_id'];
            } elseif ($assigned === 'unassigned') {
                $sql .= ' AND t.assigned_to IS NULL';
            } elseif (ctype_digit($assigned) && (int) $assigned > 0) {
                $sql .= ' AND t.assigned_to = :f_assigned';
                $params[':f_assigned'] = (int) $assigned;
            }

            if (($f['overdue'] ?? '') === '1') {
                $sql .= ' AND ' . self::OVERDUE_SQL;
            }
        }

        return $sql;
    }

    /* ------------------------------------------------------------------
     * Listing, stats and details
     * ---------------------------------------------------------------- */

    public function listTickets(array $filters, array $viewer, string $view, int $page, int $perPage): array
    {
        $params = [];
        $where  = $this->scopeClause($viewer, $view, $params) . $this->filterSql($filters, $viewer, $view, $params);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_concern_tickets t WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;
        $order      = self::SORTS[(string) ($filters['sort'] ?? '')] ?? self::SORTS['newest'];

        $sql = "SELECT t.ticket_id, t.ticket_reference, t.requester_id, t.assigned_to, t.category, t.subject,
                       t.priority, t.status, t.is_confidential, t.submitted_at, t.updated_at,
                       t.resolved_at, t.closed_at, t.due_at,
                       " . self::OVERDUE_SQL . " AS is_overdue,
                       " . $this->nameExpr('req') . " AS requester_name,
                       " . $this->nameExpr('asg') . " AS assigned_name
                FROM ssc_concern_tickets t
                " . $this->nameJoins('req', 't.requester_id')
                  . $this->nameJoins('asg', 't.assigned_to') . "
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
            'tickets'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /** Counts for the summary cards; they follow the scope only, never the filters. */
    public function getStats(array $viewer, string $view): array
    {
        $params = [];
        $scope  = $this->scopeClause($viewer, $view, $params);

        $sql = "SELECT COUNT(*) AS total,
                       COALESCE(SUM(t.status IN ('open', 'reopened')), 0) AS open_count,
                       COALESCE(SUM(t.status = 'in_progress'), 0)         AS in_progress_count,
                       COALESCE(SUM(t.status = 'awaiting_response'), 0)   AS awaiting_count,
                       COALESCE(SUM(t.status = 'resolved'), 0)            AS resolved_count,
                       COALESCE(SUM(t.status = 'closed'), 0)              AS closed_count,
                       COALESCE(SUM(" . self::OVERDUE_SQL . "), 0)         AS overdue_count
                FROM ssc_concern_tickets t
                WHERE $scope";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'total'             => (int) $r['total'],
            'open'              => (int) $r['open_count'],
            'in_progress'       => (int) $r['in_progress_count'],
            'awaiting_response' => (int) $r['awaiting_count'],
            'resolved'          => (int) $r['resolved_count'],
            'closed'            => (int) $r['closed_count'],
            'overdue'           => (int) $r['overdue_count'],
        ];
    }

    /** One ticket the viewer may see, or null (a missing and a forbidden ticket look the same). */
    public function getTicket(int $id, array $viewer): ?array
    {
        $params = [':id' => $id];
        $scope  = $this->visibleClause($viewer, $params);

        $sql = "SELECT t.*,
                       " . self::OVERDUE_SQL . " AS is_overdue,
                       " . $this->nameExpr('req') . " AS requester_name,
                       " . $this->nameExpr('asg') . " AS assigned_name
                FROM ssc_concern_tickets t
                " . $this->nameJoins('req', 't.requester_id')
                  . $this->nameJoins('asg', 't.assigned_to') . "
                WHERE t.ticket_id = :id AND $scope";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** $includeInternal must be true only for personnel; students never receive internal notes. */
    public function getMessages(int $ticketId, bool $includeInternal): array
    {
        $sql = "SELECT m.message_id, m.sender_id, m.message, m.is_internal, m.created_at,
                       " . $this->nameExpr('snd') . " AS sender_name
                FROM ssc_concern_messages m
                " . $this->nameJoins('snd', 'm.sender_id') . "
                WHERE m.ticket_id = :id" . ($includeInternal ? '' : ' AND m.is_internal = 0') . "
                ORDER BY m.created_at ASC, m.message_id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $ticketId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Attachments on internal notes are hidden from anyone who may not see internal notes. */
    public function getAttachments(int $ticketId, bool $includeInternal): array
    {
        $sql = "SELECT a.attachment_id, a.message_id, a.uploaded_by, a.original_filename, a.file_type,
                       a.file_size, a.uploaded_at,
                       " . $this->nameExpr('upl') . " AS uploaded_by_name
                FROM ssc_concern_attachments a
                LEFT JOIN ssc_concern_messages m ON m.message_id = a.message_id
                " . $this->nameJoins('upl', 'a.uploaded_by') . "
                WHERE a.ticket_id = :id" . ($includeInternal ? '' : ' AND (a.message_id IS NULL OR m.is_internal = 0)') . "
                ORDER BY a.uploaded_at ASC, a.attachment_id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $ticketId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Internal row (with stored path) for one attachment. The caller MUST check that the
     * viewer may see the ticket and, when message_is_internal = 1, may see internal notes.
     */
    public function getAttachmentRow(int $attachmentId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT a.*, COALESCE(m.is_internal, 0) AS message_is_internal
             FROM ssc_concern_attachments a
             LEFT JOIN ssc_concern_messages m ON m.message_id = a.message_id
             WHERE a.attachment_id = :id"
        );
        $stmt->execute([':id' => $attachmentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Full history for personnel; the requester's status timeline otherwise. */
    public function getLogs(int $ticketId, bool $fullHistory): array
    {
        $filter = $fullHistory ? '' : " AND l.action_type IN ('" . implode("','", self::STUDENT_LOG_TYPES) . "')";
        $sql = "SELECT l.log_id, l.user_id, l.action_type, l.action_description, l.created_at,
                       " . $this->nameExpr('lg') . " AS user_name
                FROM ssc_concern_activity_logs l
                " . $this->nameJoins('lg', 'l.user_id') . "
                WHERE l.ticket_id = :id$filter
                ORDER BY l.created_at ASC, l.log_id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $ticketId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** True while a resolved ticket has a reopen request that nobody has acted on yet. */
    public function hasPendingReopenRequest(int $ticketId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_concern_activity_logs l
             JOIN ssc_concern_tickets t ON t.ticket_id = l.ticket_id
             WHERE l.ticket_id = :id AND t.status = 'resolved'
               AND l.action_type = 'reopen_requested' AND l.created_at >= t.resolved_at"
        );
        $stmt->execute([':id' => $ticketId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /* ------------------------------------------------------------------
     * Internal helpers
     * ---------------------------------------------------------------- */

    private function transaction(callable $work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function lockTicket(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_concern_tickets WHERE ticket_id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ConcernException('Ticket not found.', 404);
        }
        return $row;
    }

    /** Activity entry. Descriptions must never contain message text. */
    public function log(int $ticketId, int $userId, string $type, string $description): void
    {
        $this->db->prepare(
            "INSERT INTO ssc_concern_activity_logs (ticket_id, user_id, action_type, action_description)
             VALUES (:ticket, :user, :type, :description)"
        )->execute([
            ':ticket'      => $ticketId,
            ':user'        => $userId,
            ':type'        => $type,
            ':description' => $description,
        ]);
    }

    private function insertMessage(int $ticketId, int $senderId, string $text, bool $internal): int
    {
        $this->db->prepare(
            "INSERT INTO ssc_concern_messages (ticket_id, sender_id, message, is_internal)
             VALUES (:ticket, :sender, :message, :internal)"
        )->execute([
            ':ticket'   => $ticketId,
            ':sender'   => $senderId,
            ':message'  => $text,
            ':internal' => $internal ? 1 : 0,
        ]);
        return (int) $this->db->lastInsertId();
    }

    private function touch(int $ticketId): void
    {
        $this->db->prepare("UPDATE ssc_concern_tickets SET updated_at = NOW() WHERE ticket_id = :id")
            ->execute([':id' => $ticketId]);
    }

    /**
     * @param array $files each: original_name, stored_name, path, mime, size
     */
    private function insertAttachments(int $ticketId, ?int $messageId, int $userId, array $files): void
    {
        if (!$files) {
            return;
        }
        $stmt = $this->db->prepare(
            "INSERT INTO ssc_concern_attachments
                (ticket_id, message_id, uploaded_by, original_filename, stored_filename, file_path, file_type, file_size)
             VALUES (:ticket, :message, :user, :original, :stored, :path, :type, :size)"
        );
        foreach ($files as $f) {
            $stmt->execute([
                ':ticket'   => $ticketId,
                ':message'  => $messageId,
                ':user'     => $userId,
                ':original' => $f['original_name'],
                ':stored'   => $f['stored_name'],
                ':path'     => $f['path'],
                ':type'     => $f['mime'],
                ':size'     => $f['size'],
            ]);
        }
        $n = count($files);
        $this->log($ticketId, $userId, 'attachment_uploaded', 'Uploaded ' . $n . ' attachment' . ($n === 1 ? '' : 's') . '.');
    }

    /** Applies a status the caller has already validated, and logs it. */
    private function changeStatus(array $t, string $to, int $actorId, string $suffix = ''): void
    {
        $sets = ['status = :status', 'updated_at = NOW()'];
        if ($to === 'resolved') {
            $sets[] = 'resolved_at = NOW()';
            $sets[] = 'closed_at = NULL';
        } elseif ($to === 'closed') {
            $sets[] = 'closed_at = NOW()';
        } elseif ($to === 'reopened') {
            $sets[] = 'resolved_at = NULL';
            $sets[] = 'closed_at = NULL';
            $sets[] = 'due_at = DATE_ADD(NOW(), INTERVAL ' . self::DUE_DAYS[$t['priority']] . ' DAY)';
        }

        $this->db->prepare("UPDATE ssc_concern_tickets SET " . implode(', ', $sets) . " WHERE ticket_id = :id")
            ->execute([':status' => $to, ':id' => $t['ticket_id']]);

        $types = ['resolved' => 'ticket_resolved', 'closed' => 'ticket_closed', 'reopened' => 'ticket_reopened'];
        $this->log(
            (int) $t['ticket_id'],
            $actorId,
            $types[$to] ?? 'status_changed',
            'Status changed from ' . self::STATUS_LABELS[$t['status']] . ' to ' . self::STATUS_LABELS[$to] . $suffix . '.'
        );
    }

    /* ------------------------------------------------------------------
     * Tickets
     * ---------------------------------------------------------------- */

    /**
     * @param array $d     category, subject, description, is_confidential (bool)
     * @param array $files uploaded files already stored (see insertAttachments)
     * @return array ticket_id, ticket_reference
     */
    public function createTicket(array $d, int $userId, array $files): array
    {
        return $this->transaction(function () use ($d, $userId, $files): array {
            $priority = self::DEFAULT_PRIORITY[$d['category']] ?? 'normal';
            $days     = (int) self::DUE_DAYS[$priority];

            // The real reference needs the new ticket_id, so a random placeholder is used first.
            $placeholder = 'TMP' . bin2hex(random_bytes(12));

            $this->db->prepare(
                "INSERT INTO ssc_concern_tickets
                    (ticket_reference, requester_id, category, subject, description, priority,
                     status, is_confidential, submitted_at, due_at)
                 VALUES
                    (:ref, :requester, :category, :subject, :description, :priority,
                     'open', :confidential, NOW(), DATE_ADD(NOW(), INTERVAL $days DAY))"
            )->execute([
                ':ref'          => $placeholder,
                ':requester'    => $userId,
                ':category'     => $d['category'],
                ':subject'      => $d['subject'],
                ':description'  => $d['description'],
                ':priority'     => $priority,
                ':confidential' => $d['is_confidential'] ? 1 : 0,
            ]);
            $id = (int) $this->db->lastInsertId();

            $reference = sprintf('SSC-%s-%06d', date('Y'), $id);
            $this->db->prepare("UPDATE ssc_concern_tickets SET ticket_reference = :ref WHERE ticket_id = :id")
                ->execute([':ref' => $reference, ':id' => $id]);

            $this->log($id, $userId, 'ticket_submitted', 'Ticket submitted.');
            $this->insertAttachments($id, null, $userId, $files);

            return ['ticket_id' => $id, 'ticket_reference' => $reference];
        });
    }

    /**
     * Adds a message or internal note, optionally with attachments.
     * @param array       $allowedStatuses statuses in which this message may be sent (re-checked under lock)
     * @param string|null $moveTo          status to move to as part of the reply (for example in_progress)
     * @return int message_id
     */
    public function addMessage(
        int $ticketId,
        int $senderId,
        string $text,
        bool $internal,
        array $files,
        array $allowedStatuses,
        ?string $moveTo = null
    ): int {
        return $this->transaction(function () use ($ticketId, $senderId, $text, $internal, $files, $allowedStatuses, $moveTo): int {
            $t = $this->lockTicket($ticketId);
            if (!in_array($t['status'], $allowedStatuses, true)) {
                throw new ConcernException('The ticket status changed. Please refresh and try again.', 409);
            }

            $messageId = $this->insertMessage($ticketId, $senderId, $text, $internal);
            $this->touch($ticketId);
            $this->log(
                $ticketId,
                $senderId,
                $internal ? 'internal_note_added' : 'message_sent',
                $internal ? 'Internal note added.' : 'Message sent.'
            );
            $this->insertAttachments($ticketId, $messageId, $senderId, $files);

            if ($moveTo !== null && $moveTo !== $t['status']) {
                $this->changeStatus($t, $moveTo, $senderId, ' (requester replied)');
            }
            return $messageId;
        });
    }

    /**
     * Moves a ticket to a new status if the actor's level allows it. Used for every status change.
     * @param string      $level 'staff' | 'admin' | 'super'
     * @param string|null $note  optional message to the requester, sent with the change
     */
    public function transition(int $ticketId, string $to, int $actorId, string $level, ?string $note): void
    {
        $this->transaction(function () use ($ticketId, $to, $actorId, $level, $note): void {
            $t = $this->lockTicket($ticketId);
            if (!in_array($to, self::allowedTransitions($t['status'], $level), true)) {
                throw new ConcernException('That status change is not allowed for this ticket.', 409);
            }

            $this->changeStatus($t, $to, $actorId);

            if ($note !== null && $note !== '') {
                $this->insertMessage($ticketId, $actorId, $note, false);
                $this->log($ticketId, $actorId, 'message_sent', 'Message sent.');
            }
        });
    }

    /** A requester asks for a resolved ticket to be reopened. Staff decide; nothing changes status here. */
    public function requestReopen(int $ticketId, int $userId, string $reason): void
    {
        $this->transaction(function () use ($ticketId, $userId, $reason): void {
            $t = $this->lockTicket($ticketId);
            if ($t['status'] !== 'resolved') {
                throw new ConcernException('Only resolved tickets can be reopened.', 409);
            }
            if ($this->hasPendingReopenRequest($ticketId)) {
                throw new ConcernException('A reopen request is already waiting for review.', 409);
            }

            $this->insertMessage($ticketId, $userId, $reason, false);
            $this->touch($ticketId);
            $this->log($ticketId, $userId, 'reopen_requested', 'Requested reopening of the ticket.');
        });
    }

    /** @return array assigned_to, assigned_name */
    public function assignTicket(int $ticketId, ?int $assigneeId, int $actorId): array
    {
        return $this->transaction(function () use ($ticketId, $assigneeId, $actorId): array {
            $t = $this->lockTicket($ticketId);
            if ($t['status'] === 'closed') {
                throw new ConcernException('Closed tickets cannot be changed. Reopen the ticket first.', 409);
            }
            if ($assigneeId !== null && !$this->isAssignableUser($assigneeId, (int) $t['requester_id'])) {
                throw new ConcernException('That user cannot be assigned to this ticket.', 422);
            }

            $current = $t['assigned_to'] === null ? null : (int) $t['assigned_to'];
            if ($current === $assigneeId) {
                throw new ConcernException($assigneeId === null
                    ? 'The ticket is already unassigned.'
                    : 'The ticket is already assigned to that user.', 409);
            }

            $this->db->prepare("UPDATE ssc_concern_tickets SET assigned_to = :a, updated_at = NOW() WHERE ticket_id = :id")
                ->execute([':a' => $assigneeId, ':id' => $ticketId]);

            $newName = $assigneeId === null ? null : $this->getUserName($assigneeId);
            if ($assigneeId === null) {
                $description = 'Unassigned (was ' . $this->getUserName((int) $current) . ').';
            } else {
                $description = 'Assigned to ' . $newName . '.';
            }
            $this->log($ticketId, $actorId, 'ticket_assigned', $description);

            return ['assigned_to' => $assigneeId, 'assigned_name' => $newName];
        });
    }

    /** Changes priority and shifts the due date by the difference in allowed days. */
    public function updatePriority(int $ticketId, string $priority, int $actorId): void
    {
        $this->transaction(function () use ($ticketId, $priority, $actorId): void {
            $t = $this->lockTicket($ticketId);
            if ($t['status'] === 'closed') {
                throw new ConcernException('Closed tickets cannot be changed. Reopen the ticket first.', 409);
            }
            if ($t['priority'] === $priority) {
                throw new ConcernException('The ticket already has that priority.', 409);
            }

            $newDays = (int) self::DUE_DAYS[$priority];
            $due = $t['due_at'] === null
                ? "DATE_ADD(NOW(), INTERVAL $newDays DAY)"
                : 'DATE_ADD(due_at, INTERVAL ' . ($newDays - (int) self::DUE_DAYS[$t['priority']]) . ' DAY)';

            $this->db->prepare(
                "UPDATE ssc_concern_tickets SET priority = :p, due_at = $due, updated_at = NOW() WHERE ticket_id = :id"
            )->execute([':p' => $priority, ':id' => $ticketId]);

            $this->log(
                $ticketId,
                $actorId,
                'priority_changed',
                'Priority changed from ' . self::PRIORITY_LABELS[$t['priority']] . ' to ' . self::PRIORITY_LABELS[$priority] . '.'
            );
        });
    }
}