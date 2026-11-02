<?php
class AuthController {
    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 300;

    public function login(): void {
        if (Session::user()) redirect('/dashboard');
        $_SERVER['REQUEST_METHOD'] === 'POST' ? $this->attempt() : $this->form();
    }

    public function logout(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::valid($_POST['_csrf'] ?? null)) redirect('/dashboard');
        Session::destroy();
        redirect('/login');
    }

    private function form(string $error = '', string $email = '', int $status = 200): void {
        http_response_code($status);
        header('Cache-Control: no-store');
        View::render('auth/login', ['title' => 'Login', 'error' => $error, 'email' => $email], 'auth');
    }

    private function attempt(): void {
        $email = trim((string)($_POST['email'] ?? ''));
        $pass  = (string)($_POST['password'] ?? '');

        if (!Csrf::valid($_POST['_csrf'] ?? null)) {
            $this->form('Your session expired. Please try again.', $email, 419); return;
        }
        if ($this->locked()) {
            $this->form('Too many attempts. Please wait a few minutes and try again.', $email, 429); return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '' || strlen($pass) > 1024) {
            $this->form('Please enter a valid email address and password.', $email, 422); return;
        }

        try {
            $user = User::findActiveByEmail($email);
        } catch (RuntimeException $e) {
            $this->form('Sign-in is not available yet. The portal database has not been configured.', $email, 503); return;
        } catch (PDOException $e) {
            error_log('SSC login DB error: ' . $e->getMessage());
            $this->form('Sign-in is temporarily unavailable. Please try again later.', $email, 503); return;
        }

        // Always run password_verify so response time doesn't reveal whether the email exists.
        $hash = $user['password_hash'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        if (!$user || !password_verify($pass, $hash)) {
            $this->fail();
            $this->form('Invalid email or password.', $email, 401); return;
        }

        unset($_SESSION['login_fail']);
        Session::login($user);
        redirect('/dashboard');
    }

    private function locked(): bool {
        $f = $_SESSION['login_fail'] ?? null;
        return $f && $f['count'] >= self::MAX_ATTEMPTS && (time() - $f['first']) < self::LOCK_SECONDS;
    }
    private function fail(): void {
        $f = $_SESSION['login_fail'] ?? ['count' => 0, 'first' => time()];
        if (time() - $f['first'] >= self::LOCK_SECONDS) $f = ['count' => 0, 'first' => time()];
        $f['count']++;
        $_SESSION['login_fail'] = $f;
    }
}
