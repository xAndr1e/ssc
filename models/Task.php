<?php
/**
 * TaskModel
 *
 * All database operations and business rules for the SSC Task Management module.
 *
 * ADAPT-HERE (same assumptions as EventModel, not verifiable from the schema dump):
 *   - Officer names come from em_employees (first_name, last_name) or
 *     enr_applicants (first_name, surname) through ssc_officers. Edit OFFICER_JOINS /
 *     OFFICER_NAME if those columns differ.
 *   - ssc_positions.position_name is the position label.
 *
 * Design notes
 *   - "Overdue" is never stored. It is computed by OVERDUE from due date/time + task_status.
 *   - Overall progress is computed from assignment rows (completed / total).
 *   - The overall task_status follows the assignments (see recomputeStatus) unless an
 *     administrator changes it manually through applyTransition().
 */
class TaskModel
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

    /** Derived: open task whose deadline (date, plus time when set) has passed. */
    private const OVERDUE = "(t.task_status IN ('pending','in_progress') AND (
        t.due_date < CURDATE()
        OR (t.due_date = CURDATE() AND t.due_time IS NOT NULL AND t.due_time < CURTIME())))";

    private const STATUS_LABELS = [
        'pending'     => 'Pending',
        'in_progress' => 'In Progress',
        'completed'   => 'Completed',
        'cancelled'   => 'Cancelled',
    ];

    /** Manual status transitions an administrator may apply. */
    private const TRANSITIONS = [
        'start'    => ['from' => ['pending'],                'to' => 'in_progress'],
        'complete' => ['from' => ['pending', 'in_progress'], 'to' => 'completed'],
        'reopen'   => ['from' => ['completed'],              'to' => 'in_progress'],
        'cancel'   => ['from' => ['pending', 'in_progress'], 'to' => 'cancelled'],
        'restore'  => ['from' => ['cancelled'],              'to' => 'pending'],
    ];

    private const FIELD_LABELS = [
        'task_title'        => 'title',
        'task_description'  => 'description',
        'task_instructions' => 'instructions',
        'category_id'       => 'category',
        'term_id'           => 'academic term',
        'start_date'        => 'start date',
        'due_date'          => 'due date',
        'due_time'          => 'due time',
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
        return $this->db->query(
            "SELECT category_id, category_name FROM ssc_task_categories
             WHERE status = 'active' ORDER BY category_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getTerms(): array
    {
        return $this->db->query(
            "SELECT term_id, term_name, status FROM ssc_terms ORDER BY start_date DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Active officers from the Officer Directory (no duplicate officer data). */
    public function getOfficers(): array
    {
        $sql = "SELECT o.officer_id, " . self::OFFICER_NAME . " AS full_name, p.position_name
                FROM ssc_officers o " . self::OFFICER_JOINS . "
                LEFT JOIN ssc_positions p ON p.position_id = o.position_id
                WHERE o.officer_status = 'active'
                ORDER BY full_name ASC";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The officer record linked to a portal user (null when the user has none). */
    public function getOfficerIdForUser(int $userId): ?int
    {
        $stmt = $this->db->prepare("SELECT officer_id FROM ssc_users WHERE user_id = :id");
        $stmt->execute([':id' => $userId]);
        $value = $stmt->fetchColumn();
        return $value ? (int) $value : null;
    }

    public function categoryExists(int $id): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM ssc_task_categories WHERE category_id = :id AND status = 'active'"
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

    /** How many of the given officer IDs exist and are active. */
    public function countActiveOfficers(array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt  = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_officers WHERE officer_status = 'active' AND officer_id IN ($marks)"
        );
        $stmt->execute(array_values($ids));
        return (int) $stmt->fetchColumn();
    }

    private function officerName(int $officerId): string
    {
        $sql = "SELECT " . self::OFFICER_NAME . " FROM ssc_officers o " . self::OFFICER_JOINS . "
                WHERE o.officer_id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $officerId]);
        $name = $stmt->fetchColumn();
        return $name !== false ? (string) $name : 'Unknown';
    }

    /* ------------------------------------------------------------------
     * Visibility scope
     *   ['all' => bool, 'officer_id' => ?int, 'user_id' => int]
     *   Staff (all = false) only see tasks that have an assignment for their officer record.
     * ---------------------------------------------------------------- */

    private function scopeClause(array $scope, array &$params): string
    {
        if (!empty($scope['all'])) {
            return '1 = 1';
        }
        if (empty($scope['officer_id'])) {
            return '1 = 0';
        }
        $params[':scope_officer'] = (int) $scope['officer_id'];
        return "EXISTS (SELECT 1 FROM ssc_task_assignments sc
                        WHERE sc.task_id = t.task_id AND sc.officer_id = :scope_officer)";
    }

    public function isVisible(int $taskId, array $scope): bool
    {
        $params = [':tid' => $taskId];
        $sql = "SELECT 1 FROM ssc_tasks t WHERE t.task_id = :tid AND " . $this->scopeClause($scope, $params);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Listing, statistics and details
     * ---------------------------------------------------------------- */

    private function buildWhere(array $f, array $scope): array
    {
        $params = [];
        $where  = [$this->scopeClause($scope, $params)];

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $or   = [
                't.task_title LIKE :s1',
                "EXISTS (SELECT 1 FROM ssc_task_assignments sa
                         JOIN ssc_officers o ON o.officer_id = sa.officer_id " . self::OFFICER_JOINS . "
                         WHERE sa.task_id = t.task_id AND " . self::OFFICER_NAME . " LIKE :s2)",
            ];
            $params[':s1'] = $like;
            $params[':s2'] = $like;
            if (preg_match('/^(?:tsk-?)?(\d+)$/i', $search, $m)) {
                $or[] = 't.task_id = :s3';
                $params[':s3'] = (int) $m[1];
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        $status = (string) ($f['status'] ?? '');
        if (isset(self::STATUS_LABELS[$status])) {
            $where[] = 't.task_status = :status';
            $params[':status'] = $status;
        }

        $priority = (string) ($f['priority'] ?? '');
        if (in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
            $where[] = 't.priority = :priority';
            $params[':priority'] = $priority;
        }

        if (!empty($f['category_id'])) {
            $where[] = 't.category_id = :category_id';
            $params[':category_id'] = (int) $f['category_id'];
        }

        if (!empty($f['term_id'])) {
            $where[] = 't.term_id = :term_id';
            $params[':term_id'] = (int) $f['term_id'];
        }

        switch ((string) ($f['assignment'] ?? '')) {
            case 'mine':
                if (empty($scope['officer_id'])) {
                    $where[] = '1 = 0';
                } else {
                    $where[] = "EXISTS (SELECT 1 FROM ssc_task_assignments sm
                                WHERE sm.task_id = t.task_id AND sm.officer_id = :mine_officer)";
                    $params[':mine_officer'] = (int) $scope['officer_id'];
                }
                break;
            case 'by_me':
                $where[] = "(t.created_by = :by_me1 OR EXISTS (SELECT 1 FROM ssc_task_assignments sb
                            WHERE sb.task_id = t.task_id AND sb.assigned_by = :by_me2))";
                $params[':by_me1'] = (int) $scope['user_id'];
                $params[':by_me2'] = (int) $scope['user_id'];
                break;
        }

        switch ((string) ($f['date_filter'] ?? '')) {
            case 'today':
                $where[] = "t.due_date = CURDATE() AND t.task_status IN ('pending','in_progress')";
                break;
            case 'upcoming':
                $where[] = "t.due_date > CURDATE() AND t.task_status IN ('pending','in_progress')";
                break;
            case 'overdue':
                $where[] = self::OVERDUE;
                break;
        }

        return [implode(' AND ', $where), $params];
    }

    private static function progress(int $total, int $done, string $status): int
    {
        if ($total === 0) {
            return $status === 'completed' ? 100 : 0;
        }
        return (int) round($done / $total * 100);
    }

    public function listTasks(array $filters, int $page, int $perPage, array $scope): array
    {
        [$where, $params] = $this->buildWhere($filters, $scope);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_tasks t WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;

        $sql = "SELECT t.task_id, t.task_title, t.task_description, t.category_id, t.term_id,
                       t.priority, t.start_date, t.due_date, t.due_time, t.task_status, t.created_by,
                       c.category_name, tm.term_name,
                       " . self::OVERDUE . " AS is_overdue,
                       (SELECT COUNT(*) FROM ssc_task_assignments a
                         WHERE a.task_id = t.task_id) AS assignment_total,
                       (SELECT COUNT(*) FROM ssc_task_assignments a
                         WHERE a.task_id = t.task_id AND a.assignment_status = 'completed') AS assignment_done
                FROM ssc_tasks t
                LEFT JOIN ssc_task_categories c ON c.category_id = t.category_id
                LEFT JOIN ssc_terms tm ON tm.term_id = t.term_id
                WHERE $where
                ORDER BY FIELD(t.task_status, 'in_progress', 'pending', 'completed', 'cancelled'),
                         t.due_date ASC, t.task_id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($tasks as &$task) {
            $task['is_overdue'] = (bool) $task['is_overdue'];
            $task['progress']   = self::progress((int) $task['assignment_total'], (int) $task['assignment_done'], $task['task_status']);
        }
        unset($task);
        $this->attachAssignees($tasks);

        return [
            'tasks'       => $tasks,
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /** Adds an "assignees" list (officer, status) to each task in the page. */
    private function attachAssignees(array &$tasks): void
    {
        if (!$tasks) {
            return;
        }
        $ids   = array_column($tasks, 'task_id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $sql   = "SELECT a.task_id, a.officer_id, a.assignment_status, " . self::OFFICER_NAME . " AS full_name
                  FROM ssc_task_assignments a
                  JOIN ssc_officers o ON o.officer_id = a.officer_id " . self::OFFICER_JOINS . "
                  WHERE a.task_id IN ($marks)
                  ORDER BY full_name ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_values($ids));

        $byTask = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byTask[$row['task_id']][] = [
                'officer_id'        => (int) $row['officer_id'],
                'full_name'         => $row['full_name'],
                'assignment_status' => $row['assignment_status'],
            ];
        }
        foreach ($tasks as &$task) {
            $task['assignees'] = $byTask[$task['task_id']] ?? [];
        }
    }

    public function getStats(array $scope): array
    {
        [$where, $params] = $this->buildWhere([], $scope);
        $sql = "SELECT COUNT(*) AS total,
                       SUM(t.task_status = 'pending')     AS pending,
                       SUM(t.task_status = 'in_progress') AS in_progress,
                       SUM(t.task_status = 'completed')   AS completed,
                       SUM(" . self::OVERDUE . ")         AS overdue
                FROM ssc_tasks t WHERE $where";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total'       => (int) ($row['total'] ?? 0),
            'pending'     => (int) ($row['pending'] ?? 0),
            'in_progress' => (int) ($row['in_progress'] ?? 0),
            'completed'   => (int) ($row['completed'] ?? 0),
            'overdue'     => (int) ($row['overdue'] ?? 0),
        ];
    }

    /** Full task record with assignments, attachments, comments and history (null if not visible). */
    public function getTask(int $id, array $scope): ?array
    {
        $params   = [':id' => $id];
        $scopeSql = $this->scopeClause($scope, $params);

        $sql = "SELECT t.*, c.category_name, tm.term_name,
                       " . self::OVERDUE . " AS is_overdue,
                       (SELECT COUNT(*) FROM ssc_task_assignments a
                         WHERE a.task_id = t.task_id) AS assignment_total,
                       (SELECT COUNT(*) FROM ssc_task_assignments a
                         WHERE a.task_id = t.task_id AND a.assignment_status = 'completed') AS assignment_done,
                       " . self::OFFICER_NAME . " AS creator_name
                FROM ssc_tasks t
                LEFT JOIN ssc_task_categories c ON c.category_id = t.category_id
                LEFT JOIN ssc_terms tm ON tm.term_id = t.term_id
                LEFT JOIN ssc_users u ON u.user_id = t.created_by
                LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
                WHERE t.task_id = :id AND $scopeSql";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            return null;
        }

        $task['is_overdue'] = (bool) $task['is_overdue'];
        $task['progress']   = self::progress((int) $task['assignment_total'], (int) $task['assignment_done'], $task['task_status']);

        $stmt = $this->db->prepare(
            "SELECT a.assignment_id, a.officer_id, a.assignment_status, a.assignment_remarks,
                    a.assigned_at, a.completed_at, a.updated_at,
                    " . self::OFFICER_NAME . " AS full_name, p.position_name
             FROM ssc_task_assignments a
             JOIN ssc_officers o ON o.officer_id = a.officer_id " . self::OFFICER_JOINS . "
             LEFT JOIN ssc_positions p ON p.position_id = o.position_id
             WHERE a.task_id = :id
             ORDER BY full_name ASC"
        );
        $stmt->execute([':id' => $id]);
        $task['assignments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT x.attachment_id, x.file_name, x.file_type, x.uploaded_by, x.uploaded_at,
                    " . self::OFFICER_NAME . " AS uploader_name
             FROM ssc_task_attachments x
             LEFT JOIN ssc_users u ON u.user_id = x.uploaded_by
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE x.task_id = :id ORDER BY x.uploaded_at DESC, x.attachment_id DESC"
        );
        $stmt->execute([':id' => $id]);
        $task['attachments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT cm.comment_id, cm.user_id, cm.comment_content, cm.created_at,
                    " . self::OFFICER_NAME . " AS author_name
             FROM ssc_task_comments cm
             LEFT JOIN ssc_users u ON u.user_id = cm.user_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE cm.task_id = :id ORDER BY cm.created_at ASC, cm.comment_id ASC"
        );
        $stmt->execute([':id' => $id]);
        $task['comments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT l.log_id, l.action_type, l.action_description, l.created_at,
                    " . self::OFFICER_NAME . " AS user_name
             FROM ssc_task_activity_logs l
             LEFT JOIN ssc_users u ON u.user_id = l.user_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE l.task_id = :id ORDER BY l.created_at DESC, l.log_id DESC"
        );
        $stmt->execute([':id' => $id]);
        $task['history'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $task;
    }

    /* ------------------------------------------------------------------
     * Activity log + automatic status
     * ---------------------------------------------------------------- */

    private function log(int $taskId, int $userId, string $type, string $description): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO ssc_task_activity_logs (task_id, user_id, action_type, action_description)
             VALUES (:task, :user, :type, :description)"
        );
        $stmt->execute([
            ':task'        => $taskId,
            ':user'        => $userId > 0 ? $userId : null,
            ':type'        => $type,
            ':description' => $description,
        ]);
    }

    /**
     * Keeps the overall status in step with the assignments. Must run inside a transaction
     * (callers have already locked the task row). Cancelled tasks are never touched.
     */
    private function recomputeStatus(int $taskId, int $userId): void
    {
        $stmt = $this->db->prepare("SELECT task_status FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
        $stmt->execute([':id' => $taskId]);
        $old = $stmt->fetchColumn();
        if ($old === false || $old === 'cancelled') {
            return;
        }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(assignment_status = 'completed')   AS done,
                    SUM(assignment_status = 'in_progress') AS progressing
             FROM ssc_task_assignments WHERE task_id = :id"
        );
        $stmt->execute([':id' => $taskId]);
        $row   = $stmt->fetch(PDO::FETCH_ASSOC);
        $total = (int) $row['total'];
        if ($total === 0) {
            return;
        }
        $done        = (int) $row['done'];
        $progressing = (int) $row['progressing'];

        if ($done === $total) {
            $new = 'completed';
        } elseif ($done > 0 || $progressing > 0) {
            $new = 'in_progress';
        } else {
            $new = $old === 'completed' ? 'pending' : $old;
        }
        if ($new === $old) {
            return;
        }

        $upd = $this->db->prepare(
            "UPDATE ssc_tasks SET task_status = :status, completed_at = :completed WHERE task_id = :id"
        );
        $upd->execute([
            ':status'    => $new,
            ':completed' => $new === 'completed' ? date('Y-m-d H:i:s') : null,
            ':id'        => $taskId,
        ]);

        if ($new === 'completed') {
            $this->log($taskId, $userId, 'TASK_COMPLETED', 'All assigned officers completed their assignments. Task completed.');
        } else {
            $this->log($taskId, $userId, 'STATUS_CHANGED',
                'Status changed from ' . self::STATUS_LABELS[$old] . ' to ' . self::STATUS_LABELS[$new] . '.');
        }
    }

    /* ------------------------------------------------------------------
     * Create / update (task + assignments + log in one transaction)
     * ---------------------------------------------------------------- */

    /**
     * @param int|null $id          null to create
     * @param array    $d           validated task fields
     * @param array    $assignments [['officer_id' => int, 'assignment_remarks' => ?string], ...]
     * @return int task_id
     * @throws RuntimeException with a user-safe message for business-rule failures
     */
    public function saveTask(?int $id, array $d, array $assignments, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $fields = [
                ':title'        => $d['task_title'],
                ':description'  => $d['task_description'],
                ':instructions' => $d['task_instructions'],
                ':category'     => $d['category_id'],
                ':term'         => $d['term_id'],
                ':priority'     => $d['priority'],
                ':start_date'   => $d['start_date'],
                ':due_date'     => $d['due_date'],
                ':due_time'     => $d['due_time'],
            ];

            if ($id === null) {
                $stmt = $this->db->prepare(
                    "INSERT INTO ssc_tasks
                        (task_title, task_description, task_instructions, category_id, term_id,
                         priority, start_date, due_date, due_time, task_status, created_by)
                     VALUES
                        (:title, :description, :instructions, :category, :term,
                         :priority, :start_date, :due_date, :due_time, 'pending', :created_by)"
                );
                $stmt->execute($fields + [':created_by' => $userId]);
                $id = (int) $this->db->lastInsertId();

                $this->log($id, $userId, 'TASK_CREATED', 'Task created: ' . $d['task_title']);
                $this->syncAssignments($id, $assignments, $userId);
            } else {
                $lock = $this->db->prepare("SELECT * FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
                $lock->execute([':id' => $id]);
                $old = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$old) {
                    throw new RuntimeException('Task not found.');
                }
                if (!in_array($old['task_status'], ['pending', 'in_progress'], true)) {
                    throw new RuntimeException('Completed or cancelled tasks cannot be edited. Reopen or restore the task first.');
                }

                $stmt = $this->db->prepare(
                    "UPDATE ssc_tasks SET
                        task_title = :title, task_description = :description,
                        task_instructions = :instructions, category_id = :category, term_id = :term,
                        priority = :priority, start_date = :start_date,
                        due_date = :due_date, due_time = :due_time
                     WHERE task_id = :id"
                );
                $stmt->execute($fields + [':id' => $id]);

                $changed = [];
                foreach (self::FIELD_LABELS as $column => $label) {
                    if ((string) ($old[$column] ?? '') !== (string) ($d[$column] ?? '')) {
                        $changed[] = $label;
                    }
                }
                if ($changed) {
                    $this->log($id, $userId, 'TASK_UPDATED', 'Task updated (' . implode(', ', $changed) . ').');
                }
                if ($old['priority'] !== $d['priority']) {
                    $this->log($id, $userId, 'PRIORITY_CHANGED',
                        'Priority changed from ' . ucfirst($old['priority']) . ' to ' . ucfirst($d['priority']) . '.');
                }

                $this->syncAssignments($id, $assignments, $userId);
                $this->recomputeStatus($id, $userId);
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

    /** Adds new officers, removes unselected ones, updates remarks. Existing progress is kept. */
    private function syncAssignments(int $taskId, array $assignments, int $userId): void
    {
        $stmt = $this->db->prepare("SELECT officer_id, assignment_remarks FROM ssc_task_assignments WHERE task_id = :id");
        $stmt->execute([':id' => $taskId]);
        $existing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(int) $row['officer_id']] = $row['assignment_remarks'];
        }

        $wanted = [];
        foreach ($assignments as $a) {
            $wanted[(int) $a['officer_id']] = $a['assignment_remarks'];
        }

        $del = $this->db->prepare("DELETE FROM ssc_task_assignments WHERE task_id = :task AND officer_id = :officer");
        foreach (array_diff_key($existing, $wanted) as $officerId => $_) {
            $del->execute([':task' => $taskId, ':officer' => $officerId]);
            $this->log($taskId, $userId, 'TASK_UNASSIGNED', 'Removed ' . $this->officerName($officerId) . ' from the task.');
        }

        $ins = $this->db->prepare(
            "INSERT INTO ssc_task_assignments (task_id, officer_id, assignment_remarks, assigned_by)
             VALUES (:task, :officer, :remarks, :by)"
        );
        foreach (array_diff_key($wanted, $existing) as $officerId => $remarks) {
            $ins->execute([':task' => $taskId, ':officer' => $officerId, ':remarks' => $remarks, ':by' => $userId]);
            $this->log($taskId, $userId, 'TASK_ASSIGNED', 'Assigned to ' . $this->officerName($officerId) . '.');
        }

        $upd = $this->db->prepare(
            "UPDATE ssc_task_assignments SET assignment_remarks = :remarks
             WHERE task_id = :task AND officer_id = :officer"
        );
        foreach (array_intersect_key($wanted, $existing) as $officerId => $remarks) {
            if ((string) $existing[$officerId] !== (string) $remarks) {
                $upd->execute([':remarks' => $remarks, ':task' => $taskId, ':officer' => $officerId]);
            }
        }
    }

    /* ------------------------------------------------------------------
     * Status, priority, assignment progress, deletion
     * ---------------------------------------------------------------- */

    /** Manual transitions available for a stored status. */
    public function statusActions(string $status): array
    {
        $out = [];
        foreach (self::TRANSITIONS as $action => $rule) {
            if (in_array($status, $rule['from'], true)) {
                $out[] = $action;
            }
        }
        return $out;
    }

    /** Applies start / complete / reopen / cancel / restore. Returns [ok, message]. */
    public function applyTransition(int $id, string $action, int $userId): array
    {
        if (!isset(self::TRANSITIONS[$action])) {
            return [false, 'Unknown status action.'];
        }
        $rule = self::TRANSITIONS[$action];

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT task_status FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $current = $stmt->fetchColumn();

            if ($current === false) {
                $this->db->rollBack();
                return [false, 'Task not found.'];
            }
            if (!in_array($current, $rule['from'], true)) {
                $this->db->rollBack();
                return [false, 'That action is not available for a ' . strtolower(self::STATUS_LABELS[$current]) . ' task.'];
            }

            $new = $rule['to'];
            $upd = $this->db->prepare(
                "UPDATE ssc_tasks SET task_status = :status, completed_at = :completed WHERE task_id = :id"
            );
            $upd->execute([
                ':status'    => $new,
                ':completed' => $new === 'completed' ? date('Y-m-d H:i:s') : null,
                ':id'        => $id,
            ]);

            if ($action === 'complete') {
                // Progress comes from assignments, so finishing the task finishes open assignments.
                $this->db->prepare(
                    "UPDATE ssc_task_assignments SET assignment_status = 'completed', completed_at = NOW()
                     WHERE task_id = :id AND assignment_status <> 'completed'"
                )->execute([':id' => $id]);
                $this->log($id, $userId, 'TASK_COMPLETED', 'Task marked as completed.');
            } elseif ($action === 'cancel') {
                $this->log($id, $userId, 'TASK_CANCELLED', 'Task cancelled.');
            } else {
                if ($action === 'reopen') {
                    $this->db->prepare(
                        "UPDATE ssc_task_assignments SET assignment_status = 'in_progress', completed_at = NULL
                         WHERE task_id = :id AND assignment_status = 'completed'"
                    )->execute([':id' => $id]);
                }
                $this->log($id, $userId, 'STATUS_CHANGED',
                    'Status changed from ' . self::STATUS_LABELS[$current] . ' to ' . self::STATUS_LABELS[$new] . '.');
            }

            $this->db->commit();
            return [true, 'Task status changed to ' . strtolower(self::STATUS_LABELS[$new]) . '.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function changePriority(int $id, string $priority, int $userId): array
    {
        if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
            return [false, 'Invalid priority.'];
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT priority, task_status FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $this->db->rollBack();
                return [false, 'Task not found.'];
            }
            if (!in_array($row['task_status'], ['pending', 'in_progress'], true)) {
                $this->db->rollBack();
                return [false, 'Priority can only be changed on pending or in-progress tasks.'];
            }
            if ($row['priority'] === $priority) {
                $this->db->rollBack();
                return [false, 'The task already has that priority.'];
            }

            $this->db->prepare("UPDATE ssc_tasks SET priority = :p WHERE task_id = :id")
                ->execute([':p' => $priority, ':id' => $id]);
            $this->log($id, $userId, 'PRIORITY_CHANGED',
                'Priority changed from ' . ucfirst($row['priority']) . ' to ' . ucfirst($priority) . '.');

            $this->db->commit();
            return [true, 'Priority changed to ' . $priority . '.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Updates one officer's assignment, then re-derives the overall status. */
    public function updateAssignmentStatus(int $taskId, int $officerId, string $status, int $userId): array
    {
        if (!in_array($status, ['pending', 'in_progress', 'completed'], true)) {
            return [false, 'Invalid assignment status.'];
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT task_status FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
            $stmt->execute([':id' => $taskId]);
            $taskStatus = $stmt->fetchColumn();

            if ($taskStatus === false) {
                $this->db->rollBack();
                return [false, 'Task not found.'];
            }
            if (!in_array($taskStatus, ['pending', 'in_progress'], true)) {
                $this->db->rollBack();
                return [false, 'Assignments on completed or cancelled tasks are locked. Ask an administrator to reopen the task.'];
            }

            $stmt = $this->db->prepare(
                "SELECT assignment_status FROM ssc_task_assignments
                 WHERE task_id = :task AND officer_id = :officer FOR UPDATE"
            );
            $stmt->execute([':task' => $taskId, ':officer' => $officerId]);
            $current = $stmt->fetchColumn();

            if ($current === false) {
                $this->db->rollBack();
                return [false, 'Assignment not found.'];
            }
            if ($current === $status) {
                $this->db->rollBack();
                return [false, 'The assignment already has that status.'];
            }

            $this->db->prepare(
                "UPDATE ssc_task_assignments SET assignment_status = :status, completed_at = :completed
                 WHERE task_id = :task AND officer_id = :officer"
            )->execute([
                ':status'    => $status,
                ':completed' => $status === 'completed' ? date('Y-m-d H:i:s') : null,
                ':task'      => $taskId,
                ':officer'   => $officerId,
            ]);

            $labels = ['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed'];
            $this->log($taskId, $userId, 'STATUS_CHANGED',
                $this->officerName($officerId) . ' changed their assignment from ' . $labels[$current] . ' to ' . $labels[$status] . '.');

            $this->recomputeStatus($taskId, $userId);

            $this->db->commit();
            return [true, 'Assignment updated.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Deletes a task that has no recorded progress (cancel it instead otherwise).
     * Comments, assignments, logs and attachment rows cascade.
     * Returns [ok, message, filePathsToRemove].
     */
    public function deleteTask(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT task_status FROM ssc_tasks WHERE task_id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $status = $stmt->fetchColumn();

            if ($status === false) {
                $this->db->rollBack();
                return [false, 'Task not found.', []];
            }

            $stmt = $this->db->prepare(
                "SELECT COUNT(*) FROM ssc_task_assignments WHERE task_id = :id AND assignment_status = 'completed'"
            );
            $stmt->execute([':id' => $id]);
            if ($status === 'completed' || (int) $stmt->fetchColumn() > 0) {
                $this->db->rollBack();
                return [false, 'Tasks with completed work cannot be deleted. Cancel the task instead to keep its history.', []];
            }

            $stmt = $this->db->prepare("SELECT file_path FROM ssc_task_attachments WHERE task_id = :id");
            $stmt->execute([':id' => $id]);
            $files = $stmt->fetchAll(PDO::FETCH_COLUMN);

            $this->db->prepare("DELETE FROM ssc_tasks WHERE task_id = :id")->execute([':id' => $id]);

            $this->db->commit();
            return [true, 'Task deleted.', $files];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /* ------------------------------------------------------------------
     * Comments
     * ---------------------------------------------------------------- */

    public function addComment(int $taskId, int $userId, string $content): array
    {
        $this->db->prepare(
            "INSERT INTO ssc_task_comments (task_id, user_id, comment_content) VALUES (:task, :user, :content)"
        )->execute([':task' => $taskId, ':user' => $userId, ':content' => $content]);
        $id = (int) $this->db->lastInsertId();

        $stmt = $this->db->prepare(
            "SELECT cm.comment_id, cm.user_id, cm.comment_content, cm.created_at,
                    " . self::OFFICER_NAME . " AS author_name
             FROM ssc_task_comments cm
             LEFT JOIN ssc_users u ON u.user_id = cm.user_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . self::OFFICER_JOINS . "
             WHERE cm.comment_id = :id"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /* ------------------------------------------------------------------
     * Attachments
     * ---------------------------------------------------------------- */

    public function addAttachment(int $taskId, string $name, string $path, string $type, int $userId): int
    {
        $this->db->prepare(
            "INSERT INTO ssc_task_attachments (task_id, file_name, file_path, file_type, uploaded_by)
             VALUES (:task, :name, :path, :type, :user)"
        )->execute([
            ':task' => $taskId,
            ':name' => $name,
            ':path' => $path,
            ':type' => $type,
            ':user' => $userId,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function getAttachment(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT a.*, t.task_status
             FROM ssc_task_attachments a
             JOIN ssc_tasks t ON t.task_id = a.task_id
             WHERE a.attachment_id = :id"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Removes the record and returns the stored file path (null when not found). */
    public function deleteAttachment(int $id): ?string
    {
        $att = $this->getAttachment($id);
        if (!$att) {
            return null;
        }
        $this->db->prepare("DELETE FROM ssc_task_attachments WHERE attachment_id = :id")->execute([':id' => $id]);
        return $att['file_path'];
    }
}