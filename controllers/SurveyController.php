<?php
/**
 * SurveyController
 *
 * Handles every request for the Survey & Feedback Management module.
 *     controllers/SurveyController.php?action=meta|list|get|take|results|text_responses|logs|confirmation   (GET, JSON)
 *     controllers/SurveyController.php?action=export&id=<survey_id>                                          (GET, CSV stream)
 *     controllers/SurveyController.php?action=create|update|publish|close|archive|
 *         question_add|question_update|question_remove|questions_reorder|submit                              (POST + CSRF, JSON)
 *
 * Response format (same as ConcernController): {success, message, data, errors}.
 * Status codes: 401 not signed in, 403 not allowed, 404 not found OR not visible to you,
 * 405 wrong method, 409 workflow conflict, 413 body too large, 419 bad CSRF token,
 * 422 validation, 500 unexpected error (details go to the PHP error log only).
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * Who may do what (checked per request, nothing is trusted from the browser)
 *   Module access : superadmin and admin only. Anyone else gets 403.
 *   Respondent    : any superadmin or admin may answer a survey that is open to them.
 *   Manager       : the survey's creator, or a superadmin. Managers edit details and questions,
 *                   publish, close, archive, view results and export.
 *   Activity log  : superadmin only.
 *   Status changes are separate fixed actions (publish, close, archive); the browser never
 *   sends a target status, and the model only allows the next step in the lifecycle.
 *
 * ADAPT-HERE
 *   - To let staff answer surveys later, add 'staff' to ROLES and keep $isAdmin false for them
 *     (they will see only the "available" view, because every manage action needs a manager).
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Survey.php';

class SurveyController
{
    private const ROLES = ['superadmin', 'admin'];

    private const POST_ACTIONS = [
        'create', 'update', 'publish', 'close', 'archive',
        'question_add', 'question_update', 'question_remove', 'questions_reorder',
        'submit',
    ];

    private const MAX_JSON_BYTES = 200000;

    private SurveyModel $model;
    private int $userId;
    private string $role;
    private bool $isSuper;
    private bool $isAdmin;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model   = new SurveyModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->isSuper = $this->role === 'superadmin';
        $this->isAdmin = $this->isSuper || $this->role === 'admin';
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

        try {
            if ($this->userId <= 0) {
                $this->respond(false, 'Authentication required.', [], 401);
            }
            if (!in_array($this->role, self::ROLES, true)) {
                $this->respond(false, 'You do not have permission to use surveys.', [], 403);
            }
            // A suspended or deactivated account loses access even if its session is still alive.
            if (!$this->model->isActiveUser($this->userId)) {
                $this->respond(false, 'Your account is not active.', [], 403);
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                // A body over post_max_size arrives empty, which would otherwise look like a CSRF failure.
                if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $this->respond(false, 'The request is larger than the server allows.', [], 413);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':              $this->actionMeta(); break;
                case 'list':              $this->actionList(); break;
                case 'get':               $this->actionGet(); break;
                case 'take':              $this->actionTake(); break;
                case 'results':           $this->actionResults(); break;
                case 'text_responses':    $this->actionTextResponses(); break;
                case 'logs':              $this->actionLogs(); break;
                case 'confirmation':      $this->actionConfirmation(); break;
                case 'export':            $this->actionExport(); break;
                case 'create':            $this->actionCreate(); break;
                case 'update':            $this->actionUpdate(); break;
                case 'publish':           $this->actionStatus('published'); break;
                case 'close':             $this->actionStatus('closed'); break;
                case 'archive':           $this->actionStatus('archived'); break;
                case 'question_add':      $this->actionQuestionAdd(); break;
                case 'question_update':   $this->actionQuestionUpdate(); break;
                case 'question_remove':   $this->actionQuestionRemove(); break;
                case 'questions_reorder': $this->actionQuestionsReorder(); break;
                case 'submit':            $this->actionSubmit(); break;
                default:                  $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (SurveyException $e) {
            $code = in_array($e->getCode(), [403, 404, 409, 422], true) ? $e->getCode() : 409;
            $this->respond(false, $e->getMessage(), [], $code, $e->getErrors());
        } catch (Throwable $e) {
            error_log('[SurveyController] ' . $e->getMessage());
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Permissions, CSRF and response helpers
     * ---------------------------------------------------------------- */

    private function viewer(): array
    {
        return ['user_id' => $this->userId, 'is_super' => $this->isSuper, 'is_admin' => $this->isAdmin];
    }

    private function assertCsrf(): void
    {
        $sent  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $valid = (string) ($_SESSION['csrf_token'] ?? '');
        if ($valid === '' || !hash_equals($valid, $sent)) {
            $this->respond(false, 'Your session has expired. Please refresh the page.', [], 419);
        }
    }

    private function respond(bool $success, string $message, array $data = [], int $status = 200, array $errors = []): never
    {
        if (!$success && $status === 200) {
            $status = 422;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo json_encode(
            ['success' => $success, 'message' => $message, 'data' => $data, 'errors' => $errors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    /** The survey creator or a superadmin. */
    private function canManage(array $s): bool
    {
        return $this->isSuper || (int) $s['created_by'] === $this->userId;
    }

    /** What the signed-in user may do with this survey right now. */
    private function capabilities(array $s): array
    {
        $manage   = $this->canManage($s);
        $status   = (string) $s['status'];
        $editable = $manage && in_array($status, ['draft', 'published'], true);

        $canRespond = $s['availability'] === 'open'
            && ($s['allow_multiple_responses'] || !$s['has_responded']);

        return [
            'edit_details'   => $editable,
            // Locked once the survey has details that cannot change safely (anonymity, repeats, start date).
            'edit_settings'  => $manage && $status === 'draft',
            'edit_questions' => $editable && $s['response_count'] === 0,
            'publish'        => $manage && $status === 'draft',
            'close'          => $manage && $status === 'published',
            'archive'        => $manage && $status === 'closed',
            'view_results'   => $manage,
            'export'         => $manage,
            'view_logs'      => $this->isSuper,
            'respond'        => $canRespond,
        ];
    }

    private function requireSurvey(int $id): array
    {
        $survey = $id > 0 ? $this->model->getSurvey($id, $this->viewer()) : null;
        if (!$survey) {
            $this->respond(false, 'Survey not found.', [], 404);
        }
        return $survey;
    }

    private function requireManage(array $survey): void
    {
        if (!$this->canManage($survey)) {
            $this->respond(false, 'You do not have permission to manage this survey.', [], 403);
        }
    }

    /** Removes details a plain respondent has no need for. */
    private function publicRow(array $s): array
    {
        $caps = $this->capabilities($s);
        $row  = $s;
        $row['can_manage']  = $this->canManage($s);
        $row['can_respond'] = $caps['respond'];
        $row['can_results'] = $caps['view_results'];
        return $row;
    }

    /** Decodes a JSON field sent as text; returns null when absent. */
    private function jsonField(string $key, string $label, bool $required = false)
    {
        $raw = $_POST[$key] ?? null;
        if ($raw === null || $raw === '') {
            if ($required) {
                $this->respond(false, $label . ' is required.', [], 422, [$key => $label . ' is required.']);
            }
            return null;
        }
        if (!is_string($raw) || strlen($raw) > self::MAX_JSON_BYTES) {
            $this->respond(false, $label . ' is not valid.', [], 422, [$key => $label . ' is not valid.']);
        }
        $data = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->respond(false, $label . ' is not valid.', [], 422, [$key => $label . ' is not valid.']);
        }
        return $data;
    }

    private function surveyInput(): array
    {
        return [
            'survey_title'             => $_POST['survey_title'] ?? '',
            'survey_description'       => $_POST['survey_description'] ?? '',
            'survey_category'          => $_POST['survey_category'] ?? '',
            'is_anonymous'             => $_POST['is_anonymous'] ?? '',
            'allow_multiple_responses' => $_POST['allow_multiple_responses'] ?? '',
            'start_date'               => $_POST['start_date'] ?? '',
            'end_date'                 => $_POST['end_date'] ?? '',
        ];
    }

    private function questionInput(): array
    {
        $options = $this->jsonField('options', 'Options');
        return [
            'question_text' => $_POST['question_text'] ?? '',
            'question_type' => $_POST['question_type'] ?? '',
            'is_required'   => $_POST['is_required'] ?? '',
            'options'       => $options,
        ];
    }

    private function labels(array $map): array
    {
        $out = [];
        foreach ($map as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->respond(true, 'OK', [
            'role'         => $this->role,
            'current_user' => ['user_id' => $this->userId, 'name' => $this->model->getUserName($this->userId)],
            'categories'   => SurveyModel::CATEGORIES,
            'statuses'     => $this->labels(SurveyModel::STATUS_LABELS),
            'question_types' => $this->labels(SurveyModel::QUESTION_TYPES),
            'permissions'  => [
                'can_create'    => true,
                'can_respond'   => true,
                'can_view_logs' => $this->isSuper,
            ],
            'limits'       => [
                'max_questions'     => SurveyModel::MAX_QUESTIONS,
                'min_options'       => SurveyModel::MIN_OPTIONS,
                'max_options'       => SurveyModel::MAX_OPTIONS,
                'max_option_length' => SurveyModel::MAX_OPTION_LEN,
                'max_question_text' => SurveyModel::MAX_QUESTION_LEN,
                'max_description'   => SurveyModel::MAX_DESCRIPTION,
                'max_short_answer'  => SurveyModel::MAX_SHORT_ANSWER,
                'max_long_answer'   => SurveyModel::MAX_LONG_ANSWER,
                'rating_default'    => SurveyModel::RATING_DEFAULT,
                'rating_max_limit'  => SurveyModel::RATING_MAX_LIMIT,
                'min_anon_group'    => SurveyModel::MIN_ANON_GROUP,
            ],
        ]);
    }

    private function actionList(): void
    {
        $view = ($_GET['view'] ?? 'manage') === 'available' ? 'available' : 'manage';

        $filters = [
            'search'    => $_GET['search'] ?? '',
            'category'  => $_GET['category'] ?? '',
            'status'    => $_GET['status'] ?? '',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to'   => $_GET['date_to'] ?? '',
            'sort'      => $_GET['sort'] ?? 'newest',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));
        $viewer  = $this->viewer();

        $result = $this->model->listSurveys($filters, $viewer, $view, $page, $perPage);
        $result['surveys'] = array_map(fn(array $s): array => $this->publicRow($s), $result['surveys']);

        $count = count($result['surveys']);
        $result['from']  = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']    = $count ? $result['from'] + $count - 1 : 0;
        $result['stats'] = $this->model->getStats($viewer, $view);
        $result['view']  = $view;

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));
        $this->respond(true, 'OK', [
            'survey'       => $this->publicRow($s),
            'questions'    => $this->model->getQuestions((int) $s['survey_id']),
            'capabilities' => $this->capabilities($s),
        ]);
    }

    /** Questions for someone about to answer. Only open surveys, only once per person unless repeats are allowed. */
    private function actionTake(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));

        if ($s['status'] === 'draft') {
            $this->respond(false, 'Survey not found.', [], 404);
        }
        if ($s['availability'] === 'scheduled') {
            $this->respond(false, 'This survey has not opened yet.', [], 409);
        }
        if ($s['availability'] !== 'open') {
            $this->respond(false, 'This survey is no longer accepting responses.', [], 409);
        }
        if (!$s['allow_multiple_responses'] && $s['has_responded']) {
            $this->respond(false, 'You have already responded to this survey.', [], 409);
        }

        $this->respond(true, 'OK', [
            'survey' => [
                'survey_id'          => $s['survey_id'],
                'survey_title'       => $s['survey_title'],
                'survey_description' => $s['survey_description'],
                'survey_category'    => $s['survey_category'],
                'is_anonymous'       => $s['is_anonymous'],
                'end_date'           => $s['end_date'],
            ],
            'questions' => $this->model->getQuestions((int) $s['survey_id']),
        ]);
    }

    private function actionResults(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));
        $this->requireManage($s);
        $this->respond(true, 'OK', [
            'survey'  => $this->publicRow($s),
            'results' => $this->model->getResults($s),
        ]);
    }

    private function actionTextResponses(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));
        $this->requireManage($s);

        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 20)));
        $this->respond(true, 'OK', $this->model->getTextResponses($s, (int) ($_GET['question_id'] ?? 0), $page, $perPage));
    }

    private function actionLogs(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));
        if (!$this->isSuper) {
            $this->respond(false, 'Only Super Admins can view the activity log.', [], 403);
        }
        $this->respond(true, 'OK', ['logs' => $this->model->getLogs((int) $s['survey_id'])]);
    }

    /** The user's own confirmation for a named survey. */
    private function actionConfirmation(): void
    {
        $c = $this->model->getConfirmation((int) ($_GET['id'] ?? 0), $this->userId);
        if (!$c) {
            $this->respond(false, 'Confirmation not found.', [], 404);
        }
        $this->respond(true, 'OK', ['confirmation' => $c]);
    }

    /** Streams the results as CSV after the same manager check as the results screen. */
    private function actionExport(): void
    {
        $s = $this->requireSurvey((int) ($_GET['id'] ?? 0));
        $this->requireManage($s);

        $rows = $this->model->exportRows($s, $this->userId);

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s['survey_title'])), '-');
        $name = 'survey-' . (int) $s['survey_id'] . '-' . ($slug !== '' ? substr($slug, 0, 40) : 'results') . '-' . date('Ymd') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // lets Excel read UTF-8
        foreach ($rows as $row) {
            fputcsv($out, array_map([$this, 'csvCell'], $row));
        }
        fclose($out);
        exit;
    }

    /** Stops spreadsheet programs from running text that starts like a formula. */
    private function csvCell($value): string
    {
        $text = (string) $value;
        if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false && !is_numeric($text)) {
            return "'" . $text;
        }
        return $text;
    }

    /* ------------------------------------------------------------------
     * Write actions
     * ---------------------------------------------------------------- */

    private function actionCreate(): void
    {
        [$clean, $errors] = SurveyModel::cleanSurvey($this->surveyInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $id = $this->model->createSurvey($clean, $this->userId);
        $this->respond(true, 'Survey created as a draft.', ['survey_id' => $id], 201);
    }

    private function actionUpdate(): void
    {
        $s = $this->requireSurvey((int) ($_POST['survey_id'] ?? 0));
        $this->requireManage($s);
        if (!$this->capabilities($s)['edit_details']) {
            $this->respond(false, 'A ' . $s['status'] . ' survey cannot be edited.', [], 409);
        }

        [$clean, $errors] = SurveyModel::cleanSurvey($this->surveyInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $this->model->updateSurvey((int) $s['survey_id'], $clean, $this->userId);
        $this->respond(true, 'Survey updated.');
    }

    /** publish, close and archive all land here; the target is fixed by the action, never by the browser. */
    private function actionStatus(string $to): void
    {
        $s = $this->requireSurvey((int) ($_POST['survey_id'] ?? 0));
        $this->requireManage($s);

        $this->model->changeStatus((int) $s['survey_id'], $to, $this->userId);

        $messages = [
            'published' => 'Survey published.',
            'closed'    => 'Survey closed.',
            'archived'  => 'Survey archived.',
        ];
        $this->respond(true, $messages[$to], ['status' => $to]);
    }

    /** Loads the survey a question belongs to (from the database) and checks that the user manages it. */
    private function managedSurveyOfQuestion(int $questionId): array
    {
        $q = $questionId > 0 ? $this->model->getQuestionRow($questionId) : null;
        if (!$q) {
            $this->respond(false, 'Question not found.', [], 404);
        }
        $s = $this->requireSurvey($q['survey_id']);
        $this->requireManage($s);
        return $s;
    }

    private function assertQuestionsEditable(array $s): void
    {
        if (!$this->capabilities($s)['edit_questions']) {
            $this->respond(
                false,
                $s['response_count'] > 0
                    ? 'Questions are locked because responses have already been submitted.'
                    : 'Questions can no longer be changed because this survey is ' . $s['status'] . '.',
                [], 409
            );
        }
    }

    private function actionQuestionAdd(): void
    {
        $s = $this->requireSurvey((int) ($_POST['survey_id'] ?? 0));
        $this->requireManage($s);
        $this->assertQuestionsEditable($s);

        [$clean, $errors] = SurveyModel::cleanQuestion($this->questionInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $id = $this->model->addQuestion((int) $s['survey_id'], $clean, $this->userId);
        $this->respond(true, 'Question added.', [
            'question_id' => $id,
            'questions'   => $this->model->getQuestions((int) $s['survey_id']),
        ], 201);
    }

    private function actionQuestionUpdate(): void
    {
        $s = $this->managedSurveyOfQuestion((int) ($_POST['question_id'] ?? 0));
        $this->assertQuestionsEditable($s);

        [$clean, $errors] = SurveyModel::cleanQuestion($this->questionInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $this->model->updateQuestion((int) $_POST['question_id'], $clean, $this->userId);
        $this->respond(true, 'Question updated.', ['questions' => $this->model->getQuestions((int) $s['survey_id'])]);
    }

    private function actionQuestionRemove(): void
    {
        $s = $this->managedSurveyOfQuestion((int) ($_POST['question_id'] ?? 0));
        $this->assertQuestionsEditable($s);

        $this->model->removeQuestion((int) $_POST['question_id'], $this->userId);
        $this->respond(true, 'Question removed.', ['questions' => $this->model->getQuestions((int) $s['survey_id'])]);
    }

    private function actionQuestionsReorder(): void
    {
        $s = $this->requireSurvey((int) ($_POST['survey_id'] ?? 0));
        $this->requireManage($s);
        $this->assertQuestionsEditable($s);

        $order = $this->jsonField('order', 'Question order', true);
        if (!is_array($order) || !$order) {
            $this->respond(false, 'Question order is not valid.', [], 422);
        }
        foreach ($order as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                $this->respond(false, 'Question order is not valid.', [], 422);
            }
        }
        $this->model->reorderQuestions((int) $s['survey_id'], array_values($order), $this->userId);
        $this->respond(true, 'Question order saved.', ['questions' => $this->model->getQuestions((int) $s['survey_id'])]);
    }

    /** answers = JSON object {"<question_id>": value}; the model re-checks every id and value. */
    private function actionSubmit(): void
    {
        $s = $this->requireSurvey((int) ($_POST['survey_id'] ?? 0));

        // Quick, friendly checks; the model repeats them under a lock.
        if ($s['status'] === 'draft') {
            $this->respond(false, 'Survey not found.', [], 404);
        }
        if ($s['availability'] !== 'open') {
            $this->respond(false, 'This survey is not accepting responses.', [], 409);
        }
        if (!$s['allow_multiple_responses'] && $s['has_responded']) {
            $this->respond(false, 'You have already responded to this survey.', [], 409);
        }

        $answers = $this->jsonField('answers', 'Answers', true);
        if (!is_array($answers)) {
            $this->respond(false, 'Answers are not valid.', [], 422);
        }

        $result = $this->model->submitResponse((int) $s['survey_id'], $this->userId, $answers);
        $this->respond(true, 'Thank you! Your response has been submitted.', $result, 201);
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new SurveyController($database->getConnection()))->handle();
}