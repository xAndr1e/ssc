<?php
/**
 * ConcernController
 *
 * Handles every request for the Student Concern & Grievance Ticketing module.
 *     controllers/ConcernController.php?action=meta|list|get                          (GET, JSON)
 *     controllers/ConcernController.php?action=download&id=<attachment_id>            (GET, file stream)
 *     controllers/ConcernController.php?action=create|reply|internal_note|assign|
 *         priority|status|resolve|close|reopen|request_reopen                         (POST + CSRF, JSON)
 *
 * Response format (same as DocumentController): {success, message, data, errors}.
 * Status codes: 401 not signed in, 403 not allowed, 404 not found OR not visible to you,
 * 405 wrong method, 409 workflow conflict, 413 upload too large, 419 bad CSRF token,
 * 422 validation, 500 unexpected error (details go to the PHP error log only).
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * Who is who (every ticket is checked per request, nothing is trusted from the browser)
 *   requester : the user who filed the ticket. Any signed-in user can file tickets.
 *   personnel : superadmin; an admin who is not the requester; or the assigned staff member
 *               (who is not the requester). Only personnel see internal notes.
 *   level     : 'super', 'admin' or 'staff' (assignee). Decides which status changes are allowed.
 *
 * ADAPT-HERE
 *   - Storage: files go to <project>/uploads/concerns/attachments unless CONCERN_STORAGE_PATH
 *     is defined with an absolute path OUTSIDE the web root (safer). The default folder is
 *     locked with a deny-all .htaccess; downloads always go through the "download" action.
 *   - CONCERN_MAX_FILE_SIZE (bytes) defaults to 5 MB per file, capped by PHP's own limits.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Concern.php';

class ConcernController
{
    private const ROLES = ['superadmin', 'admin', 'staff'];

    private const POST_ACTIONS = [
        'create', 'reply', 'internal_note', 'assign', 'priority',
        'status', 'resolve', 'close', 'reopen', 'request_reopen',
    ];

    /** Extensions and the MIME types accepted for each (checked against the file content). */
    private const ALLOWED = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    ];

    /** Types the browser may display inline (?inline=1), with the Content-Type we send. */
    private const PREVIEWABLE = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
    ];

    private const MAX_FILES         = 5;
    private const DEFAULT_MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_TEXT          = 5000;

    private ConcernModel $model;
    private int $userId;
    private string $role;
    private bool $isSuper;
    private bool $isAdmin;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model   = new ConcernModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->isSuper = $this->role === 'superadmin';
        $this->isAdmin = $this->isSuper || $this->role === 'admin';
        $this->rootDir = dirname(__DIR__);
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

        try {
            if ($this->userId <= 0 || !in_array($this->role, self::ROLES, true)) {
                $this->respond(false, 'Authentication required.', [], 401);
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
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $this->respond(false, 'The upload is larger than the server allows. Try fewer or smaller files.', [], 413);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':           $this->actionMeta(); break;
                case 'list':           $this->actionList(); break;
                case 'get':            $this->actionGet(); break;
                case 'download':       $this->actionDownload(); break;
                case 'create':         $this->actionCreate(); break;
                case 'reply':          $this->actionMessage(false); break;
                case 'internal_note':  $this->actionMessage(true); break;
                case 'assign':         $this->actionAssign(); break;
                case 'priority':       $this->actionPriority(); break;
                case 'status':         $this->actionTransition('status'); break;
                case 'resolve':        $this->actionTransition('resolved'); break;
                case 'close':          $this->actionTransition('closed'); break;
                case 'reopen':         $this->actionTransition('reopened'); break;
                case 'request_reopen': $this->actionRequestReopen(); break;
                default:               $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (ConcernException $e) {
            $this->respond(false, $e->getMessage(), [], in_array($e->getCode(), [404, 409, 422], true) ? $e->getCode() : 409);
        } catch (Throwable $e) {
            error_log('[ConcernController] ' . $e->getMessage());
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

    /** How the signed-in user relates to one ticket. Call only with a ticket the user may see. */
    private function access(array $t): array
    {
        $isRequester = (int) $t['requester_id'] === $this->userId;
        $isAssignee  = $t['assigned_to'] !== null && (int) $t['assigned_to'] === $this->userId;
        $personnel   = $this->isSuper || (!$isRequester && ($this->isAdmin || $isAssignee));

        $level = null;
        if ($personnel) {
            $level = $this->isSuper ? 'super' : ($this->isAdmin ? 'admin' : 'staff');
        }
        return ['requester' => $isRequester, 'assignee' => $isAssignee, 'personnel' => $personnel, 'level' => $level];
    }

    /** What the signed-in user may do with this ticket right now. */
    private function capabilities(array $t, bool $reopenPending): array
    {
        $a      = $this->access($t);
        $status = (string) $t['status'];
        $closed = $status === 'closed';
        $admin  = $a['personnel'] && in_array($a['level'], ['admin', 'super'], true);

        if ($a['personnel']) {
            $canReply = !$closed;
        } else {
            $canReply = $a['requester'] && in_array($status, ConcernModel::ACTIVE_STATUSES, true);
        }

        return [
            'reply'          => $canReply,
            'internal_note'  => $a['personnel'],
            // Confidential tickets are assigned by superadmins only.
            'assign'         => $admin && !$closed && (!$t['is_confidential'] || $this->isSuper),
            'priority'       => $admin && !$closed,
            'transitions'    => $a['personnel'] ? ConcernModel::allowedTransitions($status, $a['level']) : [],
            'request_reopen' => !$a['personnel'] && $a['requester'] && $status === 'resolved' && !$reopenPending,
        ];
    }

    /** Removes everything a requester must not see; personnel keep staff-side fields. */
    private function scrub(array $t, array $a): array
    {
        $t['is_confidential'] = (bool) $t['is_confidential'];
        $t['is_overdue']      = (bool) ($t['is_overdue'] ?? false);

        if (!$a['personnel']) {
            unset(
                $t['requester_id'], $t['requester_name'], $t['assigned_to'], $t['assigned_name'],
                $t['due_at'], $t['is_overdue']
            );
        }
        return $t;
    }

    private function publicRow(array $t): array
    {
        $caps    = $this->capabilities($t, true);
        $actions = ['view'];
        if ($caps['assign']) {
            $actions[] = 'assign';
        }
        if ($caps['priority']) {
            $actions[] = 'priority';
        }
        if ($caps['transitions']) {
            $actions[] = 'status';
        }

        $row            = $this->scrub($t, $this->access($t));
        $row['actions'] = $actions;
        return $row;
    }

    private function requireTicket(int $id): array
    {
        $ticket = $id > 0 ? $this->model->getTicket($id, $this->viewer()) : null;
        if (!$ticket) {
            $this->respond(false, 'Ticket not found.', [], 404);
        }
        return $ticket;
    }

    private function flag($value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    /** Trimmed text with length checks; problems are added to $errors under $key. */
    private function cleanText(string $key, int $min, int $max, string $label, array &$errors): string
    {
        $value = trim(str_replace("\0", '', (string) ($_POST[$key] ?? '')));
        $len   = mb_strlen($value);
        if ($len < $min) {
            $errors[$key] = $min <= 1 ? $label . ' is required.' : $label . ' must be at least ' . $min . ' characters.';
        } elseif ($len > $max) {
            $errors[$key] = $label . ' must be ' . $max . ' characters or fewer.';
        }
        return $value;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $labels = static function (array $map): array {
            $out = [];
            foreach ($map as $value => $label) {
                $out[] = ['value' => $value, 'label' => $label];
            }
            return $out;
        };

        $this->respond(true, 'OK', [
            'role'             => $this->role,
            'current_user'     => ['user_id' => $this->userId, 'name' => $this->model->getUserName($this->userId)],
            'categories'       => ConcernModel::CATEGORIES,
            'priorities'       => $labels(ConcernModel::PRIORITY_LABELS),
            'statuses'         => $labels(ConcernModel::STATUS_LABELS),
            'permissions'      => [
                'can_submit'       => true,
                'can_manage_queue' => true,
                'can_assign'       => $this->isAdmin,
                'can_set_priority' => $this->isAdmin,
            ],
            'assignable_users' => $this->isAdmin ? $this->model->getAssignableUsers() : [],
            'limits'           => [
                'max_bytes'  => $this->maxBytes(),
                'max_label'  => $this->formatBytes($this->maxBytes()),
                'max_files'  => self::MAX_FILES,
                'extensions' => array_keys(self::ALLOWED),
                'max_text'   => self::MAX_TEXT,
            ],
        ]);
    }

    private function actionList(): void
    {
        $view = ($_GET['view'] ?? 'mine') === 'manage' ? 'manage' : 'mine';

        $filters = [
            'search'      => $_GET['search'] ?? '',
            'category'    => $_GET['category'] ?? '',
            'status'      => $_GET['status'] ?? '',
            'priority'    => $_GET['priority'] ?? '',
            'assigned_to' => $_GET['assigned_to'] ?? '',
            'overdue'     => $_GET['overdue'] ?? '',
            'date_from'   => $_GET['date_from'] ?? '',
            'date_to'     => $_GET['date_to'] ?? '',
            'sort'        => $_GET['sort'] ?? 'newest',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));
        $viewer  = $this->viewer();

        $result = $this->model->listTickets($filters, $viewer, $view, $page, $perPage);
        $result['tickets'] = array_map(fn(array $t): array => $this->publicRow($t), $result['tickets']);

        $count = count($result['tickets']);
        $result['from'] = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']   = $count ? $result['from'] + $count - 1 : 0;

        $stats = $this->model->getStats($viewer, $view);
        if ($view === 'mine') {
            unset($stats['overdue']);   // due dates are a staff-side detail
        }
        $result['stats'] = $stats;
        $result['view']  = $view;

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $t = $this->requireTicket((int) ($_GET['id'] ?? 0));
        $a = $this->access($t);
        $personnel = $a['personnel'];

        $messages = $this->model->getMessages((int) $t['ticket_id'], $personnel);
        foreach ($messages as &$m) {
            $m['is_own']         = (int) $m['sender_id'] === $this->userId;
            $m['from_requester'] = (int) $m['sender_id'] === (int) $t['requester_id'];
            $m['is_internal']    = (bool) $m['is_internal'];
            if (!$personnel) {
                unset($m['is_internal'], $m['sender_id']);
            }
        }
        unset($m);

        $attachments = $this->model->getAttachments((int) $t['ticket_id'], $personnel);
        foreach ($attachments as &$f) {
            $ext            = strtolower(pathinfo((string) $f['original_filename'], PATHINFO_EXTENSION));
            $f['can_preview'] = isset(self::PREVIEWABLE[$ext]);
            if (!$personnel) {
                unset($f['uploaded_by']);
            }
        }
        unset($f);

        $logs = $this->model->getLogs((int) $t['ticket_id'], $personnel);
        if (!$personnel) {
            $logs = array_map(static function (array $l): array {
                unset($l['user_id'], $l['user_name']);
                return $l;
            }, $logs);
        }

        $pending = $this->model->hasPendingReopenRequest((int) $t['ticket_id']);
        $caps    = $this->capabilities($t, $pending);

        $ticket = $this->scrub($t, $a);
        $ticket['reopen_pending'] = $pending;

        $this->respond(true, 'OK', [
            'ticket'       => $ticket,
            'messages'     => $messages,
            'attachments'  => $attachments,
            'logs'         => $logs,
            'capabilities' => $caps,
            'is_personnel' => $personnel,
        ]);
    }

    /** Streams an attachment after checking the ticket AND the internal-note rule. */
    private function actionDownload(): void
    {
        $row = $this->model->getAttachmentRow((int) ($_GET['id'] ?? 0));
        $ticket = $row ? $this->model->getTicket((int) $row['ticket_id'], $this->viewer()) : null;

        if (!$row || !$ticket) {
            $this->respond(false, 'File not found.', [], 404);
        }
        // Files on internal notes are for personnel only; to everyone else they do not exist.
        if ((int) $row['message_is_internal'] === 1 && !$this->access($ticket)['personnel']) {
            $this->respond(false, 'File not found.', [], 404);
        }

        $real = $this->resolveStoredPath((string) $row['file_path']);
        if (!$real) {
            $this->respond(false, 'The file is missing from storage.', [], 404);
        }

        $name     = (string) $row['original_filename'];
        $safeName = preg_replace('/[^\w.\- ]+/u', '_', $name);
        $ext      = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $inline   = ($_GET['inline'] ?? '') === '1' && isset(self::PREVIEWABLE[$ext]);

        header('Content-Type: ' . ($inline ? self::PREVIEWABLE[$ext] : 'application/octet-stream'));
        header('Content-Length: ' . filesize($real));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
            . "; filename=\"$safeName\"; filename*=UTF-8''" . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Cache-Control: private, no-store');
        readfile($real);
        exit;
    }

    /* ------------------------------------------------------------------
     * Write actions
     * ---------------------------------------------------------------- */

    private function actionCreate(): void
    {
        $errors = [];
        $subject     = $this->cleanText('subject', 3, 255, 'Subject', $errors);
        $description = $this->cleanText('description', 10, self::MAX_TEXT, 'Description', $errors);

        $category = trim((string) ($_POST['category'] ?? ''));
        if (!in_array($category, ConcernModel::CATEGORIES, true)) {
            $errors['category'] = 'Please choose a category.';
        }

        // Priority is never read from the browser: the system assigns it.
        $uploads = $this->collectUploads($errors);

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $stored = $this->storeUploads($uploads);
        try {
            $result = $this->model->createTicket([
                'category'        => $category,
                'subject'         => $subject,
                'description'     => $description,
                'is_confidential' => $this->flag($_POST['is_confidential'] ?? ''),
            ], $this->userId, $stored);
        } catch (Throwable $e) {
            $this->discardUploads($stored);
            throw $e;
        }

        $this->respond(true, 'Your concern has been submitted.', $result, 201);
    }

    /** Ordinary reply (everyone with access) or internal note (personnel only). */
    private function actionMessage(bool $internal): void
    {
        $t = $this->requireTicket((int) ($_POST['ticket_id'] ?? 0));
        $a = $this->access($t);

        if ($internal) {
            if (!$a['personnel']) {
                $this->respond(false, 'Only staff can add internal notes.', [], 403);
            }
            $allowed = ConcernModel::STATUSES;
        } else {
            if ($this->flag($_POST['is_internal'] ?? '')) {
                $a['personnel']
                    ? $this->respond(false, 'Use the internal note option for staff-only notes.', [], 422)
                    : $this->respond(false, 'You cannot add internal notes.', [], 403);
            }
            $allowed = $a['personnel']
                ? array_merge(ConcernModel::ACTIVE_STATUSES, ['resolved'])
                : ($a['requester'] ? ConcernModel::ACTIVE_STATUSES : []);

            if (!in_array($t['status'], $allowed, true)) {
                if ($t['status'] === 'resolved') {
                    $this->respond(false, 'This ticket is resolved. Request reopening if you still need help.', [], 409);
                }
                $this->respond(false, 'This ticket is closed. A staff member must reopen it before you can reply.', [], 409);
            }
        }

        $errors = [];
        $text   = trim(str_replace("\0", '', (string) ($_POST['message'] ?? '')));
        if (mb_strlen($text) > self::MAX_TEXT) {
            $errors['message'] = 'Message must be ' . self::MAX_TEXT . ' characters or fewer.';
        }
        $uploads = $this->collectUploads($errors);
        if ($text === '' && !$uploads && !$errors) {
            $errors['message'] = 'Enter a message or attach a file.';
        }
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        // A requester answering a ticket that was waiting on them puts it back in progress.
        $moveTo = (!$internal && $a['requester'] && $t['status'] === 'awaiting_response') ? 'in_progress' : null;

        $stored = $this->storeUploads($uploads);
        try {
            $messageId = $this->model->addMessage(
                (int) $t['ticket_id'], $this->userId, $text, $internal, $stored, $allowed, $moveTo
            );
        } catch (Throwable $e) {
            $this->discardUploads($stored);
            throw $e;
        }

        $this->respond(true, $internal ? 'Internal note added.' : 'Message sent.', ['message_id' => $messageId], 201);
    }

    private function actionAssign(): void
    {
        $t = $this->requireTicket((int) ($_POST['ticket_id'] ?? 0));
        $caps = $this->capabilities($t, false);

        if (!$caps['assign']) {
            $closed = $t['status'] === 'closed' && $this->access($t)['personnel'];
            $this->respond(false, $closed
                ? 'Closed tickets cannot be changed. Reopen the ticket first.'
                : 'You do not have permission to assign this ticket.', [], $closed ? 409 : 403);
        }

        $raw = trim((string) ($_POST['assigned_to'] ?? ''));
        if ($raw === '' || !ctype_digit($raw)) {
            $this->respond(false, 'Choose who to assign the ticket to.', [], 422, ['assigned_to' => 'Choose a staff member.']);
        }
        $assignee = (int) $raw === 0 ? null : (int) $raw;   // 0 = remove the assignment

        $result = $this->model->assignTicket((int) $t['ticket_id'], $assignee, $this->userId);
        $this->respond(true, $assignee === null ? 'Ticket unassigned.' : 'Ticket assigned.', $result);
    }

    private function actionPriority(): void
    {
        $t = $this->requireTicket((int) ($_POST['ticket_id'] ?? 0));
        $caps = $this->capabilities($t, false);

        if (!$caps['priority']) {
            $closed = $t['status'] === 'closed' && $this->access($t)['personnel'];
            $this->respond(false, $closed
                ? 'Closed tickets cannot be changed. Reopen the ticket first.'
                : 'You do not have permission to change the priority.', [], $closed ? 409 : 403);
        }

        $priority = (string) ($_POST['priority'] ?? '');
        if (!in_array($priority, ConcernModel::PRIORITIES, true)) {
            $this->respond(false, 'Choose a valid priority.', [], 422, ['priority' => 'Choose a valid priority.']);
        }

        $this->model->updatePriority((int) $t['ticket_id'], $priority, $this->userId);
        $this->respond(true, 'Priority updated.');
    }

    /**
     * Every status change goes through here. $target is a status, or 'status' for the
     * plain in_progress / awaiting_response switch. The model re-checks the rule under lock.
     */
    private function actionTransition(string $target): void
    {
        $t = $this->requireTicket((int) ($_POST['ticket_id'] ?? 0));
        $a = $this->access($t);

        if (!$a['personnel']) {
            $this->respond(false, 'You do not have permission to change this ticket\'s status.', [], 403);
        }

        if ($target === 'status') {
            $target = (string) ($_POST['status'] ?? '');
            if (!in_array($target, ['in_progress', 'awaiting_response'], true)) {
                $this->respond(false, 'Choose a valid status.', [], 422, ['status' => 'Choose a valid status.']);
            }
        }

        if (!in_array($target, ConcernModel::allowedTransitions((string) $t['status'], (string) $a['level']), true)) {
            $this->respond(false, 'That status change is not allowed for this ticket.', [], 409);
        }

        $note = trim(str_replace("\0", '', (string) ($_POST['message'] ?? '')));
        if (mb_strlen($note) > self::MAX_TEXT) {
            $this->respond(false, 'Message must be ' . self::MAX_TEXT . ' characters or fewer.', [], 422,
                ['message' => 'Message is too long.']);
        }

        $this->model->transition((int) $t['ticket_id'], $target, $this->userId, (string) $a['level'], $note !== '' ? $note : null);

        $messages = [
            'resolved' => 'Ticket resolved.',
            'closed'   => 'Ticket closed.',
            'reopened' => 'Ticket reopened.',
        ];
        $this->respond(true, $messages[$target] ?? 'Status updated.', ['status' => $target]);
    }

    private function actionRequestReopen(): void
    {
        $t = $this->requireTicket((int) ($_POST['ticket_id'] ?? 0));
        $a = $this->access($t);

        if ($a['personnel'] || !$a['requester']) {
            $this->respond(false, 'Only the person who filed this ticket can request reopening.', [], 403);
        }
        if ($t['status'] !== 'resolved') {
            $this->respond(false, 'Only resolved tickets can be reopened.', [], 409);
        }

        $errors = [];
        $reason = $this->cleanText('reason', 5, 2000, 'Reason', $errors);
        if ($errors) {
            $this->respond(false, 'Please tell us why the ticket should be reopened.', [], 422, $errors);
        }

        $this->model->requestReopen((int) $t['ticket_id'], $this->userId, $reason);
        $this->respond(true, 'Your reopen request was sent to the staff.');
    }

    /* ------------------------------------------------------------------
     * File handling
     * ---------------------------------------------------------------- */

    private function iniBytes(string $key): int
    {
        $v    = trim((string) ini_get($key));
        $unit = strtolower(substr($v, -1));
        $n    = (int) $v;
        switch ($unit) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return $n;
    }

    /** Per-file limit: the configured limit, capped by PHP's own limits. */
    private function maxBytes(): int
    {
        $max = defined('CONCERN_MAX_FILE_SIZE') ? (int) CONCERN_MAX_FILE_SIZE : self::DEFAULT_MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $limit = $this->iniBytes($key);
            if ($limit > 0) {
                $max = min($max, $limit);
            }
        }
        return $max;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
        }
        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Reads and validates $_FILES['attachments'] (one or many). Problems go to $errors['attachments'].
     * @return array checked files: tmp, original_name, extension, mime, size
     */
    private function collectUploads(array &$errors): array
    {
        $raw = $_FILES['attachments'] ?? null;
        if (!$raw) {
            return [];
        }

        $files = [];
        if (is_array($raw['name'])) {
            foreach ($raw['name'] as $i => $name) {
                $files[] = [
                    'name'     => $name,
                    'tmp_name' => $raw['tmp_name'][$i],
                    'error'    => $raw['error'][$i],
                    'size'     => $raw['size'][$i],
                ];
            }
        } else {
            $files[] = $raw;
        }
        $files = array_values(array_filter($files, static fn(array $f): bool => (int) $f['error'] !== UPLOAD_ERR_NO_FILE));

        if (count($files) > self::MAX_FILES) {
            $errors['attachments'] = 'You can attach up to ' . self::MAX_FILES . ' files at a time.';
            return [];
        }

        $checked = [];
        foreach ($files as $f) {
            [$info, $error] = $this->checkUpload($f);
            if ($error) {
                $label = mb_substr(basename(str_replace('\\', '/', (string) $f['name'])), 0, 60);
                $errors['attachments'] = $label . ': ' . $error;
                return [];
            }
            $checked[] = ['tmp' => $f['tmp_name']] + $info;
        }
        return $checked;
    }

    /** @return array [info|null, errorOrNull] where info = original_name, extension, mime, size */
    private function checkUpload(array $file): array
    {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            return [null, 'The file is too large (' . $this->formatBytes($this->maxBytes()) . ' maximum).'];
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            return [null, 'The upload failed. Please try again.'];
        }
        if ($file['size'] <= 0) {
            return [null, 'The file is empty.'];
        }
        if ($file['size'] > $this->maxBytes()) {
            return [null, 'The file is too large (' . $this->formatBytes($this->maxBytes()) . ' maximum).'];
        }

        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) {
            return [null, 'Unsupported file type. Allowed: PDF, DOCX, JPG, PNG.'];
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, self::ALLOWED[$ext], true)) {
            return [null, 'The file content does not match its extension.'];
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png'], true) && @getimagesize($file['tmp_name']) === false) {
            return [null, 'The image is damaged or not a real image.'];
        }
        if ($ext === 'docx' && !$this->looksLikeDocx($file['tmp_name'])) {
            return [null, 'The Word file is damaged or not a real .docx file.'];
        }

        return [[
            'original_name' => mb_substr(basename(str_replace('\\', '/', (string) $file['name'])), 0, 255),
            'extension'     => $ext,
            'mime'          => $mime,
            'size'          => (int) $file['size'],
        ], null];
    }

    /** A .docx is a zip that contains word/document.xml (skipped when the zip extension is missing). */
    private function looksLikeDocx(string $path): bool
    {
        if (!class_exists('ZipArchive')) {
            return true;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('word/document.xml') !== false;
        $zip->close();
        return $ok;
    }

    /** Absolute storage folder; created (and locked down) on first use. */
    private function storageBase(): ?string
    {
        $dir = defined('CONCERN_STORAGE_PATH') ? (string) CONCERN_STORAGE_PATH : $this->rootDir . '/uploads/concerns/attachments';

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        // Deny direct web access, even if the folder ends up inside the web root.
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            );
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }

        $real = realpath($dir);
        return $real ?: null;
    }

    /**
     * Moves one upload into storage under a random name (never the client's filename).
     * @return array|null [stored_name, path] where path is relative to the storage folder
     */
    private function storeUpload(string $tmpPath, string $ext): ?array
    {
        $base = $this->storageBase();
        if (!$base) {
            return null;
        }

        $sub = date('Y') . '/' . date('m');
        $abs = $base . '/' . $sub;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            return null;
        }

        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmpPath, $abs . '/' . $name)) {
            return null;
        }
        return ['stored_name' => $name, 'path' => $sub . '/' . $name];
    }

    /** Stores every checked upload, or none (already stored files are removed on failure). */
    private function storeUploads(array $checked): array
    {
        $stored = [];
        foreach ($checked as $c) {
            $s = $this->storeUpload($c['tmp'], $c['extension']);
            if (!$s) {
                $this->discardUploads($stored);
                $this->respond(false, 'The file could not be stored.', [], 500);
            }
            $stored[] = $c + $s;
        }
        return $stored;
    }

    private function discardUploads(array $stored): void
    {
        foreach ($stored as $s) {
            $real = $this->resolveStoredPath($s['path']);
            if ($real) {
                @unlink($real);
            }
        }
    }

    /** Resolves a stored relative path to a real file, only if it sits inside the storage folder. */
    private function resolveStoredPath(string $relative): ?string
    {
        $base = $this->storageBase();
        if (!$base) {
            return null;
        }
        $real = realpath($base . '/' . ltrim($relative, '/\\'));
        if (!$real || !is_file($real) || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $real;
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new ConcernController($database->getConnection()))->handle();
}