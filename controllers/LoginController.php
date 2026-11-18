<?php
declare(strict_types=1);

/**
 * Handles the POST from public/login.php.
 * Expected form fields:  identifier (ID number or email), password, csrf_token
 * ("username" and "email" are also accepted for the identifier field).
 *
 * On success: sets $_SESSION['user_id', 'officer_id', 'role', 'role_name', 'full_name', 'csrf_token']
 *             and redirects to the portal.
 * On failure: sets $_SESSION['login_error'] (and 'login_lock_seconds' when locked)
 *             and redirects back to the login page.
 *
 * Brute-force defense: per-account lock (ssc_users.failed_attempts / locked_until) via SscUser,
 * plus a simple rate limit on how many login attempts one IP can make.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';

// App root URL, e.g. "/ssc" locally or "" at a domain root.
$appRoot = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? ''))), '/');

define('LOGIN_PAGE',  $appRoot . '/public/login.php');
define('PORTAL_PAGE', $appRoot . '/portal.php?page=dashboard');

// ── Simple rate limit: max login attempts per IP per time window ─────────────
// Every attempt counts, whether the ID/password is right or wrong.
const RATE_MAX_ATTEMPTS = 5;    // attempts allowed...
const RATE_WINDOW       = 60;   // ...per this many seconds

/**
 * Counts this attempt. If the IP is over the limit, sends the user back with a countdown.
 * Otherwise returns ['left' => attempts remaining after this one, 'reset' => seconds until the window resets].
 */
function rateLimit(string $ip): array
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ssc_rate_' . md5($ip) . '.json';
    $now  = time();

    $fh = @fopen($file, 'c+');
    if (!$fh) {
        return ['left' => RATE_MAX_ATTEMPTS, 'reset' => RATE_WINDOW];   // can't store the count: don't block anyone
    }

    flock($fh, LOCK_EX);
    $d = json_decode((string)stream_get_contents($fh), true);
    if (!is_array($d) || $now - (int)($d['start'] ?? 0) >= RATE_WINDOW) {
        $d = ['start' => $now, 'count' => 0];   // new window
    }

    $blocked = $d['count'] >= RATE_MAX_ATTEMPTS;
    if (!$blocked) {
        $d['count']++;
    }
    $reset = max(1, $d['start'] + RATE_WINDOW - $now);

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($d));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    if ($blocked) {
        lockedOut($reset);
    }
    return ['left' => RATE_MAX_ATTEMPTS - $d['count'], 'reset' => $reset];
}

function backToLogin(string $message): never
{
    $_SESSION['login_error'] = $message;
    header('Location: ' . LOGIN_PAGE);
    exit;
}

/** Locked: send the user back with a countdown. */
function lockedOut(int $seconds): never
{
    $_SESSION['login_lock_seconds'] = max(1, $seconds);
    backToLogin('Too many failed attempts. Your account is locked.');
}

// Only accept POST
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . LOGIN_PAGE);
    exit;
}

// CSRF
$sent = (string)($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
    backToLogin('Your session expired. Reload the page and try again.');
}

// Rate limit: counts every login attempt, right or wrong, before any other work.
$rate = rateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

$identifier = trim((string)($_POST['identifier'] ?? $_POST['username'] ?? $_POST['email'] ?? ''));
$password   = (string)($_POST['password'] ?? '');
if ($identifier === '' || $password === '' || strlen($identifier) > 100 || strlen($password) > 1000) {
    backToLogin('Enter your ID number and password.');
}

$users      = new SscUser((new Database())->getConnection());
$candidates = $users->loginCandidates($identifier);

// 1. Locked? Decided by the database clock, checked before any password work.
foreach ($candidates as $c) {
    if ($c['status'] === 'active' && (int)$c['is_locked'] === 1) {
        lockedOut((int)$c['lock_seconds']);
    }
}

// 2. Check the password against active accounts.
$active = array_values(array_filter($candidates, fn($c) => $c['status'] === 'active'));

$matched = null;
foreach ($active as $c) {
    if (SscUser::roleKey($c['role_name']) !== '' && password_verify($password, $c['password_hash'])) {
        $matched = $c;
        break;
    }
}

if (!$active) {
    // Same work as a real check, so response time does not reveal whether the ID exists.
    password_verify($password, '$2y$10$abcdefghijklmnopqrstuuabcdefghijklmnopqrstuvwxyz01234');
}

// 3. Failure: count it and tell the user how many attempts they have left.
if (!$matched) {
    $left    = $rate['left'];   // attempts left under the IP rate limit
    $lockFor = 0;

    foreach ($active as $c) {
        $s    = $users->recordFailure((int)$c['user_id']);
        $left = min($left, $s['attempts_left']);   // the account lock may run out sooner
        if ($s['locked']) {
            $lockFor = max($lockFor, $s['lock_seconds']);
        }
    }

    if ($left <= 0 && $lockFor === 0) {
        $lockFor = $rate['reset'];   // that was the last attempt allowed this minute
    }
    if ($lockFor > 0) {
        lockedOut($lockFor);
    }

    backToLogin('Invalid ID number or password. ' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left.');
}

// 4. Success.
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