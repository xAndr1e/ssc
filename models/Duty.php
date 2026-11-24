<?php
/**
 * DutyModel - all database operations for the SSC Duty Monitoring module.
 *
 * ADJUST the constants below if your existing schema uses different
 * table / column names. Nothing else in this file needs to change.
 */
class DutyModel
{
    // ---- Existing SSC tables / columns (verified against the bcp schema) -----
    const T_USERS    = 'ssc_users';     // user_id (UNSIGNED), officer_id, role_id, status
    const T_OFFICERS = 'ssc_officers';  // officer_id, employee_id, student_number, position_id, officer_status
    const OFFICER_PK = 'officer_id';
    const T_TERMS    = 'ssc_terms';
    const TERM_PK    = 'term_id';
    const TERM_NAME  = 'term_name';

    // Officer names are not stored on ssc_officers: they come from em_employees (first_name/last_name)
    // or, for student officers, from enr_applicants via enr_students (columns detected automatically).

    // Fallback grace period (minutes) if the project has no configurable one.
    const GRACE_MINUTES  = 15;

    const ATTENDANCE = ['present', 'late', 'absent', 'excused', 'incomplete', 'not_recorded'];

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* =================================================================
     * Helpers
     * ================================================================= */

    /** Derived duty status: stored cancelled/completed win, otherwise by clock. */
    private function statusExpr(string $a = 'd'): string
    {
        return "CASE
            WHEN {$a}.duty_status IN ('cancelled','completed') THEN {$a}.duty_status
            WHEN NOW() < TIMESTAMP({$a}.duty_date, {$a}.start_time) THEN 'upcoming'
            ELSE 'ongoing' END";
    }

