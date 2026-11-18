<?php
// auth/logout.php
// Standalone logout. Do NOT include LoginController or anything that runs login/CSRF checks.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Only accept POST + valid CSRF token (prevents logout via image tags / links on other sites).
// If your sidebar logout is a plain <a href>, remove this block or switch the sidebar to a POST form.
$allowGetLogout = true; // set to false once the sidebar uses a POST form with a csrf_token

if (!$allowGetLogout) {
    $valid = $_SERVER['REQUEST_METHOD'] === 'POST'
        && isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);

    if (!$valid) {
        http_response_code(400);
        exit('Invalid logout request.');
    }
}

// Clear all session data
$_SESSION = [];

// Delete the session cookie
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}

// (If you add a Remember Me cookie later, clear it here too.)

session_destroy();

// Redirect to the login page (adjust path to match your folder layout)
header('Location: /ssc/public/login.php?logged_out=1');
exit;