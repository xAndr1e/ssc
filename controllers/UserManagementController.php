<?php
declare(strict_types=1);

/**
 * User account endpoint (JSON). Admin and Super Admin only.
 *   GET  ?action=list | roles | officers&q=...
 *   POST action=create  (officer_id, role_id, password)
 *
 * Role rules: Super Admin can assign any role. Admin can only assign Staff,
 * so an admin cannot create accounts more powerful than their own.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';

function respond(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $code = 400): never
{
    respond(['ok' => false, 'error' => $message], $code);
}

$actorRole = $_SESSION['role'] ?? '';
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (!$actorId || !in_array($actorRole, ['admin', 'superadmin'], true)) {
    fail('You do not have access to this page.', 403);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        fail('Your session expired. Refresh the page and try again.', 419);
    }
}

function canAssign(string $actorRole, ?string $roleName): bool
{
    $key = SscUser::roleKey($roleName);
    if ($key === '') return false;
    return $actorRole === 'superadmin' || $key === 'staff';
}

$users = new SscUser((new Database())->getConnection());
$action = $_GET['action'] ?? $_POST['action'] ?? '';

try {
    switch ($action) {
        case 'list':
            respond(['ok' => true, 'data' => $users->accounts()]);

        case 'roles':
            $roles = array_values(array_filter(
                $users->roles(),
                fn($r) => canAssign($actorRole, $r['role_name'])
            ));
            respond(['ok' => true, 'data' => $roles]);

        case 'officers':
            $q = trim((string)($_GET['q'] ?? ''));
            respond(['ok' => true, 'data' => mb_strlen($q) < 2 ? [] : $users->eligibleOfficers($q)]);

        case 'create':
            $officerId = (int)($_POST['officer_id'] ?? 0);
            $roleId = (int)($_POST['role_id'] ?? 0);
            $password = (string)($_POST['password'] ?? '');

            $officer = $officerId ? $users->officerState($officerId) : null;
            if (!$officer) fail('Pick an officer from the search results.');
            if ($officer['officer_status'] !== 'active') fail('Only active officers can have an account.');
            if ((int)$officer['has_account'] > 0) fail('This officer already has an account.');

            $role = $roleId ? $users->findRole($roleId) : null;
            if (!$role) fail('Choose a role.');
            if (!canAssign($actorRole, $role['role_name'])) fail('You are not allowed to assign that role.', 403);

            // bcrypt only uses the first 72 bytes, so longer passwords are rejected, not silently cut.
            if (strlen($password) < 8) fail('Password must be at least 8 characters.');
            if (strlen($password) > 72) fail('Password must be 72 characters or fewer.');

            try {
                $id = $users->create($officerId, $roleId, password_hash($password, PASSWORD_DEFAULT), $actorId);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') fail('This officer already has an account.');
                throw $e;
            }
            respond(['ok' => true, 'id' => $id, 'full_name' => $officer['full_name']], 201);

        default:
            fail('Unknown action.', 404);
    }
} catch (PDOException $e) {
    error_log('[users-management] ' . $e->getMessage());
    fail('Something went wrong saving to the database.', 500);
}