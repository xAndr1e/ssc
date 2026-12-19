<?php
declare(strict_types=1);

/**
 * NotificationController
 *
 * JSON endpoint for the notification panel, called by js/notifications.js:
 *   GET  controllers/NotificationController.php?action=count
 *   GET  controllers/NotificationController.php?action=list&filter=all|unread|read&before=<id>
 *   POST controllers/NotificationController.php  action=read       id=<id>   (CSRF)
 *   POST controllers/NotificationController.php  action=read_all             (CSRF)
 *   POST controllers/NotificationController.php  action=open       id=<id>   (CSRF)
 *
 * Response shape matches the Activity Logs endpoint: {ok: true, data: ...} or {ok: false, error: "..."}.
 *
 * Security
 *   - The recipient is ALWAYS the signed-in user ($_SESSION['user_id']); an id sent by the browser only
 *     selects one of that user's own notifications. Anyone else's id answers "not found".
 *   - The role and the active status are read from the database on every request, not from the session.
 *   - "open" marks the notification read, then asks the related module's own visibility rule whether this
 *     user may see the record. If not, no link and no details are returned.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/sidebar-menu.php';
require_once dirname(__DIR__) . '/models/Notification.php';

final class NotificationController
{
    /** module key => portal page slug (must exist in config/sidebar-menu.php). */
    private const PAGES = [
        'permits'       => 'permit-request',
        'concerns'      => 'student-concern',
        'documents'     => 'document-management',
        'tasks'         => 'task-management',
        'duty'          => 'duty-monitoring',
        'events'        => 'events-and-activities',
        'announcements' => 'announcement-and-news',
    ];

    private const FILTERS = ['all', 'unread', 'read'];

    private PDO $db;
    private Notification $model;
    private int $userId = 0;
    private string $role = '';
    private ?int $officerId = null;
    private bool $isAdmin = false;

    public function __construct(PDO $db)
    {
        $this->db    = $db;
        $this->model = new Notification($db);
    }

    public function handle(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        try {
            $this->authorize();

            $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

            switch ($action) {
                case 'count':
                    $this->need($method, 'GET');
                    $this->respond(['ok' => true, 'data' => ['unread' => $this->model->countUnread($this->userId)]]);

                case 'list':
                    $this->need($method, 'GET');
                    $this->actionList();

                case 'read':
                    $this->need($method, 'POST');
                    $this->csrf();
                    $this->actionRead();

                case 'read_all':
                    $this->need($method, 'POST');
                    $this->csrf();
                    $this->model->markAllRead($this->userId);
                    $this->respond(['ok' => true, 'data' => ['unread' => $this->model->countUnread($this->userId)]]);

                case 'open':
                    $this->need($method, 'POST');
                    $this->csrf();
                    $this->actionOpen();

                default:
                    $this->fail('Unknown action.', 404);
            }
        } catch (Throwable $e) {
            error_log('[NotificationController] ' . $e->getMessage());
            $this->fail('Something went wrong while loading notifications.', 500);
        }
    }

    /* ------------------------------------------------------------------
     * Access control
     * ---------------------------------------------------------------- */

    private function authorize(): void
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            $this->fail('Please sign in again.', 401);
        }

        $st = $this->db->prepare(
            'SELECT u.status, u.officer_id, r.role_name
             FROM ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id
             WHERE u.user_id = :id'
        );
        $st->execute([':id' => $uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'active') {
            $this->fail('Your account is not active.', 401);
        }

        $role = ssc_normalize_role($row['role_name'] ?? '');
        if (!in_array($role, ['superadmin', 'admin', 'staff'], true)) {
            $this->fail('You do not have access to notifications.', 403);
        }

        $this->userId    = $uid;
        $this->role      = $role;
        $this->isAdmin   = in_array($role, ['superadmin', 'admin'], true);
        $this->officerId = $row['officer_id'] ? (int) $row['officer_id'] : null;
    }

    private function need(string $actual, string $expected): void
    {
        if ($actual !== $expected) {
            header('Allow: ' . $expected);
            $this->fail('This action needs a ' . $expected . ' request.', 405);
        }
    }

    private function csrf(): void
    {
        $sent  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $known = (string) ($_SESSION['csrf_token'] ?? '');
        if ($known === '' || !hash_equals($known, $sent)) {
            $this->fail('Your session expired. Refresh the page and try again.', 419);
        }
    }

    /** A notification id from the browser: digits only, otherwise rejected. */
    private function postedId(): int
    {
        $raw = (string) ($_POST['id'] ?? '');
        if (!ctype_digit($raw) || strlen($raw) > 18 || (int) $raw <= 0) {
            $this->fail('Invalid notification.', 422);
        }
        return (int) $raw;
    }

    /* ------------------------------------------------------------------
     * Actions
     * ---------------------------------------------------------------- */

    private function actionList(): void
    {
        $filter = (string) ($_GET['filter'] ?? 'all');
        if (!in_array($filter, self::FILTERS, true)) {
            $this->fail('Choose a valid filter.', 422);
        }
        $before = (string) ($_GET['before'] ?? '0');
        if (!ctype_digit($before) || strlen($before) > 18) {
            $this->fail('Invalid page.', 422);
        }

        $page = $this->model->feed($this->userId, $filter, (int) $before);
        $page['unread'] = $this->model->countUnread($this->userId);
        $this->respond(['ok' => true, 'data' => $page]);
    }

    private function actionRead(): void
    {
        $id = $this->postedId();
        if (!$this->model->find($this->userId, $id)) {
            $this->fail('Notification not found.', 404);
        }
        $this->model->markRead($this->userId, $id);
        $this->respond(['ok' => true, 'data' => ['unread' => $this->model->countUnread($this->userId)]]);
    }

    /** Marks the notification read and says where it leads, if this user may go there. */
    private function actionOpen(): void
    {
        $id = $this->postedId();
        $n  = $this->model->find($this->userId, $id);
        if (!$n) {
            $this->fail('Notification not found.', 404);
        }

        $this->model->markRead($this->userId, $id);
        [$available, $url, $message] = $this->destination($n);

        $this->respond(['ok' => true, 'data' => [
            'available' => $available,
            'url'       => $url,
            'message'   => $message,
            'unread'    => $this->model->countUnread($this->userId),
        ]]);
    }

    /* ------------------------------------------------------------------
     * Destination + authorization (each module's own visibility rule)
     * ---------------------------------------------------------------- */

    /** @return array [available(bool), url|null, message] */
    private function destination(array $n): array
    {
        $gone   = [false, null, 'This record is no longer available, or you no longer have access to it.'];
        $module = (string) $n['module'];
        $id     = $n['related_record_id'] !== null ? (int) $n['related_record_id'] : 0;
        $page   = self::PAGES[$module] ?? null;

        if ($page === null || !ssc_can_access($page . '.php', $this->role)) {
            return $gone;
        }
        if ($id <= 0) {
            return [true, 'portal.php?page=' . $page, ''];
        }

        try {
            $ok = false;
            switch ($module) {
                case 'permits':
                    require_once dirname(__DIR__) . '/models/Permit.php';
                    $ok = (new PermitModel($this->db))->isVisible($id, ['all' => $this->isAdmin, 'user_id' => $this->userId]);
                    break;

                case 'concerns':
                    require_once dirname(__DIR__) . '/models/Concern.php';
                    $viewer = ['user_id' => $this->userId, 'is_super' => $this->role === 'superadmin', 'is_admin' => $this->isAdmin];
                    $ok = (new ConcernModel($this->db))->getTicket($id, $viewer) !== null;
                    break;

                case 'documents':
                    require_once dirname(__DIR__) . '/models/Document.php';
                    $viewer = [
                        'user_id'    => $this->userId,
                        'is_super'   => $this->role === 'superadmin',
                        'is_admin'   => $this->isAdmin,
                        'is_officer' => $this->isAdmin || $this->officerId !== null,
                    ];
                    $ok = (new DocumentModel($this->db))->getDocument($id, $viewer, $this->isAdmin) !== null;
                    break;

                case 'tasks':
                    require_once dirname(__DIR__) . '/models/Task.php';
                    $scope = ['all' => $this->isAdmin, 'officer_id' => $this->officerId, 'user_id' => $this->userId];
                    $ok = (new TaskModel($this->db))->isVisible($id, $scope);
                    break;

                case 'duty':
                    require_once dirname(__DIR__) . '/models/Duty.php';
                    $duty = new DutyModel($this->db);
                    $ok = $duty->dutyExists($id) && ($this->isAdmin || $duty->isAssignedToDuty($id, (int) $this->officerId));
                    break;

                case 'events':
                    require_once dirname(__DIR__) . '/models/Event.php';
                    $event = (new EventModel($this->db))->getEvent($id);
                    $ok = $event !== null && ($this->isAdmin || $event['event_status'] === 'published');
                    break;

                case 'announcements':
                    return $this->announcementDestination($id, $page, $gone);
            }

            return $ok ? [true, 'portal.php?page=' . $page . '&open=' . $id, ''] : $gone;
        } catch (Throwable $e) {
            error_log('[NotificationController] destination check failed: ' . $e->getMessage());
            return $gone;
        }
    }

    /** Announcements open by slug when live; otherwise the management list (authors and admins only). */
    private function announcementDestination(int $id, string $page, array $gone): array
    {
        require_once dirname(__DIR__) . '/models/Announcement.php';
        $model = new Announcement($this->db);
        $rec   = $model->findById($id);
        if (!$rec) {
            return $gone;
        }

        $live = $model->findVisibleBySlug((string) $rec['slug']);
        if ($live) {
            return [true, 'portal.php?page=' . $page . '&slug=' . rawurlencode((string) $rec['slug']), ''];
        }

        $mine = (int) ($rec['author_id'] ?? 0) === $this->userId;
        if (!$this->isAdmin && !$mine) {
            return $gone;
        }
        $tab = in_array($rec['status'], ['draft', 'archived'], true) ? $rec['status'] : 'scheduled';
        return [true, 'portal.php?page=' . $page . '&status=' . $tab, ''];
    }

    /* ------------------------------------------------------------------
     * Responses
     * ---------------------------------------------------------------- */

    private function respond(array $payload, int $status = 200): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private function fail(string $message, int $status): never
    {
        $this->respond(['ok' => false, 'error' => $message], $status);
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    (new NotificationController((new Database())->getConnection()))->handle();
}