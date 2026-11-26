<?php
/**
 * SurveyModel
 *
 * All database operations for the SSC Survey & Feedback Management module.
 *
 * ADAPT-HERE (same assumptions as ConcernModel)
 *   - Names come from em_employees (first_name, last_name) or enr_applicants
 *     (first_name, surname) through ssc_users -> ssc_officers -> enr_students.
 *     Users with no officer record fall back to their role name (ssc_roles.role_name).
 *   - CATEGORIES are a plain constant (there is no category-management module).
 *   - Eligible respondents (for the participation rate) are active users whose role
 *     is superadmin or admin, because only those roles can open this module.
 *
 * Visibility (viewer array: user_id, is_super, is_admin)
 *   superadmin : every survey
 *   admin      : every non-draft survey, plus drafts they created
 *   A survey the viewer may not see is reported as "not found".
 *
 * Lifecycle (one step at a time, checked under a row lock)
 *   draft -> published -> closed -> archived
 *
 * Questions can change only while the survey is draft or published AND has no responses.
 *
 * Anonymous surveys
 *   - ssc_survey_responses.respondent_id is never written (NULL).
 *   - submitted_at is stored at day precision (midnight), so it cannot be matched to a login time.
 *   - "Who already answered" lives in ssc_survey_participants (survey_id, user_id): no response id,
 *     no timestamp, so it cannot be joined to an answer.
 *   - The activity log stores no user for anonymous submissions.
 *   - Results and text answers stay hidden until MIN_ANON_GROUP people have answered.
 *   - Results never include respondent identities, for anonymous or named surveys.
 */

/** A business-rule failure with a user-safe message. getCode() is the HTTP status; getErrors() holds field errors. */
class SurveyException extends RuntimeException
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

class SurveyModel
{
    public const CATEGORIES = [
        'Student Satisfaction',
        'Events and Activities',
        'Student Organization',
        'Campus Facilities',
        'Student Welfare',
        'General Feedback',
        'Other',
    ];

    public const STATUSES = ['draft', 'published', 'closed', 'archived'];

    public const STATUS_LABELS = [
        'draft'     => 'Draft',
        'published' => 'Published',
        'closed'    => 'Closed',
        'archived'  => 'Archived',
    ];

    public const QUESTION_TYPES = [
        'short_text'      => 'Short Text',
        'long_text'       => 'Long Text',
        'multiple_choice' => 'Multiple Choice',
        'checkbox'        => 'Checkboxes',
        'rating'          => 'Rating',
        'yes_no'          => 'Yes / No',
    ];

    public const TEXT_TYPES   = ['short_text', 'long_text'];
    public const CHOICE_TYPES = ['multiple_choice', 'checkbox'];

    /** Anonymous results (and text answers) stay hidden below this many answers. */
    public const MIN_ANON_GROUP = 5;

    public const MAX_QUESTIONS     = 50;
    public const MIN_OPTIONS       = 2;
    public const MAX_OPTIONS       = 10;
    public const MAX_OPTION_LEN    = 200;
    public const MAX_QUESTION_LEN  = 1000;
    public const MAX_DESCRIPTION   = 2000;
    public const MAX_SHORT_ANSWER  = 500;
    public const MAX_LONG_ANSWER   = 5000;
    public const RATING_MIN        = 1;
    public const RATING_DEFAULT    = 5;
    public const RATING_MAX_LIMIT  = 10;

    /** The only status each status may move to. */
    private const NEXT_STATUS = [
        'draft'     => 'published',
        'published' => 'closed',
        'closed'    => 'archived',
    ];

    private const SORTS = [
        'newest' => 's.created_at DESC, s.survey_id DESC',
        'oldest' => 's.created_at ASC, s.survey_id ASC',
        'title'  => 's.survey_title ASC, s.survey_id ASC',
        'ending' => 's.end_date IS NULL, s.end_date ASC, s.survey_id DESC',
    ];