    private function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $type = is_int($v) ? PDO::PARAM_INT : (is_null($v) ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $st->bindValue(is_int($k) ? $k + 1 : $k, $v, $type);
        }
        $st->execute();
        return $st;
    }

    private function fail(string $message, int $code = 422): void
    {
        throw new RuntimeException($message, $code);
    }

    private function time(?string $t): ?string
    {
        if ($t === null || $t === '') {
            return null;
        }
        return strlen($t) === 5 ? $t . ':00' : $t;
    }

    /**
     * JOINs that resolve an officer's name and position. $o = alias of ssc_officers, $p = unique alias prefix.
     */
    private function oj(string $o, string $p): string
    {
        return " LEFT JOIN em_employees {$p}_e ON {$p}_e.employee_id = {$o}.employee_id
                 LEFT JOIN enr_students {$p}_s ON {$p}_s.student_number = {$o}.student_number
                 LEFT JOIN enr_applicants {$p}_a ON {$p}_a.applicant_id = {$p}_s.applicant_id
                 LEFT JOIN ssc_positions {$p}_p ON {$p}_p.position_id = {$o}.position_id ";
    }

    /** SQL expression for an officer's display name (needs oj() with the same aliases). */
    private function nm(string $o, string $p): string
    {
        return "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', {$p}_e.first_name, {$p}_e.last_name)), ''),
                         " . $this->applicantNameSql($p) . ",
                         CONCAT('Officer #', {$o}.officer_id))";
    }

    /** @var string[]|null column names of enr_applicants, read once from information_schema */
    private $applicantCols = null;

    /**
     * Name expression for the enr_applicants alias "{$p}_a". The column names are detected from the
     * database (first/last name, or a single full-name column) instead of being assumed.
     */
    private function applicantNameSql(string $p): string
    {
        if ($this->applicantCols === null) {
            $this->applicantCols = $this->run(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enr_applicants'"
            )->fetchAll(PDO::FETCH_COLUMN);
        }
        $have  = array_map('strtolower', $this->applicantCols);
        $pick  = function (array $names) use ($have) {
            foreach ($names as $n) {
                if (in_array($n, $have, true)) {
                    return $n;
                }
            }
            return null;
        };
        $first = $pick(['first_name', 'firstname', 'given_name', 'fname']);
        $last  = $pick(['last_name', 'lastname', 'surname', 'family_name', 'lname']);
        $full  = $pick(['full_name', 'fullname', 'applicant_name', 'name']);

        if ($first && $last) {
            return "NULLIF(TRIM(CONCAT_WS(' ', {$p}_a.`$first`, {$p}_a.`$last`)), '')";
        }
        if ($full) {
            return "NULLIF(TRIM({$p}_a.`$full`), '')";
        }
        return 'NULL';
    }

    /** Scalar subquery: display name of a system user (ssc_users has no name; use the linked officer). */
    private function userNameSql(string $col): string
    {
        return '(SELECT COALESCE(' . $this->nm('uo', 'n') . ", CONCAT('User #', uu.user_id))
                 FROM ssc_users uu LEFT JOIN ssc_officers uo ON uo.officer_id = uu.officer_id"
                . $this->oj('uo', 'n') . " WHERE uu.user_id = $col)";
    }

    /** Role of a user from ssc_roles, normalised: "Super Admin" -> "superadmin". Empty if inactive/unknown. */
    public function roleForUser(int $userId): string
    {
        $n = $this->run(
            "SELECT r.role_name FROM ssc_users u JOIN ssc_roles r ON r.role_id = u.role_id
             WHERE u.user_id = :u AND u.status = 'active'",
            [':u' => $userId]
        )->fetchColumn();
        return $n ? strtolower(preg_replace('/[^a-z0-9]/i', '', $n)) : '';
    }

    public function log(int $dutyId, int $userId, string $type, string $description): void
    {
        $this->run(
            'INSERT INTO ssc_duty_activity_logs (duty_id, user_id, action_type, action_description)
             VALUES (:d, :u, :t, :x)',
            [':d' => $dutyId, ':u' => $userId, ':t' => $type, ':x' => $description]
        );
    }

    /* =================================================================
     * Lookups and identity
     * ================================================================= */

    public function officerIdForUser(int $userId): int
    {
        $st = $this->run('SELECT officer_id FROM ssc_users WHERE user_id = :u LIMIT 1', [':u' => $userId]);
        return (int) ($st->fetchColumn() ?: 0);
    }
    public function lookups(): array
    {
        return [
            'categories' => $this->run(
                "SELECT category_id, category_name FROM ssc_duty_categories WHERE status = 'active' ORDER BY category_name"
            )->fetchAll(PDO::FETCH_ASSOC),
            'terms' => $this->run(
                'SELECT ' . self::TERM_PK . ' AS term_id, ' . self::TERM_NAME . ' AS term_name
                 FROM ' . self::T_TERMS . ' ORDER BY ' . self::TERM_PK . ' DESC'
            )->fetchAll(PDO::FETCH_ASSOC),
            'officers' => $this->run(
                'SELECT o.officer_id, ' . $this->nm('o', 'l') . ' AS full_name, l_p.position_name AS `position`
                 FROM ' . self::T_OFFICERS . ' o' . $this->oj('o', 'l') . "
                 WHERE o.officer_status = 'active' ORDER BY full_name"
            )->fetchAll(PDO::FETCH_ASSOC),
        ];
    }
    public function categoryExists(int $id): bool
    {
        return (bool) $this->run("SELECT 1 FROM ssc_duty_categories WHERE category_id = :i AND status = 'active'", [':i' => $id])->fetchColumn();
    }

    public function termExists(int $id): bool
    {
        return (bool) $this->run('SELECT 1 FROM ' . self::T_TERMS . ' WHERE ' . self::TERM_PK . ' = :i', [':i' => $id])->fetchColumn();
    }

    public function officersExist(array $ids): bool
    {
        if (!$ids) {
            return false;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->run('SELECT COUNT(*) FROM ' . self::T_OFFICERS . ' WHERE ' . self::OFFICER_PK . " IN ($in)", array_values($ids));
        return (int) $st->fetchColumn() === count($ids);
    }

    /** Staff may only touch duties where they hold an assignment. */
    public function isAssignedToDuty(int $dutyId, int $officerId): bool
    {
        if ($officerId <= 0) {
            return false;
        }
        return (bool) $this->run(
            'SELECT 1 FROM ssc_duty_assignments WHERE duty_id = :d AND officer_id = :o',
            [':d' => $dutyId, ':o' => $officerId]
        )->fetchColumn();
    }

    public function dutyExists(int $dutyId): bool
    {
        return (bool) $this->run('SELECT 1 FROM ssc_duty_schedules WHERE duty_id = :d', [':d' => $dutyId])->fetchColumn();
    }

    /** Assignment + duty context + owning user id (for ownership / self-review checks). */
    public function assignmentContext(int $assignmentId): ?array
    {
        $st = $this->run(
            'SELECT a.*, ou.user_id AS officer_user_id, ' . $this->nm('o', 'c') . ' AS officer_name,
                    d.duty_title, d.duty_date, d.start_time, d.end_time, d.duty_status,
                    (' . $this->statusExpr('d') . ') AS derived_status
             FROM ssc_duty_assignments a
             JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
             JOIN ' . self::T_OFFICERS . ' o ON o.officer_id = a.officer_id'
            . $this->oj('o', 'c') . ' LEFT JOIN ssc_users ou ON ou.officer_id = o.officer_id
             WHERE a.assignment_id = :a',
            [':a' => $assignmentId]
        );
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function dutyStatusRow(int $dutyId): ?array
    {
        $st = $this->run(
            'SELECT d.*, (' . $this->statusExpr('d') . ') AS derived_status FROM ssc_duty_schedules d WHERE d.duty_id = :d',
            [':d' => $dutyId]
        );
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* =================================================================
     * Listing, filters, summary
     * ================================================================= */

    /** Build WHERE clause shared by list() and summary(). */
    private function where(array $f, ?int $scopeOfficer): array
    {
        $w = ['1=1'];
        $p = [];

        if ($scopeOfficer !== null) {
            if ($scopeOfficer <= 0) {
                return ['1=0', []];
            }
            $w[] = 'EXISTS (SELECT 1 FROM ssc_duty_assignments sa WHERE sa.duty_id = d.duty_id AND sa.officer_id = :scope)';
            $p[':scope'] = $scopeOfficer;
        }

        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $digits = preg_replace('/\D/', '', $q);
            $parts  = [
                'd.duty_title LIKE :q1',
                'EXISTS (SELECT 1 FROM ssc_duty_assignments qa JOIN ' . self::T_OFFICERS . ' qo ON qo.officer_id = qa.officer_id'
                . $this->oj('qo', 'q') . ' WHERE qa.duty_id = d.duty_id AND ' . $this->nm('qo', 'q') . ' LIKE :q2)',
            ];
            $p[':q1'] = '%' . $q . '%';
            $p[':q2'] = '%' . $q . '%';
            if ($digits !== '' && preg_match('/^(duty[-\s]?)?\d+$/i', $q)) {
                $parts[] = 'd.duty_id = :qid';
                $p[':qid'] = (int) $digits;
            }
            $w[] = '(' . implode(' OR ', $parts) . ')';
        }

        if (!empty($f['status']) && in_array($f['status'], ['upcoming', 'ongoing', 'completed', 'cancelled'], true)) {
            $w[] = '(' . $this->statusExpr('d') . ') = :status';
            $p[':status'] = $f['status'];
        }

        if (!empty($f['attendance']) && in_array($f['attendance'], self::ATTENDANCE, true)) {
            $w[] = "EXISTS (SELECT 1 FROM ssc_duty_assignments xa
                            LEFT JOIN ssc_duty_attendance xt ON xt.assignment_id = xa.assignment_id
                            WHERE xa.duty_id = d.duty_id AND COALESCE(xt.attendance_status,'not_recorded') = :att)";
            $p[':att'] = $f['attendance'];
        }

        if (!empty($f['officer'])) {
            $w[] = 'EXISTS (SELECT 1 FROM ssc_duty_assignments oa WHERE oa.duty_id = d.duty_id AND oa.officer_id = :off)';
            $p[':off'] = (int) $f['officer'];
        }
        if (!empty($f['category'])) {
            $w[] = 'd.category_id = :cat';
            $p[':cat'] = (int) $f['category'];
        }
        if (!empty($f['term'])) {
            $w[] = 'd.term_id = :term';
            $p[':term'] = (int) $f['term'];
        }

        switch ($f['date'] ?? '') {
            case 'today':
                $w[] = 'd.duty_date = CURDATE()';
                break;
            case 'week':
                $w[] = 'YEARWEEK(d.duty_date, 1) = YEARWEEK(CURDATE(), 1)';
                break;
            case 'month':
                $w[] = 'YEAR(d.duty_date) = YEAR(CURDATE()) AND MONTH(d.duty_date) = MONTH(CURDATE())';
                break;
            case 'custom':
                if (!empty($f['from'])) {
                    $w[] = 'd.duty_date >= :from';
                    $p[':from'] = $f['from'];
                }
                if (!empty($f['to'])) {
                    $w[] = 'd.duty_date <= :to';
                    $p[':to'] = $f['to'];
                }
                break;
        }

        return [implode(' AND ', $w), $p];
    }

    public function listDuties(array $f, int $page, int $perPage, ?int $scopeOfficer): array
    {
        [$where, $params] = $this->where($f, $scopeOfficer);

        $total = (int) $this->run("SELECT COUNT(*) FROM ssc_duty_schedules d WHERE $where", $params)->fetchColumn();

        $params[':lim'] = $perPage;
        $params[':off_'] = max(0, ($page - 1) * $perPage);

        $rows = $this->run(
            'SELECT d.duty_id, d.duty_title, d.duty_description, d.duty_date, d.start_time, d.end_time, d.venue,
                    d.duty_status, c.category_name, (' . $this->statusExpr('d') . ') AS derived_status
             FROM ssc_duty_schedules d
             JOIN ssc_duty_categories c ON c.category_id = d.category_id
             WHERE ' . $where . '
             ORDER BY d.duty_date DESC, d.start_time DESC, d.duty_id DESC
             LIMIT :lim OFFSET :off_',
            $params
        )->fetchAll(PDO::FETCH_ASSOC);

        if ($rows) {
            $ids = array_column($rows, 'duty_id');
            $in  = implode(',', array_fill(0, count($ids), '?'));

            $off = $this->run(
                'SELECT a.duty_id, o.officer_id, ' . $this->nm('o', 'x') . ' AS full_name
                 FROM ssc_duty_assignments a JOIN ' . self::T_OFFICERS . ' o ON o.officer_id = a.officer_id'
                . $this->oj('o', 'x') . " WHERE a.duty_id IN ($in) ORDER BY full_name",
                $ids
            )->fetchAll(PDO::FETCH_ASSOC);

            $att = $this->run(
                "SELECT a.duty_id, COALESCE(t.attendance_status,'not_recorded') AS s, COUNT(*) AS n
                 FROM ssc_duty_assignments a LEFT JOIN ssc_duty_attendance t ON t.assignment_id = a.assignment_id
                 WHERE a.duty_id IN ($in) GROUP BY a.duty_id, s",
                $ids
            )->fetchAll(PDO::FETCH_ASSOC);

            $byDuty = [];
            foreach ($off as $o) {
                $byDuty[$o['duty_id']]['officers'][] = ['officer_id' => (int) $o['officer_id'], 'full_name' => $o['full_name']];
            }
            foreach ($att as $a) {
                $byDuty[$a['duty_id']]['att'][$a['s']] = (int) $a['n'];
            }
            foreach ($rows as &$r) {
                $r['officers']   = $byDuty[$r['duty_id']]['officers'] ?? [];
                $r['attendance'] = $byDuty[$r['duty_id']]['att'] ?? [];
            }
            unset($r);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /** Dashboard counts. Officers are counted per assignment, so nobody is double counted within a duty. */
    public function summary(array $f, ?int $scopeOfficer): array
    {
        [$where, $params] = $this->where($f, $scopeOfficer);

        $d = $this->run(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(s = \'upcoming\'),0) AS upcoming,
                    COALESCE(SUM(s = \'ongoing\'),0) AS ongoing,
                    COALESCE(SUM(s = \'completed\'),0) AS completed
             FROM (SELECT (' . $this->statusExpr('d') . ') AS s FROM ssc_duty_schedules d WHERE ' . $where . ') x',
            $params
        )->fetch(PDO::FETCH_ASSOC);

        // Attendance counts: cancelled duties are excluded so they do not inflate Absent/Not Recorded.
        $a = $this->run(
            "SELECT COUNT(*) AS assigned,
                    COALESCE(SUM(st='present'),0) AS present,
                    COALESCE(SUM(st='late'),0)    AS late,
                    COALESCE(SUM(st='absent'),0)  AS absent
             FROM (SELECT COALESCE(t.attendance_status,'not_recorded') AS st
                   FROM ssc_duty_schedules d
                   JOIN ssc_duty_assignments a ON a.duty_id = d.duty_id
                   LEFT JOIN ssc_duty_attendance t ON t.assignment_id = a.assignment_id
                   WHERE d.duty_status <> 'cancelled' AND $where"
            . ($scopeOfficer !== null ? ' AND a.officer_id = :me' : '') . ') y',
            $scopeOfficer !== null ? $params + [':me' => $scopeOfficer] : $params
        )->fetch(PDO::FETCH_ASSOC);

        return array_map('intval', $d + $a);
    }

    /* =================================================================
     * Details
     * ================================================================= */

    public function getDuty(int $dutyId, int $viewerUserId, bool $withHistory, ?int $scopeOfficer): ?array
    {
        $duty = $this->run(
            'SELECT d.*, (' . $this->statusExpr('d') . ') AS derived_status, c.category_name,
                    t.' . self::TERM_NAME . ' AS term_name,
                    ' . $this->userNameSql('d.created_by') . ' AS created_by_name,
                    ' . $this->userNameSql('d.completed_by') . ' AS completed_by_name
             FROM ssc_duty_schedules d
             JOIN ssc_duty_categories c ON c.category_id = d.category_id
             JOIN ' . self::T_TERMS . ' t ON t.' . self::TERM_PK . ' = d.term_id
             WHERE d.duty_id = :d',
            [':d' => $dutyId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$duty) {
            return null;
        }

        $assignments = $this->run(
            "SELECT a.assignment_id, a.officer_id, a.responsibility, a.assignment_remarks, a.assigned_at,
                    " . $this->nm('o', 'g') . " AS officer_name, g_p.position_name AS officer_position,
                    (ou.user_id = :viewer) AS is_mine,
                    COALESCE(t.attendance_status,'not_recorded') AS attendance_status,
                    t.time_in, t.time_out, t.attendance_remarks, t.recorded_at,
                    " . $this->userNameSql('t.recorded_by') . " AS recorded_by_name,
                    r.report_id, r.accomplishment_description, r.challenges_encountered, r.report_status,
                    r.reviewer_remarks, r.submitted_at, r.reviewed_at,
                    " . $this->userNameSql('r.submitted_by') . " AS submitted_by_name,
                    " . $this->userNameSql('r.reviewer_id') . " AS reviewer_name
             FROM ssc_duty_assignments a
             JOIN " . self::T_OFFICERS . " o ON o.officer_id = a.officer_id"
             . $this->oj('o', 'g') . " LEFT JOIN ssc_users ou ON ou.officer_id = o.officer_id
             LEFT JOIN ssc_duty_attendance t ON t.assignment_id = a.assignment_id
             LEFT JOIN ssc_duty_reports r ON r.assignment_id = a.assignment_id
             WHERE a.duty_id = :d ORDER BY officer_name",
            [':d' => $dutyId, ':viewer' => $viewerUserId]
        )->fetchAll(PDO::FETCH_ASSOC);

        // Staff only see their own attendance/report rows; the summary still counts everyone.
        $summary = array_fill_keys(self::ATTENDANCE, 0);
        foreach ($assignments as $a) {
            $summary[$a['attendance_status']]++;
        }
        $summary['total'] = count($assignments);

        $reportIds = array_values(array_filter(array_column($assignments, 'report_id')));
        $files = [];
        if ($reportIds) {
            $in = implode(',', array_fill(0, count($reportIds), '?'));
            foreach ($this->run("SELECT attachment_id, report_id, file_name, file_type, uploaded_at FROM ssc_duty_attachments WHERE report_id IN ($in)", $reportIds)->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $files[$f['report_id']][] = $f;
            }
        }
        foreach ($assignments as &$a) {
            $a['attachments'] = $files[$a['report_id']] ?? [];
            $a['is_mine']     = (bool) $a['is_mine'];
        }
        unset($a);

        if ($scopeOfficer !== null) {
            $assignments = array_values(array_filter($assignments, fn($a) => (int) $a['officer_id'] === $scopeOfficer));
        }

        $history = [];
        if ($withHistory) {
            $history = $this->run(
                'SELECT l.log_id, l.action_type, l.action_description, l.created_at, ' . $this->userNameSql('l.user_id') . ' AS user_name
                 FROM ssc_duty_activity_logs l
                 WHERE l.duty_id = :d ORDER BY l.created_at DESC, l.log_id DESC',
                [':d' => $dutyId]
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        return ['duty' => $duty, 'assignments' => $assignments, 'summary' => $summary, 'history' => $history];
    }

    /* =================================================================
     * Duty create / update / status
     * ================================================================= */

    /**
     * Create (dutyId = 0) or update a duty and sync its officer assignments atomically.
     * $officers: [['officer_id'=>int,'responsibility'=>?string,'remarks'=>?string], ...] (already de-duplicated)
     */
    public function saveDuty(int $dutyId, array $d, array $officers, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $vals = [
                ':title' => $d['title'], ':descr' => $d['description'], ':instr' => $d['instructions'] ?: null,
                ':cat' => $d['category_id'], ':term' => $d['term_id'], ':date' => $d['date'],
                ':st' => $this->time($d['start_time']), ':et' => $this->time($d['end_time']), ':venue' => $d['venue'],
            ];

            if ($dutyId === 0) {
                $this->run(
                    'INSERT INTO ssc_duty_schedules
                     (duty_title, duty_description, additional_instructions, category_id, term_id, duty_date, start_time, end_time, venue, duty_status, created_by)
                     VALUES (:title,:descr,:instr,:cat,:term,:date,:st,:et,:venue,\'upcoming\',:by)',
                    $vals + [':by' => $userId]
                );
                $dutyId = (int) $this->db->lastInsertId();
                $this->log($dutyId, $userId, 'DUTY_CREATED', 'Created duty schedule "' . $d['title'] . '".');
            } else {
                $old = $this->dutyStatusRow($dutyId);
                if (!$old) {
                    $this->fail('Duty schedule not found.', 404);
                }
                $this->run(
                    'UPDATE ssc_duty_schedules SET duty_title=:title, duty_description=:descr, additional_instructions=:instr,
                            category_id=:cat, term_id=:term, duty_date=:date, start_time=:st, end_time=:et, venue=:venue
                     WHERE duty_id=:id',
                    $vals + [':id' => $dutyId]
                );
                $changes = [];
                foreach (['duty_title' => 'title', 'duty_date' => 'date', 'start_time' => 'start_time', 'end_time' => 'end_time', 'venue' => 'venue'] as $col => $key) {
                    $new = in_array($key, ['start_time', 'end_time'], true) ? $this->time($d[$key]) : $d[$key];
                    if ((string) $old[$col] !== (string) $new) {
                        $changes[] = "$col: \"{$old[$col]}\" -> \"$new\"";
                    }
                }
                $this->log($dutyId, $userId, 'DUTY_UPDATED', 'Updated duty schedule' . ($changes ? ' (' . implode('; ', $changes) . ')' : '') . '.');
            }

            $this->syncAssignments($dutyId, $officers, $userId);
            $this->db->commit();
            return $dutyId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function syncAssignments(int $dutyId, array $officers, int $userId): void
    {
        $existing = [];
        foreach ($this->run('SELECT assignment_id, officer_id, responsibility, assignment_remarks FROM ssc_duty_assignments WHERE duty_id = :d', [':d' => $dutyId])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $existing[(int) $r['officer_id']] = $r;
        }
        $incoming = [];

        foreach ($officers as $o) {
            $oid = (int) $o['officer_id'];
            $incoming[$oid] = true;
            $resp = ($o['responsibility'] ?? '') !== '' ? $o['responsibility'] : null;
            $rem  = ($o['remarks'] ?? '') !== '' ? $o['remarks'] : null;
            $name = $this->officerName($oid);

            if (isset($existing[$oid])) {
                $row = $existing[$oid];
                if ((string) $row['responsibility'] !== (string) $resp || (string) $row['assignment_remarks'] !== (string) $rem) {
                    $this->run('UPDATE ssc_duty_assignments SET responsibility=:r, assignment_remarks=:m WHERE assignment_id=:a',
                        [':r' => $resp, ':m' => $rem, ':a' => (int) $row['assignment_id']]);
                    $this->log($dutyId, $userId, 'DUTY_UPDATED', "Updated responsibility for $name.");
                }
            } else {
                $this->run('INSERT INTO ssc_duty_assignments (duty_id, officer_id, responsibility, assignment_remarks, assigned_by)
                            VALUES (:d,:o,:r,:m,:u)', [':d' => $dutyId, ':o' => $oid, ':r' => $resp, ':m' => $rem, ':u' => $userId]);
                $aid = (int) $this->db->lastInsertId();
                // Explicit placeholder record: never auto-marked Present.
                $this->run("INSERT INTO ssc_duty_attendance (assignment_id, attendance_status) VALUES (:a, 'not_recorded')", [':a' => $aid]);
                $this->log($dutyId, $userId, 'OFFICER_ASSIGNED', "Assigned $name" . ($resp ? " ($resp)" : '') . '.');
            }
        }

        foreach ($existing as $oid => $row) {
            if (!isset($incoming[$oid])) {
                $name = $this->officerName($oid);
                $this->run('DELETE FROM ssc_duty_assignments WHERE assignment_id = :a', [':a' => (int) $row['assignment_id']]);
                $this->log($dutyId, $userId, 'OFFICER_REMOVED', "Removed $name from the duty (their attendance and report were removed with the assignment).");
            }
        }
    }

    private function officerName(int $officerId): string
    {
        $n = $this->run(
            'SELECT ' . $this->nm('o', 'n') . ' FROM ' . self::T_OFFICERS . ' o' . $this->oj('o', 'n') . ' WHERE o.officer_id = :o',
            [':o' => $officerId]
        )->fetchColumn();
        return $n ?: ('Officer #' . $officerId);
    }
    public function cancelDuty(int $dutyId, int $userId, string $reason): void
    {
        $row = $this->dutyStatusRow($dutyId) ?: $this->fail('Duty schedule not found.', 404);
        if (in_array($row['derived_status'], ['cancelled', 'completed'], true)) {
            $this->fail('Only upcoming or ongoing duties can be cancelled.');
        }
        $this->db->beginTransaction();
        try {
            $this->run("UPDATE ssc_duty_schedules SET duty_status='cancelled' WHERE duty_id=:d", [':d' => $dutyId]);
            $this->log($dutyId, $userId, 'DUTY_CANCELLED', 'Cancelled the duty' . ($reason !== '' ? ': ' . $reason : '.'));
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function completeDuty(int $dutyId, int $userId): void
    {
        $row = $this->dutyStatusRow($dutyId) ?: $this->fail('Duty schedule not found.', 404);
        if ($row['derived_status'] === 'upcoming') {
            $this->fail('An upcoming duty cannot be marked as completed before it starts.');
        }
        if ($row['derived_status'] !== 'ongoing') {
            $this->fail('Only ongoing duties can be marked as completed.');
        }
        $this->db->beginTransaction();
        try {
            $this->run("UPDATE ssc_duty_schedules SET duty_status='completed', completed_by=:u, completed_at=NOW() WHERE duty_id=:d",
                [':u' => $userId, ':d' => $dutyId]);
            $unrecorded = (int) $this->run("SELECT COUNT(*) FROM ssc_duty_assignments a LEFT JOIN ssc_duty_attendance t ON t.assignment_id=a.assignment_id
                                            WHERE a.duty_id=:d AND COALESCE(t.attendance_status,'not_recorded')='not_recorded'", [':d' => $dutyId])->fetchColumn();
            $this->log($dutyId, $userId, 'DUTY_COMPLETED', 'Marked the duty as completed' . ($unrecorded ? " ($unrecorded officer(s) still not recorded)." : '.'));
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /* =================================================================
     * Attendance
     * ================================================================= */

    public function recordAttendance(int $assignmentId, array $in, int $userId): string
    {
        $ctx = $this->assignmentContext($assignmentId) ?: $this->fail('Assignment not found.', 404);
        if ($ctx['derived_status'] === 'cancelled') {
            $this->fail('Attendance cannot be recorded for a cancelled duty.');
        }

        $status = $in['status'];
        $tin    = $this->time($in['time_in'] ?? null);
        $tout   = $this->time($in['time_out'] ?? null);
        $remark = trim((string) ($in['remarks'] ?? ''));

        if (!in_array($status, self::ATTENDANCE, true)) {
            $this->fail('Invalid attendance status.');
        }
        if ($ctx['derived_status'] === 'upcoming' && !in_array($status, ['excused', 'not_recorded'], true)) {
            $this->fail('Attendance can only be recorded once the duty has started (an officer may be marked Excused in advance).');
        }
        if ($tout && !$tin) {
            $this->fail('Time Out cannot be recorded without a Time In.');
        }
        if ($tin && $tout && $tin > $tout) {
            $this->fail('Time In cannot be later than Time Out.');
        }
        if (in_array($status, ['present', 'late', 'incomplete'], true) && !$tin) {
            $this->fail('Time In is required for Present, Late, and Incomplete.');
        }
        if (in_array($status, ['absent', 'excused', 'not_recorded'], true) && ($tin || $tout)) {
            $this->fail('Time In/Out must be empty for Absent, Excused, and Not Recorded.');
        }
        if (in_array($status, ['absent', 'excused', 'incomplete'], true) && $remark === '') {
            $this->fail('Please add a remark explaining this status.');
        }

        // Late is derived from scheduled start + grace period.
        if ($status === 'present' && $tin) {
            $limit = strtotime($ctx['start_time']) + self::GRACE_MINUTES * 60;
            if (strtotime($tin) > $limit) {
                $status = 'late';
            }
        }

        $old = $this->run("SELECT attendance_status, time_in, time_out, attendance_remarks FROM ssc_duty_attendance WHERE assignment_id=:a", [':a' => $assignmentId])->fetch(PDO::FETCH_ASSOC);
        $wasRecorded = $old && $old['attendance_status'] !== 'not_recorded';

        $this->db->beginTransaction();
        try {
            $reset = $status === 'not_recorded';
            $params = [':s' => $status, ':ti' => $tin, ':to' => $tout, ':r' => $remark !== '' ? $remark : null,
                       ':u' => $reset ? null : $userId, ':a' => $assignmentId];
            if ($old) {
                $this->run('UPDATE ssc_duty_attendance SET attendance_status=:s, time_in=:ti, time_out=:to, attendance_remarks=:r,
                                   recorded_by=:u, recorded_at=' . ($reset ? 'NULL' : 'NOW()') . ' WHERE assignment_id=:a', $params);
            } else {
                $this->run('INSERT INTO ssc_duty_attendance (attendance_status, time_in, time_out, attendance_remarks, recorded_by, recorded_at, assignment_id)
                            VALUES (:s,:ti,:to,:r,:u,' . ($reset ? 'NULL' : 'NOW()') . ',:a)', $params);
            }

            $fmt = fn($x) => $x ? substr($x, 0, 5) : '-';
            $new = "{$status} (in {$fmt($tin)}, out {$fmt($tout)})";
            if ($wasRecorded) {
                $prev = "{$old['attendance_status']} (in {$fmt($old['time_in'])}, out {$fmt($old['time_out'])}"
                      . ($old['attendance_remarks'] ? ", remarks: \"{$old['attendance_remarks']}\"" : '') . ')';
                $this->log((int) $ctx['duty_id'], $userId, 'ATTENDANCE_UPDATED', "Corrected attendance of {$ctx['officer_name']}: $prev -> $new.");
            } else {
                $this->log((int) $ctx['duty_id'], $userId, 'ATTENDANCE_RECORDED', "Recorded attendance of {$ctx['officer_name']}: $new.");
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $status;
    }

    /* =================================================================
     * Accomplishment reports
     * ================================================================= */

    public function saveReport(int $assignmentId, string $description, ?string $challenges, int $userId): int
    {
        $ctx = $this->assignmentContext($assignmentId) ?: $this->fail('Assignment not found.', 404);
        if (in_array($ctx['derived_status'], ['upcoming', 'cancelled'], true)) {
            $this->fail('Reports can only be submitted for ongoing or completed duties.');
        }
        $existing = $this->run('SELECT report_id, report_status FROM ssc_duty_reports WHERE assignment_id=:a', [':a' => $assignmentId])->fetch(PDO::FETCH_ASSOC);
        if ($existing && $existing['report_status'] === 'reviewed') {
            $this->fail('This report has already been reviewed and can no longer be edited.');
        }

        if ($existing) {
            // Edits / resubmissions go back to "submitted"; reviewer remarks are kept for reference until re-reviewed.
            $this->run("UPDATE ssc_duty_reports SET accomplishment_description=:d, challenges_encountered=:c, report_status='submitted',
                               submitted_by=:u, submitted_at=NOW() WHERE report_id=:r",
                [':d' => $description, ':c' => $challenges, ':u' => $userId, ':r' => (int) $existing['report_id']]);
            $reportId = (int) $existing['report_id'];
        } else {
            $this->run("INSERT INTO ssc_duty_reports (assignment_id, accomplishment_description, challenges_encountered, report_status, submitted_by, submitted_at)
                        VALUES (:a,:d,:c,'submitted',:u,NOW())",
                [':a' => $assignmentId, ':d' => $description, ':c' => $challenges, ':u' => $userId]);
            $reportId = (int) $this->db->lastInsertId();
        }
        $this->log((int) $ctx['duty_id'], $userId, 'REPORT_SUBMITTED',
            ($existing ? 'Updated' : 'Submitted') . " the accomplishment report of {$ctx['officer_name']}.");
        return $reportId;
    }

    public function addAttachment(int $reportId, string $name, string $path, string $mime, int $userId): void
    {
        $this->run('INSERT INTO ssc_duty_attachments (report_id, file_name, file_path, file_type, uploaded_by) VALUES (:r,:n,:p,:t,:u)',
            [':r' => $reportId, ':n' => $name, ':p' => $path, ':t' => $mime, ':u' => $userId]);
    }

    public function countAttachments(int $reportId): int
    {
        return (int) $this->run('SELECT COUNT(*) FROM ssc_duty_attachments WHERE report_id=:r', [':r' => $reportId])->fetchColumn();
    }

    public function reportContext(int $reportId): ?array
    {
        $st = $this->run(
            'SELECT r.*, a.duty_id, a.officer_id, ou.user_id AS officer_user_id, ' . $this->nm('o', 'r') . ' AS officer_name
             FROM ssc_duty_reports r
             JOIN ssc_duty_assignments a ON a.assignment_id = r.assignment_id
             JOIN ' . self::T_OFFICERS . ' o ON o.officer_id = a.officer_id'
            . $this->oj('o', 'r') . ' LEFT JOIN ssc_users ou ON ou.officer_id = o.officer_id
             WHERE r.report_id = :r',
            [':r' => $reportId]
        );
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function reviewReport(int $reportId, string $status, string $remarks, int $userId): void
    {
        $ctx = $this->reportContext($reportId) ?: $this->fail('Report not found.', 404);
        if ((int) $ctx['officer_user_id'] === $userId) {
            $this->fail('You cannot review your own accomplishment report.', 403);
        }
        if (!in_array($status, ['reviewed', 'revision_required'], true)) {
            $this->fail('Invalid review status.');
        }
        if ($status === 'revision_required' && $remarks === '') {
            $this->fail('Please add remarks explaining the requested revision.');
        }
        $this->run('UPDATE ssc_duty_reports SET report_status=:s, reviewer_id=:u, reviewer_remarks=:m, reviewed_at=NOW() WHERE report_id=:r',
            [':s' => $status, ':u' => $userId, ':m' => $remarks !== '' ? $remarks : null, ':r' => $reportId]);
        $this->log((int) $ctx['duty_id'], $userId, 'REPORT_REVIEWED',
            ($status === 'reviewed' ? 'Marked as reviewed' : 'Requested revision of') . " the report of {$ctx['officer_name']}.");
    }

    public function attachment(int $attachmentId): ?array
    {
        $st = $this->run(
            'SELECT t.*, a.duty_id, a.officer_id, ou.user_id AS officer_user_id
             FROM ssc_duty_attachments t
             JOIN ssc_duty_reports r ON r.report_id = t.report_id
             JOIN ssc_duty_assignments a ON a.assignment_id = r.assignment_id
             JOIN ' . self::T_OFFICERS . ' o ON o.officer_id = a.officer_id
             LEFT JOIN ssc_users ou ON ou.officer_id = o.officer_id
             WHERE t.attachment_id = :i',
            [':i' => $attachmentId]
        );
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}