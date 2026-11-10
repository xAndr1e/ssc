<?php
/**
 * Session handling for the SSC system.
 * Stores the logged-in user's info in $_SESSION['user'] (never the password hash).
 *
 * Usage on any page:
 *   require_once __DIR__ . '/../auth/session.php';
 *   Session::start();
 *   Session::requireLogin('../public/login.php');
 */
final class Session
{
    /** Log the user out after this many seconds of inactivity. */
    private const IDLE_TIMEOUT = 1800; // 30 minutes

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) == 443);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('SSCSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Idle timeout (only applies to logged-in sessions)
        if (self::isLoggedIn()) {
            $last = $_SESSION['last_activity'] ?? 0;
            if (time() - $last > self::IDLE_TIMEOUT) {
                self::logout();
                self::setFlash('error', 'Your session expired. Please log in again.');
            } else {
                $_SESSION['last_activity'] = time();
            }
        }
    }

    /* ---------------- Login / logout ---------------- */

    /**
     * @param array    $user  row from ssc_users
     * @param string[] $roles role names
     */
    public static function login(array $user, array $roles): void
    {
        session_regenerate_id(true); // prevent session fixation

        $_SESSION['user'] = [
            'user_id'    => (int) $user['user_id'],
            'username'   => $user['username'],
            'email'      => $user['email'],
            'first_name' => $user['first_name'],
            'last_name'  => $user['last_name'],
            'full_name'  => trim($user['first_name'] . ' ' . $user['last_name']),
            'roles'      => $roles,
        ];
        $_SESSION['login_time']    = time();
        $_SESSION['last_activity'] = time();
        unset($_SESSION['csrf_token']); // fresh token after login
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
        session_start();            // fresh, empty session (needed for flash + CSRF)
        session_regenerate_id(true);
    }

    /* ---------------- Reading user info ---------------- */

    public static function isLoggedIn(): bool
    {
        return !empty($_SESSION['user']['user_id']);
    }

    public static function user(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function userId(): ?int
    {
        return isset($_SESSION['user']['user_id']) ? (int) $_SESSION['user']['user_id'] : null;
    }

    public static function hasRole(string $role): bool
    {
        return in_array($role, $_SESSION['user']['roles'] ?? [], true);
    }

    public static function hasAnyRole(array $roles): bool
    {
        return (bool) array_intersect($roles, $_SESSION['user']['roles'] ?? []);
    }

    /* ---------------- Route guards ---------------- */

    public static function requireLogin(string $loginUrl): void
    {
        if (!self::isLoggedIn()) {
            header('Location: ' . $loginUrl);
            exit;
        }
    }

    public static function requireRole(array $roles, string $deniedUrl): void
    {
        if (!self::isLoggedIn() || !self::hasAnyRole($roles)) {
            header('Location: ' . $deniedUrl);
            exit;
        }
    }

    /* ---------------- CSRF ---------------- */

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        return !empty($_SESSION['csrf_token'])
            && is_string($token)
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    /* ---------------- Flash messages ---------------- */

    public static function setFlash(string $key, string $message): void
    {
        $_SESSION['flash'][$key] = $message;
    }

    public static function getFlash(string $key): ?string
    {
        $msg = $_SESSION['flash'][$key] ?? null;
        unset($_SESSION['flash'][$key]);
        return $msg;
    }
}