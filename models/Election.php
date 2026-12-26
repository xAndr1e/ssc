<?php
/**
 * ElectionModel
 *
 * Elections, lifecycle, positions, voter eligibility and activity logs for the SSC Election module.
 * Candidates live in models/Candidate.php; ballots, voting and results live in models/Ballot.php.
 *
 * ADAPT-HERE
 *   - VOTER_POSITION_IDS / CANDIDATE_POSITION_IDS are ssc_positions.position_id values:
 *       15 = Section Mayor (may vote), 13 = Senator and 14 = Governor (may run).
 *     Anyone in those positions needs an ssc_officers row AND an active ssc_users account.
 *   - The voter list is built from officers in VOTER_POSITION_IDS with an active account. It does not
 *     filter on ssc_officers.officer_status or term, because those values are not known here: the admin
 *     reviews the imported list before the election is published. Add the filter in sourceWhere() if needed.
 *   - Names come from em_employees (first_name, last_name) or enr_applicants (first_name, surname)
 *     through ssc_users -> ssc_officers -> enr_students (same lookup as the other modules).
 *
 * Visibility (viewer array: user_id, is_admin)   is_admin = admin or superadmin
 *   admin / superadmin : every election
 *   staff              : non-draft elections where they are an eligible voter or a candidate
 *   An election the viewer may not see is reported as "not found".
 *
 * Lifecycle (each step is validated under a row lock)
 *   draft -> upcoming (publish) -> ongoing (open) -> closed (close) -> completed (complete)
 *   cancelled (cancel) from draft, upcoming, ongoing or closed.
 *   Results publication is a separate step on a completed election (results_published_at).
 *
 * Ballot secrecy: nothing in this file reads or writes ballots or votes except counts used for
 * the integrity check before an election is finalised.
 */

/** A business-rule failure with a user-safe message. getCode() is the HTTP status; getErrors() holds field errors. */
class ElectionException extends RuntimeException
{
    private array $errors;

    public function __construct(string $message, int $code = 409, array $errors = [])
    {
        parent::__construct($message, $code);
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

class ElectionModel
{
    public const ELECTION_TYPES = ['SSC Officer Election', 'Special Election', 'By-Election'];

    public const STATUSES = ['draft', 'upcoming', 'ongoing', 'closed', 'completed', 'cancelled'];

    public const STATUS_LABELS = [
        'draft'     => 'Draft',
        'upcoming'  => 'Upcoming',
        'ongoing'   => 'Ongoing',
        'closed'    => 'Closed',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    /** ssc_positions ids of people who may vote (Section Mayor) and who may run (Senator, Governor). */
    public const VOTER_POSITION_IDS     = [15];
    public const CANDIDATE_POSITION_IDS = [13, 14];

    public const MAX_POSITIONS    = 20;
    public const MAX_WINNERS      = 10;
    public const MAX_DESCRIPTION  = 2000;

    /** step => [from status, to status, log type, log text] */
    private const STEPS = [
        'publish'  => ['draft', 'upcoming', 'election_published', 'Election published (now upcoming).'],
        'open'     => ['upcoming', 'ongoing', 'voting_opened', 'Voting opened.'],
        'close'    => ['ongoing', 'closed', 'voting_closed', 'Voting closed.'],
        'complete' => ['closed', 'completed', 'election_completed', 'Election finalized.'],
    ];

    private const CANCELLABLE = ['draft', 'upcoming', 'ongoing', 'closed'];

    private const SORTS = [
        'newest' => 'e.start_datetime DESC, e.election_id DESC',
        'oldest' => 'e.start_datetime ASC, e.election_id ASC',
        'title'  => 'e.election_title ASC, e.election_id ASC',
    ];

    private const OPEN_SQL = "(e.status = 'ongoing' AND e.start_datetime <= NOW() AND e.end_datetime >= NOW())";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ------------------------------------------------------------------
     * Shared helpers (aliases are fixed strings chosen in the models, never user input)
     * ---------------------------------------------------------------- */

    public static function nameJoins(string $a, string $userColumn): string
    {
        return "
        LEFT JOIN ssc_users u_$a ON u_$a.user_id = $userColumn
        LEFT JOIN ssc_officers o_$a ON o_$a.officer_id = u_$a.officer_id
        LEFT JOIN em_employees emp_$a ON emp_$a.employee_id = o_$a.employee_id
        LEFT JOIN enr_students stu_$a ON stu_$a.student_number = o_$a.student_number
        LEFT JOIN enr_applicants app_$a ON app_$a.applicant_id = stu_$a.applicant_id
        LEFT JOIN ssc_roles rl_$a ON rl_$a.role_id = u_$a.role_id";
    }

    public static function nameExpr(string $a): string
    {
        return "COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', emp_$a.first_name, emp_$a.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', app_$a.first_name, app_$a.surname)), ''),
            rl_$a.role_name,
            'Unknown')";
    }

    /** Needs nameJoins() with the same alias. Gives sp_$a.position_name (the officer's SSC position). */
    public static function positionJoin(string $a): string
    {
        return " LEFT JOIN ssc_positions sp_$a ON sp_$a.position_id = o_$a.position_id";
    }

    public static function idList(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }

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

    /** Locks the election row so a lifecycle change, an edit and a ballot submission cannot interleave. */
    public function lockElection(int $id): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.*, (e.start_datetime > NOW()) AS before_start, (e.end_datetime < NOW()) AS after_end,
                    " . self::OPEN_SQL . " AS voting_open
             FROM ssc_elections e WHERE e.election_id = :id FOR UPDATE"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ElectionException('Election not found.', 404);
        }
        return $row;
    }

