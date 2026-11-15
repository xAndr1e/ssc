<?php
/**
 * auth/guard.php
 * Require this at the top of every protected shell/page (portal.php does).
 * It starts the session and sends guests to the login page.
 *
 * Expected session shape once your login backend is done:
 *     $_SESSION['user'] = ['id' => 1, 'full_name' => 'Juan Dela Cruz', 'role' => 'admin'];
 */

/* ------------------------------------------------------------------
 * DEV PREVIEW - lets you see the portal before login exists.
 * While true, a fake user is created and you can switch roles with:
 *     portal.php?page=dashboard&role=staff   (or admin / superadmin)
 * SET THIS TO false BEFORE DEPLOYING.
 * ------------------------------------------------------------------ */
const SSC_DEV_PREVIEW = false;

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

if (SSC_DEV_PREVIEW) {
    $allowed = ['superadmin', 'admin', 'staff'];

    if (isset($_GET['role']) && in_array($_GET['role'], $allowed, true)) {
        $_SESSION['user'] = [
            'id'        => 0,
            'full_name' => 'Preview User',
            'role'      => $_GET['role'],
        ];
    }

    if (empty($_SESSION['user'])) {
        $_SESSION['user'] = [
            'id'        => 0,
            'full_name' => 'Preview User',
            'role'      => 'superadmin',
        ];
    }
}

/* ---------- Real check: must be logged in ---------- */
if (empty($_SESSION['user']['id']) && !SSC_DEV_PREVIEW) {
    $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
    header('Location: ' . $base . 'public/login.php');
    exit;
}