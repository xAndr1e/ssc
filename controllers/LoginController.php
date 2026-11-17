<?php
declare(strict_types=1);

/**
 * Handles the POST from public/login.php.
 * Expected form fields:  identifier (ID number or email), password, csrf_token
 * ("username" and "email" are also accepted for the identifier field).
 *
 * On success: sets $_SESSION['user_id', 'officer_id', 'role', 'role_name', 'full_name', 'csrf_token']
 *             and redirects to the portal.
 * On failure: sets $_SESSION['login_error'] and redirects back to the login page.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';

// App root URL, e.g. "/ssc" locally or "" at a domain root.
// /ssc/controllers/LoginController.php -> /ssc
$appRoot = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? ''))), '/');

define('LOGIN_PAGE',  $appRoot . '/public/login.php');
define('PORTAL_PAGE', $appRoot . '/portal.php?page=dashboard');
const GENERIC_ERROR = 'Invalid ID number or password, or the account is locked or inactive. Ask an admin if you need help.';

function backToLogin(string $message): never
{
    die('LOGIN FAILED: ' . htmlspecialchars($message));   // TEMPORARY
    $_SESSION['login_error'] = $message;
    header('Location: ' . LOGIN_PAGE);
    exit;
}
// CSRF
$sent = (string)($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
    backToLogin('Your session expired. Reload the page and try again.');
}

$identifier = trim((string)($_POST['identifier'] ?? $_POST['username'] ?? $_POST['email'] ?? ''));
$password   = (string)($_POST['password'] ?? '');
if ($identifier === '' || $password === '' || strlen($identifier) > 100 || strlen($password) > 1000) {
    backToLogin('Enter your ID number and password.');
}

$users = new SscUser((new Database())->getConnection());
$now = time();

// Only accounts that are active and not locked can sign in.
$usable = [];
foreach ($users->loginCandidates($identifier) as $c) {
    $locked = $c['locked_until'] !== null && strtotime($c['locked_until']) > $now;
    if ($c['status'] === 'active' && !$locked && SscUser::roleKey($c['role_name']) !== '') {
        $usable[] = $c;
    }
}

$matched = null;
foreach ($usable as $c) {
    if (password_verify($password, $c['password_hash'])) {
        $matched = $c;
        break;
    }
}

if (!$usable) {
    // Same work as a real check, so response time does not reveal whether the ID exists.
    password_verify($password, '$2y$10$abcdefghijklmnopqrstuuabcdefghijklmnopqrstuvwxyz01234');
}

if (!$matched) {
    foreach ($usable as $c) {
        $users->recordFailure((int)$c['user_id']);
    }
    backToLogin(GENERIC_ERROR);
}

$newHash = password_needs_rehash($matched['password_hash'], PASSWORD_DEFAULT)
    ? password_hash($password, PASSWORD_DEFAULT) : null;
$users->recordSuccess((int)$matched['user_id'], $_SERVER['REMOTE_ADDR'] ?? '', $newHash);

session_regenerate_id(true);
$_SESSION = [
    'user_id'    => (int)$matched['user_id'],
    'officer_id' => (int)$matched['officer_id'],
    'role'       => SscUser::roleKey($matched['role_name']),
    'role_name'  => $matched['role_name'],
    'full_name'  => $matched['full_name'],
    'csrf_token' => bin2hex(random_bytes(32)),
];

header('Location: ' . PORTAL_PAGE);
exit;