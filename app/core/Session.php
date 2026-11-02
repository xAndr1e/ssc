<?php
class Session {
    public static function start(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') == 443;
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('ssc_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => BASE_URL ?: '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }
    public static function login(array $user): void {
        session_regenerate_id(true); // prevent session fixation
        $_SESSION['user'] = ['id' => (int)$user['id'], 'name' => $user['full_name'] ?? '', 'role' => $user['role'] ?? ''];
    }
    public static function user(): ?array { return $_SESSION['user'] ?? null; }
    public static function destroy(): void {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        }
        session_destroy();
    }
}
