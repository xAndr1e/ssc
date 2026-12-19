<?php
declare(strict_types=1);

/**
 * ActivityLogController
 *
 * JSON endpoint for the Activity Logs page, called directly by js/activity-logs.js:
 *   GET  controllers/ActivityLogController.php?action=meta | list | details
 *       list filters: q, module, act, user, range (all|today|7d|30d|custom), from, to, page, per_page
 *   POST controllers/ActivityLogController.php  action=export  (CSRF token required)
 *
 * Response shape matches the Officer Directory endpoint: {ok: true, data: ...} or {ok: false, error: "..."}.
 *
 * Access: Super Admin only, matching config/sidebar-menu.php. The role is read from the database on every
 * request (not from the session), the account must be active, and ssc_can_access('activity-logs.php', role)
 * must allow it. This applies to list, details and export alike; hiding the sidebar item is not relied on.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/sidebar-menu.php';
require_once dirname(__DIR__) . '/models/ActivityLog.php';

final class ActivityLogController
{
    private PDO $db;
    private ActivityLog $model;
    private int $userId = 0;

    public function __construct(PDO $db)
    {
        $this->db    = $db;
        $this->model = new ActivityLog($db);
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
                case 'meta':
                    $this->need($method, 'GET');
                    $this->respond(['ok' => true, 'data' => $this->model->options() + ['per_page_options' => ActivityLog::PER_PAGE_OPTIONS]]);

                case 'list':
                    $this->need($method, 'GET');
                    $this->actionList();

                case 'details':
                    $this->need($method, 'GET');
                    $this->actionDetails();

                case 'export':
                    $this->need($method, 'POST');
                    $this->csrf();
                    $this->actionExport();

                default:
                    $this->fail('Unknown action.', 404);
            }
        } catch (Throwable $e) {
            error_log('[ActivityLogController] ' . $e->getMessage());
            $this->fail('Something went wrong while loading the activity logs.', 500);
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
            'SELECT u.status, r.role_name FROM ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id WHERE u.user_id = :id'
        );
        $st->execute([':id' => $uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'active') {
            $this->fail('Your account is not active.', 401);
        }

        $role = ssc_normalize_role($row['role_name'] ?? '');
        if ($role !== 'superadmin' || !ssc_can_access('activity-logs.php', $role)) {
            $this->fail('Only a Super Admin can view the activity logs.', 403);
        }
        $this->userId = $uid;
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

    /* ------------------------------------------------------------------
     * Filters
     * ---------------------------------------------------------------- */

    /** Validates the filters from the request. Unknown values are rejected, never passed on. */
    private function filters(array $src): array
    {
        $f = ['q' => '', 'module' => '', 'action' => '', 'user' => 0, 'range' => 'all', 'from' => '', 'to' => ''];

        $q = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($src['q'] ?? '')));
        $f['q'] = mb_substr($q, 0, 100);

        $module = (string) ($src['module'] ?? '');
        if ($module !== '') {
            if (!isset(ActivityLog::MODULES[$module])) {
                $this->fail('Choose a valid module.', 422);
            }
            $f['module'] = $module;
        }

        // The request field is "act": "action" already names the endpoint action (list, details, export).
        $action = (string) ($src['act'] ?? '');
        if ($action !== '') {
            if (!isset(ActivityLog::ACTIONS[$action])) {
                $this->fail('Choose a valid action.', 422);
            }
            $f['action'] = $action;
        }

        $user = (string) ($src['user'] ?? '');
        if ($user !== '') {
            if (!ctype_digit($user) || strlen($user) > 10) {
                $this->fail('Choose a valid user.', 422);
            }
            $f['user'] = (int) $user;
        }

        $range = (string) ($src['range'] ?? 'all');
        if (!in_array($range, ['all', 'today', '7d', '30d', 'custom'], true)) {
            $this->fail('Choose a valid date range.', 422);
        }
        $f['range'] = $range;

        if ($range === 'custom') {
            foreach (['from', 'to'] as $key) {
                $v = trim((string) ($src[$key] ?? ''));
                if ($v === '') {
                    continue;
                }
                $d = DateTime::createFromFormat('Y-m-d', $v);
                if (!$d || $d->format('Y-m-d') !== $v) {
                    $this->fail('Enter valid dates for the custom range.', 422);
                }
                $f[$key] = $v;
            }
            if ($f['from'] === '' && $f['to'] === '') {
                $this->fail('Pick a start date, an end date, or both for the custom range.', 422);
            }
            if ($f['from'] !== '' && $f['to'] !== '' && $f['from'] > $f['to']) {
                $this->fail('The end date must not be before the start date.', 422);
            }
        }
        return $f;
    }

    /* ------------------------------------------------------------------
     * Actions
     * ---------------------------------------------------------------- */

    private function actionList(): void
    {
        $f       = $this->filters($_GET);
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = (int) ($_GET['per_page'] ?? 25);
        if (!in_array($perPage, ActivityLog::PER_PAGE_OPTIONS, true)) {
            $perPage = 25;
        }
        $this->respond(['ok' => true, 'data' => $this->model->feed($f, $page, $perPage)]);
    }

    private function actionDetails(): void
    {
        $source = (string) ($_GET['source'] ?? '');
        $id     = (string) ($_GET['id'] ?? '');
        if (!ctype_digit($id) || strlen($id) > 18) {
            $this->fail('That entry does not exist.', 404);
        }
        $row = $this->model->find($source, (int) $id);
        if (!$row) {
            $this->fail('That entry does not exist.', 404);
        }
        $this->respond(['ok' => true, 'data' => $row]);
    }

    /** CSV of the filtered results, built in memory and streamed. Nothing is stored on the server. */
    private function actionExport(): void
    {
        $f    = $this->filters($_POST);
        $data = $this->model->feed($f, 1, 25, true);

        ActivityLog::write(
            'activity_logs', 'export', null,
            'Exported ' . number_format(count($data['rows'])) . ' activity log entries to CSV.',
            $this->userId, $this->db
        );

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="activity-logs_' . date('Ymd-His') . '.csv"');
        header('Pragma: no-cache');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads names correctly
        fputcsv($out, ['#', 'Date & Time', 'User', 'Role', 'Module', 'Action', 'Description', 'IP Address', 'Related Record']);
        foreach ($data['rows'] as $i => $r) {
            fputcsv($out, array_map([$this, 'cell'], [
                $i + 1, $r['created_at'], $r['user_name'], $r['role'], $r['module_label'], $r['action_label'],
                $r['description'], $r['ip_address'] ?? '', $r['record'] ?? '',
            ]));
        }
        if ($data['truncated']) {
            fputcsv($out, ['Only the first ' . number_format(ActivityLog::EXPORT_LIMIT) . ' of ' . number_format($data['total']) . ' entries are included. Narrow the filters to export the rest.']);
        }
        fclose($out);
        exit;
    }

    /** Stops spreadsheet programs from running a cell that starts with =, +, - or @ as a formula. */
    private function cell($value): string
    {
        $text = (string) $value;
        return $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false ? "'" . $text : $text;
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
    (new ActivityLogController((new Database())->getConnection()))->handle();
}