    /** Published and inside its availability window (server clock). */
    private const OPEN_SQL = "(s.status = 'published'
        AND (s.start_date IS NULL OR s.start_date <= NOW())
        AND (s.end_date IS NULL OR s.end_date >= NOW()))";

    /** Needs :me1 and :me2 bound to the viewer's user id. */
    private const RESPONDED_SQL = "(EXISTS (SELECT 1 FROM ssc_survey_participants p
            WHERE p.survey_id = s.survey_id AND p.user_id = :me1)
        OR (s.is_anonymous = 0 AND EXISTS (SELECT 1 FROM ssc_survey_responses r2
            WHERE r2.survey_id = s.survey_id AND r2.respondent_id = :me2)))";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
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

    /** Active users who can open this module (superadmin or admin). Used for the participation rate. */
    public function eligibleRespondentCount(): int
    {
        $roleKey = "LOWER(REPLACE(REPLACE(REPLACE(TRIM(rl.role_name), ' ', ''), '_', ''), '-', ''))";
        $sql = "SELECT COUNT(*) FROM ssc_users au
                LEFT JOIN ssc_roles rl ON rl.role_id = au.role_id
                WHERE au.status = 'active' AND $roleKey IN ('superadmin', 'admin')";
        return (int) $this->db->query($sql)->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Input cleaning (static so the controller can validate before touching the database)
     * ---------------------------------------------------------------- */

    private static function parseDateTime($raw, array &$errors, string $key, string $label): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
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

    /**
     * Validates survey details.
     * @return array [clean, errors]
     */
    public static function cleanSurvey(array $in): array
    {
        $errors = [];

        $title = trim(str_replace("\0", '', (string) ($in['survey_title'] ?? '')));
        $len   = mb_strlen($title);
        if ($len < 3) {
            $errors['survey_title'] = 'Title must be at least 3 characters.';
        } elseif ($len > 255) {
            $errors['survey_title'] = 'Title must be 255 characters or fewer.';
        }

        $description = trim(str_replace("\0", '', (string) ($in['survey_description'] ?? '')));
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['survey_description'] = 'Description must be ' . self::MAX_DESCRIPTION . ' characters or fewer.';
        }

        $category = trim((string) ($in['survey_category'] ?? ''));
        if (!in_array($category, self::CATEGORIES, true)) {
            $errors['survey_category'] = 'Please choose a category.';
        }

        $start = self::parseDateTime($in['start_date'] ?? '', $errors, 'start_date', 'Start date');
        $end   = self::parseDateTime($in['end_date'] ?? '', $errors, 'end_date', 'End date');
        if ($start !== null && $end !== null && $end <= $start) {
            $errors['end_date'] = 'End date must be after the start date.';
        }

        return [[
            'survey_title'             => $title,
            'survey_description'       => $description === '' ? null : $description,
            'survey_category'          => $category,
            'is_anonymous'             => self::flag($in['is_anonymous'] ?? ''),
            'allow_multiple_responses' => self::flag($in['allow_multiple_responses'] ?? ''),
            'start_date'               => $start,
            'end_date'                 => $end,
        ], $errors];
    }

    /**
     * Validates one question's configuration.
     * $in: question_text, question_type, is_required, options (already decoded: list for choices, {max} or number for rating)
     * @return array [clean, errors] clean = question_text, question_type, is_required, options (JSON string or null)
     */
    public static function cleanQuestion(array $in): array
    {
        $errors = [];

        $text = trim(str_replace("\0", '', (string) ($in['question_text'] ?? '')));
        $len  = mb_strlen($text);
        if ($len < 3) {
            $errors['question_text'] = 'Question must be at least 3 characters.';
        } elseif ($len > self::MAX_QUESTION_LEN) {
            $errors['question_text'] = 'Question must be ' . self::MAX_QUESTION_LEN . ' characters or fewer.';
        }

        $type = (string) ($in['question_type'] ?? '');
        if (!isset(self::QUESTION_TYPES[$type])) {
            $errors['question_type'] = 'Please choose a question type.';
            $type = '';
        }

        $raw     = $in['options'] ?? null;
        $options = null;

        if (in_array($type, self::CHOICE_TYPES, true)) {
            $clean = [];
            $seen  = [];
            if (!is_array($raw)) {
                $errors['options'] = 'Add at least ' . self::MIN_OPTIONS . ' options.';
            } else {
                foreach ($raw as $opt) {
                    if (!is_string($opt) && !is_int($opt)) {
                        $errors['options'] = 'Options must be plain text.';
                        break;
                    }
                    $opt = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $opt) ?? '');
                    if ($opt === '') {
                        continue;
                    }
                    if (mb_strlen($opt) > self::MAX_OPTION_LEN) {
                        $errors['options'] = 'Each option must be ' . self::MAX_OPTION_LEN . ' characters or fewer.';
                        break;
                    }
                    $key = mb_strtolower($opt);
                    if (isset($seen[$key])) {
                        $errors['options'] = 'Options must be different from each other.';
                        break;
                    }
                    $seen[$key] = true;
                    $clean[]    = $opt;
                }
                if (!isset($errors['options'])) {
                    if (count($clean) < self::MIN_OPTIONS) {
                        $errors['options'] = 'Add at least ' . self::MIN_OPTIONS . ' options.';
                    } elseif (count($clean) > self::MAX_OPTIONS) {
                        $errors['options'] = 'Use at most ' . self::MAX_OPTIONS . ' options.';
                    } else {
                        $options = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
            }
        } elseif ($type === 'rating') {
            $max = self::RATING_DEFAULT;
            if (is_array($raw) && isset($raw['max'])) {
                $max = $raw['max'];
            } elseif (is_int($raw) || (is_string($raw) && $raw !== '')) {
                $max = $raw;
            }
            if (!is_numeric($max) || (string) (int) $max !== (string) $max
                || (int) $max < 3 || (int) $max > self::RATING_MAX_LIMIT) {
                $errors['options'] = 'The rating scale must go from 1 up to a number between 3 and ' . self::RATING_MAX_LIMIT . '.';
            } else {
                $options = json_encode(['min' => self::RATING_MIN, 'max' => (int) $max]);
            }
        }

        return [[
            'question_text' => $text,
            'question_type' => $type,
            'is_required'   => self::flag($in['is_required'] ?? ''),
            'options'       => $options,
        ], $errors];
    }

    /** Stored options text -> array (list for choices, {min,max} for rating) or null. */
    private static function decodeOptions(?string $json, string $type): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        if ($type === 'rating') {
            return ['min' => (int) ($data['min'] ?? self::RATING_MIN), 'max' => (int) ($data['max'] ?? self::RATING_DEFAULT)];
        }
        if (in_array($type, self::CHOICE_TYPES, true)) {
            return array_values(array_map('strval', $data));
        }
        return null;
    }

    private function shapeQuestion(array $q): array
    {
        return [
            'question_id'   => (int) $q['question_id'],
            'survey_id'     => (int) $q['survey_id'],
            'question_text' => (string) $q['question_text'],
            'question_type' => (string) $q['question_type'],
            'is_required'   => (bool) $q['is_required'],
            'display_order' => (int) $q['display_order'],
            'options'       => self::decodeOptions($q['options'], (string) $q['question_type']),
        ];
    }

    /* ------------------------------------------------------------------
     * Visibility and filters
     * ---------------------------------------------------------------- */

    private function visibleClause(array $viewer, array &$params): string
    {
        if (!empty($viewer['is_super'])) {
            return '1 = 1';
        }
        $params[':vis_uid'] = (int) $viewer['user_id'];
        return "(s.status <> 'draft' OR s.created_by = :vis_uid)";
    }

    private function validDate(string $value): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value;
    }

    private function filterSql(array $f, string $view, array &$params): string
    {
        $sql = '';

        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $sql .= ' AND s.survey_title LIKE :search';
            $params[':search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        $category = (string) ($f['category'] ?? '');
        if (in_array($category, self::CATEGORIES, true)) {
            $sql .= ' AND s.survey_category = :category';
            $params[':category'] = $category;
        }

        if ($view === 'manage') {
            $status = (string) ($f['status'] ?? '');
            if (in_array($status, self::STATUSES, true)) {
                $sql .= ' AND s.status = :status';
                $params[':status'] = $status;
            }
        }

        $from = (string) ($f['date_from'] ?? '');
        if ($from !== '' && $this->validDate($from)) {
            $sql .= ' AND DATE(s.created_at) >= :date_from';
            $params[':date_from'] = $from;
        }
        $to = (string) ($f['date_to'] ?? '');
        if ($to !== '' && $this->validDate($to)) {
            $sql .= ' AND DATE(s.created_at) <= :date_to';
            $params[':date_to'] = $to;
        }

        return $sql;
    }

    /** Column list shared by the list and the single-survey query. Needs :me1 and :me2. */
    private function surveySelect(): string
    {
        return "s.survey_id, s.survey_title, s.survey_description, s.survey_category, s.created_by, s.status,
                s.is_anonymous, s.allow_multiple_responses, s.start_date, s.end_date, s.created_at, s.updated_at,
                (SELECT COUNT(*) FROM ssc_survey_responses rc WHERE rc.survey_id = s.survey_id) AS response_count,
                (SELECT COUNT(*) FROM ssc_survey_questions qc WHERE qc.survey_id = s.survey_id) AS question_count,
                CASE
                    WHEN s.status = 'published' AND s.start_date IS NOT NULL AND s.start_date > NOW() THEN 'scheduled'
                    WHEN s.status = 'published' AND s.end_date IS NOT NULL AND s.end_date < NOW() THEN 'expired'
                    WHEN s.status = 'published' THEN 'open'
                    ELSE s.status
                END AS availability,
                " . self::RESPONDED_SQL . " AS has_responded,
                " . $this->nameExpr('cr') . " AS creator_name";
    }

    private function shapeSurvey(array $s): array
    {
        $s['survey_id']                = (int) $s['survey_id'];
        $s['created_by']               = (int) $s['created_by'];
        $s['is_anonymous']             = (bool) $s['is_anonymous'];
        $s['allow_multiple_responses'] = (bool) $s['allow_multiple_responses'];
        $s['response_count']           = (int) $s['response_count'];
        $s['question_count']           = (int) $s['question_count'];
        $s['has_responded']            = (bool) $s['has_responded'];
        // For an anonymous survey that allows repeats, nothing records who answered.
        $s['participation_known']      = !($s['is_anonymous'] && $s['allow_multiple_responses']);
        return $s;
    }

    /* ------------------------------------------------------------------
     * Listing, stats and details
     * ---------------------------------------------------------------- */

    /** $view: 'manage' (everything the viewer may see) or 'available' (open surveys to answer). */
    public function listSurveys(array $filters, array $viewer, string $view, int $page, int $perPage): array
    {
        $params = [];
        $where  = $view === 'available' ? self::OPEN_SQL : $this->visibleClause($viewer, $params);
        $where .= $this->filterSql($filters, $view, $params);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_surveys s WHERE $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);
        $offset     = ($page - 1) * $perPage;
        $order      = self::SORTS[(string) ($filters['sort'] ?? '')] ?? self::SORTS['newest'];

        $sql = "SELECT " . $this->surveySelect() . "
                FROM ssc_surveys s
                " . $this->nameJoins('cr', 's.created_by') . "
                WHERE $where
                ORDER BY $order
                LIMIT :limit OFFSET :offset";

        $params[':me1'] = (int) $viewer['user_id'];
        $params[':me2'] = (int) $viewer['user_id'];

        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'surveys'     => array_map([$this, 'shapeSurvey'], $stmt->fetchAll(PDO::FETCH_ASSOC)),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /** Counts for the summary cards; they follow the viewer's scope only, never the filters. */
    public function getStats(array $viewer, string $view): array
    {
        if ($view === 'available') {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) AS available, COALESCE(SUM(" . self::RESPONDED_SQL . "), 0) AS answered
                 FROM ssc_surveys s WHERE " . self::OPEN_SQL
            );
            $stmt->execute([':me1' => (int) $viewer['user_id'], ':me2' => (int) $viewer['user_id']]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            return ['available' => (int) $r['available'], 'answered' => (int) $r['answered']];
        }

        $params = [];
        $scope  = $this->visibleClause($viewer, $params);

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(s.status = 'published'), 0) AS published_count,
                    COALESCE(SUM(s.status = 'draft'), 0)     AS draft_count,
                    COALESCE(SUM(s.status = 'closed'), 0)    AS closed_count,
                    COALESCE(SUM(s.status = 'archived'), 0)  AS archived_count
             FROM ssc_surveys s WHERE $scope"
        );
        $stmt->execute($params);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        $params2 = [];
        $scope2  = $this->visibleClause($viewer, $params2);
        $stmt2 = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_survey_responses r
             JOIN ssc_surveys s ON s.survey_id = r.survey_id WHERE $scope2"
        );
        $stmt2->execute($params2);

        return [
            'total'     => (int) $r['total'],
            'published' => (int) $r['published_count'],
            'draft'     => (int) $r['draft_count'],
            'closed'    => (int) $r['closed_count'],
            'archived'  => (int) $r['archived_count'],
            'responses' => (int) $stmt2->fetchColumn(),
        ];
    }

    /** One survey the viewer may see, or null (a missing and a hidden survey look the same). */
    public function getSurvey(int $id, array $viewer): ?array
    {
        $params = [':id' => $id];
        $scope  = $this->visibleClause($viewer, $params);
        $params[':me1'] = (int) $viewer['user_id'];
        $params[':me2'] = (int) $viewer['user_id'];

        $stmt = $this->db->prepare(
            "SELECT " . $this->surveySelect() . "
             FROM ssc_surveys s
             " . $this->nameJoins('cr', 's.created_by') . "
             WHERE s.survey_id = :id AND $scope"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->shapeSurvey($row) : null;
    }

    public function getQuestions(int $surveyId): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM ssc_survey_questions WHERE survey_id = :id ORDER BY display_order ASC, question_id ASC"
        );
        $stmt->execute([':id' => $surveyId]);
        return array_map([$this, 'shapeQuestion'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** One question (to find its survey). Never trust a survey id sent with a question id. */
    public function getQuestionRow(int $questionId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_survey_questions WHERE question_id = :id");
        $stmt->execute([':id' => $questionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->shapeQuestion($row) : null;
    }

    /** The viewer's own confirmation. Only named surveys can show one; anonymous responses cannot be traced. */
    public function getConfirmation(int $responseId, int $userId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT r.response_id, r.submitted_at, s.survey_title, s.survey_category,
                    (SELECT COUNT(*) FROM ssc_survey_answers a WHERE a.response_id = r.response_id) AS answer_count
             FROM ssc_survey_responses r
             JOIN ssc_surveys s ON s.survey_id = r.survey_id
             WHERE r.response_id = :id AND s.is_anonymous = 0 AND r.respondent_id = :user"
        );
        $stmt->execute([':id' => $responseId, ':user' => $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getLogs(int $surveyId): array
    {
        $stmt = $this->db->prepare(
            "SELECT l.log_id, l.user_id, l.action_type, l.action_description, l.created_at,
                    " . $this->nameExpr('lg') . " AS user_name
             FROM ssc_survey_activity_logs l
             " . $this->nameJoins('lg', 'l.user_id') . "
             WHERE l.survey_id = :id
             ORDER BY l.created_at DESC, l.log_id DESC
             LIMIT 500"
        );
        $stmt->execute([':id' => $surveyId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            if ($r['user_id'] === null) {
                $r['user_name'] = null;   // anonymous submissions have no user, never the "Unknown" fallback
            }
        }
        unset($r);
        return $rows;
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

    /** Locks the survey row so a lifecycle change, an edit and a submission cannot interleave. */
    private function lockSurvey(int $id): array
    {
        $stmt = $this->db->prepare(
            "SELECT s.*, " . self::OPEN_SQL . " AS is_open FROM ssc_surveys s WHERE s.survey_id = :id FOR UPDATE"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new SurveyException('Survey not found.', 404);
        }
        return $row;
    }

    private function responseCount(int $surveyId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM ssc_survey_responses WHERE survey_id = :id");
        $stmt->execute([':id' => $surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** Activity entry. Descriptions must never contain answer text. $userId is null only for anonymous submissions. */
    public function log(int $surveyId, ?int $userId, string $type, string $description): void
    {
        $this->db->prepare(
            "INSERT INTO ssc_survey_activity_logs (survey_id, user_id, action_type, action_description)
             VALUES (:survey, :user, :type, :description)"
        )->execute([
            ':survey'      => $surveyId,
            ':user'        => $userId,
            ':type'        => $type,
            ':description' => $description,
        ]);
    }

    private function assertQuestionsEditable(array $survey): void
    {
        if (!in_array($survey['status'], ['draft', 'published'], true)) {
            throw new SurveyException('Questions can no longer be changed because this survey is ' . $survey['status'] . '.', 409);
        }
        if ($this->responseCount((int) $survey['survey_id']) > 0) {
            throw new SurveyException('Questions are locked because responses have already been submitted.', 409);
        }
    }

    private function renumberQuestions(int $surveyId): void
    {
        $stmt = $this->db->prepare(
            "SELECT question_id FROM ssc_survey_questions WHERE survey_id = :id ORDER BY display_order ASC, question_id ASC"
        );
        $stmt->execute([':id' => $surveyId]);
        $update = $this->db->prepare("UPDATE ssc_survey_questions SET display_order = :o WHERE question_id = :q");
        $order  = 1;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $qid) {
            $update->execute([':o' => $order++, ':q' => (int) $qid]);
        }
    }

    /* ------------------------------------------------------------------
     * Surveys
     * ---------------------------------------------------------------- */

    /** @param array $d output of cleanSurvey() @return int survey_id */
    public function createSurvey(array $d, int $userId): int
    {
        return $this->transaction(function () use ($d, $userId): int {
            $this->db->prepare(
                "INSERT INTO ssc_surveys
                    (survey_title, survey_description, survey_category, created_by, status,
                     is_anonymous, allow_multiple_responses, start_date, end_date)
                 VALUES
                    (:title, :description, :category, :user, 'draft', :anon, :multiple, :start, :end)"
            )->execute([
                ':title'       => $d['survey_title'],
                ':description' => $d['survey_description'],
                ':category'    => $d['survey_category'],
                ':user'        => $userId,
                ':anon'        => $d['is_anonymous'],
                ':multiple'    => $d['allow_multiple_responses'],
                ':start'       => $d['start_date'],
                ':end'         => $d['end_date'],
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->log($id, $userId, 'survey_created', 'Survey created.');
            return $id;
        });
    }

    /**
     * Draft: every detail may change. Published: only title, description, category and end date
     * (anonymity, repeat rule and start date are locked). Closed and archived: nothing.
     * @param array $d output of cleanSurvey()
     */
    public function updateSurvey(int $surveyId, array $d, int $actorId): void
    {
        $this->transaction(function () use ($surveyId, $d, $actorId): void {
            $t = $this->lockSurvey($surveyId);

            if ($t['status'] === 'draft') {
                $fields = ['survey_title', 'survey_description', 'survey_category',
                           'is_anonymous', 'allow_multiple_responses', 'start_date', 'end_date'];
            } elseif ($t['status'] === 'published') {
                $fields = ['survey_title', 'survey_description', 'survey_category', 'end_date'];
                $start  = $t['start_date'];
                if ($d['end_date'] !== null) {
                    if ($start !== null && $d['end_date'] <= $start) {
                        throw new SurveyException('End date must be after the start date.', 422, ['end_date' => 'End date must be after the start date.']);
                    }
                    $stmt = $this->db->prepare("SELECT :e >= NOW()");
                    $stmt->execute([':e' => $d['end_date']]);
                    if (!(int) $stmt->fetchColumn()) {
                        throw new SurveyException('The end date must be in the future.', 422, ['end_date' => 'The end date must be in the future.']);
                    }
                }
            } else {
                throw new SurveyException('A ' . $t['status'] . ' survey cannot be edited.', 409);
            }

            $sets    = [];
            $params  = [':id' => $surveyId];
            $changed = [];
            foreach ($fields as $f) {
                $old = $t[$f];
                $new = $d[$f];
                if ((string) $old !== (string) $new) {
                    $changed[] = str_replace('_', ' ', preg_replace('/^survey_/', '', $f));
                }
                $sets[]          = "$f = :$f";
                $params[':' . $f] = $new;
            }
            if (!$changed) {
                return;
            }

            $this->db->prepare("UPDATE ssc_surveys SET " . implode(', ', $sets) . " WHERE survey_id = :id")
                ->execute($params);
            $this->log($surveyId, $actorId, 'survey_updated', 'Survey details updated (' . implode(', ', $changed) . ').');
        });
    }

    /**
     * Moves a survey one step along draft -> published -> closed -> archived.
     * @param string $to the target status (it must be the next step)
     */
    public function changeStatus(int $surveyId, string $to, int $actorId): void
    {
        $this->transaction(function () use ($surveyId, $to, $actorId): void {
            $t = $this->lockSurvey($surveyId);

            if ((self::NEXT_STATUS[$t['status']] ?? null) !== $to) {
                throw new SurveyException(
                    'A ' . $t['status'] . ' survey cannot be moved to ' . $to . '.', 409
                );
            }
            if ($to === 'published') {
                $this->assertPublishable($t);
            }

            $this->db->prepare("UPDATE ssc_surveys SET status = :s WHERE survey_id = :id")
                ->execute([':s' => $to, ':id' => $surveyId]);

            $types = ['published' => 'survey_published', 'closed' => 'survey_closed', 'archived' => 'survey_archived'];
            $this->log($surveyId, $actorId, $types[$to], 'Survey ' . $to . '.');
        });
    }

    /** A survey may be published only when its details and every question are valid. */
    private function assertPublishable(array $t): void
    {
        [, $errors] = self::cleanSurvey($t);
        if ($errors) {
            throw new SurveyException('Fix the survey details before publishing.', 422, $errors);
        }

        $questions = $this->getQuestions((int) $t['survey_id']);
        if (!$questions) {
            throw new SurveyException('Add at least one question before publishing.', 422, ['questions' => 'Add at least one question.']);
        }
        foreach ($questions as $i => $q) {
            [, $qErrors] = self::cleanQuestion($q);
            if ($qErrors) {
                throw new SurveyException('Question ' . ($i + 1) . ' is not set up correctly: ' . reset($qErrors), 422, ['questions' => 'Question ' . ($i + 1) . ' is invalid.']);
            }
        }

        if ($t['end_date'] !== null) {
            $stmt = $this->db->prepare("SELECT :e > NOW()");
            $stmt->execute([':e' => $t['end_date']]);
            if (!(int) $stmt->fetchColumn()) {
                throw new SurveyException('The end date has already passed. Change it before publishing.', 422, ['end_date' => 'The end date must be in the future.']);
            }
        }
    }

    /* ------------------------------------------------------------------
     * Questions
     * ---------------------------------------------------------------- */

    /** @param array $d output of cleanQuestion() @return int question_id */
    public function addQuestion(int $surveyId, array $d, int $actorId): int
    {
        return $this->transaction(function () use ($surveyId, $d, $actorId): int {
            $t = $this->lockSurvey($surveyId);
            $this->assertQuestionsEditable($t);

            $stmt = $this->db->prepare("SELECT COUNT(*), COALESCE(MAX(display_order), 0) FROM ssc_survey_questions WHERE survey_id = :id");
            $stmt->execute([':id' => $surveyId]);
            [$count, $max] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
            if ($count >= self::MAX_QUESTIONS) {
                throw new SurveyException('A survey can have at most ' . self::MAX_QUESTIONS . ' questions.', 422);
            }

            $this->db->prepare(
                "INSERT INTO ssc_survey_questions (survey_id, question_text, question_type, is_required, display_order, options)
                 VALUES (:survey, :text, :type, :required, :ord, :options)"
            )->execute([
                ':survey'   => $surveyId,
                ':text'     => $d['question_text'],
                ':type'     => $d['question_type'],
                ':required' => $d['is_required'],
                ':ord'      => $max + 1,
                ':options'  => $d['options'],
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->log($surveyId, $actorId, 'question_added', 'Question added.');
            return $id;
        });
    }

    /** @param array $d output of cleanQuestion() */
    public function updateQuestion(int $questionId, array $d, int $actorId): int
    {
        return $this->transaction(function () use ($questionId, $d, $actorId): int {
            $q = $this->getQuestionRow($questionId);
            if (!$q) {
                throw new SurveyException('Question not found.', 404);
            }
            $surveyId = (int) $q['survey_id'];
            $t = $this->lockSurvey($surveyId);
            $this->assertQuestionsEditable($t);

            $this->db->prepare(
                "UPDATE ssc_survey_questions
                 SET question_text = :text, question_type = :type, is_required = :required, options = :options
                 WHERE question_id = :id"
            )->execute([
                ':text'     => $d['question_text'],
                ':type'     => $d['question_type'],
                ':required' => $d['is_required'],
                ':options'  => $d['options'],
                ':id'       => $questionId,
            ]);
            $this->log($surveyId, $actorId, 'question_updated', 'Question updated.');
            return $surveyId;
        });
    }

    /** @return int the survey id the question belonged to */
    public function removeQuestion(int $questionId, int $actorId): int
    {
        return $this->transaction(function () use ($questionId, $actorId): int {
            $q = $this->getQuestionRow($questionId);
            if (!$q) {
                throw new SurveyException('Question not found.', 404);
            }
            $surveyId = (int) $q['survey_id'];
            $t = $this->lockSurvey($surveyId);
            $this->assertQuestionsEditable($t);

            $this->db->prepare("DELETE FROM ssc_survey_questions WHERE question_id = :id")
                ->execute([':id' => $questionId]);
            $this->renumberQuestions($surveyId);
            $this->log($surveyId, $actorId, 'question_removed', 'Question removed.');
            return $surveyId;
        });
    }

    /** @param int[] $orderedIds every question id of the survey, in the new order */
    public function reorderQuestions(int $surveyId, array $orderedIds, int $actorId): void
    {
        $this->transaction(function () use ($surveyId, $orderedIds, $actorId): void {
            $t = $this->lockSurvey($surveyId);
            $this->assertQuestionsEditable($t);

            $stmt = $this->db->prepare("SELECT question_id FROM ssc_survey_questions WHERE survey_id = :id");
            $stmt->execute([':id' => $surveyId]);
            $existing = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $given = array_map('intval', $orderedIds);
            $a = $existing;
            $b = $given;
            sort($a);
            sort($b);
            if ($a !== $b || count(array_unique($given)) !== count($given)) {
                throw new SurveyException('The question list is out of date. Please refresh and try again.', 409);
            }

            $update = $this->db->prepare("UPDATE ssc_survey_questions SET display_order = :o WHERE question_id = :q AND survey_id = :s");
            foreach ($given as $i => $qid) {
                $update->execute([':o' => $i + 1, ':q' => $qid, ':s' => $surveyId]);
            }
            $this->log($surveyId, $actorId, 'questions_reordered', 'Questions reordered.');
        });
    }

    /* ------------------------------------------------------------------
     * Responses
     * ---------------------------------------------------------------- */

    /**
     * Checks one submitted answer against its stored question.
     * @return array [storedValue|null, errorOrNull]. A null value with no error means "left blank".
     */
    private function cleanAnswer(array $q, $raw): array
    {
        $type     = $q['question_type'];
        $required = $q['is_required'];
        $options  = $q['options'];

        $blank = static function ($v): bool {
            return $v === null || $v === '' || (is_array($v) && !$v) || (is_string($v) && trim($v) === '');
        };

        if ($blank($raw)) {
            return $required ? [null, 'This question is required.'] : [null, null];
        }

        switch ($type) {
            case 'short_text':
            case 'long_text':
                if (!is_string($raw)) {
                    return [null, 'Enter a text answer.'];
                }
                $text = trim(str_replace("\0", '', $raw));
                $max  = $type === 'short_text' ? self::MAX_SHORT_ANSWER : self::MAX_LONG_ANSWER;
                if (mb_strlen($text) > $max) {
                    return [null, 'Answer must be ' . $max . ' characters or fewer.'];
                }
                if ($type === 'short_text' && preg_match('/[\r\n]/', $text)) {
                    return [null, 'Use a single line for this answer.'];
                }
                return [$text, null];

            case 'multiple_choice':
                if (!is_string($raw) || !in_array($raw, $options ?? [], true)) {
                    return [null, 'Choose one of the listed options.'];
                }
                return [$raw, null];

            case 'checkbox':
                if (!is_array($raw)) {
                    return [null, 'Choose one or more of the listed options.'];
                }
                $picked = [];
                foreach ($raw as $v) {
                    if (!is_string($v) || !in_array($v, $options ?? [], true)) {
                        return [null, 'Choose only from the listed options.'];
                    }
                    $picked[$v] = true;
                }
                // Stored in the question's own option order, so the format is always consistent.
                $ordered = array_values(array_filter($options, static fn(string $o): bool => isset($picked[$o])));
                return [json_encode($ordered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), null];

            case 'rating':
                $min = (int) ($options['min'] ?? self::RATING_MIN);
                $max = (int) ($options['max'] ?? self::RATING_DEFAULT);
                if ((!is_int($raw) && !(is_string($raw) && ctype_digit($raw)))
                    || (int) $raw < $min || (int) $raw > $max) {
                    return [null, 'Choose a rating from ' . $min . ' to ' . $max . '.'];
                }
                return [(string) (int) $raw, null];

            case 'yes_no':
                $v = is_string($raw) ? strtolower($raw) : '';
                if (!in_array($v, ['yes', 'no'], true)) {
                    return [null, 'Choose Yes or No.'];
                }
                return [$v, null];
        }
        return [null, 'Unsupported question type.'];
    }

    /**
     * Saves one submission. Everything is re-checked against the database under a lock.
     * @param array $rawAnswers question_id => value, straight from the browser
     * @return array survey_title, is_anonymous, answer_count, plus response_id and submitted_at for NAMED surveys only
     */
    public function submitResponse(int $surveyId, int $userId, array $rawAnswers): array
    {
        return $this->transaction(function () use ($surveyId, $userId, $rawAnswers): array {
            $t = $this->lockSurvey($surveyId);

            // Drafts do not exist for respondents.
            if ($t['status'] === 'draft') {
                throw new SurveyException('Survey not found.', 404);
            }
            if ($t['status'] !== 'published') {
                throw new SurveyException('This survey is no longer accepting responses.', 409);
            }
            if (!(int) $t['is_open']) {
                throw new SurveyException('This survey is not open right now.', 409);
            }

            $questions = $this->getQuestions($surveyId);
            if (!$questions) {
                throw new SurveyException('This survey has no questions.', 409);
            }

            $byId = [];
            foreach ($questions as $q) {
                $byId[$q['question_id']] = $q;
            }
            foreach (array_keys($rawAnswers) as $qid) {
                if (!ctype_digit((string) $qid) || !isset($byId[(int) $qid])) {
                    throw new SurveyException('The survey changed while you were answering. Please reload and try again.', 409);
                }
            }

            $clean  = [];
            $errors = [];
            foreach ($questions as $q) {
                $qid = $q['question_id'];
                [$value, $error] = $this->cleanAnswer($q, $rawAnswers[$qid] ?? $rawAnswers[(string) $qid] ?? null);
                if ($error) {
                    $errors['q_' . $qid] = $error;
                } elseif ($value !== null) {
                    $clean[$qid] = $value;
                }
            }
            if ($errors) {
                throw new SurveyException('Please check your answers.', 422, $errors);
            }
            if (!$clean) {
                throw new SurveyException('Answer at least one question before submitting.', 422);
            }

            $anonymous = (bool) $t['is_anonymous'];

            // Duplicate guard. The primary key makes this safe even if two requests race.
            if (!(int) $t['allow_multiple_responses']) {
                try {
                    $this->db->prepare("INSERT INTO ssc_survey_participants (survey_id, user_id) VALUES (:s, :u)")
                        ->execute([':s' => $surveyId, ':u' => $userId]);
                } catch (PDOException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                        throw new SurveyException('You have already responded to this survey.', 409);
                    }
                    throw $e;
                }
            }

            // Anonymous: no user id, and the time is cut to the day.
            $this->db->prepare(
                "INSERT INTO ssc_survey_responses (survey_id, respondent_id, submitted_at, completion_status)
                 VALUES (:survey, :respondent, " . ($anonymous ? 'CURDATE()' : 'NOW()') . ", 'completed')"
            )->execute([
                ':survey'     => $surveyId,
                ':respondent' => $anonymous ? null : $userId,
            ]);
            $responseId = (int) $this->db->lastInsertId();

            $insert = $this->db->prepare(
                "INSERT INTO ssc_survey_answers (response_id, question_id, answer_value) VALUES (:r, :q, :v)"
            );
            foreach ($clean as $qid => $value) {
                $insert->execute([':r' => $responseId, ':q' => $qid, ':v' => $value]);
            }

            $this->log(
                $surveyId,
                $anonymous ? null : $userId,
                'response_submitted',
                $anonymous ? 'Anonymous response submitted.' : 'Response submitted.'
            );

            $result = [
                'survey_title' => (string) $t['survey_title'],
                'is_anonymous' => $anonymous,
                'answer_count' => count($clean),
            ];
            if (!$anonymous) {
                $result['response_id']  = $responseId;
                $result['submitted_at'] = date('Y-m-d H:i:s');
            }
            return $result;
        });
    }

    /* ------------------------------------------------------------------
     * Results (aggregate only: never respondent identities)
     * ---------------------------------------------------------------- */

    private function percent(int $count, int $of): float
    {
        return $of > 0 ? round($count / $of * 100, 1) : 0.0;
    }

    /** Distribution for one question from its stored answer values. */
    private function summarize(array $q, array $values): array
    {
        $answered = count($values);
        $out = ['answered' => $answered];

        if ($q['question_type'] === 'multiple_choice' || $q['question_type'] === 'checkbox') {
            $counts = array_fill_keys($q['options'] ?? [], 0);
            foreach ($values as $v) {
                $picked = $q['question_type'] === 'checkbox' ? (json_decode((string) $v, true) ?: []) : [$v];
                foreach ($picked as $p) {
                    if (isset($counts[$p])) {
                        $counts[$p]++;
                    }
                }
            }
            $out['distribution'] = [];
            foreach ($counts as $label => $n) {
                $out['distribution'][] = ['label' => (string) $label, 'count' => $n, 'percent' => $this->percent($n, $answered)];
            }
        } elseif ($q['question_type'] === 'yes_no') {
            $yes = count(array_filter($values, static fn($v): bool => $v === 'yes'));
            $no  = count(array_filter($values, static fn($v): bool => $v === 'no'));
            $out['distribution'] = [
                ['label' => 'Yes', 'count' => $yes, 'percent' => $this->percent($yes, $answered)],
                ['label' => 'No',  'count' => $no,  'percent' => $this->percent($no, $answered)],
            ];
        } elseif ($q['question_type'] === 'rating') {
            $min = (int) ($q['options']['min'] ?? self::RATING_MIN);
            $max = (int) ($q['options']['max'] ?? self::RATING_DEFAULT);
            $counts = array_fill($min, $max - $min + 1, 0);
            $sum = 0;
            foreach ($values as $v) {
                $n = (int) $v;
                if (isset($counts[$n])) {
                    $counts[$n]++;
                    $sum += $n;
                }
            }
            $out['min'] = $min;
            $out['max'] = $max;
            $out['average'] = $answered ? round($sum / $answered, 2) : null;
            $out['distribution'] = [];
            foreach ($counts as $label => $n) {
                $out['distribution'][] = ['label' => (string) $label, 'count' => $n, 'percent' => $this->percent($n, $answered)];
            }
        }
        return $out;
    }

    /**
     * Totals and question-level summaries. For anonymous surveys everything stays hidden
     * until MIN_ANON_GROUP people have answered (overall, and again per question).
     * @param array $survey a row from getSurvey()
     */
    public function getResults(array $survey): array
    {
        $surveyId  = (int) $survey['survey_id'];
        $anonymous = (bool) $survey['is_anonymous'];
        $total     = (int) $survey['response_count'];
        $eligible  = $this->eligibleRespondentCount();

        // When repeats are off, each response is a different user, so the rate is reliable.
        $rate = null;
        if (!$survey['allow_multiple_responses'] && $eligible > 0) {
            $rate = round(min(100, $total / $eligible * 100), 1);
        }

        $suppressedAll = $anonymous && $total > 0 && $total < self::MIN_ANON_GROUP;

        $byQuestion = [];
        if (!$suppressedAll && $total > 0) {
            $stmt = $this->db->prepare(
                "SELECT a.question_id, a.answer_value
                 FROM ssc_survey_answers a
                 JOIN ssc_survey_responses r ON r.response_id = a.response_id
                 WHERE r.survey_id = :id AND a.answer_value IS NOT NULL AND a.answer_value <> ''"
            );
            $stmt->execute([':id' => $surveyId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $byQuestion[(int) $row['question_id']][] = $row['answer_value'];
            }
        }

        $questions = [];
        foreach ($this->getQuestions($surveyId) as $q) {
            $values   = $byQuestion[$q['question_id']] ?? [];
            $answered = count($values);
            $item = [
                'question_id'   => $q['question_id'],
                'question_text' => $q['question_text'],
                'question_type' => $q['question_type'],
                'is_required'   => $q['is_required'],
                'is_text'       => in_array($q['question_type'], self::TEXT_TYPES, true),
                'suppressed'    => $suppressedAll || ($anonymous && $answered > 0 && $answered < self::MIN_ANON_GROUP),
            ];
            if ($suppressedAll) {
                $item['answered'] = null;
            } elseif ($item['suppressed']) {
                $item['answered'] = null;
            } else {
                $item += $this->summarize($q, $values);
            }
            $questions[] = $item;
        }

        return [
            'survey_id'          => $surveyId,
            'is_anonymous'       => $anonymous,
            'total_responses'    => $total,
            'completed'          => $total,
            'eligible_users'     => $eligible,
            'participation_rate' => $rate,
            'min_group'          => self::MIN_ANON_GROUP,
            'suppressed'         => $suppressedAll,
            'questions'          => $questions,
        ];
    }

    /** Number of non-empty answers to one text question. */
    private function textAnswerCount(int $questionId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_survey_answers WHERE question_id = :q AND answer_value IS NOT NULL AND answer_value <> ''"
        );
        $stmt->execute([':q' => $questionId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * One page of text answers, with no identity and no time. Anonymous answers are shown in a
     * fixed scrambled order so the order cannot be matched to submission order.
     */
    public function getTextResponses(array $survey, int $questionId, int $page, int $perPage): array
    {
        $q = $this->getQuestionRow($questionId);
        if (!$q || $q['survey_id'] !== (int) $survey['survey_id'] || !in_array($q['question_type'], self::TEXT_TYPES, true)) {
            throw new SurveyException('Question not found.', 404);
        }

        $anonymous = (bool) $survey['is_anonymous'];
        $total     = $this->textAnswerCount($questionId);
        if ($anonymous && $total > 0 && $total < self::MIN_ANON_GROUP) {
            throw new SurveyException(
                'Text answers stay hidden until at least ' . self::MIN_ANON_GROUP . ' people have answered.', 403
            );
        }

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page   = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $order  = $anonymous ? "CRC32(CONCAT(a.answer_id, ':ssc'))" : 'a.answer_id';

        $stmt = $this->db->prepare(
            "SELECT a.answer_value FROM ssc_survey_answers a
             WHERE a.question_id = :q AND a.answer_value IS NOT NULL AND a.answer_value <> ''
             ORDER BY $order LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue(':q', $questionId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'responses'   => array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Rows for the CSV export (the same data and the same hiding rules as the results screen).
     * @return array list of rows; each row is a list of cell values
     */
    public function exportRows(array $survey, int $actorId): array
    {
        $results = $this->getResults($survey);
        $rows = [
            ['Survey', $survey['survey_title']],
            ['Category', $survey['survey_category']],
            ['Status', self::STATUS_LABELS[$survey['status']] ?? $survey['status']],
            ['Anonymous', $survey['is_anonymous'] ? 'Yes' : 'No'],
            ['Total responses', $results['total_responses']],
            ['Participation rate', $results['participation_rate'] === null ? 'Not available' : $results['participation_rate'] . '%'],
            ['Exported on', date('Y-m-d H:i')],
            [],
        ];

        if ($results['suppressed']) {
            $rows[] = ['Results are hidden until at least ' . self::MIN_ANON_GROUP . ' people have answered this anonymous survey.'];
        } else {
            $rows[] = ['#', 'Question', 'Type', 'Answer / option', 'Count', 'Percent of answers'];
            foreach ($results['questions'] as $i => $q) {
                $n = $i + 1;
                $type = self::QUESTION_TYPES[$q['question_type']] ?? $q['question_type'];
                if ($q['suppressed']) {
                    $rows[] = [$n, $q['question_text'], $type, 'Hidden (fewer than ' . self::MIN_ANON_GROUP . ' answers)', '', ''];
                    continue;
                }
                if ($q['is_text']) {
                    $rows[] = [$n, $q['question_text'], $type, 'Text answers (listed below)', $q['answered'], ''];
                    continue;
                }
                foreach ($q['distribution'] as $d) {
                    $rows[] = [$n, $q['question_text'], $type, $d['label'], $d['count'], $d['percent']];
                }
                if ($q['question_type'] === 'rating') {
                    $rows[] = [$n, $q['question_text'], $type, 'Average', $q['average'] ?? '', ''];
                }
            }

            $textRows = [];
            foreach ($results['questions'] as $i => $q) {
                if (!$q['is_text'] || $q['suppressed']) {
                    continue;
                }
                $stmt = $this->db->prepare(
                    "SELECT a.answer_value FROM ssc_survey_answers a
                     WHERE a.question_id = :q AND a.answer_value IS NOT NULL AND a.answer_value <> ''
                     ORDER BY " . ($survey['is_anonymous'] ? "CRC32(CONCAT(a.answer_id, ':ssc'))" : 'a.answer_id') . "
                     LIMIT 5000"
                );
                $stmt->execute([':q' => $q['question_id']]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $text) {
                    $textRows[] = [$i + 1, $q['question_text'], $text];
                }
            }
            if ($textRows) {
                $rows[] = [];
                $rows[] = ['#', 'Question', 'Text answer'];
                foreach ($textRows as $r) {
                    $rows[] = $r;
                }
            }
        }

        $this->log((int) $survey['survey_id'], $actorId, 'results_exported', 'Results exported to CSV.');
        return $rows;
    }
}