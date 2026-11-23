<?php
/**
 * TaskController
 *
 * Handles every request for the Task Management module and answers with JSON.
 * Called directly by js/task-management.js:
 *     controllers/TaskController.php?action=meta|list|get|download                (GET)
 *     controllers/TaskController.php?action=save|status|priority|assignment|delete|
 *                                      comment|upload_attachment|delete_attachment (POST + CSRF)
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * ADAPT-HERE: ROLE_ABILITIES is a role map, the same approach as EventController.
 * If you later add a granular permission system, replace the body of can().
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Task.php';

class TaskController
{
    private const ROLE_ABILITIES = [
        'superadmin' => [
            'view_all', 'create', 'edit', 'assign', 'status', 'delete',
            'comment', 'attach', 'manage_attachments',
            'update_any_assignment', 'update_own_assignment',
        ],
        'admin' => [
            'view_all', 'create', 'edit', 'assign', 'status',
            'comment', 'attach', 'manage_attachments',
            'update_any_assignment', 'update_own_assignment',
        ],
        'staff' => ['comment', 'attach', 'update_own_assignment'],
    ];

    private const POST_ACTIONS = [
        'save', 'status', 'priority', 'assignment', 'delete',
        'comment', 'upload_attachment', 'delete_attachment',
    ];

    private const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    private const ATTACH_EXT = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
    ];
    private const ATTACH_MAX      = 10 * 1024 * 1024;
    private const ATTACH_PER_SAVE = 5;

    private TaskModel $model;
    private int $userId;
    private string $role;
    private ?int $officerId = null;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model   = new TaskModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->rootDir = dirname(__DIR__);

        if ($this->userId > 0) {
            $this->officerId = $this->model->getOfficerIdForUser($this->userId);
        }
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
                case 'download':          $this->actionDownload(); break;
                case 'save':              $this->actionSave(); break;
                case 'status':            $this->actionStatus(); break;
                case 'priority':          $this->actionPriority(); break;
                case 'assignment':        $this->actionAssignment(); break;
                case 'delete':            $this->actionDelete(); break;
                case 'comment':           $this->actionComment(); break;
                case 'upload_attachment': $this->actionUploadAttachment(); break;
                case 'delete_attachment': $this->actionDeleteAttachment(); break;
                default:                  $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (Throwable $e) {
            error_log('[TaskController] ' . $e->getMessage());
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

    /** Which tasks this user may see: everything, or only tasks assigned to their officer record. */
    private function scope(): array
    {
        return [
            'all'        => $this->can('view_all'),
            'officer_id' => $this->officerId,
            'user_id'    => $this->userId,
        ];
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

    private function permissions(): array
    {
        return [
            'create'   => $this->can('create'),
            'edit'     => $this->can('edit'),
            'assign'   => $this->can('assign'),
            'view_all' => $this->can('view_all'),
        ];
    }

    private function isOpen(string $status): bool
    {
        return in_array($status, ['pending', 'in_progress'], true);
    }

    /** Row actions: current status rules AND this user's permissions. */
    private function actionsFor(array $task): array
    {
        $status  = (string) $task['task_status'];
        $actions = ['view'];

        if ($this->can('edit') && $this->isOpen($status)) {
            $actions[] = 'edit';
            $actions[] = 'priority';
        }
        if ($this->can('status')) {
            foreach ($this->model->statusActions($status) as $a) {
                $actions[] = $a;
            }
        }
        if ($this->can('delete') && in_array($status, ['pending', 'cancelled'], true)) {
            $actions[] = 'delete';
        }
        return $actions;
    }

    /** Fetches a task this user may see, or answers 404. */
    private function requireTask(int $id): array
    {
        $task = $this->model->getTask($id, $this->scope());
        if (!$task) {
            $this->respond(false, 'Task not found.', [], 404);
        }
        return $task;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $canEdit = $this->can('create') || $this->can('edit');
        $this->respond(true, 'OK', [
            'categories'  => $this->model->getCategories(),
            'terms'       => $this->model->getTerms(),
            'officers'    => $canEdit ? $this->model->getOfficers() : [],
            'permissions' => $this->permissions(),
            'me'          => ['user_id' => $this->userId, 'officer_id' => $this->officerId, 'role' => $this->role],
        ]);
    }

    private function actionList(): void
    {
        $filters = [
            'search'      => $_GET['search'] ?? '',
            'status'      => $_GET['status'] ?? '',
            'priority'    => $_GET['priority'] ?? '',
            'category_id' => $_GET['category_id'] ?? '',
            'term_id'     => $_GET['term_id'] ?? '',
            'assignment'  => $_GET['assignment'] ?? '',
            'date_filter' => $_GET['date_filter'] ?? '',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));

        $result = $this->model->listTasks($filters, $page, $perPage, $this->scope());
        foreach ($result['tasks'] as &$task) {
            $task['actions'] = $this->actionsFor($task);
        }
        unset($task);

        $count = count($result['tasks']);
        $result['from']  = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']    = $count ? $result['from'] + $count - 1 : 0;
        $result['stats'] = $this->model->getStats($this->scope());

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $task = $this->requireTask((int) ($_GET['id'] ?? 0));
        $open = $this->isOpen($task['task_status']);

        foreach ($task['attachments'] as &$att) {
            $att['can_delete'] = $this->can('manage_attachments') || (int) $att['uploaded_by'] === $this->userId;
        }
        unset($att);

        $task['actions'] = $this->actionsFor($task);

        $this->respond(true, 'OK', [
            'task' => $task,
            'can'  => [
                'edit'           => $this->can('edit') && $open,
                'comment'        => $this->can('comment'),
                'attach'         => $this->can('attach') && $open,
                'update_any'     => $this->can('update_any_assignment') && $open,
                'update_own'     => $this->can('update_own_assignment') && $open,
                'my_officer_id'  => $this->officerId,
            ],
        ]);
    }

    /** Streams an attachment after checking the user may see its task. */
    private function actionDownload(): void
    {
        $att = $this->model->getAttachment((int) ($_GET['id'] ?? 0));
        if (!$att || !$this->model->isVisible((int) $att['task_id'], $this->scope())) {
            $this->respond(false, 'File not found.', [], 404);
        }

        $base = realpath($this->rootDir . '/uploads/tasks');
        $real = realpath($this->rootDir . '/' . ltrim($att['file_path'], '/'));
        if (!$real || !$base || strpos($real, $base) !== 0 || !is_file($real)) {
            $this->respond(false, 'File not found.', [], 404);
        }

        $safeName = preg_replace('/[^\w.\- ]+/u', '_', $att['file_name']);
        header('Content-Type: ' . $att['file_type']);
        header('Content-Length: ' . filesize($real));
        header("Content-Disposition: attachment; filename=\"$safeName\"; filename*=UTF-8''" . rawurlencode($att['file_name']));
        header('X-Content-Type-Options: nosniff');
        readfile($real);
        exit;
    }

    /* ------------------------------------------------------------------
     * Write actions
     * ---------------------------------------------------------------- */

    private function actionSave(): void
    {
        $id = (int) ($_POST['task_id'] ?? 0);

        if ($id > 0) {
            if (!$this->can('edit')) {
                $this->respond(false, 'You do not have permission to edit tasks.', [], 403);
            }
            $existing = $this->requireTask($id);
            if (!$this->isOpen($existing['task_status'])) {
                $this->respond(false, 'Completed or cancelled tasks cannot be edited. Reopen or restore the task first.');
            }
        } elseif (!$this->can('create')) {
            $this->respond(false, 'You do not have permission to create tasks.', [], 403);
        }

        [$clean, $assignments, $errors] = $this->validateTaskInput($_POST);

        $uploads = [];
        $files   = $this->collectFiles('attachments');
        if (count($files) > self::ATTACH_PER_SAVE) {
            $errors['attachments'] = 'You can attach up to ' . self::ATTACH_PER_SAVE . ' files at a time.';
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
            $savedId = $this->model->saveTask($id > 0 ? $id : null, $clean, $assignments, $this->userId);
        } catch (RuntimeException $e) {
            $this->respond(false, $e->getMessage());
        }

        $failed = 0;
        foreach ($uploads as $u) {
            $stored = $this->storeUpload($u['file']['tmp_name'], $u['ext']);
            if (!$stored) {
                $failed++;
                continue;
            }
            try {
                $this->model->addAttachment($savedId, mb_substr(basename($u['file']['name']), 0, 255), $stored, $u['mime'], $this->userId);
            } catch (Throwable $e) {
                $this->deleteStoredFile($stored);
                $failed++;
            }
        }

        $message = $id > 0 ? 'Task updated.' : 'Task created.';
        if ($failed > 0) {
            $message .= " $failed attachment(s) could not be uploaded.";
        }
        $this->respond(true, $message, ['task_id' => $savedId]);
    }

    private function actionStatus(): void
    {
        $id = (int) ($_POST['task_id'] ?? 0);
        $do = (string) ($_POST['do'] ?? '');

        if (!$this->can('status')) {
            $this->respond(false, 'You do not have permission to change task status.', [], 403);
        }
        $this->requireTask($id);

        [$ok, $message] = $this->model->applyTransition($id, $do, $this->userId);
        $this->respond($ok, $message);
    }

    private function actionPriority(): void
    {
        $id = (int) ($_POST['task_id'] ?? 0);
        if (!$this->can('edit')) {
            $this->respond(false, 'You do not have permission to change priority.', [], 403);
        }
        $this->requireTask($id);

        [$ok, $message] = $this->model->changePriority($id, (string) ($_POST['priority'] ?? ''), $this->userId);
        $this->respond($ok, $message);
    }

    /** Updates one officer's assignment status. Staff can only touch their own. */
    private function actionAssignment(): void
    {
        $taskId    = (int) ($_POST['task_id'] ?? 0);
        $officerId = (int) ($_POST['officer_id'] ?? 0);
        $status    = (string) ($_POST['status'] ?? '');

        $this->requireTask($taskId);

        $isOwn = $this->officerId !== null && $officerId === $this->officerId;
        if (!($this->can('update_any_assignment') || ($isOwn && $this->can('update_own_assignment')))) {
            $this->respond(false, 'You can only update your own assignment.', [], 403);
        }

        [$ok, $message] = $this->model->updateAssignmentStatus($taskId, $officerId, $status, $this->userId);
        $this->respond($ok, $message);
    }

    private function actionDelete(): void
    {
        if (!$this->can('delete')) {
            $this->respond(false, 'You do not have permission to delete tasks.', [], 403);
        }

        [$ok, $message, $files] = $this->model->deleteTask((int) ($_POST['task_id'] ?? 0));
        if ($ok) {
            foreach ($files as $path) {
                $this->deleteStoredFile($path);
            }
        }
        $this->respond($ok, $message);
    }

    private function actionComment(): void
    {
        if (!$this->can('comment')) {
            $this->respond(false, 'You do not have permission to comment.', [], 403);
        }
        $task = $this->requireTask((int) ($_POST['task_id'] ?? 0));

        $content = trim((string) ($_POST['comment'] ?? ''));
        if ($content === '') {
            $this->respond(false, 'Please write a comment first.');
        }
        if (mb_strlen($content) > 2000) {
            $this->respond(false, 'Comments are limited to 2000 characters.');
        }

        $comment = $this->model->addComment((int) $task['task_id'], $this->userId, $content);
        $this->respond(true, 'Comment added.', ['comment' => $comment]);
    }

    private function actionUploadAttachment(): void
    {
        if (!$this->can('attach')) {
            $this->respond(false, 'You do not have permission to upload files.', [], 403);
        }
        $task = $this->requireTask((int) ($_POST['task_id'] ?? 0));
        if (!$this->isOpen($task['task_status'])) {
            $this->respond(false, 'Files can only be added to pending or in-progress tasks.');
        }

        $file = $_FILES['attachment'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $this->respond(false, 'Please choose a file to upload.');
        }
        [$ext, $mime, $error] = $this->checkUpload($file);
        if ($error) {
            $this->respond(false, $error);
        }

        $stored = $this->storeUpload($file['tmp_name'], $ext);
        if (!$stored) {
            $this->respond(false, 'The file could not be stored.', [], 500);
        }

        try {
            $this->model->addAttachment((int) $task['task_id'], mb_substr(basename($file['name']), 0, 255), $stored, $mime, $this->userId);
        } catch (Throwable $e) {
            $this->deleteStoredFile($stored);
            throw $e;
        }
        $this->respond(true, 'Attachment uploaded.');
    }

    private function actionDeleteAttachment(): void
    {
        $att = $this->model->getAttachment((int) ($_POST['attachment_id'] ?? 0));
        if (!$att || !$this->model->isVisible((int) $att['task_id'], $this->scope())) {
            $this->respond(false, 'Attachment not found.', [], 404);
        }
        if (!$this->can('manage_attachments') && (int) $att['uploaded_by'] !== $this->userId) {
            $this->respond(false, 'You can only remove files that you uploaded.', [], 403);
        }

        $path = $this->model->deleteAttachment((int) $att['attachment_id']);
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
        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m)) {
            return null;
        }
        if ((int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
    }

    /** @return array [cleanFields, assignments, errors] */
    private function validateTaskInput(array $in): array
    {
        $errors = [];
        $text   = fn(string $k): string => trim((string) ($in[$k] ?? ''));

        $title = $text('task_title');
        if ($title === '') {
            $errors['task_title'] = 'Task title is required.';
        } elseif (mb_strlen($title) > 255) {
            $errors['task_title'] = 'Task title must be 255 characters or fewer.';
        }

        $description = $text('task_description');
        if ($description === '') {
            $errors['task_description'] = 'Task description is required.';
        }

        $categoryId = (int) ($in['category_id'] ?? 0);
        if ($categoryId <= 0) {
            $errors['category_id'] = 'Task category is required.';
        } elseif (!$this->model->categoryExists($categoryId)) {
            $errors['category_id'] = 'Selected category is not available.';
        }

        $termId = (int) ($in['term_id'] ?? 0);
        if ($termId <= 0) {
            $errors['term_id'] = 'Academic term is required.';
        } elseif (!$this->model->termExists($termId)) {
            $errors['term_id'] = 'Selected academic term does not exist.';
        }

        $priority = $text('priority');
        if (!in_array($priority, self::PRIORITIES, true)) {
            $errors['priority'] = 'Priority level is required.';
        }

        $startDate = $text('start_date');
        $dueDate   = $text('due_date');
        if (!$this->validDate($startDate)) {
            $errors['start_date'] = 'A valid start date is required.';
        }
        if (!$this->validDate($dueDate)) {
            $errors['due_date'] = 'A valid due date is required.';
        } elseif ($this->validDate($startDate) && $dueDate < $startDate) {
            $errors['due_date'] = 'Due date cannot be earlier than the start date.';
        }

        $dueTime    = null;
        $dueTimeRaw = $text('due_time');
        if ($dueTimeRaw !== '') {
            $dueTime = $this->normalizeTime($dueTimeRaw);
            if ($dueTime === null) {
                $errors['due_time'] = 'Due time is not valid.';
            }
        }

        $instructions = $text('task_instructions');

        $assignments = $this->parseAssignments($in['officers'] ?? '[]', $errors);
        $unassigned  = ($in['unassigned'] ?? '0') === '1';
        if (!$assignments && !$unassigned && !isset($errors['officers'])) {
            $errors['officers'] = 'Select at least one officer, or choose "Leave unassigned".';
        }
        if ($unassigned) {
            $assignments = [];
        }

        $clean = [
            'task_title'        => $title,
            'task_description'  => $description,
            'task_instructions' => $instructions !== '' ? $instructions : null,
            'category_id'       => $categoryId,
            'term_id'           => $termId,
            'priority'          => $priority,
            'start_date'        => $startDate,
            'due_date'          => $dueDate,
            'due_time'          => $dueTime,
        ];

        return [$clean, $assignments, $errors];
    }

    private function parseAssignments($raw, array &$errors): array
    {
        $list = json_decode((string) $raw, true);
        if (!is_array($list)) {
            $errors['officers'] = 'Officer data is invalid.';
            return [];
        }

        $result = [];
        foreach ($list as $item) {
            $officerId = (int) ($item['officer_id'] ?? 0);
            if ($officerId <= 0 || isset($result[$officerId])) {
                continue;
            }
            $remarks = trim((string) ($item['assignment_remarks'] ?? ''));
            $result[$officerId] = [
                'officer_id'         => $officerId,
                'assignment_remarks' => $remarks !== '' ? mb_substr($remarks, 0, 500) : null,
            ];
        }

        if ($result && $this->model->countActiveOfficers(array_keys($result)) !== count($result)) {
            $errors['officers'] = 'One or more selected officers do not exist or are inactive.';
        }
        return array_values($result);
    }

    /* ------------------------------------------------------------------
     * File handling
     * ---------------------------------------------------------------- */

    /** Normalises $_FILES[$key] (single or multiple) into a flat list, skipping empty slots. */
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
                $out[] = [
                    'name'     => $name,
                    'tmp_name' => $f['tmp_name'][$i],
                    'size'     => $f['size'][$i],
                    'error'    => $f['error'][$i],
                ];
            }
        } elseif ($f['error'] !== UPLOAD_ERR_NO_FILE) {
            $out[] = $f;
        }
        return $out;
    }

    /** @return array [ext, mime, errorOrNull] */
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
            return [null, null, 'Unsupported file type. Allowed: PDF, Word, Excel, PowerPoint, JPG, PNG.'];
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, self::ATTACH_EXT[$ext], true)) {
            return [null, null, 'The file content does not match its extension.'];
        }
        return [$ext, $mime, null];
    }

    /** Moves an upload to uploads/tasks/attachments/ under a random name. Returns the relative path. */
    private function storeUpload(string $tmpPath, string $ext): ?string
    {
        $relDir = 'uploads/tasks/attachments';
        $absDir = $this->rootDir . '/' . $relDir;
        if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            return null;
        }

        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmpPath, $absDir . '/' . $name)) {
            return null;
        }
        return $relDir . '/' . $name;
    }

    private function deleteStoredFile(string $relativePath): void
    {
        $base = realpath($this->rootDir . '/uploads/tasks');
        $real = realpath($this->rootDir . '/' . ltrim($relativePath, '/'));
        if ($base && $real && strpos($real, $base) === 0 && is_file($real)) {
            @unlink($real);
        }
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new TaskController($database->getConnection()))->handle();
}