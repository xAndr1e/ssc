<?php
/**
 * EventController
 *
 * Handles every request for the Event Management module and answers with JSON.
 * Called directly by js/event-management.js:
 *     controllers/EventController.php?action=list|get|meta|download   (GET)
 *     controllers/EventController.php?action=save|status|delete|
 *                                       upload_attachment|delete_attachment  (POST + CSRF)
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * ADAPT-HERE: ROLE_ABILITIES below is a role map. If your project has a granular
 * permission system, replace the body of can() with a call to it.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Event.php';

class EventController
{
    private const ROLE_ABILITIES = [
        'superadmin' => ['view_all', 'create', 'edit', 'publish', 'cancel', 'complete', 'delete', 'delete_any'],
        'admin'      => ['view_all', 'create', 'edit', 'publish', 'cancel', 'complete', 'delete'],
        'staff'      => [],
    ];

    private const POST_ACTIONS = ['save', 'status', 'delete', 'upload_attachment', 'delete_attachment'];

    private const POSTER_EXT  = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const POSTER_MAX  = 3 * 1024 * 1024;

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
    private const ATTACH_MAX = 10 * 1024 * 1024;

    private EventModel $model;
    private int $userId;
    private string $role;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model   = new EventModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = strtolower((string) ($_SESSION['role'] ?? ''));
        $this->rootDir = dirname(__DIR__);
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
                case 'save':              $this->actionSave(); break;
                case 'status':            $this->actionStatus(); break;
                case 'delete':            $this->actionDelete(); break;
                case 'upload_attachment': $this->actionUploadAttachment(); break;
                case 'delete_attachment': $this->actionDeleteAttachment(); break;
                case 'download':          $this->actionDownload(); break;
                default:                  $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (Throwable $e) {
            error_log('[EventController] ' . $e->getMessage());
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
            'create'  => $this->can('create'),
            'edit'    => $this->can('edit'),
            'publish' => $this->can('publish'),
            'view_all' => $this->can('view_all'),
        ];
    }

    /** Actions this user may perform on this event: status rules AND permissions. */
    private function actionsFor(array $event): array
    {
        $actions = ['view'];
        foreach ($this->model->statusActions((string) $event['event_status']) as $a) {
            if (!$this->can($a)) {
                continue;
            }
            if ($a === 'delete' && !$this->can('delete_any') && (int) $event['created_by'] !== $this->userId) {
                continue;
            }
            $actions[] = $a;
        }
        return $actions;
    }

    private function assertCanSee(array $event): void
    {
        if (!$this->can('view_all') && $event['event_status'] !== 'published') {
            $this->respond(false, 'Event not found.', [], 404);
        }
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->respond(true, 'OK', [
            'categories'  => $this->model->getCategories(),
            'terms'       => $this->model->getTerms(),
            'officers'    => $this->can('edit') || $this->can('create') ? $this->model->getOfficers() : [],
            'permissions' => $this->permissions(),
        ]);
    }

    private function actionList(): void
    {
        $filters = [
            'search'      => $_GET['search'] ?? '',
            'status'      => $_GET['status'] ?? '',
            'category_id' => $_GET['category_id'] ?? '',
            'term_id'     => $_GET['term_id'] ?? '',
            'date_filter' => $_GET['date_filter'] ?? '',
            'date_from'   => $this->validDate($_GET['date_from'] ?? '') ? $_GET['date_from'] : '',
            'date_to'     => $this->validDate($_GET['date_to'] ?? '') ? $_GET['date_to'] : '',
        ];
        $page        = max(1, (int) ($_GET['page'] ?? 1));
        $perPage     = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));
        $publishedOnly = !$this->can('view_all');

        $result = $this->model->listEvents($filters, $page, $perPage, $publishedOnly);
        foreach ($result['events'] as &$event) {
            $event['actions'] = $this->actionsFor($event);
        }
        unset($event);

        $count = count($result['events']);
        $result['from']  = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']    = $count ? $result['from'] + $count - 1 : 0;
        $result['stats'] = $this->model->getStats($publishedOnly);

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $event = $this->model->getEvent((int) ($_GET['id'] ?? 0));
        if (!$event) {
            $this->respond(false, 'Event not found.', [], 404);
        }
        $this->assertCanSee($event);

        $event['actions'] = $this->actionsFor($event);
        $this->respond(true, 'OK', ['event' => $event]);
    }

    /** Streams an attachment after checking that the user may see its event. */
    private function actionDownload(): void
    {
        $att = $this->model->getAttachment((int) ($_GET['id'] ?? 0));
        if (!$att) {
            $this->respond(false, 'File not found.', [], 404);
        }
        if (!$this->can('view_all') && $att['event_status'] !== 'published') {
            $this->respond(false, 'File not found.', [], 404);
        }

        $full = $this->rootDir . '/' . ltrim($att['file_path'], '/');
        $base = realpath($this->rootDir . '/uploads/events');
        $real = realpath($full);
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
        $id     = (int) ($_POST['event_id'] ?? 0);
        $intent = (string) ($_POST['intent'] ?? 'draft');
        if (!in_array($intent, ['draft', 'publish', 'update'], true)) {
            $this->respond(false, 'Invalid request.', [], 400);
        }

        $existing = null;
        if ($id > 0) {
            $existing = $this->model->getEvent($id);
            if (!$existing) {
                $this->respond(false, 'Event not found.', [], 404);
            }
            if (!$this->can('edit')) {
                $this->respond(false, 'You do not have permission to edit events.', [], 403);
            }
            if (!in_array($existing['event_status'], ['draft', 'published'], true)) {
                $this->respond(false, 'Completed or cancelled events can no longer be edited.');
            }
        } elseif (!$this->can('create')) {
            $this->respond(false, 'You do not have permission to create events.', [], 403);
        }

        if ($intent === 'publish' && !$this->can('publish')) {
            $this->respond(false, 'You do not have permission to publish events.', [], 403);
        }

        [$clean, $organizers, $schedules, $errors] = $this->validateEventInput($_POST);

        $posterPath = null;
        if (!$errors) {
            [$posterPath, $posterError] = $this->handlePosterUpload();
            if ($posterError) {
                $errors['poster'] = $posterError;
            }
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $clean['poster_path'] = $posterPath;
        $target = $intent === 'publish' ? 'published' : 'draft';

        try {
            $savedId = $this->model->saveEvent($id > 0 ? $id : null, $clean, $organizers, $schedules, $this->userId, $target);
        } catch (Throwable $e) {
            if ($posterPath) {
                $this->deleteStoredFile($posterPath);
            }
            error_log('[EventController] save: ' . $e->getMessage());
            $this->respond(false, 'The event could not be saved.', [], 500);
        }

        if ($posterPath && $existing && !empty($existing['poster_path'])) {
            $this->deleteStoredFile($existing['poster_path']);
        }

        $label = $id > 0
            ? ($intent === 'publish' ? 'Event updated and published.' : 'Event updated.')
            : ($intent === 'publish' ? 'Event published.' : 'Event saved as draft.');

        $this->respond(true, $label, ['event_id' => $savedId]);
    }

    private function actionStatus(): void
    {
        $id = (int) ($_POST['event_id'] ?? 0);
        $do = (string) ($_POST['do'] ?? '');

        if (!in_array($do, ['publish', 'cancel', 'complete'], true)) {
            $this->respond(false, 'Invalid request.', [], 400);
        }
        if (!$this->can($do)) {
            $this->respond(false, 'You do not have permission to do that.', [], 403);
        }

        [$ok, $message] = $this->model->applyTransition($id, $do, $this->userId);
        $this->respond($ok, $message);
    }

    private function actionDelete(): void
    {
        if (!$this->can('delete')) {
            $this->respond(false, 'You do not have permission to delete events.', [], 403);
        }

        $id    = (int) ($_POST['event_id'] ?? 0);
        $owner = $this->can('delete_any') ? null : $this->userId;

        [$ok, $message, $files] = $this->model->deleteDraft($id, $owner);
        if ($ok) {
            foreach ($files as $path) {
                $this->deleteStoredFile($path);
            }
        }
        $this->respond($ok, $message);
    }

    private function actionUploadAttachment(): void
    {
        if (!$this->can('edit')) {
            $this->respond(false, 'You do not have permission to manage attachments.', [], 403);
        }

        $eventId = (int) ($_POST['event_id'] ?? 0);
        $event   = $this->model->getEvent($eventId);
        if (!$event) {
            $this->respond(false, 'Event not found.', [], 404);
        }

        $file = $_FILES['attachment'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $this->respond(false, 'Please choose a file to upload.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $this->respond(false, 'The upload failed. Please try again.');
        }
        if ($file['size'] > self::ATTACH_MAX) {
            $this->respond(false, 'The file is too large (10 MB maximum).');
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!isset(self::ATTACH_EXT[$ext])) {
            $this->respond(false, 'Unsupported file type. Allowed: PDF, Word, Excel, PowerPoint, JPG, PNG.');
        }
        $mime = $this->detectMime($file['tmp_name']);
        if (!in_array($mime, self::ATTACH_EXT[$ext], true)) {
            $this->respond(false, 'The file content does not match its extension.');
        }

        $stored = $this->storeUpload($file['tmp_name'], 'attachments', $ext);
        if (!$stored) {
            $this->respond(false, 'The file could not be stored.', [], 500);
        }

        $originalName = mb_substr(basename($file['name']), 0, 255);
        try {
            $row = $this->model->addAttachment($eventId, $originalName, $stored, $mime, $this->userId);
        } catch (Throwable $e) {
            $this->deleteStoredFile($stored);
            throw $e;
        }

        $this->respond(true, 'Attachment uploaded.', ['attachment' => $row]);
    }

    private function actionDeleteAttachment(): void
    {
        if (!$this->can('edit')) {
            $this->respond(false, 'You do not have permission to manage attachments.', [], 403);
        }

        $path = $this->model->deleteAttachment((int) ($_POST['attachment_id'] ?? 0));
        if ($path === null) {
            $this->respond(false, 'Attachment not found.', [], 404);
        }
        $this->deleteStoredFile($path);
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

    /** @return array [cleanFields, organizers, schedules, errors] */
    private function validateEventInput(array $in): array
    {
        $errors = [];
        $text   = fn(string $k): string => trim((string) ($in[$k] ?? ''));

        $title = $text('event_title');
        if ($title === '') {
            $errors['event_title'] = 'Event title is required.';
        } elseif (mb_strlen($title) > 255) {
            $errors['event_title'] = 'Event title must be 255 characters or fewer.';
        }

        $description = $text('event_description');
        if ($description === '') {
            $errors['event_description'] = 'Event description is required.';
        }

        $venue = $text('venue');
        if ($venue === '') {
            $errors['venue'] = 'Venue is required.';
        } elseif (mb_strlen($venue) > 255) {
            $errors['venue'] = 'Venue must be 255 characters or fewer.';
        }

        $categoryId = (int) ($in['category_id'] ?? 0);
        if ($categoryId <= 0) {
            $errors['category_id'] = 'Event category is required.';
        } elseif (!$this->model->categoryExists($categoryId)) {
            $errors['category_id'] = 'Selected category is not available.';
        }

        $termId = (int) ($in['term_id'] ?? 0);
        if ($termId <= 0) {
            $errors['term_id'] = 'Academic term is required.';
        } elseif (!$this->model->termExists($termId)) {
            $errors['term_id'] = 'Selected academic term does not exist.';
        }

        $startDate = $text('start_date');
        $endDate   = $text('end_date');
        $startTime = $this->normalizeTime($text('start_time'));
        $endTime   = $this->normalizeTime($text('end_time'));

        if (!$this->validDate($startDate)) {
            $errors['start_date'] = 'A valid start date is required.';
        }
        if (!$this->validDate($endDate)) {
            $errors['end_date'] = 'A valid end date is required.';
        }
        if ($startTime === null) {
            $errors['start_time'] = 'A valid start time is required.';
        }
        if ($endTime === null) {
            $errors['end_time'] = 'A valid end time is required.';
        }

        $startTs = null;
        if ($startTime !== null && $this->validDate($startDate)) {
            $startTs = strtotime("$startDate $startTime");
        }
        if ($startTs !== null && $endTime !== null && $this->validDate($endDate)) {
            if (strtotime("$endDate $endTime") < $startTs) {
                $errors['end_date'] = 'End date and time cannot be earlier than the start.';
            }
        }

        $max = null;
        $maxRaw = $text('max_participants');
        if ($maxRaw !== '') {
            if (!ctype_digit($maxRaw) || (int) $maxRaw < 1 || (int) $maxRaw > 1000000) {
                $errors['max_participants'] = 'Maximum participants must be a positive whole number.';
            } else {
                $max = (int) $maxRaw;
            }
        }

        $deadline = null;
        $deadlineRaw = $text('registration_deadline');
        if ($deadlineRaw !== '') {
            $dl = DateTime::createFromFormat('Y-m-d\TH:i', $deadlineRaw)
                ?: DateTime::createFromFormat('Y-m-d H:i:s', $deadlineRaw);
            if (!$dl) {
                $errors['registration_deadline'] = 'Registration deadline is not a valid date and time.';
            } elseif ($startTs !== null && $dl->getTimestamp() > $startTs) {
                $errors['registration_deadline'] = 'Registration deadline cannot be after the event starts.';
            } else {
                $deadline = $dl->format('Y-m-d H:i:s');
            }
        }

        $notes = $text('additional_notes');

        $organizers = $this->parseOrganizers($in['organizers'] ?? '[]', $errors);
        $schedules  = $this->parseSchedules($in['schedules'] ?? '[]', $errors);

        $clean = [
            'event_title'           => $title,
            'event_description'     => $description,
            'category_id'           => $categoryId,
            'term_id'               => $termId,
            'venue'                 => $venue,
            'start_date'            => $startDate,
            'start_time'            => $startTime,
            'end_date'              => $endDate,
            'end_time'              => $endTime,
            'max_participants'      => $max,
            'registration_deadline' => $deadline,
            'additional_notes'      => $notes !== '' ? $notes : null,
        ];

        return [$clean, $organizers, $schedules, $errors];
    }

    private function parseOrganizers($raw, array &$errors): array
    {
        $list = json_decode((string) $raw, true);
        if (!is_array($list)) {
            $errors['organizers'] = 'Organizer data is invalid.';
            return [];
        }

        $result = [];
        foreach ($list as $item) {
            $officerId = (int) ($item['officer_id'] ?? 0);
            if ($officerId <= 0 || isset($result[$officerId])) {
                continue;
            }
            $role = trim((string) ($item['assignment_role'] ?? ''));
            $result[$officerId] = [
                'officer_id'      => $officerId,
                'assignment_role' => $role !== '' ? mb_substr($role, 0, 100) : null,
            ];
        }

        if ($result && $this->model->countExistingOfficers(array_keys($result)) !== count($result)) {
            $errors['organizers'] = 'One or more selected officers do not exist.';
        }
        return array_values($result);
    }

    private function parseSchedules($raw, array &$errors): array
    {
        $list = json_decode((string) $raw, true);
        if (!is_array($list)) {
            $errors['schedules'] = 'Schedule data is invalid.';
            return [];
        }

        $result = [];
        foreach ($list as $i => $item) {
            $row   = $i + 1;
            $title = trim((string) ($item['activity_title'] ?? ''));
            $start = $this->normalizeTime(trim((string) ($item['start_time'] ?? '')));
            $end   = $this->normalizeTime(trim((string) ($item['end_time'] ?? '')));

            if ($title === '' || mb_strlen($title) > 255) {
                $errors['schedules'] = "Schedule item $row needs a title (255 characters or fewer).";
                break;
            }
            if ($start === null || $end === null) {
                $errors['schedules'] = "Schedule item $row needs a valid start and end time.";
                break;
            }
            if ($end < $start) {
                $errors['schedules'] = "Schedule item $row ends before it starts.";
                break;
            }

            $desc   = trim((string) ($item['activity_description'] ?? ''));
            $person = trim((string) ($item['assigned_person'] ?? ''));
            $result[] = [
                'activity_title'       => $title,
                'activity_description' => $desc !== '' ? $desc : null,
                'start_time'           => $start,
                'end_time'             => $end,
                'assigned_person'      => $person !== '' ? mb_substr($person, 0, 150) : null,
            ];
        }
        return $result;
    }

    /* ------------------------------------------------------------------
     * File handling
     * ---------------------------------------------------------------- */

    private function detectMime(string $tmpPath): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        return (string) $finfo->file($tmpPath);
    }

    /** @return array [relativePathOrNull, errorOrNull] */
    private function handlePosterUpload(): array
    {
        $file = $_FILES['poster'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return [null, null];
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return [null, 'The poster upload failed. Please try again.'];
        }
        if ($file['size'] > self::POSTER_MAX) {
            return [null, 'The poster must be 3 MB or smaller.'];
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!isset(self::POSTER_EXT[$ext])) {
            return [null, 'The poster must be a JPG, PNG or WEBP image.'];
        }
        if ($this->detectMime($file['tmp_name']) !== self::POSTER_EXT[$ext] || @getimagesize($file['tmp_name']) === false) {
            return [null, 'The poster is not a valid image file.'];
        }

        $stored = $this->storeUpload($file['tmp_name'], 'posters', $ext);
        return $stored ? [$stored, null] : [null, 'The poster could not be stored.'];
    }

    /** Moves an upload to uploads/events/<folder>/ under a random name. Returns the relative path. */
    private function storeUpload(string $tmpPath, string $folder, string $ext): ?string
    {
        $relDir = 'uploads/events/' . $folder;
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
        $base = realpath($this->rootDir . '/uploads/events');
        $real = realpath($this->rootDir . '/' . ltrim($relativePath, '/'));
        if ($base && $real && strpos($real, $base) === 0 && is_file($real)) {
            @unlink($real);
        }
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new EventController($database->getConnection()))->handle();
}