    /** Activity entry. Descriptions must never contain ballot or vote information. */
    public function log(int $electionId, int $userId, string $type, string $description): void
    {
        $this->db->prepare(
            "INSERT INTO ssc_election_activity_logs (election_id, user_id, action_type, action_description)
             VALUES (:election, :user, :type, :description)"
        )->execute([
            ':election'    => $electionId,
            ':user'        => $userId,
            ':type'        => $type,
            ':description' => $description,
        ]);
    }

    private function assertStatus(array $e, array $allowed, string $what): void
    {
        if (!in_array($e['status'], $allowed, true)) {
            throw new ElectionException(
                $what . ' can only be changed while the election is ' . implode(' or ', $allowed) . '. This election is ' . $e['status'] . '.',
                409
            );
        }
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
            "SELECT " . self::nameExpr('n') . " FROM ssc_users au "
            . self::nameJoins('n', 'au.user_id') . " WHERE au.user_id = :id"
        );
        $stmt->execute([':id' => $userId]);
        return (string) ($stmt->fetchColumn() ?: 'Unknown');
    }

    public function getTerms(): array
    {
        return $this->db->query("SELECT term_id, term_name FROM ssc_terms ORDER BY term_id DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function termExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM ssc_terms WHERE term_id = :id");
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Input cleaning
     * ---------------------------------------------------------------- */

    private static function parseDateTime($raw, array &$errors, string $key, string $label): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            $errors[$key] = $label . ' is required.';
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $d = DateTime::createFromFormat($format, $raw);
            if ($d && $d->format($format) === $raw) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        $errors[$key] = $label . ' is not a valid date and time.';
        return null;
    }

    private static function flag($value): int
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }

    /** @return array [clean, errors] */
    public static function cleanElection(array $in): array
    {
        $errors = [];

        $title = trim(str_replace("\0", '', (string) ($in['election_title'] ?? '')));
        $len   = mb_strlen($title);
        if ($len < 3) {
            $errors['election_title'] = 'Title must be at least 3 characters.';
        } elseif ($len > 255) {
            $errors['election_title'] = 'Title must be 255 characters or fewer.';
        }

        $description = trim(str_replace("\0", '', (string) ($in['election_description'] ?? '')));
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['election_description'] = 'Description must be ' . self::MAX_DESCRIPTION . ' characters or fewer.';
        }

        $type = trim((string) ($in['election_type'] ?? ''));
        if (!in_array($type, self::ELECTION_TYPES, true)) {
            $errors['election_type'] = 'Please choose an election type.';
        }

        $term = trim((string) ($in['academic_term_id'] ?? ''));
        $termId = null;
        if ($term !== '') {
            if (!ctype_digit($term)) {
                $errors['academic_term_id'] = 'Please choose a valid academic term.';
            } else {
                $termId = (int) $term;
            }
        }

        $start = self::parseDateTime($in['start_datetime'] ?? '', $errors, 'start_datetime', 'Voting start');
        $end   = self::parseDateTime($in['end_datetime'] ?? '', $errors, 'end_datetime', 'Voting end');
        if ($start !== null && $end !== null && $end <= $start) {
            $errors['end_datetime'] = 'Voting end must be after the voting start.';
        }

        return [[
            'election_title'       => $title,
            'election_description' => $description === '' ? null : $description,
            'election_type'        => $type,
            'academic_term_id'     => $termId,
            'start_datetime'       => $start,
            'end_datetime'         => $end,
        ], $errors];
    }

    /** @return array [clean, errors] */
    public static function cleanPosition(array $in): array
    {
        $errors = [];

        $title = trim(str_replace("\0", '', (string) ($in['position_title'] ?? '')));
        $len   = mb_strlen($title);
        if ($len < 2) {
            $errors['position_title'] = 'Position name must be at least 2 characters.';
        } elseif ($len > 150) {
            $errors['position_title'] = 'Position name must be 150 characters or fewer.';
        }

        $description = trim(str_replace("\0", '', (string) ($in['position_description'] ?? '')));
        if (mb_strlen($description) > 1000) {
            $errors['position_description'] = 'Details must be 1000 characters or fewer.';
        }

        $winners = trim((string) ($in['max_winners'] ?? '1'));
        $votes   = trim((string) ($in['max_votes_per_voter'] ?? '1'));
        if (!ctype_digit($winners) || (int) $winners < 1 || (int) $winners > self::MAX_WINNERS) {
            $errors['max_winners'] = 'Winners must be a number from 1 to ' . self::MAX_WINNERS . '.';
        }
        if (!ctype_digit($votes) || (int) $votes < 1) {
            $errors['max_votes_per_voter'] = 'Votes per voter must be at least 1.';
        } elseif (!isset($errors['max_winners']) && (int) $votes > (int) $winners) {
            $errors['max_votes_per_voter'] = 'A voter cannot choose more candidates than the number of winners.';
        }

        return [[
            'position_title'       => $title,
            'position_description' => $description === '' ? null : $description,
            'max_winners'          => (int) $winners,
            'max_votes_per_voter'  => (int) $votes,
            'allow_abstain'        => array_key_exists('allow_abstain', $in) ? self::flag($in['allow_abstain']) : 1,
        ], $errors];
    }

    /* ------------------------------------------------------------------
     * Visibility, listing, stats and details
     * ---------------------------------------------------------------- */

    private function visibleClause(array $viewer, array &$params): string
    {
        if (!empty($viewer['is_admin'])) {
            return '1 = 1';
        }
        $params[':vis_a'] = (int) $viewer['user_id'];
        $params[':vis_b'] = (int) $viewer['user_id'];

        return "(e.status <> 'draft' AND (
            EXISTS (SELECT 1 FROM ssc_election_voters vv
                    WHERE vv.election_id = e.election_id AND vv.user_id = :vis_a AND vv.eligibility_status = 'eligible')
            OR EXISTS (SELECT 1 FROM ssc_election_candidates cc
                    WHERE cc.election_id = e.election_id AND cc.user_id = :vis_b)))";
    }

    private function filterSql(array $f, array &$params): string
    {
        $sql = '';

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $sql .= ' AND e.election_title LIKE :search';
            $params[':search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        $status = (string) ($f['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $sql .= ' AND e.status = :status';
            $params[':status'] = $status;
        }

        $type = (string) ($f['election_type'] ?? '');
        if (in_array($type, self::ELECTION_TYPES, true)) {
            $sql .= ' AND e.election_type = :type';
            $params[':type'] = $type;
        }

        $term = (string) ($f['term'] ?? '');
        if ($term !== '' && ctype_digit($term)) {
            $sql .= ' AND e.academic_term_id = :term';
            $params[':term'] = (int) $term;
        }

        return $sql;
    }

    /** Column list shared by the list and the single-election query. Needs :me1 and :me2. */
    private function electionSelect(): string
    {
        return "e.election_id, e.election_title, e.election_description, e.election_type, e.academic_term_id,
                e.start_datetime, e.end_datetime, e.status, e.results_published_at, e.created_by,
                e.created_at, e.updated_at, t.term_name,
                (SELECT COUNT(*) FROM ssc_election_positions pc WHERE pc.election_id = e.election_id) AS position_count,
                (SELECT COUNT(*) FROM ssc_election_candidates ca WHERE ca.election_id = e.election_id AND ca.status = 'approved') AS candidate_count,
                (SELECT COUNT(*) FROM ssc_election_candidates cp WHERE cp.election_id = e.election_id AND cp.status = 'pending') AS pending_count,
                (SELECT COUNT(*) FROM ssc_election_voters v1 WHERE v1.election_id = e.election_id AND v1.eligibility_status = 'eligible') AS eligible_count,
                (SELECT COUNT(*) FROM ssc_election_voters v2 WHERE v2.election_id = e.election_id AND v2.eligibility_status = 'eligible' AND v2.has_voted = 1) AS voted_count,
                (SELECT v3.has_voted FROM ssc_election_voters v3
                  WHERE v3.election_id = e.election_id AND v3.user_id = :me1 AND v3.eligibility_status = 'eligible' LIMIT 1) AS my_voted,
                (SELECT c3.status FROM ssc_election_candidates c3
                  WHERE c3.election_id = e.election_id AND c3.user_id = :me2 LIMIT 1) AS my_candidacy,
                " . self::OPEN_SQL . " AS voting_open,
                " . self::nameExpr('cr') . " AS creator_name";
    }

    private function shapeElection(array $e): array
    {
        $e['election_id']    = (int) $e['election_id'];
        $e['created_by']     = (int) $e['created_by'];
        $e['position_count'] = (int) $e['position_count'];
        $e['candidate_count'] = (int) $e['candidate_count'];
        $e['pending_count']  = (int) $e['pending_count'];
        $e['eligible_count'] = (int) $e['eligible_count'];
        $e['voted_count']    = (int) $e['voted_count'];
        $e['is_voter']       = $e['my_voted'] !== null;
        $e['has_voted']      = (bool) $e['my_voted'];
        $e['voting_open']    = (bool) $e['voting_open'];
        $e['participation_rate'] = $e['eligible_count'] > 0 ? round($e['voted_count'] / $e['eligible_count'] * 100, 1) : 0.0;
        unset($e['my_voted']);
        return $e;
    }

    public function listElections(array $filters, array $viewer, int $page, int $perPage): array
    {
        $params = [];
        $where  = $this->visibleClause($viewer, $params) . $this->filterSql($filters, $params);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_elections e WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page   = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $order  = self::SORTS[(string) ($filters['sort'] ?? '')] ?? self::SORTS['newest'];

        $params[':me1'] = (int) $viewer['user_id'];
        $params[':me2'] = (int) $viewer['user_id'];

        $stmt = $this->db->prepare(
            "SELECT " . $this->electionSelect() . "
             FROM ssc_elections e
             LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id
             " . self::nameJoins('cr', 'e.created_by') . "
             WHERE $where
             ORDER BY $order
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'elections'   => array_map([$this, 'shapeElection'], $stmt->fetchAll(PDO::FETCH_ASSOC)),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /** Dashboard counts. They follow the viewer's scope only, never the list filters. */
    public function getStats(array $viewer): array
    {
        $params = [];
        $scope  = $this->visibleClause($viewer, $params);

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(e.status = 'upcoming'), 0)  AS upcoming_count,
                    COALESCE(SUM(e.status = 'ongoing'), 0)   AS ongoing_count,
                    COALESCE(SUM(e.status = 'completed'), 0) AS completed_count
             FROM ssc_elections e WHERE $scope"
        );
        $stmt->execute($params);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        $stats = [
            'total'     => (int) $r['total'],
            'upcoming'  => (int) $r['upcoming_count'],
            'ongoing'   => (int) $r['ongoing_count'],
            'completed' => (int) $r['completed_count'],
        ];

        if (!empty($viewer['is_admin'])) {
            $row = $this->db->query(
                "SELECT COUNT(*) AS eligible, COALESCE(SUM(has_voted), 0) AS voted
                 FROM ssc_election_voters WHERE eligibility_status = 'eligible'"
            )->fetch(PDO::FETCH_ASSOC);
            $stats['eligible_voters'] = (int) $row['eligible'];
            $stats['participation']   = (int) $row['voted'];
        }
        return $stats;
    }

    /** One election the viewer may see, or null (a missing and a hidden election look the same). */
    public function getElection(int $id, array $viewer): ?array
    {
        $params = [':id' => $id];
        $scope  = $this->visibleClause($viewer, $params);
        $params[':me1'] = (int) $viewer['user_id'];
        $params[':me2'] = (int) $viewer['user_id'];

        $stmt = $this->db->prepare(
            "SELECT " . $this->electionSelect() . "
             FROM ssc_elections e
             LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id
             " . self::nameJoins('cr', 'e.created_by') . "
             WHERE e.election_id = :id AND $scope"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->shapeElection($row) : null;
    }

    public function getLogs(int $electionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT l.log_id, l.user_id, l.action_type, l.action_description, l.created_at,
                    " . self::nameExpr('lg') . " AS user_name
             FROM ssc_election_activity_logs l
             " . self::nameJoins('lg', 'l.user_id') . "
             WHERE l.election_id = :id
             ORDER BY l.created_at DESC, l.log_id DESC
             LIMIT 500"
        );
        $stmt->execute([':id' => $electionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ------------------------------------------------------------------
     * Elections
     * ---------------------------------------------------------------- */

    /** @param array $d output of cleanElection() @return int election_id */
    public function createElection(array $d, int $userId): int
    {
        if ($d['academic_term_id'] !== null && !$this->termExists($d['academic_term_id'])) {
            throw new ElectionException('Please choose a valid academic term.', 422, ['academic_term_id' => 'Please choose a valid academic term.']);
        }

        return $this->transaction(function () use ($d, $userId): int {
            $this->db->prepare(
                "INSERT INTO ssc_elections
                    (election_title, election_description, election_type, academic_term_id,
                     start_datetime, end_datetime, status, created_by)
                 VALUES (:title, :description, :type, :term, :start, :end, 'draft', :user)"
            )->execute([
                ':title'       => $d['election_title'],
                ':description' => $d['election_description'],
                ':type'        => $d['election_type'],
                ':term'        => $d['academic_term_id'],
                ':start'       => $d['start_datetime'],
                ':end'         => $d['end_datetime'],
                ':user'        => $userId,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->log($id, $userId, 'election_created', 'Election created.');
            return $id;
        });
    }

    /** Details can change only while the election is draft or upcoming (no ballot can exist yet). */
    public function updateElection(int $id, array $d, int $actorId): void
    {
        if ($d['academic_term_id'] !== null && !$this->termExists($d['academic_term_id'])) {
            throw new ElectionException('Please choose a valid academic term.', 422, ['academic_term_id' => 'Please choose a valid academic term.']);
        }

        $this->transaction(function () use ($id, $d, $actorId): void {
            $e = $this->lockElection($id);
            $this->assertStatus($e, ['draft', 'upcoming'], 'Election details');

            if ($e['status'] === 'upcoming') {
                $stmt = $this->db->prepare("SELECT :e > NOW()");
                $stmt->execute([':e' => $d['end_datetime']]);
                if (!(int) $stmt->fetchColumn()) {
                    throw new ElectionException('The voting end must be in the future.', 422, ['end_datetime' => 'The voting end must be in the future.']);
                }
            }

            $this->db->prepare(
                "UPDATE ssc_elections
                 SET election_title = :title, election_description = :description, election_type = :type,
                     academic_term_id = :term, start_datetime = :start, end_datetime = :end
                 WHERE election_id = :id"
            )->execute([
                ':title'       => $d['election_title'],
                ':description' => $d['election_description'],
                ':type'        => $d['election_type'],
                ':term'        => $d['academic_term_id'],
                ':start'       => $d['start_datetime'],
                ':end'         => $d['end_datetime'],
                ':id'          => $id,
            ]);
            $this->log($id, $actorId, 'election_updated', 'Election details updated.');
        });
    }

    /** An ongoing election whose end time has passed is closed the next time anything is requested. */
    public function autoCloseExpired(): void
    {
        $ids = $this->db->query(
            "SELECT election_id FROM ssc_elections WHERE status = 'ongoing' AND end_datetime < NOW()"
        )->fetchAll(PDO::FETCH_COLUMN);

        foreach ($ids as $id) {
            $this->transaction(function () use ($id): void {
                $e = $this->lockElection((int) $id);
                if ($e['status'] !== 'ongoing' || !(int) $e['after_end']) {
                    return;
                }
                $this->db->prepare("UPDATE ssc_elections SET status = 'closed' WHERE election_id = :id")
                    ->execute([':id' => (int) $id]);
                // The log needs a user; the election's creator is used and the text says it was automatic.
                $this->log((int) $id, (int) $e['created_by'], 'voting_closed', 'Voting closed automatically because the end time was reached.');
            });
        }
    }

    private function scalar(string $sql, array $params): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** Checks that an election is complete enough to be published or opened. */
    private function assertReady(array $e, bool $checkPending): void
    {
        $id = (int) $e['election_id'];

        if (!$this->scalar("SELECT COUNT(*) FROM ssc_election_positions WHERE election_id = :id", [':id' => $id])) {
            throw new ElectionException('Add at least one position first.', 422);
        }

        $stmt = $this->db->prepare(
            "SELECT p.position_title FROM ssc_election_positions p
             WHERE p.election_id = :id
               AND NOT EXISTS (SELECT 1 FROM ssc_election_candidates c
                               WHERE c.position_id = p.position_id AND c.status = 'approved')"
        );
        $stmt->execute([':id' => $id]);
        $empty = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($empty) {
            throw new ElectionException('Every position needs at least one approved candidate. Missing for: ' . implode(', ', $empty) . '.', 422);
        }

        if ($checkPending && $this->scalar("SELECT COUNT(*) FROM ssc_election_candidates WHERE election_id = :id AND status = 'pending'", [':id' => $id])) {
            throw new ElectionException('Review every pending candidate application first.', 422);
        }

        if (!$this->scalar("SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :id AND eligibility_status = 'eligible'", [':id' => $id])) {
            throw new ElectionException('Add at least one eligible voter first.', 422);
        }
    }

    /**
     * Moves an election along its lifecycle. $step: publish | open | close | complete | cancel.
     * Every rule is checked here, under a lock, whatever the browser asked for.
     * @return string the new status
     */
    public function transition(int $id, string $step, int $actorId, ?string $reason = null): string
    {
        return $this->transaction(function () use ($id, $step, $actorId, $reason): string {
            $e = $this->lockElection($id);
            $status = (string) $e['status'];

            if ($step === 'cancel') {
                if (!in_array($status, self::CANCELLABLE, true)) {
                    throw new ElectionException('A ' . $status . ' election cannot be cancelled.', 409);
                }
                $this->db->prepare("UPDATE ssc_elections SET status = 'cancelled' WHERE election_id = :id")
                    ->execute([':id' => $id]);
                $this->log($id, $actorId, 'election_cancelled', 'Election cancelled. Reason: ' . $reason);
                return 'cancelled';
            }

            if (!isset(self::STEPS[$step])) {
                throw new ElectionException('Unknown lifecycle step.', 409);
            }
            [$from, $to, $logType, $logText] = self::STEPS[$step];
            if ($status !== $from) {
                throw new ElectionException('Only a ' . $from . ' election can be moved to ' . $to . '. This election is ' . $status . '.', 409);
            }

            if ($step === 'publish') {
                if ((int) $e['after_end']) {
                    throw new ElectionException('The voting end time has already passed. Edit the schedule first.', 422);
                }
                $this->assertReady($e, true);
            } elseif ($step === 'open') {
                if ((int) $e['before_start']) {
                    throw new ElectionException('Voting can only be opened from the scheduled start time.', 409);
                }
                if ((int) $e['after_end']) {
                    throw new ElectionException('The voting period has already ended.', 409);
                }
                $this->assertReady($e, false);
            } elseif ($step === 'complete') {
                // Every participation flag must be backed by exactly one anonymous ballot (and the other way round).
                $ballots = $this->scalar("SELECT COUNT(*) FROM ssc_election_ballots WHERE election_id = :id", [':id' => $id]);
                $voted   = $this->scalar("SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :id AND has_voted = 1", [':id' => $id]);
                if ($ballots !== $voted) {
                    throw new ElectionException('The number of ballots does not match voter participation. Investigate before finalizing.', 409);
                }
            }

            $this->db->prepare("UPDATE ssc_elections SET status = :s WHERE election_id = :id")
                ->execute([':s' => $to, ':id' => $id]);
            $this->log($id, $actorId, $logType, $logText);
            return $to;
        });
    }

    /** Makes the results visible to participants. Only a completed election, only once. */
    public function publishResults(int $id, int $actorId): void
    {
        $this->transaction(function () use ($id, $actorId): void {
            $e = $this->lockElection($id);
            if ($e['status'] !== 'completed') {
                throw new ElectionException('Results can only be published after the election is finalized.', 409);
            }
            if ($e['results_published_at'] !== null) {
                throw new ElectionException('The results are already published.', 409);
            }
            $this->db->prepare(
                "UPDATE ssc_elections SET results_published_at = NOW(), results_published_by = :u WHERE election_id = :id"
            )->execute([':u' => $actorId, ':id' => $id]);
            $this->log($id, $actorId, 'results_published', 'Results published.');
        });
    }

    /* ------------------------------------------------------------------
     * Positions (draft only)
     * ---------------------------------------------------------------- */

    public function getPositions(int $electionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT p.position_id, p.election_id, p.position_title, p.position_description, p.max_winners,
                    p.max_votes_per_voter, p.allow_abstain, p.display_order,
                    (SELECT COUNT(*) FROM ssc_election_candidates c
                      WHERE c.position_id = p.position_id AND c.status = 'approved') AS candidate_count
             FROM ssc_election_positions p
             WHERE p.election_id = :id
             ORDER BY p.display_order ASC, p.position_id ASC"
        );
        $stmt->execute([':id' => $electionId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['position_id']         = (int) $r['position_id'];
            $r['election_id']         = (int) $r['election_id'];
            $r['max_winners']         = (int) $r['max_winners'];
            $r['max_votes_per_voter'] = (int) $r['max_votes_per_voter'];
            $r['allow_abstain']       = (bool) $r['allow_abstain'];
            $r['display_order']       = (int) $r['display_order'];
            $r['candidate_count']     = (int) $r['candidate_count'];
        }
        unset($r);
        return $rows;
    }

    public function getPositionRow(int $positionId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_election_positions WHERE position_id = :id");
        $stmt->execute([':id' => $positionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function renumberPositions(int $electionId): void
    {
        $stmt = $this->db->prepare(
            "SELECT position_id FROM ssc_election_positions WHERE election_id = :id ORDER BY display_order ASC, position_id ASC"
        );
        $stmt->execute([':id' => $electionId]);
        $update = $this->db->prepare("UPDATE ssc_election_positions SET display_order = :o WHERE position_id = :p");
        $order  = 1;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $update->execute([':o' => $order++, ':p' => (int) $pid]);
        }
    }

    private function isDuplicate(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    /** @param array $d output of cleanPosition() @return int position_id */
    public function addPosition(int $electionId, array $d, int $actorId): int
    {
        return $this->transaction(function () use ($electionId, $d, $actorId): int {
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Positions');

            $stmt = $this->db->prepare("SELECT COUNT(*), COALESCE(MAX(display_order), 0) FROM ssc_election_positions WHERE election_id = :id");
            $stmt->execute([':id' => $electionId]);
            [$count, $max] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
            if ($count >= self::MAX_POSITIONS) {
                throw new ElectionException('An election can have at most ' . self::MAX_POSITIONS . ' positions.', 422);
            }

            try {
                $this->db->prepare(
                    "INSERT INTO ssc_election_positions
                        (election_id, position_title, position_description, max_winners, max_votes_per_voter, allow_abstain, display_order)
                     VALUES (:e, :title, :description, :winners, :votes, :abstain, :ord)"
                )->execute([
                    ':e'           => $electionId,
                    ':title'       => $d['position_title'],
                    ':description' => $d['position_description'],
                    ':winners'     => $d['max_winners'],
                    ':votes'       => $d['max_votes_per_voter'],
                    ':abstain'     => $d['allow_abstain'],
                    ':ord'         => $max + 1,
                ]);
            } catch (PDOException $ex) {
                if ($this->isDuplicate($ex)) {
                    throw new ElectionException('This election already has a position with that name.', 422, ['position_title' => 'Position name already used.']);
                }
                throw $ex;
            }
            $id = (int) $this->db->lastInsertId();
            $this->log($electionId, $actorId, 'position_added', 'Position added: ' . $d['position_title'] . '.');
            return $id;
        });
    }

    /** @return int election_id */
    public function updatePosition(int $positionId, array $d, int $actorId): int
    {
        return $this->transaction(function () use ($positionId, $d, $actorId): int {
            $p = $this->getPositionRow($positionId);
            if (!$p) {
                throw new ElectionException('Position not found.', 404);
            }
            $electionId = (int) $p['election_id'];
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Positions');

            try {
                $this->db->prepare(
                    "UPDATE ssc_election_positions
                     SET position_title = :title, position_description = :description, max_winners = :winners,
                         max_votes_per_voter = :votes, allow_abstain = :abstain
                     WHERE position_id = :id"
                )->execute([
                    ':title'       => $d['position_title'],
                    ':description' => $d['position_description'],
                    ':winners'     => $d['max_winners'],
                    ':votes'       => $d['max_votes_per_voter'],
                    ':abstain'     => $d['allow_abstain'],
                    ':id'          => $positionId,
                ]);
            } catch (PDOException $ex) {
                if ($this->isDuplicate($ex)) {
                    throw new ElectionException('This election already has a position with that name.', 422, ['position_title' => 'Position name already used.']);
                }
                throw $ex;
            }
            $this->log($electionId, $actorId, 'position_updated', 'Position updated: ' . $d['position_title'] . '.');
            return $electionId;
        });
    }

    /** @return int election_id */
    public function removePosition(int $positionId, int $actorId): int
    {
        return $this->transaction(function () use ($positionId, $actorId): int {
            $p = $this->getPositionRow($positionId);
            if (!$p) {
                throw new ElectionException('Position not found.', 404);
            }
            $electionId = (int) $p['election_id'];
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Positions');

            if ($this->scalar("SELECT COUNT(*) FROM ssc_election_candidates WHERE position_id = :p", [':p' => $positionId])) {
                throw new ElectionException('This position has candidate records, so it cannot be removed.', 409);
            }

            $this->db->prepare("DELETE FROM ssc_election_positions WHERE position_id = :id")->execute([':id' => $positionId]);
            $this->renumberPositions($electionId);
            $this->log($electionId, $actorId, 'position_removed', 'Position removed: ' . $p['position_title'] . '.');
            return $electionId;
        });
    }

    /** @param int[] $orderedIds every position id of the election, in the new order */
    public function reorderPositions(int $electionId, array $orderedIds, int $actorId): void
    {
        $this->transaction(function () use ($electionId, $orderedIds, $actorId): void {
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Positions');

            $stmt = $this->db->prepare("SELECT position_id FROM ssc_election_positions WHERE election_id = :id");
            $stmt->execute([':id' => $electionId]);
            $existing = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $given    = array_map('intval', $orderedIds);

            $a = $existing;
            $b = $given;
            sort($a);
            sort($b);
            if ($a !== $b || count(array_unique($given)) !== count($given)) {
                throw new ElectionException('The position list is out of date. Please refresh and try again.', 409);
            }

            $update = $this->db->prepare("UPDATE ssc_election_positions SET display_order = :o WHERE position_id = :p AND election_id = :e");
            foreach ($given as $i => $pid) {
                $update->execute([':o' => $i + 1, ':p' => $pid, ':e' => $electionId]);
            }
            $this->log($electionId, $actorId, 'positions_reordered', 'Positions reordered.');
        });
    }

    /* ------------------------------------------------------------------
     * Voter eligibility (draft only; locked from upcoming)
     * ---------------------------------------------------------------- */

    /** Active users in a voter position (Section Mayor) who are not yet on this election's voter list. */
    public function getVoterSources(int $electionId): array
    {
        $sql = "SELECT au.user_id, " . self::nameExpr('s') . " AS name, sp_s.position_name AS position_name
                FROM ssc_users au "
                . self::nameJoins('s', 'au.user_id') . self::positionJoin('s') . "
                WHERE au.status = 'active' AND o_s.position_id IN (" . self::idList(self::VOTER_POSITION_IDS) . ")
                  AND NOT EXISTS (SELECT 1 FROM ssc_election_voters v
                                  WHERE v.election_id = :e AND v.user_id = au.user_id)
                ORDER BY name ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':e' => $electionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function isVoterSource(int $userId): bool
    {
        return (bool) $this->scalar(
            "SELECT COUNT(*) FROM ssc_users au JOIN ssc_officers o ON o.officer_id = au.officer_id
             WHERE au.user_id = :u AND au.status = 'active' AND o.position_id IN (" . self::idList(self::VOTER_POSITION_IDS) . ")",
            [':u' => $userId]
        );
    }

    /** One page of the voter list: who may vote and whether they have voted. Never anything about choices. */
    public function listVoters(int $electionId, array $filters, int $page, int $perPage): array
    {
        $params = [':e' => $electionId];
        $where  = 'v.election_id = :e';

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where .= ' AND ' . self::nameExpr('vo') . ' LIKE :search';
            $params[':search'] = '%' . addcslashes($search, '%_\\') . '%';
        }
        $status = (string) ($filters['eligibility'] ?? '');
        if (in_array($status, ['eligible', 'ineligible', 'revoked'], true)) {
            $where .= ' AND v.eligibility_status = :status';
            $params[':status'] = $status;
        }
        $voted = (string) ($filters['voted'] ?? '');
        if ($voted === '1' || $voted === '0') {
            $where .= ' AND v.has_voted = :voted';
            $params[':voted'] = (int) $voted;
        }

        $joins = self::nameJoins('vo', 'v.user_id') . self::positionJoin('vo');

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_election_voters v $joins WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page   = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->db->prepare(
            "SELECT v.voter_id, v.user_id, v.eligibility_status, v.has_voted, v.registered_at, v.voted_at,
                    " . self::nameExpr('vo') . " AS name, sp_vo.position_name AS position_name
             FROM ssc_election_voters v $joins
             WHERE $where
             ORDER BY name ASC, v.voter_id ASC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['has_voted'] = (bool) $r['has_voted'];
        }
        unset($r);

        return ['voters' => $rows, 'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages];
    }

    /** Adds every active Section Mayor who is not on the list yet. @return int number added */
    public function importVoters(int $electionId, int $actorId): int
    {
        return $this->transaction(function () use ($electionId, $actorId): int {
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Voter eligibility');

            $stmt = $this->db->prepare(
                "INSERT INTO ssc_election_voters (election_id, user_id, eligibility_status)
                 SELECT :e, au.user_id, 'eligible'
                 FROM ssc_users au JOIN ssc_officers o ON o.officer_id = au.officer_id
                 WHERE au.status = 'active' AND o.position_id IN (" . self::idList(self::VOTER_POSITION_IDS) . ")
                   AND NOT EXISTS (SELECT 1 FROM ssc_election_voters v
                                   WHERE v.election_id = :e2 AND v.user_id = au.user_id)"
            );
            $stmt->execute([':e' => $electionId, ':e2' => $electionId]);
            $added = $stmt->rowCount();

            $this->log($electionId, $actorId, 'voters_imported', 'Imported ' . $added . ' eligible voter' . ($added === 1 ? '' : 's') . '.');
            return $added;
        });
    }

    public function addVoter(int $electionId, int $userId, int $actorId): void
    {
        $this->transaction(function () use ($electionId, $userId, $actorId): void {
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Voter eligibility');

            if (!$this->isVoterSource($userId)) {
                throw new ElectionException('That person is not in a position that may vote.', 422);
            }
            try {
                $this->db->prepare(
                    "INSERT INTO ssc_election_voters (election_id, user_id, eligibility_status) VALUES (:e, :u, 'eligible')"
                )->execute([':e' => $electionId, ':u' => $userId]);
            } catch (PDOException $ex) {
                if ($this->isDuplicate($ex)) {
                    throw new ElectionException('That person is already on the voter list.', 409);
                }
                throw $ex;
            }
            $this->log($electionId, $actorId, 'voter_added', 'Voter added: ' . $this->getUserName($userId) . '.');
        });
    }

    private function getVoterRow(int $voterId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_election_voters WHERE voter_id = :id");
        $stmt->execute([':id' => $voterId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return int election_id */
    public function setVoterStatus(int $voterId, string $status, int $actorId): int
    {
        if (!in_array($status, ['eligible', 'ineligible', 'revoked'], true)) {
            throw new ElectionException('Choose a valid eligibility status.', 422);
        }
        return $this->transaction(function () use ($voterId, $status, $actorId): int {
            $v = $this->getVoterRow($voterId);
            if (!$v) {
                throw new ElectionException('Voter not found.', 404);
            }
            $electionId = (int) $v['election_id'];
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Voter eligibility');

            $this->db->prepare("UPDATE ssc_election_voters SET eligibility_status = :s WHERE voter_id = :id")
                ->execute([':s' => $status, ':id' => $voterId]);
            $this->log($electionId, $actorId, 'voter_eligibility_updated',
                'Eligibility set to ' . $status . ' for ' . $this->getUserName((int) $v['user_id']) . '.');
            return $electionId;
        });
    }

    /** @return int election_id */
    public function removeVoter(int $voterId, int $actorId): int
    {
        return $this->transaction(function () use ($voterId, $actorId): int {
            $v = $this->getVoterRow($voterId);
            if (!$v) {
                throw new ElectionException('Voter not found.', 404);
            }
            $electionId = (int) $v['election_id'];
            $e = $this->lockElection($electionId);
            $this->assertStatus($e, ['draft'], 'Voter eligibility');
            if ((int) $v['has_voted'] === 1) {
                throw new ElectionException('A voter who has already voted cannot be removed.', 409);
            }

            $this->db->prepare("DELETE FROM ssc_election_voters WHERE voter_id = :id")->execute([':id' => $voterId]);
            $this->log($electionId, $actorId, 'voter_removed', 'Voter removed: ' . $this->getUserName((int) $v['user_id']) . '.');
            return $electionId;
        });
    }

    /** Eligible voters, how many have voted, and turnout. Counts only. */
    public function getParticipation(int $electionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS eligible, COALESCE(SUM(has_voted), 0) AS voted
             FROM ssc_election_voters WHERE election_id = :id AND eligibility_status = 'eligible'"
        );
        $stmt->execute([':id' => $electionId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        $eligible = (int) $r['eligible'];
        $voted    = (int) $r['voted'];
        return [
            'eligible' => $eligible,
            'voted'    => $voted,
            'turnout'  => $eligible > 0 ? round($voted / $eligible * 100, 1) : 0.0,
        ];
    }

    /* ------------------------------------------------------------------
     * Public website (no viewer): published elections only
     * Never draft or cancelled elections, and nothing about voters, creators or pending candidates.
     * ---------------------------------------------------------------- */

    private const PUBLIC_STATUSES = "('upcoming', 'ongoing', 'closed', 'completed')";

    private function publicSelect(): string
    {
        return "e.election_id, e.election_title, e.election_description, e.election_type,
                e.start_datetime, e.end_datetime, e.status, e.results_published_at, t.term_name,
                (SELECT COUNT(*) FROM ssc_election_positions pc WHERE pc.election_id = e.election_id) AS position_count,
                (SELECT COUNT(*) FROM ssc_election_candidates ca
                  WHERE ca.election_id = e.election_id AND ca.status = 'approved') AS candidate_count,
                " . self::OPEN_SQL . " AS voting_open";
    }

    public function listPublic(int $page, int $perPage): array
    {
        $where = 'e.status IN ' . self::PUBLIC_STATUSES;
        $total = (int) $this->db->query("SELECT COUNT(*) FROM ssc_elections e WHERE $where")->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);

        $stmt = $this->db->prepare(
            "SELECT " . $this->publicSelect() . "
             FROM ssc_elections e
             LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id
             WHERE $where
             ORDER BY e.start_datetime DESC, e.election_id DESC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'elections'   => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'        => $page,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    public function getPublic(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT " . $this->publicSelect() . "
             FROM ssc_elections e
             LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id
             WHERE e.election_id = :id AND e.status IN " . self::PUBLIC_STATUSES
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}