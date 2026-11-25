<?php
/**
 * PermitController
 *
 * Requests, drafts, submission, cancellation, details, statistics, attachments and logs.
 * Answers with JSON. Called directly by js/permit-request.js:
 *     controllers/PermitController.php?action=meta|list|get|logs|download                       (GET)
 *     controllers/PermitController.php?action=save|submit|cancel|upload_attachment|delete_attachment (POST + CSRF)
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 * Approval decisions are handled by PermitApprovalController.
 *
 * ADAPT-HERE: ROLE_ABILITIES is a role map, the same approach as TaskController.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Permit.php';
require_once dirname(__DIR__) . '/models/PermitApproval.php';

class PermitController
{
    private const ROLE_ABILITIES = [
        'superadmin' => ['view_all', 'create', 'cancel_any'],
        'admin'      => ['view_all', 'create'],
        'staff'      => ['create'],
    ];

    private const POST_ACTIONS = ['save', 'submit', 'cancel', 'upload_attachment', 'delete_attachment'];

    private const ACTIVITY_TYPES = [
        'SSC-Sponsored Event',
        'Student Organization Activity',
        'Departmental Activity',
        'Off-Campus Activity',
        'Fundraising Activity',
        'Other School-Related Activity',
    ];

    private const ATTACH_EXT = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
    ];
    private const ATTACH_MAX      = 10 * 1024 * 1024;
    private const ATTACH_PER_SAVE = 5;
    private const ATTACH_PER_PERMIT = 10;

    private PermitModel $model;
    private PermitApprovalModel $approvals;
    private int $userId;
    private string $role;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model     = new PermitModel($db);
        $this->approvals = new PermitApprovalModel($db);
        $this->userId    = (int) ($_SESSION['user_id'] ?? 0);
        $this->role      = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->rootDir   = dirname(__DIR__);
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string) ($_REQUEST['action'] ?? '');

        try {
            if ($this->userId <= 0 || !isset(self::ROLE_ABILITIES[$this->role])) {
                $this->respond(false, 'Authentication required.', [], 401);
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':              $this->actionMeta(); break;
                case 'list':              $this->actionList(); break;
                case 'get':               $this->actionGet(); break;
                case 'logs':              $this->actionLogs(); break;
                case 'download':          $this->actionDownload(); break;
                case 'save':              $this->actionSave(); break;
                case 'submit':            $this->actionSubmit(); break;
                case 'cancel':            $this->actionCancel(); break;
                case 'upload_attachment': $this->actionUploadAttachment(); break;
                case 'delete_attachment': $this->actionDeleteAttachment(); break;
                default:                  $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (Throwable $e) {
            error_log('[PermitController] ' . $e->getMessage());
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Permissions, CSRF and response helpers
     * ---------------------------------------------------------------- */

    private function can(string $ability): bool
    {
        return in_array($ability, self::ROLE_ABILITIES[$this->role] ?? [], true);
    }

    private function scope(): array
    {
        return ['all' => $this->can('view_all'), 'user_id' => $this->userId];
    }

    private function assertCsrf(): void
    {
        $sent  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $valid = (string) ($_SESSION['csrf_token'] ?? '');
        if ($valid === '' || !hash_equals($valid, $sent)) {
            $this->respond(false, 'Your session has expired. Please refresh the page.', [], 419);
        }
    }

    private function respond(bool $success, string $message, array $data = [], int $status = 200, array $errors = []): void
    {
        if (!$success && $status === 200) {
            $status = 422;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            ['success' => $success, 'message' => $message, 'data' => $data, 'errors' => $errors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    /** Row actions: permit state AND this user's permissions. */
    private function actionsFor(array $permit): array
    {
        $mine    = (int) $permit['requester_id'] === $this->userId;
        $status  = (string) $permit['status'];
        $actions = ['view'];

        if ($mine && $status === 'draft') {
            $actions[] = 'edit';
            $actions[] = 'submit';
        }
        $cancellable = ($mine && in_array($status, ['draft', 'pending'], true))
            || ($this->can('cancel_any') && in_array($status, ['draft', 'pending', 'under_review'], true));
        if ($cancellable && ($mine || $status !== 'draft')) {
            $actions[] = 'cancel';
        }
        return $actions;
    }

    private function requirePermit(int $id): array
    {
        $permit = $this->model->getPermit($id, $this->scope());
        if (!$permit) {
            $this->respond(false, 'Permit request not found.', [], 404);
        }
        return $permit;
    }

    /** Owner-only draft check used by every write that changes a draft. */
    private function requireOwnDraft(int $id): array
    {
        $permit = $this->requirePermit($id);
        if ((int) $permit['requester_id'] !== $this->userId) {
            $this->respond(false, 'Only the requester can change this request.', [], 403);
        }
        if ($permit['status'] !== 'draft') {
            $this->respond(false, 'Submitted requests are locked. Only drafts can be changed.');
        }
        return $permit;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->respond(true, 'OK', [
            'activity_types' => self::ACTIVITY_TYPES,
            'events'         => $this->model->getEvents(),
            'can_create'     => $this->can('create'),
            'can_review'     => (bool) PermitApprovalModel::levelsForRole($this->role),
            'level_labels'   => PermitApprovalModel::LEVEL_LABELS,
            'me'             => ['user_id' => $this->userId, 'role' => $this->role],
        ]);
    }

    private function actionList(): void
    {
        $filters = [
            'search'    => $_GET['search'] ?? '',
            'status'    => $_GET['status'] ?? '',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to'   => $_GET['date_to'] ?? '',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));

        $result = $this->model->listPermits($filters, $page, $perPage, $this->scope());
        foreach ($result['permits'] as &$permit) {
            $permit['needs_correction'] = (bool) $permit['needs_correction'];
            $permit['actions']          = $this->actionsFor($permit);
        }
        unset($permit);

        $count = count($result['permits']);
        $result['from']  = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']    = $count ? $result['from'] + $count - 1 : 0;
        $result['stats'] = $this->model->getStats($this->scope());

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $permit = $this->requirePermit((int) ($_GET['id'] ?? 0));
        $permit['needs_correction'] = (bool) $permit['needs_correction'];
        $mine  = (int) $permit['requester_id'] === $this->userId;
        $draft = $mine && $permit['status'] === 'draft';

        foreach ($permit['attachments'] as &$att) {
            $att['can_delete'] = $draft;
        }
        unset($att);

        $permit['actions'] = $this->actionsFor($permit);

        $this->respond(true, 'OK', [
            'permit'    => $permit,
            'approvals' => $this->approvals->getHistory((int) $permit['permit_id']),
            'review'    => $this->approvals->reviewState($permit, $this->userId, $this->role),
        ]);
    }

    private function actionLogs(): void
    {
        $permit = $this->requirePermit((int) ($_GET['id'] ?? 0));
        $this->respond(true, 'OK', ['logs' => $this->model->getLogs((int) $permit['permit_id'])]);
    }

    /** Streams an attachment after checking the user may see its permit. */
    private function actionDownload(): void
    {
        $att = $this->model->getAttachment((int) ($_GET['id'] ?? 0));
        if (!$att || !$this->model->isVisible((int) $att['permit_id'], $this->scope())) {
            $this->respond(false, 'File not found.', [], 404);
        }

        $base = realpath($this->rootDir . '/uploads/permits');
        $real = realpath($this->rootDir . '/' . ltrim($att['file_path'], '/'));
        if (!$real || !$base || strpos($real, $base) !== 0 || !is_file($real)) {
            $this->respond(false, 'File not found.', [], 404);
        }

        $safeName = preg_replace('/[^\w.\- ]+/u', '_', $att['original_filename']);
        header('Content-Type: ' . $att['file_type']);
        header('Content-Length: ' . filesize($real));
        header("Content-Disposition: attachment; filename=\"$safeName\"; filename*=UTF-8''" . rawurlencode($att['original_filename']));
        header('X-Content-Type-Options: nosniff');
        readfile($real);
        exit;
    }

    /* ------------------------------------------------------------------
     * Write actions
     * ---------------------------------------------------------------- */

    /** Creates or updates a draft, stores attachments, and submits when mode = submit. */
    private function actionSave(): void
    {
        if (!$this->can('create')) {
            $this->respond(false, 'You do not have permission to create permit requests.', [], 403);
        }

        $id     = (int) ($_POST['permit_id'] ?? 0);
        $submit = (string) ($_POST['mode'] ?? 'draft') === 'submit';

        $existingCount = 0;
        if ($id > 0) {
            $this->requireOwnDraft($id);
            $existingCount = $this->model->countAttachments($id);
        }

        [$clean, $errors] = $this->validateInput($_POST, $submit);

        $uploads = [];
        $files   = $this->collectFiles('attachments');
        if (count($files) > self::ATTACH_PER_SAVE || $existingCount + count($files) > self::ATTACH_PER_PERMIT) {
            $errors['attachments'] = 'You can attach up to ' . self::ATTACH_PER_PERMIT . ' files per request (' . self::ATTACH_PER_SAVE . ' at a time).';
        } else {
            foreach ($files as $file) {
                [$ext, $mime, $error] = $this->checkUpload($file);
                if ($error) {
                    $errors['attachments'] = $file['name'] . ': ' . $error;
                    break;
                }
                $uploads[] = ['file' => $file, 'ext' => $ext, 'mime' => $mime];
            }
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        try {
            $savedId = $this->model->save($id > 0 ? $id : null, $clean, $this->userId);
        } catch (RuntimeException $e) {
            $this->respond(false, $e->getMessage());
        }

        $failed = 0;
        foreach ($uploads as $u) {
            if (!$this->storeAndRecord($savedId, $u['file'], $u['ext'], $u['mime'])) {
                $failed++;
            }
        }
        $warning = $failed > 0 ? " $failed attachment(s) could not be uploaded." : '';

        if ($submit) {
            [$ok, $message] = $this->model->submit($savedId, $this->userId);
            if (!$ok) {
                $this->respond(false, 'Saved as a draft, but it could not be submitted: ' . $message . $warning, ['permit_id' => $savedId]);
            }
            $this->respond(true, $message . $warning, ['permit_id' => $savedId]);
        }

        $this->respond(true, 'Draft saved.' . $warning, ['permit_id' => $savedId]);
    }

    /** Submits an existing draft straight from the table. */
    private function actionSubmit(): void
    {
        $id = (int) ($_POST['permit_id'] ?? 0);
        $this->requireOwnDraft($id);

        [$ok, $message] = $this->model->submit($id, $this->userId);
        $this->respond($ok, $message);
    }

    private function actionCancel(): void
    {
        $id = (int) ($_POST['permit_id'] ?? 0);
        $this->requirePermit($id);

        [$ok, $message] = $this->model->cancel($id, $this->userId, $this->can('cancel_any'));
        $this->respond($ok, $message);
    }

    private function actionUploadAttachment(): void
    {
        $id = (int) ($_POST['permit_id'] ?? 0);
        $this->requireOwnDraft($id);

        if ($this->model->countAttachments($id) >= self::ATTACH_PER_PERMIT) {
            $this->respond(false, 'This request already has the maximum number of attachments.');
        }

        $file = $_FILES['attachment'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $this->respond(false, 'Please choose a file to upload.');
        }
        [$ext, $mime, $error] = $this->checkUpload($file);
        if ($error) {
            $this->respond(false, $error);
        }
        if (!$this->storeAndRecord($id, $file, $ext, $mime)) {
            $this->respond(false, 'The file could not be stored.', [], 500);
        }
        $this->respond(true, 'Attachment uploaded.');
    }

    private function actionDeleteAttachment(): void
    {
        $att = $this->model->getAttachment((int) ($_POST['attachment_id'] ?? 0));
        if (!$att || !$this->model->isVisible((int) $att['permit_id'], $this->scope())) {
            $this->respond(false, 'Attachment not found.', [], 404);
        }
        $this->requireOwnDraft((int) $att['permit_id']);

        $path = $this->model->deleteAttachment((int) $att['attachment_id'], $this->userId);
        if ($path !== null) {
            $this->deleteStoredFile($path);
        }
        $this->respond(true, 'Attachment removed.');
    }

    /* ------------------------------------------------------------------
     * Validation
     * ---------------------------------------------------------------- */

    private function validDate(string $value): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value;
    }

    private function normalizeTime(string $value): ?string
    {
        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
    }

    /**
     * Drafts only need a title; everything else is validated when present.
     * Submitting requires every field plus a future date and a valid time range.
     * @return array [cleanFields, errors]
     */
    private function validateInput(array $in, bool $strict): array
    {
        $errors = [];
        $text   = fn(string $k): string => trim((string) ($in[$k] ?? ''));
        $need   = function (string $key, string $label) use (&$errors, $strict, $text): void {
            if ($strict && $text($key) === '') {
                $errors[$key] = "$label is required.";
            }
        };

        $title = $text('activity_title');
        if ($title === '') {
            $errors['activity_title'] = 'Activity title is required.';
        } elseif (mb_strlen($title) > 255) {
            $errors['activity_title'] = 'Activity title must be 255 characters or fewer.';
        }

        $need('activity_description', 'Activity description');
        $need('organization_name', 'Organization name');
        $need('activity_type', 'Activity type');
        $need('venue', 'Venue');
        $need('purpose', 'Purpose');

        foreach (['organization_name' => 'Organization name', 'venue' => 'Venue'] as $key => $label) {
            if (mb_strlen($text($key)) > 255) {
                $errors[$key] = "$label must be 255 characters or fewer.";
            }
        }

        $type = $text('activity_type');
        if ($type !== '' && !in_array($type, self::ACTIVITY_TYPES, true)) {
            $errors['activity_type'] = 'Select a valid activity type.';
        }

        $eventId = (int) ($in['event_id'] ?? 0);
        if ($eventId > 0 && !$this->model->eventExists($eventId)) {
            $errors['event_id'] = 'Selected event does not exist.';
        }

        $date = $text('activity_date');
        if ($date === '') {
            $need('activity_date', 'Activity date');
        } elseif (!$this->validDate($date)) {
            $errors['activity_date'] = 'Enter a valid activity date.';
        } elseif ($strict && $date < date('Y-m-d')) {
            $errors['activity_date'] = 'The activity date cannot be in the past.';
        }

        $times = [];
        foreach (['start_time' => 'Start time', 'end_time' => 'End time'] as $key => $label) {
            $raw = $text($key);
            if ($raw === '') {
                $need($key, $label);
                $times[$key] = null;
            } elseif (($times[$key] = $this->normalizeTime($raw)) === null) {
                $errors[$key] = "$label is not valid.";
            }
        }
        if ($times['start_time'] && $times['end_time'] && $times['end_time'] <= $times['start_time']) {
            $errors['end_time'] = 'End time must be later than the start time.';
        }

        $participants = $text('expected_participants');
        if ($participants === '') {
            $need('expected_participants', 'Expected participants');
        } elseif (!ctype_digit($participants) || (int) $participants < 1 || (int) $participants > 100000) {
            $errors['expected_participants'] = 'Enter a whole number of participants (at least 1).';
        }

        $nullable = fn(string $v): ?string => $v !== '' ? $v : null;

        return [[
            'activity_title'        => $title,
            'activity_description'  => $nullable($text('activity_description')),
            'organization_name'     => $nullable($text('organization_name')),
            'activity_type'         => $nullable($type),
            'event_id'              => $eventId > 0 ? $eventId : null,
            'venue'                 => $nullable($text('venue')),
            'activity_date'         => $nullable($date),
            'start_time'            => $times['start_time'] ?? null,
            'end_time'              => $times['end_time'] ?? null,
            'expected_participants' => $participants !== '' ? (int) $participants : null,
            'purpose'               => $nullable($text('purpose')),
            'special_requirements'  => $nullable($text('special_requirements')),
        ], $errors];
    }

    /* ------------------------------------------------------------------
     * File handling
     * ---------------------------------------------------------------- */

    private function collectFiles(string $key): array
    {
        if (empty($_FILES[$key])) {
            return [];
        }
        $f   = $_FILES[$key];
        $out = [];

        if (is_array($f['name'])) {
            foreach ($f['name'] as $i => $name) {
                if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $out[] = ['name' => $name, 'tmp_name' => $f['tmp_name'][$i], 'size' => $f['size'][$i], 'error' => $f['error'][$i]];
            }
        } elseif ($f['error'] !== UPLOAD_ERR_NO_FILE) {
            $out[] = $f;
        }
        return $out;
    }

    /** @return array [ext, mime, errorOrNull]; the MIME type is read from the file content, never the browser. */
    private function checkUpload(array $file): array
    {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return [null, null, 'The upload failed. Please try again.'];
        }
        if ($file['size'] > self::ATTACH_MAX) {
            return [null, null, 'The file is too large (10 MB maximum).'];
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!isset(self::ATTACH_EXT[$ext])) {
            return [null, null, 'Unsupported file type. Allowed: PDF, DOC, DOCX, JPG, PNG.'];
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, self::ATTACH_EXT[$ext], true)) {
            return [null, null, 'The file content does not match its extension.'];
        }
        return [$ext, $mime, null];
    }

    /** Stores the file under a random name and records it. Cleans up the file if the insert fails. */
    private function storeAndRecord(int $permitId, array $file, string $ext, string $mime): bool
    {
        $relDir = 'uploads/permits/attachments';
        $absDir = $this->rootDir . '/' . $relDir;
        if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            return false;
        }

        // Block direct web access; files are only served through the download action.
        $guard = $absDir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }

        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $absDir . '/' . $stored)) {
            return false;
        }
        $path = $relDir . '/' . $stored;

        try {
            $this->model->addAttachment(
                $permitId, $this->userId, mb_substr(basename($file['name']), 0, 255),
                $stored, $path, $mime, (int) $file['size']
            );
            return true;
        } catch (Throwable $e) {
            error_log('[PermitController] attachment insert failed: ' . $e->getMessage());
            $this->deleteStoredFile($path);
            return false;
        }
    }

    private function deleteStoredFile(string $relativePath): void
    {
        $base = realpath($this->rootDir . '/uploads/permits');
        $real = realpath($this->rootDir . '/' . ltrim($relativePath, '/'));
        if ($base && $real && strpos($real, $base) === 0 && is_file($real)) {
            @unlink($real);
        }
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new PermitController($database->getConnection()))->handle();
}