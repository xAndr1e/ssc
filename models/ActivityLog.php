<?php
/**
 * ActivityLog
 *
 * Two jobs in one class:
 *
 * 1. WRITING  ActivityLog::write(...) records one activity in ssc_activity_logs. It is a static
 *    one-liner so any controller can call it. It never throws and never stops the request: if the
 *    log cannot be written, the failure goes to the PHP error log and the user's action carries on.
 *
 * 2. READING  An instance reads one combined feed made of
 *      - ssc_activity_logs (central table: logins, officers, organizations, events, users, reports ...)
 *      - the seven existing per-module tables (concerns, documents, tasks, duty, permits, elections, surveys)
 *    Old rows stay where they are. Nothing is copied and nothing is invented.
 *
 * Privacy rules applied to every read (screen, details and export)
 *   - Anonymous survey submissions are never shown (their user is NULL by design).
 *   - Ballot and vote events are never shown (BallotModel logs none; this is a guard for the future).
 *   - Duty attendance remarks and permit reviewer remarks are masked in descriptions.
 *   - Descriptions are plain text, cut to 500 characters, with control characters removed.
 *   - Passwords, typed login IDs, message text and votes are never written by this class.
 *
 * Collations: ssc_document_activity_logs is utf8mb4_unicode_ci while the other tables are
 * utf8mb4_general_ci, so every text column is converted to one collation before the tables are combined.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/sidebar-menu.php';

class ActivityLog
{
    /** module key => label. 'auth' and 'activity_logs' are added for logins and for log exports. */
    public const MODULES = [
        'auth'          => 'Authentication',
        'users'         => 'User Management',
        'officers'      => 'Officer Directory',
        'organizations' => 'Organization Management',
        'announcements' => 'Announcements',
        'events'        => 'Events',
        'tasks'         => 'Task Management',
        'duty'          => 'Duty Monitoring',
        'documents'     => 'Document Management',
        'permits'       => 'Permit Requests',
        'concerns'      => 'Student Concerns',
        'elections'     => 'Elections',
        'surveys'       => 'Surveys',
        'reports'       => 'Reports',
        'activity_logs' => 'Activity Logs',
    ];

    /** Action categories shown in the Action filter and column. */
    public const ACTIONS = [
        'login'          => 'Login',
        'logout'         => 'Logout',
        'login_failed'   => 'Failed login',
        'account_locked' => 'Account locked',
        'create'         => 'Create',
        'update'         => 'Update',
        'delete'         => 'Delete',
        'approve'        => 'Approve',
        'reject'         => 'Reject',
        'publish'        => 'Publish',
        'unpublish'      => 'Unpublish',
        'status_change'  => 'Status change',
        'assign'         => 'Assign',
        'comment'        => 'Comment',
        'upload'         => 'Upload',
        'submit'         => 'Submit',
        'cancel'         => 'Cancel',
        'archive'        => 'Archive / restore',
        'export'         => 'Export',
        'other'          => 'Other',
    ];

    /** Existing per-module tables: module key => [table, parent id column, record label]. */
    private const LEGACY = [
        'concerns'  => ['ssc_concern_activity_logs',  'ticket_id',   'Concern ticket'],
        'documents' => ['ssc_document_activity_logs', 'document_id', 'Document'],
        'tasks'     => ['ssc_task_activity_logs',     'task_id',     'Task'],
        'duty'      => ['ssc_duty_activity_logs',     'duty_id',     'Duty schedule'],
        'permits'   => ['ssc_permit_activity_logs',   'permit_id',   'Permit request'],
        'elections' => ['ssc_election_activity_logs', 'election_id', 'Election'],
        'surveys'   => ['ssc_survey_activity_logs',   'survey_id',   'Survey'],
    ];

    /** Label for the record id of rows in the central table. */
    private const CENTRAL_RECORD = [
        'auth' => 'User', 'users' => 'User account', 'officers' => 'Officer profile',
        'organizations' => 'Record', 'announcements' => 'Announcement', 'events' => 'Event',
        'tasks' => 'Task', 'reports' => 'Record', 'activity_logs' => 'Record',
    ];

    /** Raw action names written by the existing modules (lowercase) => category. Unknown names become "Other". */
    private const RAW = [
        // concerns
        'ticket_submitted' => 'create', 'status_changed' => 'status_change', 'ticket_resolved' => 'status_change',
        'ticket_closed' => 'status_change', 'ticket_reopened' => 'status_change', 'reopen_requested' => 'submit',
        'internal_note_added' => 'comment', 'message_sent' => 'comment', 'attachment_uploaded' => 'upload',
        'ticket_assigned' => 'assign', 'priority_changed' => 'update',
        // documents
        'upload' => 'create', 'update' => 'update', 'archive' => 'archive', 'restore' => 'archive',
        // tasks
        'task_created' => 'create', 'task_updated' => 'update', 'task_assigned' => 'assign', 'task_unassigned' => 'assign',
        'task_completed' => 'status_change', 'task_cancelled' => 'cancel',
        // duty
        'duty_created' => 'create', 'duty_updated' => 'update', 'officer_assigned' => 'assign', 'officer_removed' => 'assign',
        'duty_cancelled' => 'cancel', 'duty_completed' => 'status_change', 'attendance_recorded' => 'create',
        'attendance_updated' => 'update', 'report_submitted' => 'submit', 'report_reviewed' => 'status_change',
        // permits
        'created' => 'create', 'updated' => 'update', 'submitted' => 'submit', 'cancelled' => 'cancel',
        'attachment_deleted' => 'delete', 'review_started' => 'status_change', 'approved' => 'approve',
        'rejected' => 'reject', 'returned' => 'status_change',
        // elections
        'election_created' => 'create', 'election_updated' => 'update', 'election_published' => 'publish',
        'voting_opened' => 'status_change', 'voting_closed' => 'status_change', 'election_completed' => 'status_change',
        'election_cancelled' => 'cancel', 'results_published' => 'publish', 'position_added' => 'create',
        'position_updated' => 'update', 'position_removed' => 'delete', 'positions_reordered' => 'update',
        'voters_imported' => 'create', 'voter_added' => 'create', 'voter_eligibility_updated' => 'update',
        'voter_removed' => 'delete', 'candidate_submitted' => 'create', 'candidate_updated' => 'update',
        'candidate_approved' => 'approve', 'candidate_rejected' => 'reject', 'candidate_withdrawn' => 'cancel',
        // surveys
        'survey_created' => 'create', 'survey_updated' => 'update', 'survey_published' => 'publish',
        'survey_closed' => 'status_change', 'survey_archived' => 'archive', 'question_added' => 'create',
        'question_updated' => 'update', 'question_removed' => 'delete', 'questions_reordered' => 'update',
        'response_submitted' => 'submit', 'results_exported' => 'export',
    ];

    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];
    public const EXPORT_LIMIT     = 10000;

    private const DESC_MAX = 500;

    /** Rows that must never be shown, per legacy module. Needs alias l. */
    private const HIDDEN = [
        'surveys'   => "NOT (LOWER(l.action_type) = 'response_submitted' AND l.user_id IS NULL)",
        'elections' => "LOWER(l.action_type) NOT REGEXP '^(ballot|vote_|votes?$)'",
    ];

    private PDO $db;
    private static ?PDO $shared = null;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ==================================================================
     * Writing
     * ================================================================ */

    /**
     * Records one activity. Safe to call from anywhere: it never throws.
     *
     * @param string      $module      key of ActivityLog::MODULES
     * @param string      $action      key of ActivityLog::ACTIONS
     * @param int|null    $recordId    id of the affected record, when there is one
     * @param string      $description short plain-text sentence. Never put passwords, typed IDs, message text or votes here.
     * @param int|null    $userId      defaults to the signed-in user ($_SESSION['user_id'])
     */
    public static function write(string $module, string $action, ?int $recordId, string $description, ?int $userId = null, ?PDO $db = null): void
    {
        try {
            if (!isset(self::MODULES[$module]) || !isset(self::ACTIONS[$action])) {
                error_log('[ActivityLog] rejected unknown module/action: ' . $module . '/' . $action);
                return;
            }

            $userId ??= (int) ($_SESSION['user_id'] ?? 0);
            $db ??= self::shared();

            $db->prepare(
                'INSERT INTO ssc_activity_logs (user_id, module, action_type, record_id, description, ip_address)
                 VALUES (:user, :module, :action, :record, :description, :ip)'
            )->execute([
                ':user'        => $userId > 0 ? $userId : null,
                ':module'      => $module,
                ':action'      => $action,
                ':record'      => $recordId !== null && $recordId > 0 ? $recordId : null,
                ':description' => self::clean($description),
                ':ip'          => self::clientIp(),
            ]);
        } catch (Throwable $e) {
            error_log('[ActivityLog] could not record activity: ' . $e->getMessage());
        }
    }

    private static function shared(): PDO
    {
        return self::$shared ??= (new Database())->getConnection();
    }

    /**
     * The address the web server saw. Behind a proxy or CDN this is the proxy's address; if so, a trusted
     * forwarding header has to be read here deliberately (never trust X-Forwarded-For blindly).
     */
    private static function clientIp(): ?string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_substr($text, 0, self::DESC_MAX);
    }

    /* ==================================================================
     * Filters
     * ================================================================ */

    /** Adds a value and returns its unique placeholder. */
    private function bind(array &$p, $value): string
    {
        $name = ':p' . count($p);
        $p[$name] = $value;
        return $name;
    }

    /** Raw lowercase names that map to a category (central rows store the category itself). */
    private static function rawFor(string $category): array
    {
        return array_keys(array_filter(self::RAW, static fn(string $c): bool => $c === $category));
    }

    /** User ids whose resolved name contains the text (so a search can match "who did it"). */
    private function matchUserIds(string $q): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $st = $this->db->prepare(
            "SELECT u.user_id FROM ssc_users u
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id
             LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
             LEFT JOIN enr_students stu ON stu.student_number = o.student_number
             LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id
             WHERE TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)) LIKE :a
                OR TRIM(CONCAT_WS(' ', app.first_name, app.surname)) LIKE :b
             LIMIT 300"
        );
        $st->execute([':a' => $like, ':b' => $like]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Builds the combined query. Every filter is applied inside each branch, so each table is filtered
     * before the rows are combined and paged.
     *
     * @param array $f clean filters: q, module, action, user, range, from, to
     * @return array [sql of the combined rows, params]
     */
    private function union(array $f, array &$p, ?string $onlySource = null, ?int $onlyId = null): string
    {
        $userIds = ($f['q'] ?? '') !== '' ? $this->matchUserIds($f['q']) : [];
        $branches = [];

        $conditions = function (string $recordCol, string $descCol, string $actionCol, bool $central, ?string $moduleKey) use ($f, &$p, $userIds): array {
            $w = [];

            switch ($f['range'] ?? 'all') {
                case 'today':
                    $w[] = 'l.created_at >= CURDATE()';
                    break;
                case '7d':
                    $w[] = 'l.created_at >= CURDATE() - INTERVAL 6 DAY';
                    break;
                case '30d':
                    $w[] = 'l.created_at >= CURDATE() - INTERVAL 29 DAY';
                    break;
                case 'custom':
                    if (!empty($f['from'])) {
                        $w[] = 'l.created_at >= ' . $this->bind($p, $f['from']);
                    }
                    if (!empty($f['to'])) {
                        $w[] = 'l.created_at < ' . $this->bind($p, $f['to']) . ' + INTERVAL 1 DAY';
                    }
                    break;
            }

            if (!empty($f['user'])) {
                $w[] = 'l.user_id = ' . $this->bind($p, (int) $f['user']);
            }

            if (!empty($f['action'])) {
                if ($central) {
                    $w[] = "l.$actionCol = " . $this->bind($p, $f['action']);
                } elseif ($f['action'] === 'other') {
                    $known = [];
                    foreach (array_keys(self::RAW) as $v) {
                        $known[] = $this->bind($p, $v);
                    }
                    $w[] = "LOWER(l.$actionCol) NOT IN (" . implode(',', $known) . ')';
                } else {
                    $raw = self::rawFor($f['action']);
                    if (!$raw) {
                        $w[] = '1 = 0';
                    } else {
                        $in = [];
                        foreach ($raw as $v) {
                            $in[] = $this->bind($p, $v);
                        }
                        $w[] = "LOWER(l.$actionCol) IN (" . implode(',', $in) . ')';
                    }
                }
            }

            if (($f['q'] ?? '') !== '') {
                $like = '%' . addcslashes($f['q'], '%_\\') . '%';
                $or = ["l.$descCol LIKE " . $this->bind($p, $like)];
                if ($userIds) {
                    $or[] = 'l.user_id IN (' . implode(',', $userIds) . ')';
                }
                if (preg_match('/^#?(\d{1,10})$/', $f['q'], $m)) {
                    $or[] = "l.$recordCol = " . $this->bind($p, (int) $m[1]);
                }
                $w[] = '(' . implode(' OR ', $or) . ')';
            }

            if ($moduleKey !== null && isset(self::HIDDEN[$moduleKey])) {
                $w[] = self::HIDDEN[$moduleKey];
            }
            return $w;
        };

        $wantLegacy = function (string $key) use ($f, $onlySource): bool {
            if ($onlySource !== null) {
                return $onlySource === $key;
            }
            return empty($f['module']) || $f['module'] === $key;
        };

        foreach (self::LEGACY as $key => [$table, $recordCol, $label]) {
            if (!$wantLegacy($key)) {
                continue;
            }
            $w = $conditions($recordCol, 'action_description', 'action_type', false, $key);
            if ($onlyId !== null) {
                $w[] = 'l.log_id = ' . $this->bind($p, $onlyId);
            }
            $branches[] = "SELECT '$key' AS module, '$key' AS src, l.log_id AS log_id,
                    CONVERT(l.action_type USING utf8mb4) COLLATE utf8mb4_general_ci AS action_type,
                    CONVERT(l.action_description USING utf8mb4) COLLATE utf8mb4_general_ci AS description,
                    l.user_id AS user_id, l.$recordCol AS record_id, NULL AS ip_address, l.created_at AS created_at
                FROM $table l" . ($w ? ' WHERE ' . implode(' AND ', $w) : '');
        }

        $wantCentral = $onlySource === null ? true : $onlySource === 'central';
        if ($wantCentral) {
            $w = $conditions('record_id', 'description', 'action_type', true, null);
            if (!empty($f['module'])) {
                $w[] = 'l.module = ' . $this->bind($p, $f['module']);
            }
            if ($onlyId !== null) {
                $w[] = 'l.log_id = ' . $this->bind($p, $onlyId);
            }
            $branches[] = "SELECT l.module AS module, 'central' AS src, l.log_id AS log_id,
                    l.action_type AS action_type, l.description AS description,
                    l.user_id AS user_id, l.record_id AS record_id, l.ip_address AS ip_address, l.created_at AS created_at
                FROM ssc_activity_logs l" . ($w ? ' WHERE ' . implode(' AND ', $w) : '');
        }

        return $branches ? implode("\nUNION ALL\n", $branches) : 'SELECT NULL AS module, NULL AS src, NULL AS log_id, NULL AS action_type, NULL AS description, NULL AS user_id, NULL AS record_id, NULL AS ip_address, NULL AS created_at FROM DUAL WHERE 1 = 0';
    }

    /* ==================================================================
     * Reading
     * ================================================================ */

    /** One page of the feed plus the summary numbers for the same filters. */
    public function feed(array $f, int $page, int $perPage, bool $all = false): array
    {
        $p = [];
        $union = $this->union($f, $p);

        $st = $this->db->prepare("SELECT COUNT(*) AS total, COUNT(DISTINCT f.user_id) AS users, COUNT(DISTINCT f.module) AS modules FROM ($union) f");
        $this->run($st, $p);
        $s = $st->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'users' => 0, 'modules' => 0];
        $total = (int) $s['total'];

        if ($all) {
            $limit = self::EXPORT_LIMIT;
            $page = 1;
            $pages = 1;
        } else {
            $limit = $perPage;
            $pages = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $pages);
        }
        $offset = ($page - 1) * $limit;

        $st = $this->db->prepare("SELECT f.* FROM ($union) f ORDER BY f.created_at DESC, f.src ASC, f.log_id DESC LIMIT $limit OFFSET $offset");
        $this->run($st, $p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows'    => $this->shape($rows, $offset),
            'summary' => ['total' => $total, 'users' => (int) $s['users'], 'modules' => (int) $s['modules']],
            'page'    => $page,
            'per_page' => $all ? max(1, count($rows)) : $perPage,
            'total'   => $total,
            'total_pages' => $pages,
            'truncated'   => $all && $total > self::EXPORT_LIMIT,
        ];
    }

    /** One entry for the details view. Hidden rows cannot be fetched by id either. */
    public function find(string $source, int $id): ?array
    {
        if ($source !== 'central' && !isset(self::LEGACY[$source])) {
            return null;
        }
        $p = [];
        $union = $this->union(['range' => 'all'], $p, $source, $id);
        $st = $this->db->prepare("SELECT f.* FROM ($union) f LIMIT 1");
        $this->run($st, $p);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return $this->shape([$row], 0)[0];
    }

    private function run(PDOStatement $st, array $p): void
    {
        foreach ($p as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->execute();
    }

    /** Adds names, roles, labels and masked descriptions. One lookup for the whole page, no per-row queries. */
    private function shape(array $rows, int $offset): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn($r) => $r['user_id'] !== null ? (int) $r['user_id'] : null, $rows))));
        $people = $this->people($ids);

        $out = [];
        foreach ($rows as $i => $r) {
            $uid = $r['user_id'] !== null ? (int) $r['user_id'] : null;
            $raw = (string) $r['action_type'];
            $central = $r['src'] === 'central';
            $category = $central ? (isset(self::ACTIONS[$raw]) ? $raw : 'other') : (self::RAW[strtolower($raw)] ?? 'other');
            $module = (string) $r['module'];

            $recordLabel = null;
            if ($r['record_id'] !== null) {
                $label = $central ? (self::CENTRAL_RECORD[$module] ?? 'Record') : (self::LEGACY[$module][2] ?? 'Record');
                $recordLabel = $label . ' #' . (int) $r['record_id'];
            }

            $out[] = [
                'n'            => $offset + $i + 1,
                'source'       => (string) $r['src'],
                'log_id'       => (int) $r['log_id'],
                'created_at'   => date('M d, Y h:i A', (int) strtotime((string) $r['created_at'])),
                'user_id'      => $uid,
                'user_name'    => $uid === null ? 'System' : ($people[$uid]['name'] ?? ('User #' . $uid)),
                'role'         => $uid === null ? '—' : ($people[$uid]['role'] ?? '—'),
                'module'       => $module,
                'module_label' => self::MODULES[$module] ?? ucfirst($module),
                'action'       => $category,
                'action_label' => self::ACTIONS[$category],
                'raw_action'   => $central ? null : ucfirst(str_replace('_', ' ', strtolower($raw))),
                'description'  => $this->describe((string) $r['description'], $module, strtolower($raw)),
                'ip_address'   => $r['ip_address'] !== null ? (string) $r['ip_address'] : null,
                'record'       => $recordLabel,
            ];
        }
        return $out;
    }

    /** Masks the parts of descriptions that can carry personal remarks. */
    private function describe(string $text, string $module, string $rawLower): string
    {
        if ($module === 'duty' && in_array($rawLower, ['attendance_updated', 'attendance_recorded'], true)) {
            $text = (string) preg_replace('/remarks: ".*"\)/s', 'remarks: [hidden])', $text);
        }
        if ($module === 'permits' && in_array($rawLower, ['approved', 'rejected', 'returned'], true)) {
            $text = (string) preg_replace('/ Remarks: .*$/s', ' Remarks: [hidden]', $text);
        }
        return self::clean($text);
    }

    /** [user_id => ['name' => ..., 'role' => ...]] in one query. */
    private function people(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $rows = $this->db->query(
            "SELECT u.user_id, r.role_name,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)), ''),
                             NULLIF(TRIM(CONCAT_WS(' ', app.first_name, app.surname)), '')) AS full_name
             FROM ssc_users u
             LEFT JOIN ssc_roles r ON r.role_id = u.role_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id
             LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
             LEFT JOIN enr_students stu ON stu.student_number = o.student_number
             LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id
             WHERE u.user_id IN ($in)"
        )->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $key = ssc_normalize_role($r['role_name'] ?? '');
            $out[(int) $r['user_id']] = [
                'name' => $r['full_name'] !== null && $r['full_name'] !== '' ? $r['full_name'] : null,
                'role' => $key !== '' ? ssc_role_label($key) : '—',
            ];
        }
        foreach ($out as $id => $v) {
            if ($v['name'] === null) {
                $out[$id]['name'] = 'User #' . $id;
            }
        }
        return $out;
    }

    /* ==================================================================
     * Options for the filter bar (from what is actually recorded)
     * ================================================================ */

    public function options(): array
    {
        $modules = [];
        $categories = [];
        $userIds = [];

        foreach (self::LEGACY as $key => [$table]) {
            $has = $this->db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn();
            if ($has) {
                $modules[$key] = true;
            }
            foreach ($this->db->query("SELECT DISTINCT LOWER(action_type) FROM $table")->fetchAll(PDO::FETCH_COLUMN) as $raw) {
                $categories[self::RAW[(string) $raw] ?? 'other'] = true;
            }
            foreach ($this->db->query("SELECT DISTINCT user_id FROM $table WHERE user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $userIds[(int) $id] = true;
            }
        }
        foreach ($this->db->query('SELECT DISTINCT module FROM ssc_activity_logs')->fetchAll(PDO::FETCH_COLUMN) as $m) {
            $modules[(string) $m] = true;
        }
        foreach ($this->db->query('SELECT DISTINCT action_type FROM ssc_activity_logs')->fetchAll(PDO::FETCH_COLUMN) as $a) {
            $categories[isset(self::ACTIONS[(string) $a]) ? (string) $a : 'other'] = true;
        }
        foreach ($this->db->query('SELECT DISTINCT user_id FROM ssc_activity_logs WHERE user_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $userIds[(int) $id] = true;
        }

        $moduleOut = [];
        foreach (self::MODULES as $key => $label) {
            if (isset($modules[$key])) {
                $moduleOut[] = ['key' => $key, 'label' => $label];
            }
        }
        $actionOut = [];
        foreach (self::ACTIONS as $key => $label) {
            if (isset($categories[$key])) {
                $actionOut[] = ['key' => $key, 'label' => $label];
            }
        }

        $people = $this->people(array_slice(array_keys($userIds), 0, 500));
        $userOut = [];
        foreach ($people as $id => $v) {
            $userOut[] = ['id' => $id, 'name' => $v['name'] . ' (' . $v['role'] . ')'];
        }
        usort($userOut, static fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return ['modules' => $moduleOut, 'actions' => $actionOut, 'users' => $userOut];
    }
}