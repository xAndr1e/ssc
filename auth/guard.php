<?php
/**
 * auth/guard.php
 * Require this at the top of every protected shell/page (portal.php does).
 * It starts the session and sends guests to the login page.
 *
 * controllers/LoginController.php stores these flat keys on login:
 *     user_id, officer_id, role, role_name, full_name, csrf_token
 * This guard checks user_id and also exposes the same data as
 *     $_SESSION['user'] = ['id', 'officer_id', 'full_name', 'role', 'role_name']
 * so any portal code that reads $_SESSION['user'] keeps working.
 */

/* ------------------------------------------------------------------
 * DEV PREVIEW - lets you see the portal without logging in.
 * While true, a fake user is created and you can switch roles with:
 *     portal.php?page=dashboard&role=staff   (or admin / superadmin)
 * SET THIS TO false BEFORE DEPLOYING.
 * ------------------------------------------------------------------ */
const SSC_DEV_PREVIEW = false;

if (session_status() === PHP_SESSION_NONE) {
    // Must match controllers/LoginController.php (path '/') or the guard
    // can end up reading a different session than the one login created.
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

if (SSC_DEV_PREVIEW) {
    $allowed = ['superadmin', 'admin', 'staff'];

    if (isset($_GET['role']) && in_array($_GET['role'], $allowed, true)) {
        $_SESSION['user_id']   = 0;
        $_SESSION['officer_id'] = 0;
        $_SESSION['full_name'] = 'Preview User';
        $_SESSION['role']      = $_GET['role'];
        $_SESSION['role_name'] = $_GET['role'];
    }

    if (empty($_SESSION['role'])) {
        $_SESSION['user_id']   = 0;
        $_SESSION['officer_id'] = 0;
        $_SESSION['full_name'] = 'Preview User';
        $_SESSION['role']      = 'superadmin';
        $_SESSION['role_name'] = 'superadmin';
    }
}

/* ---------- Real check: must be logged in ---------- */
$loggedIn = SSC_DEV_PREVIEW
    ? isset($_SESSION['user_id'])
    : !empty($_SESSION['user_id']);

if (!$loggedIn) {
    // URL of the app root (e.g. "/ssc"), worked out from this file's location.
    $docRoot = str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $appDir  = str_replace('\\', '/', (string)realpath(dirname(__DIR__)));
    $base    = ($docRoot !== '' && str_starts_with($appDir, $docRoot))
        ? substr($appDir, strlen($docRoot))
        : (defined('BASE_URL') ? rtrim(BASE_URL, '/') : '');

    header('Location: ' . rtrim($base, '/') . '/public/login.php');
    exit;
}

// Same data in the shape the rest of the portal may expect.
$_SESSION['user'] = [
    'id'         => (int)$_SESSION['user_id'],
    'officer_id' => (int)($_SESSION['officer_id'] ?? 0),
    'full_name'  => (string)($_SESSION['full_name'] ?? ''),
    'role'       => (string)($_SESSION['role'] ?? ''),
    'role_name'  => (string)($_SESSION['role_name'] ?? ''),
];