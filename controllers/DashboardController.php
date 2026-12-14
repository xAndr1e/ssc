<?php
/**
 * controllers/DashboardController.php
 *
 * Request handler for the Dashboard. Requested directly, like the other module controllers:
 *
 *   GET  controllers/DashboardController.php?action=overview
 *
 * The response is JSON {success, message, data, errors}. The data holds the welcome block,
 * the summary cards, the sections and the quick actions for the signed-in user's role.
 * The dashboard has no state-changing actions, so there is nothing to protect with CSRF.
 *
 * Security
 *   - Account status and role are read from the database on every request (never from the
 *     session role and never from the browser), then checked with ssc_can_access('dashboard.php', role),
 *     the same rule Page.php applies.
 *   - The user id and officer id used to scope staff data come from the session user id and the
 *     database. A request parameter can never choose whose data is returned.
 *   - Visibility rules for every block live in DashboardModel.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/sidebar-menu.php';
require_once __DIR__ . '/../models/Dashboard.php';

if (session_status() === PHP_SESSION_NONE) {
    // Must match auth/guard.php and controllers/LoginController.php so the same session is read.
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/** A rule failure with a user-safe message. getCode() is the HTTP status. */
class DashboardException extends RuntimeException
{
}

final class DashboardController
{
    private PDO $db;
    private DashboardModel $model;
    private array $viewer = [];

    public function __construct()
    {
        $this->db    = (new Database())->getConnection();
        $this->model = new DashboardModel($this->db);
    }

    public function handle(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        try {
            $this->authenticate();

            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $action = (string) ($_GET['action'] ?? '');

            if ($action !== 'overview') {
                throw new DashboardException('Unknown action.', 404);
            }
            if ($method !== 'GET') {
                header('Allow: GET');
                throw new DashboardException('This action needs a GET request.', 405);
            }

            $this->ok($this->model->overview($this->viewer));
        } catch (DashboardException $e) {
            $this->fail($e->getMessage(), $e->getCode() ?: 422);
        } catch (Throwable $e) {
            error_log('[DashboardController] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $this->fail('Something went wrong while loading the dashboard. Please try again.', 500);
        }
    }

    /* ------------------------------------------------------------------
     * Access control
     * ---------------------------------------------------------------- */

    private function authenticate(): void
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            throw new DashboardException('Please sign in again.', 401);
        }

        $row = $this->model->findViewer($uid);
        if (!$row || $row['status'] !== 'active') {
            throw new DashboardException('Your account is not active.', 401);
        }

        $role = ssc_normalize_role($row['role_name'] ?? '');
        if (!in_array($role, ['superadmin', 'admin', 'staff'], true) || !ssc_can_access('dashboard.php', $role)) {
            throw new DashboardException('Your role cannot open the dashboard.', 403);
        }

        $name = trim((string) ($row['person_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($_SESSION['full_name'] ?? ''));
        }
        if ($name === '') {
            $name = ssc_role_label($role);
        }

        $this->viewer = [
            'user_id'    => $uid,
            'officer_id' => (int) ($row['officer_id'] ?? 0),
            'role'       => $role,
            'is_super'   => $role === 'superadmin',
            'is_admin'   => $role === 'admin',
            'name'       => $name,
            'position'   => (string) ($row['position_name'] ?? ''),
        ];
    }

    /* ------------------------------------------------------------------
     * Responses
     * ---------------------------------------------------------------- */

    private function ok(array $data): void
    {
        $this->json(['success' => true, 'message' => '', 'data' => $data, 'errors' => (object) []], 200);
    }

    private function fail(string $message, int $code): void
    {
        $code = in_array($code, [401, 403, 404, 405, 422, 500], true) ? $code : 422;
        $this->json(['success' => false, 'message' => $message, 'data' => null, 'errors' => (object) []], $code);
    }

    private function json(array $payload, int $code): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

(new DashboardController())->handle();