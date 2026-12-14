<?php
/**
 * DashboardModel
 *
 * Read-only data layer for the SSC Dashboard. It never writes to the database and keeps no
 * copy of module data: every number and list is a live query over tables the other modules own.
 *
 * Viewer array (built by DashboardController from the database, never from the browser):
 *   user_id, officer_id (0 when the account has no officer record), role (superadmin|admin|staff),
 *   is_super, is_admin, name, position
 *
 * Visibility rules mirror the module each block reads from:
 *   Tasks       superadmin/admin: all tasks. staff: only their own assignments (ssc_users.officer_id).
 *   Events      published events only, for every role.
 *   Permits     superadmin/admin: submitted requests only (drafts never). staff: their own requests.
 *   Concerns    superadmin: every ticket. admin: the staff queue (non-confidential, or assigned to them,
 *               never their own). staff: tickets they filed or are assigned to. Counts only, never
 *               subjects, requesters or messages.
 *   Elections   status and turnout counts only. Votes and voters are never selected.
 *   Surveys     published surveys only. Respondents and answers are never selected.
 *   Documents   staff: only their own uploads.
 *   Activity    superadmin: everything the logs hold. admin: only what the module lets admins see.
 *               staff: only their own actions. Concern, election, survey and document entries show the
 *               action type, never the log description. Vote and survey-response entries are left out.
 *
 * A block whose query fails (for example a missing table) is returned as null so the dashboard
 * can say "unavailable" for that block instead of breaking.
 *
 * Every query uses prepared statements. Table and column names are fixed strings in this file.
 */

require_once __DIR__ . '/../config/sidebar-menu.php';

class DashboardModel
{
    private const PERSON_KEY = "COALESCE(o.student_number, CONCAT('E', o.employee_id))";

    /** Same rule as TaskModel. Needs alias t = ssc_tasks. */
    private const TASK_OVERDUE = "(t.task_status IN ('pending', 'in_progress') AND (
        t.due_date < CURDATE()
        OR (t.due_date = CURDATE() AND t.due_time IS NOT NULL AND t.due_time < CURTIME())))";

    /** Same rule as ConcernModel. Needs alias t = ssc_concern_tickets. */
    private const CONCERN_OVERDUE = "(t.due_at IS NOT NULL AND t.due_at < NOW()
        AND t.status IN ('open', 'in_progress', 'reopened'))";

    private const CONCERN_ACTIVE = "t.status IN ('open', 'in_progress', 'awaiting_response', 'reopened')";

    /** Needs alias s = ssc_surveys. */
    private const SURVEY_ACTIVE = "(s.status = 'published'
        AND (s.start_date IS NULL OR s.start_date <= NOW())
        AND (s.end_date IS NULL OR s.end_date >= NOW()))";

    private const TONES = [
        'success' => ['active', 'approved', 'completed', 'present', 'published', 'reviewed', 'resolved', 'closed', 'on time'],
        'warning' => ['pending', 'under review', 'upcoming', 'late', 'submitted', 'draft', 'awaiting response',
                      'reopened', 'open', 'revision required', 'excused', 'incomplete', 'not recorded', 'featured'],
        'info'    => ['ongoing', 'in progress'],
        'danger'  => ['rejected', 'cancelled', 'absent', 'overdue'],
    ];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ==================================================================
     * Query helpers
     * ================================================================ */

    private function exec(string $sql, array $params): PDOStatement
    {
        $st = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $st->execute();
        return $st;
    }

    private function all(string $sql, array $params = []): array
    {
        return $this->exec($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $params = []): array
    {
        return $this->exec($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function val(string $sql, array $params = [])
    {
        return $this->exec($sql, $params)->fetchColumn();
    }

    /** Adds a value and returns its unique placeholder, so no name is ever reused. */
    private function bind(array &$p, $v): string
    {
        $n = ':p' . count($p);
        $p[$n] = $v;
        return $n;
    }

    /** Runs one block. A database failure is logged and becomes null ("unavailable"), never a broken page. */
    private function safe(callable $fn)
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            error_log('[Dashboard] ' . $e->getMessage());
            return null;
        }
    }

    private static function ints(array $row): array
    {
        return array_map('intval', $row);
    }

    /* ==================================================================
     * Formatting helpers
     * ================================================================ */

    private static function fmt(?string $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $t = strtotime($value);
        return $t ? date($format, $t) : '';
    }

    private static function humanize(?string $s): string
    {
        return ucfirst(str_replace('_', ' ', strtolower((string) $s)));
    }

    private function tone(string $label): string
    {
        $key = strtolower($label);
        foreach (self::TONES as $tone => $list) {
            if (in_array($key, $list, true)) {
                return $tone;
            }
        }
        return 'neutral';
    }

    /** Badge from a stored status such as in_progress -> "In progress". */
    private function badge(string $status): array
    {
        $text = self::humanize($status);
        return ['text' => $text, 'tone' => $this->tone($text)];
    }

    private static function eventWhen(array $e): string
    {
        if ($e['start_date'] === $e['end_date']) {
            return self::fmt($e['start_date'], 'M j, Y') . ', ' . self::fmt($e['start_time'], 'g:i A')
                . ' – ' . self::fmt($e['end_time'], 'g:i A');
        }
        return self::fmt($e['start_date'], 'M j') . ' – ' . self::fmt($e['end_date'], 'M j, Y');
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $one : $many);
    }

    private function link(string $page, string $role): ?string
    {
        return ssc_can_access($page, $role) ? 'portal.php?page=' . basename($page, '.php') : null;
    }

    private function card(string $key, string $label, ?int $value, string $sub, string $icon, string $page, string $role): array
    {
        return [
            'key'   => $key,
            'label' => $label,
            'value' => $value,
            'sub'   => $sub,
            'icon'  => $icon,
            'href'  => $this->link($page, $role),
        ];
    }

    private function section(string $key, string $title, string $kind, ?array $payload, string $empty, ?string $href, bool $wide = false): array
    {
        return [
            'key'         => $key,
            'title'       => $title,
            'kind'        => $kind,
            'wide'        => $wide,
            'unavailable' => $payload === null,
            'empty'       => $empty,
            'href'        => $href,
        ] + ($payload ?? ['items' => []]);
    }

    private static function userJoins(string $a, string $col): string
    {
        return " LEFT JOIN ssc_users u_$a ON u_$a.user_id = $col
        LEFT JOIN ssc_officers o_$a ON o_$a.officer_id = u_$a.officer_id
        LEFT JOIN em_employees emp_$a ON emp_$a.employee_id = o_$a.employee_id
        LEFT JOIN enr_students stu_$a ON stu_$a.student_number = o_$a.student_number
        LEFT JOIN enr_applicants app_$a ON app_$a.applicant_id = stu_$a.applicant_id
        LEFT JOIN ssc_roles rl_$a ON rl_$a.role_id = u_$a.role_id";
    }

    private static function userName(string $a): string
    {
        return "COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', emp_$a.first_name, emp_$a.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', app_$a.first_name, app_$a.surname)), ''),
            rl_$a.role_name, 'Unknown')";
    }

    /* ==================================================================
     * Viewer and term
     * ================================================================ */

    /** Account status, role, officer link, display name and position, straight from the database. */
    public function findViewer(int $userId): ?array
    {
        $row = $this->one(
            "SELECT u.user_id, u.status, u.officer_id, r.role_name, sp.position_name,
                    COALESCE(
                        NULLIF(TRIM(CONCAT_WS(' ', emp.first_name, emp.last_name)), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', app.first_name, app.surname)), ''),
                        '') AS person_name
             FROM ssc_users u
             LEFT JOIN ssc_roles r ON r.role_id = u.role_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id
             LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id
             LEFT JOIN em_employees emp ON emp.employee_id = o.employee_id
             LEFT JOIN enr_students stu ON stu.student_number = o.student_number
             LEFT JOIN enr_applicants app ON app.applicant_id = stu.applicant_id
             WHERE u.user_id = :id",
            [':id' => $userId]
        );
        return $row ?: null;
    }

    /** Active term first, otherwise the latest one (same rule as the Reports module). */
    private function currentTerm(): ?array
    {
        $r = $this->one(
            "SELECT term_id, term_name, start_date, end_date FROM ssc_terms
             ORDER BY (status = 'active') DESC, start_date DESC, term_id DESC LIMIT 1"
        );
        return $r ?: null;
    }

    /* ==================================================================
     * Entry point
     * ================================================================ */

    public function overview(array $v): array
    {
        $term = $this->safe(fn() => $this->currentTerm());

        $built = $v['role'] === 'staff' ? $this->staffBlocks($v) : $this->managerBlocks($v, $term);

        return [
            'welcome'       => $this->welcome($v, $term),
            'notice'        => $built['notice'],
            'cards'         => $built['cards'],
            'sections'      => $built['sections'],
            'quick_actions' => $this->quickActions($v['role']),
        ];
    }

    private function welcome(array $v, ?array $term): array
    {
        $clock = $this->safe(fn() => $this->one("SELECT HOUR(NOW()) AS h, DATE_FORMAT(NOW(), '%W, %M %e, %Y') AS d")) ?: [];
        $hour  = (int) ($clock['h'] ?? date('G'));

        $termRange = '';
        if ($term && $term['start_date'] && $term['end_date']) {
            $termRange = self::fmt($term['start_date'], 'M j, Y') . ' – ' . self::fmt($term['end_date'], 'M j, Y');
        }

        return [
            'greeting'   => $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening'),
            'name'       => $v['name'],
            'role_label' => ssc_role_label($v['role']),
            'position'   => $v['position'],
            'term'       => $term['term_name'] ?? null,
            'term_range' => $termRange,
            'date'       => $clock['d'] ?? date('l, F j, Y'),
        ];
    }

    /** Shortcuts to the modules the role may open, in a fixed order of usefulness. */
    private function quickActions(string $role): array
    {
        $preferred = [
            'superadmin' => ['users-management', 'officers', 'events-and-activities', 'task-management', 'permit-request', 'student-concern', 'reports', 'activity-logs'],
            'admin'      => ['officers', 'events-and-activities', 'task-management', 'permit-request', 'student-concern', 'survey', 'document-management', 'reports'],
            'staff'      => ['task-management', 'duty-monitoring', 'events-and-activities', 'document-management', 'permit-request', 'student-concern', 'announcement-and-news'],
        ][$role] ?? [];

        $items = [];
        foreach (ssc_sidebar_for_role($role) as $section) {
            foreach ($section['items'] as $item) {
                $items[basename($item['page'], '.php')] = $item;
            }
        }

        $out = [];
        foreach ($preferred as $slug) {
            if (isset($items[$slug])) {
                $out[] = [
                    'label' => $items[$slug]['label'],
                    'icon'  => $items[$slug]['icon'],
                    'href'  => 'portal.php?page=' . $slug,
                ];
            }
        }
        return $out;
    }

    /* ==================================================================
     * Superadmin and admin
     * ================================================================ */

    private function managerBlocks(array $v, ?array $term): array
    {
        $role  = $v['role'];
        $super = $v['is_super'];
        $tid   = $term ? (int) $term['term_id'] : null;

        $users     = $super ? $this->safe(fn() => $this->userCounts()) : null;
        $officers  = $this->safe(fn() => $this->officerCount($tid));
        $orgs      = $this->safe(fn() => $this->orgCounts());
        $events    = $this->safe(fn() => $this->eventCounts());
        $permits   = $this->safe(fn() => $this->permitCounts());
        $concerns  = $this->safe(fn() => $this->concernStats($v));
        $tasks     = $this->safe(fn() => $this->taskStats());
        $elections = $this->safe(fn() => $this->electionCounts());
        $surveys   = $this->safe(fn() => $this->surveyActiveCount());

        $cards = [];

        if ($super) {
            $sub = $users ? number_format($users['active']) . ' active, ' . number_format($users['inactive']) . ' inactive'
                . ($users['suspended'] > 0 ? ', ' . number_format($users['suspended']) . ' suspended' : '') : '';
            $cards[] = $this->card('users', 'Registered users', $users['total'] ?? null, $sub, 'fa-users-gear', 'users-management.php', $role);
        }

        $cards[] = $this->card('officers', 'Active officers', $officers, $term ? $term['term_name'] : 'All terms', 'fa-user-tie', 'officers.php', $role);
        $cards[] = $this->card('organizations', 'Active organizations', $orgs['active'] ?? null,
            $orgs ? self::plural($orgs['total'], 'organization in total', 'organizations in total') : '', 'fa-sitemap', 'organization.php', $role);
        $cards[] = $this->card('events', 'Upcoming events', $events['upcoming'] ?? null,
            ($events && $events['ongoing'] > 0) ? number_format($events['ongoing']) . ' happening now' : '', 'fa-calendar-days', 'events-and-activities.php', $role);
        $cards[] = $this->card('permits', 'Pending permit requests', $permits ? $permits['pending'] + $permits['under_review'] : null,
            $permits ? number_format($permits['pending']) . ' new, ' . number_format($permits['under_review']) . ' under review' : '', 'fa-file-signature', 'permit-request.php', $role);
        $cards[] = $this->card('concerns', 'Open student concerns', $concerns ? $concerns['open'] + $concerns['in_progress'] + $concerns['awaiting'] : null,
            $concerns ? number_format($concerns['overdue']) . ' overdue' : '', 'fa-comments', 'student-concern.php', $role);
        $cards[] = $this->card('tasks', 'Pending tasks', $tasks ? $tasks['pending'] + $tasks['in_progress'] : null,
            $tasks ? number_format($tasks['overdue']) . ' overdue' : '', 'fa-list-check', 'task-management.php', $role);
        $cards[] = $this->card('elections', 'Active elections', $elections['ongoing'] ?? null,
            $elections ? number_format($elections['upcoming']) . ' upcoming' : '', 'fa-check-to-slot', 'elections.php', $role);
        $cards[] = $this->card('surveys', 'Active surveys', $surveys, '', 'fa-square-poll-vertical', 'survey.php', $role);

        $sections = [
            $this->section('events', 'Upcoming events and activities', 'list',
                $this->safe(fn() => ['items' => $this->eventItems()]),
                'No published events are coming up.', $this->link('events-and-activities.php', $role)),
            $this->section('permits', 'Pending permit requests', 'list',
                $this->safe(fn() => ['items' => $this->pendingPermitItems()]),
                'No permit requests are waiting for a decision.', $this->link('permit-request.php', $role)),
            $this->section('tasks', 'Task progress', 'breakdown',
                $tasks === null ? null : $this->taskBreakdown($tasks),
                'No tasks yet.', $this->link('task-management.php', $role)),
            $this->section('concerns', 'Student concern status', 'breakdown',
                $concerns === null ? null : $this->concernBreakdown($concerns),
                'No student concerns yet.', $this->link('student-concern.php', $role)),
            $this->section('organizations', 'Organization overview', 'list',
                $this->safe(fn() => ['items' => $this->organizationItems($tid)]),
                'No active organizations yet.', $this->link('organization.php', $role)),
            $this->section('polls', 'Elections and surveys', 'list',
                $this->safe(fn() => ['items' => array_merge($this->electionItems(), $this->surveyItems())]),
                'No election or survey is active right now.', $this->link('elections.php', $role)),
            $this->section('announcements', 'Announcements', 'list',
                $this->safe(fn() => ['items' => $this->announcementItems()]),
                'No announcements are published right now.', $this->link('announcement-and-news.php', $role)),
            $this->section('activity', $super ? 'Recent system activity' : 'Recent operational activity', 'list',
                $this->safe(fn() => ['items' => $this->activityItems($v)]),
                'No activity has been recorded yet.', $super ? $this->link('activity-logs.php', $role) : null, true),
        ];

        return ['cards' => $cards, 'sections' => $sections, 'notice' => null];
    }

    private function userCounts(): array
    {
        return self::ints($this->one(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'active'), 0) AS active,
                    COALESCE(SUM(status = 'inactive'), 0) AS inactive, COALESCE(SUM(status = 'suspended'), 0) AS suspended
             FROM ssc_users"
        ));
    }

    /** Distinct people, not rows: one person can hold several officer records. */
    private function officerCount(?int $termId): int
    {
        $p = [];
        $w = ["o.officer_status = 'active'"];
        if ($termId !== null) {
            $w[] = 'o.term_id = ' . $this->bind($p, $termId);
        }
        return (int) $this->val('SELECT COUNT(DISTINCT ' . self::PERSON_KEY . ') FROM ssc_officers o WHERE ' . implode(' AND ', $w), $p);
    }

    private function orgCounts(): array
    {
        return self::ints($this->one(
            "SELECT COUNT(*) AS total, COALESCE(SUM(organization_status = 'active'), 0) AS active FROM ssc_organizations"
        ));
    }

    private function eventCounts(): array
    {
        return self::ints($this->one(
            "SELECT COALESCE(SUM(TIMESTAMP(e.start_date, e.start_time) > NOW()), 0) AS upcoming,
                    COALESCE(SUM(NOW() BETWEEN TIMESTAMP(e.start_date, e.start_time) AND TIMESTAMP(e.end_date, e.end_time)), 0) AS ongoing
             FROM ssc_events e WHERE e.event_status = 'published'"
        ));
    }

    private function permitCounts(): array
    {
        return self::ints($this->one(
            "SELECT COALESCE(SUM(p.status = 'pending'), 0) AS pending, COALESCE(SUM(p.status = 'under_review'), 0) AS under_review
             FROM ssc_permit_requests p WHERE p.submitted_at IS NOT NULL"
        ));
    }

    /** Same scope as the staff/admin queue in ConcernModel. Superadmin sees all; admin never their own tickets. */
    private function concernScope(array $v, array &$p): string
    {
        if ($v['is_super']) {
            return '1 = 1';
        }
        $a = $this->bind($p, $v['user_id']);
        $b = $this->bind($p, $v['user_id']);
        return "((t.is_confidential = 0 OR t.assigned_to = $a) AND t.requester_id <> $b)";
    }

    private function concernStats(array $v): array
    {
        $p = [];
        $scope = $this->concernScope($v, $p);
        return self::ints($this->one(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(t.status IN ('open', 'reopened')), 0) AS open,
                    COALESCE(SUM(t.status = 'in_progress'), 0) AS in_progress,
                    COALESCE(SUM(t.status = 'awaiting_response'), 0) AS awaiting,
                    COALESCE(SUM(t.status = 'resolved'), 0) AS resolved,
                    COALESCE(SUM(t.status = 'closed'), 0) AS closed,
                    COALESCE(SUM(" . self::CONCERN_OVERDUE . "), 0) AS overdue
             FROM ssc_concern_tickets t WHERE $scope",
            $p
        ));
    }

    private function taskStats(): array
    {
        return self::ints($this->one(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(t.task_status = 'pending'), 0) AS pending,
                    COALESCE(SUM(t.task_status = 'in_progress'), 0) AS in_progress,
                    COALESCE(SUM(t.task_status = 'completed'), 0) AS completed,
                    COALESCE(SUM(t.task_status = 'cancelled'), 0) AS cancelled,
                    COALESCE(SUM(" . self::TASK_OVERDUE . "), 0) AS overdue
             FROM ssc_tasks t"
        ));
    }

    private function electionCounts(): array
    {
        return self::ints($this->one(
            "SELECT COALESCE(SUM(status = 'ongoing'), 0) AS ongoing, COALESCE(SUM(status = 'upcoming'), 0) AS upcoming FROM ssc_elections"
        ));
    }

    private function surveyActiveCount(): int
    {
        return (int) $this->val('SELECT COUNT(*) FROM ssc_surveys s WHERE ' . self::SURVEY_ACTIVE);
    }

    private function taskBreakdown(array $t): array
    {
        $counted = $t['total'] - $t['cancelled'];
        return [
            'rows' => [
                ['label' => 'Pending',     'value' => $t['pending'],     'tone' => 'warning'],
                ['label' => 'In progress', 'value' => $t['in_progress'], 'tone' => 'info'],
                ['label' => 'Completed',   'value' => $t['completed'],   'tone' => 'success'],
                ['label' => 'Overdue',     'value' => $t['overdue'],     'tone' => 'danger'],
            ],
            'total' => $t['total'],
            'meter' => $counted > 0
                ? ['label' => 'Completion rate', 'percent' => (int) round($t['completed'] / $counted * 100)]
                : null,
            'note'  => 'Completion rate is completed tasks out of all tasks that are not cancelled.',
        ];
    }

    private function concernBreakdown(array $c): array
    {
        return [
            'rows' => [
                ['label' => 'Open or reopened',  'value' => $c['open'],        'tone' => 'warning'],
                ['label' => 'In progress',       'value' => $c['in_progress'], 'tone' => 'info'],
                ['label' => 'Awaiting response', 'value' => $c['awaiting'],    'tone' => 'warning'],
                ['label' => 'Resolved',          'value' => $c['resolved'],    'tone' => 'success'],
                ['label' => 'Closed',            'value' => $c['closed'],      'tone' => 'neutral'],
                ['label' => 'Overdue',           'value' => $c['overdue'],     'tone' => 'danger'],
            ],
            'total' => $c['total'],
            'meter' => null,
            'note'  => 'Counts only. Concern details stay in Student Concerns.',
        ];
    }

    /* ---------------- lists shared by every role ---------------- */

    private function eventItems(): array
    {
        $rows = $this->all(
            "SELECT e.event_title, e.venue, e.start_date, e.start_time, e.end_date, e.end_time, c.category_name,
                    CASE WHEN NOW() < TIMESTAMP(e.start_date, e.start_time) THEN 'upcoming' ELSE 'ongoing' END AS st
             FROM ssc_events e LEFT JOIN ssc_event_categories c ON c.category_id = e.category_id
             WHERE e.event_status = 'published' AND TIMESTAMP(e.end_date, e.end_time) >= NOW()
             ORDER BY TIMESTAMP(e.start_date, e.start_time) ASC, e.event_id ASC LIMIT 5"
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['event_title'],
                'text'  => $r['venue'],
                'meta'  => array_values(array_filter([self::eventWhen($r), $r['category_name']])),
                'badge' => $this->badge($r['st']),
            ];
        }
        return $items;
    }

    private function announcementItems(): array
    {
        $rows = $this->all(
            "SELECT a.title, a.summary, a.is_featured, c.category_name, COALESCE(a.publish_at, a.created_at) AS shown_at
             FROM ssc_announcements a LEFT JOIN ssc_announcement_categories c ON c.category_id = a.category_id
             WHERE a.status = 'published' AND a.visibility IN ('public', 'officers')
               AND (a.publish_at IS NULL OR a.publish_at <= NOW())
               AND (a.expires_at IS NULL OR a.expires_at > NOW())
             ORDER BY shown_at DESC, a.announcement_id DESC LIMIT 4"
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['title'],
                'text'  => $r['summary'],
                'meta'  => array_values(array_filter([$r['category_name'], self::fmt($r['shown_at'], 'M j, Y')])),
                'badge' => (int) $r['is_featured'] === 1 ? ['text' => 'Featured', 'tone' => 'info'] : null,
            ];
        }
        return $items;
    }

    /* ---------------- superadmin and admin lists ---------------- */

    private function pendingPermitItems(): array
    {
        $rows = $this->all(
            'SELECT p.permit_reference, p.activity_title, p.organization_name, p.status, p.submitted_at, '
            . self::userName('rq') . " AS requester_name
             FROM ssc_permit_requests p" . self::userJoins('rq', 'p.requester_id') . "
             WHERE p.status IN ('pending', 'under_review') AND p.submitted_at IS NOT NULL
             ORDER BY p.submitted_at ASC, p.permit_id ASC LIMIT 5"
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['activity_title'],
                'text'  => $r['organization_name'],
                'meta'  => array_values(array_filter([
                    $r['permit_reference'],
                    'Requested by ' . $r['requester_name'],
                    'Submitted ' . self::fmt($r['submitted_at'], 'M j, Y'),
                ])),
                'badge' => $this->badge($r['status']),
            ];
        }
        return $items;
    }

    /** Member and officer counts are pre-aggregated per organization, so joins never inflate them. */
    private function organizationItems(?int $termId): array
    {
        $p  = [];
        $t1 = $this->bind($p, $termId);
        $t2 = $this->bind($p, $termId);
        $rows = $this->all(
            "SELECT o.organization_name, o.organization_type, COALESCE(mc.cnt, 0) AS members, COALESCE(oc.cnt, 0) AS officers
             FROM ssc_organizations o
             LEFT JOIN (SELECT organization_id, COUNT(*) AS cnt FROM ssc_organization_members
                         WHERE term_id = $t1 AND membership_status = 'active' GROUP BY organization_id) mc ON mc.organization_id = o.organization_id
             LEFT JOIN (SELECT f.organization_id, COUNT(*) AS cnt FROM ssc_organization_officers f
                         JOIN ssc_organization_members m ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                         WHERE m.term_id = $t2 AND f.assignment_status = 'active' GROUP BY f.organization_id) oc ON oc.organization_id = o.organization_id
             WHERE o.organization_status = 'active'
             ORDER BY members DESC, o.organization_name ASC LIMIT 6",
            $p
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['organization_name'],
                'text'  => $r['organization_type'],
                'meta'  => [
                    self::plural((int) $r['members'], 'active member', 'active members'),
                    self::plural((int) $r['officers'], 'active officer', 'active officers'),
                ],
                'badge' => null,
            ];
        }
        return $items;
    }

    /** Counts only: eligible voters and how many voted. Individual votes are never read. */
    private function electionItems(): array
    {
        $rows = $this->all(
            "SELECT e.election_title, e.status, e.start_datetime, e.end_datetime,
                    COALESCE(v.eligible, 0) AS eligible, COALESCE(v.voted, 0) AS voted
             FROM ssc_elections e
             LEFT JOIN (SELECT election_id, SUM(eligibility_status = 'eligible') AS eligible,
                               SUM(eligibility_status = 'eligible' AND has_voted = 1) AS voted
                          FROM ssc_election_voters GROUP BY election_id) v ON v.election_id = e.election_id
             WHERE e.status IN ('ongoing', 'upcoming')
             ORDER BY FIELD(e.status, 'ongoing', 'upcoming'), e.start_datetime ASC, e.election_id ASC LIMIT 4"
        );

        $items = [];
        foreach ($rows as $r) {
            $eligible = (int) $r['eligible'];
            $voted    = (int) $r['voted'];
            $meta     = ['Election', self::fmt($r['start_datetime'], 'M j, g:i A') . ' – ' . self::fmt($r['end_datetime'], 'M j, Y g:i A')];
            if ($eligible > 0) {
                $meta[] = 'Turnout ' . round($voted / $eligible * 100) . '% (' . number_format($voted) . ' of ' . number_format($eligible) . ')';
            }
            $items[] = ['title' => $r['election_title'], 'text' => '', 'meta' => $meta, 'badge' => $this->badge($r['status'])];
        }
        return $items;
    }

    private function surveyItems(): array
    {
        $rows = $this->all(
            "SELECT s.survey_title, s.end_date, COALESCE(r.n, 0) AS responses
             FROM ssc_surveys s
             LEFT JOIN (SELECT survey_id, COUNT(*) AS n FROM ssc_survey_responses GROUP BY survey_id) r ON r.survey_id = s.survey_id
             WHERE " . self::SURVEY_ACTIVE . "
             ORDER BY COALESCE(s.end_date, '9999-12-31') ASC, s.survey_id ASC LIMIT 4"
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['survey_title'],
                'text'  => '',
                'meta'  => array_values(array_filter([
                    'Survey',
                    $r['end_date'] ? 'Closes ' . self::fmt($r['end_date'], 'M j, Y') : 'No closing date',
                    self::plural((int) $r['responses'], 'response', 'responses'),
                ])),
                'badge' => ['text' => 'Open', 'tone' => 'success'],
            ];
        }
        return $items;
    }

    /* ==================================================================
     * Staff
     * ================================================================ */

    private function staffBlocks(array $v): array
    {
        $role = 'staff';
        $uid  = $v['user_id'];
        $off  = $v['officer_id'] > 0 ? $v['officer_id'] : null;

        $zero     = ['total' => 0, 'open' => 0, 'done' => 0, 'overdue' => 0];
        $tasks    = $off ? $this->safe(fn() => $this->staffTaskCounts($off)) : $zero;
        $duties   = $off ? $this->safe(fn() => $this->staffUpcomingDutyCount($off)) : 0;
        $concerns = $this->safe(fn() => $this->staffConcernCounts($uid));

        $cards = [
            $this->card('my-tasks', 'My assigned tasks', $tasks['total'] ?? null, '', 'fa-list-check', 'task-management.php', $role),
            $this->card('my-pending', 'Pending tasks', $tasks['open'] ?? null,
                $tasks ? number_format($tasks['overdue']) . ' overdue' : '', 'fa-hourglass-half', 'task-management.php', $role),
            $this->card('my-done', 'Completed tasks', $tasks['done'] ?? null, '', 'fa-circle-check', 'task-management.php', $role),
            $this->card('my-duties', 'Upcoming duties', $duties, '', 'fa-user-clock', 'duty-monitoring.php', $role),
            $this->card('my-concerns', 'My open concerns', $concerns['mine'] ?? null,
                ($concerns && $concerns['assigned'] > 0) ? number_format($concerns['assigned']) . ' assigned to me' : '',
                'fa-comments', 'student-concern.php', $role),
        ];

        $blank = fn(): array => ['items' => []];

        $sections = [
            $this->section('my-task-list', 'My assigned tasks', 'list',
                $off ? $this->safe(fn() => ['items' => $this->staffTaskItems($off)]) : $blank(),
                'You have no assigned tasks.', $this->link('task-management.php', $role)),
            $this->section('my-duty-list', 'My upcoming duties', 'list',
                $off ? $this->safe(fn() => ['items' => $this->staffDutyItems($off)]) : $blank(),
                'You have no upcoming duties.', $this->link('duty-monitoring.php', $role)),
            $this->section('events', 'Upcoming events', 'list',
                $this->safe(fn() => ['items' => $this->eventItems()]),
                'No published events are coming up.', $this->link('events-and-activities.php', $role)),
            $this->section('my-duty-records', 'My duty records', 'list',
                $off ? $this->safe(fn() => ['items' => $this->staffDutyRecordItems($off)]) : $blank(),
                'You have no duty records yet.', $this->link('duty-monitoring.php', $role)),
            $this->section('my-permits', 'My permit requests', 'list',
                $this->safe(fn() => ['items' => $this->staffPermitItems($uid)]),
                'You have not created any permit requests.', $this->link('permit-request.php', $role)),
            $this->section('my-documents', 'My recent documents', 'list',
                $this->safe(fn() => ['items' => $this->staffDocumentItems($uid)]),
                'You have not uploaded any documents.', $this->link('document-management.php', $role)),
            $this->section('announcements', 'Announcements', 'list',
                $this->safe(fn() => ['items' => $this->announcementItems()]),
                'No announcements are published right now.', $this->link('announcement-and-news.php', $role)),
            $this->section('activity', 'My recent activity', 'list',
                $this->safe(fn() => ['items' => $this->activityItems($v)]),
                'No activity has been recorded for you yet.', null, true),
        ];

        return [
            'cards'    => $cards,
            'sections' => $sections,
            'notice'   => $off ? null : 'Your account is not linked to an officer record, so tasks and duties cannot be shown. Ask a Super Admin to link it.',
        ];
    }

    /** Assignments on cancelled tasks are left out everywhere. */
    private function staffTaskCounts(int $officerId): array
    {
        return self::ints($this->one(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(a.assignment_status IN ('pending', 'in_progress')), 0) AS open,
                    COALESCE(SUM(a.assignment_status = 'completed'), 0) AS done,
                    COALESCE(SUM(a.assignment_status <> 'completed' AND " . self::TASK_OVERDUE . "), 0) AS overdue
             FROM ssc_task_assignments a JOIN ssc_tasks t ON t.task_id = a.task_id
             WHERE a.officer_id = :o AND t.task_status <> 'cancelled'",
            [':o' => $officerId]
        ));
    }

    private function staffUpcomingDutyCount(int $officerId): int
    {
        return (int) $this->val(
            "SELECT COUNT(*) FROM ssc_duty_assignments a JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
             WHERE a.officer_id = :o AND d.duty_status NOT IN ('cancelled', 'completed') AND d.duty_date >= CURDATE()",
            [':o' => $officerId]
        );
    }

    /** Tickets the staff member filed (open) and tickets assigned to them that someone else filed. */
    private function staffConcernCounts(int $userId): array
    {
        $p = [];
        $a = $this->bind($p, $userId);
        $b = $this->bind($p, $userId);
        $c = $this->bind($p, $userId);
        $d = $this->bind($p, $userId);
        $e = $this->bind($p, $userId);
        $active = self::CONCERN_ACTIVE;
        return self::ints($this->one(
            "SELECT COALESCE(SUM(t.requester_id = $a AND $active), 0) AS mine,
                    COALESCE(SUM(t.assigned_to = $b AND t.requester_id <> $c AND $active), 0) AS assigned
             FROM ssc_concern_tickets t WHERE t.requester_id = $d OR t.assigned_to = $e",
            $p
        ));
    }

    private function staffTaskItems(int $officerId): array
    {
        $rows = $this->all(
            'SELECT t.task_title, t.priority, t.due_date, t.due_time, a.assignment_status, c.category_name, ' . self::TASK_OVERDUE . " AS is_overdue
             FROM ssc_task_assignments a
             JOIN ssc_tasks t ON t.task_id = a.task_id
             LEFT JOIN ssc_task_categories c ON c.category_id = t.category_id
             WHERE a.officer_id = :o AND t.task_status <> 'cancelled'
             ORDER BY (a.assignment_status = 'completed') ASC, t.due_date ASC, t.task_id DESC LIMIT 6",
            [':o' => $officerId]
        );

        $items = [];
        foreach ($rows as $r) {
            $due = 'Due ' . self::fmt($r['due_date'], 'M j, Y') . ($r['due_time'] ? ', ' . self::fmt($r['due_time'], 'g:i A') : '');
            $overdue = (int) $r['is_overdue'] === 1 && $r['assignment_status'] !== 'completed';
            $items[] = [
                'title' => $r['task_title'],
                'text'  => $r['category_name'] ?? '',
                'meta'  => [$due, self::humanize($r['priority']) . ' priority'],
                'badge' => $overdue ? ['text' => 'Overdue', 'tone' => 'danger'] : $this->badge($r['assignment_status']),
            ];
        }
        return $items;
    }

    private function staffDutyItems(int $officerId): array
    {
        $rows = $this->all(
            "SELECT d.duty_title, d.duty_date, d.start_time, d.end_time, d.venue, c.category_name, a.responsibility,
                    CASE WHEN NOW() < TIMESTAMP(d.duty_date, d.start_time) THEN 'upcoming' ELSE 'ongoing' END AS st
             FROM ssc_duty_assignments a
             JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
             JOIN ssc_duty_categories c ON c.category_id = d.category_id
             WHERE a.officer_id = :o AND d.duty_status NOT IN ('cancelled', 'completed') AND d.duty_date >= CURDATE()
             ORDER BY d.duty_date ASC, d.start_time ASC, d.duty_id ASC LIMIT 5",
            [':o' => $officerId]
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['duty_title'],
                'text'  => $r['venue'],
                'meta'  => array_values(array_filter([
                    self::fmt($r['duty_date'], 'M j, Y') . ', ' . self::fmt($r['start_time'], 'g:i A') . ' – ' . self::fmt($r['end_time'], 'g:i A'),
                    $r['category_name'],
                    $r['responsibility'],
                ])),
                'badge' => $this->badge($r['st']),
            ];
        }
        return $items;
    }

    /** Past and current duties with the attendance recorded for this officer and the report state. */
    private function staffDutyRecordItems(int $officerId): array
    {
        $rows = $this->all(
            "SELECT d.duty_title, d.duty_date, c.category_name,
                    COALESCE(att.attendance_status, 'not_recorded') AS attendance, r.report_status
             FROM ssc_duty_assignments a
             JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
             JOIN ssc_duty_categories c ON c.category_id = d.category_id
             LEFT JOIN ssc_duty_attendance att ON att.assignment_id = a.assignment_id
             LEFT JOIN ssc_duty_reports r ON r.assignment_id = a.assignment_id
             WHERE a.officer_id = :o AND d.duty_status <> 'cancelled' AND d.duty_date <= CURDATE()
             ORDER BY d.duty_date DESC, d.start_time DESC, d.duty_id DESC LIMIT 5",
            [':o' => $officerId]
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['duty_title'],
                'text'  => $r['report_status'] ? 'Report: ' . self::humanize($r['report_status']) : 'No accomplishment report filed',
                'meta'  => array_values(array_filter([self::fmt($r['duty_date'], 'M j, Y'), $r['category_name']])),
                'badge' => $this->badge($r['attendance']),
            ];
        }
        return $items;
    }

    private function staffPermitItems(int $userId): array
    {
        $rows = $this->all(
            "SELECT p.permit_reference, p.activity_title, p.activity_date, p.status
             FROM ssc_permit_requests p WHERE p.requester_id = :u
             ORDER BY p.updated_at DESC, p.permit_id DESC LIMIT 5",
            [':u' => $userId]
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['activity_title'],
                'text'  => '',
                'meta'  => array_values(array_filter([
                    $r['permit_reference'],
                    $r['activity_date'] ? 'Activity on ' . self::fmt($r['activity_date'], 'M j, Y') : '',
                ])),
                'badge' => $this->badge($r['status']),
            ];
        }
        return $items;
    }

    private function staffDocumentItems(int $userId): array
    {
        $rows = $this->all(
            "SELECT d.title, d.status, d.created_at, c.category_name
             FROM ssc_documents d LEFT JOIN ssc_document_categories c ON c.category_id = d.category_id
             WHERE d.uploaded_by = :u ORDER BY d.created_at DESC, d.document_id DESC LIMIT 5",
            [':u' => $userId]
        );

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => $r['title'],
                'text'  => '',
                'meta'  => array_values(array_filter([$r['category_name'], 'Uploaded ' . self::fmt($r['created_at'], 'M j, Y')])),
                'badge' => $this->badge($r['status']),
            ];
        }
        return $items;
    }

    /* ==================================================================
     * Recent activity (union of the per-module logs, newest first)
     * ================================================================ */

    private function activityItems(array $v): array
    {
        $role  = $v['role'];
        $staff = $role === 'staff';
        $admin = $role === 'admin';
        $me    = $v['user_id'];
        $p     = [];
        $text  = fn(string $e): string => "($e) COLLATE utf8mb4_unicode_ci";

        // [module label, page, FROM, subject, summary, extra conditions]
        $defs = [
            ['Tasks', 'task-management.php',
                'ssc_task_activity_logs l JOIN ssc_tasks t ON t.task_id = l.task_id',
                't.task_title', 'l.action_description', []],
            ['Duty', 'duty-monitoring.php',
                'ssc_duty_activity_logs l JOIN ssc_duty_schedules t ON t.duty_id = l.duty_id',
                't.duty_title', 'l.action_description', []],
            ['Permits', 'permit-request.php',
                'ssc_permit_activity_logs l JOIN ssc_permit_requests t ON t.permit_id = l.permit_id',
                't.activity_title', 'l.action_description', $staff ? [] : ['t.submitted_at IS NOT NULL']],
            ['Concerns', 'student-concern.php',
                'ssc_concern_activity_logs l JOIN ssc_concern_tickets t ON t.ticket_id = l.ticket_id',
                't.ticket_reference', 'NULL',
                $admin ? ['(t.is_confidential = 0 OR t.requester_id = ' . $this->bind($p, $me) . ' OR t.assigned_to = ' . $this->bind($p, $me) . ')'] : []],
            ['Elections', 'elections.php',
                'ssc_election_activity_logs l JOIN ssc_elections t ON t.election_id = l.election_id',
                't.election_title', 'NULL',
                ["l.action_type NOT LIKE '%vote%'", "l.action_type NOT LIKE '%ballot%'"]],
            ['Surveys', 'survey.php',
                'ssc_survey_activity_logs l JOIN ssc_surveys t ON t.survey_id = l.survey_id',
                't.survey_title', 'NULL',
                array_merge(
                    ["l.action_type NOT LIKE '%respon%'", "l.action_type NOT LIKE '%submit%'"],
                    $admin ? ["(t.status <> 'draft' OR t.created_by = " . $this->bind($p, $me) . ')'] : []
                )],
            ['Documents', 'document-management.php',
                'ssc_document_activity_logs l JOIN ssc_documents t ON t.document_id = l.document_id',
                't.title', 'NULL',
                $admin ? ["(t.access_level IN ('Public', 'SSC Officers', 'Admin Only') OR t.uploaded_by = " . $this->bind($p, $me) . ')'] : []],
        ];

        $branches = [];
        foreach ($defs as [$module, $page, $from, $subject, $summary, $where]) {
            if (!ssc_can_access($page, $role)) {
                continue;
            }
            if ($staff) {
                $where[] = 'l.user_id = ' . $this->bind($p, $me);
            }
            $branches[] = "(SELECT '$module' AS module, l.created_at AS created_at, l.user_id AS user_id,
                    {$text($subject)} AS subject, " . ($summary === 'NULL' ? 'NULL' : $text($summary)) . " AS summary,
                    {$text('l.action_type')} AS action
                FROM $from" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
                ORDER BY l.created_at DESC, l.log_id DESC LIMIT 10)';
        }
        if (!$branches) {
            return [];
        }

        $sql = 'SELECT x.module, x.created_at, x.subject, x.summary, x.action, ' . self::userName('act') . ' AS actor
             FROM (' . implode(' UNION ALL ', $branches) . ' ORDER BY created_at DESC LIMIT 10) x'
            . self::userJoins('act', 'x.user_id') . ' ORDER BY x.created_at DESC';

        // A placeholder is bound while the branch list is built; keep only those the final SQL uses.
        foreach (array_keys($p) as $name) {
            if (!preg_match('/' . preg_quote($name, '/') . '(?![0-9])/', $sql)) {
                unset($p[$name]);
            }
        }

        $rows = $this->all($sql, $p);

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'title' => (string) $r['subject'],
                'text'  => ($r['summary'] !== null && $r['summary'] !== '') ? (string) $r['summary'] : self::humanize($r['action']),
                'meta'  => array_values(array_filter([
                    $r['module'],
                    $staff ? 'You' : $r['actor'],
                    self::fmt($r['created_at'], 'M j, Y g:i A'),
                ])),
                'badge' => null,
            ];
        }
        return $items;
    }
}