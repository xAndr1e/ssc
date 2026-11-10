<?php
require_once __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../models/User.php';

/**
 * Handles the SSC login form and logout.
 */
class LoginController
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    private User $users;
    private string $dashboardUrl;
    private string $loginUrl;

    public function __construct(
        User $users,
        string $dashboardUrl = '../views/dashboard.php',
        string $loginUrl = '../public/login.php'
    ) {
        $this->users        = $users;
        $this->dashboardUrl = $dashboardUrl;
        $this->loginUrl     = $loginUrl;
    }

    /**
     * Call this at the top of public/login.php (after Session::start()).
     * Returns the data the view needs: error, old_username, csrf_token.
     */
    public function handle(): array
    {
        if (Session::isLoggedIn()) {
            $this->redirect($this->dashboardUrl);
        }

        $data = [
            'error'        => Session::getFlash('error'),
            'old_username' => '',
        ];

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $data['error']        = $this->authenticate();
            $data['old_username'] = trim((string) ($_POST['username'] ?? ''));
        }

        $data['csrf_token'] = Session::csrfToken();
        return $data;
    }

    /**
     * Validates credentials. Redirects on success; returns an error message on failure.
     */
    private function authenticate(): ?string
    {
        if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
            return 'Your form expired. Please try again.';
        }

        $login    = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($login === '' || $password === '') {
            return 'Please enter your username and password.';
        }

        $generic = 'Invalid username or password.';
        $user    = $this->users->findByLogin($login);

        if ($user === null) {
            // Spend roughly the same time as a real check so timing doesn't reveal valid usernames.
            password_verify($password, password_hash('dummy-password', PASSWORD_DEFAULT));
            return $generic;
        }

        if ($this->users->isLocked($user)) {
            return 'Too many failed attempts. Please try again in a few minutes.';
        }

        if (!password_verify($password, $user['password_hash'])) {
            $this->users->recordFailedLogin((int) $user['user_id'], self::MAX_ATTEMPTS, self::LOCK_MINUTES);
            return $generic;
        }

        if ($user['status'] !== 'active') {
            return 'This account is not active. Please contact the administrator.';
        }

        // Success
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int) $user['user_id'], $password);
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $this->users->recordSuccessfulLogin((int) $user['user_id'], $ip);

        $roles = $this->users->getRoles((int) $user['user_id']);
        Session::login($user, $roles);

        $this->redirect($this->dashboardUrl);
        return null; // unreachable
    }

    /** Logout: expects a POST with a valid csrf_token. */
    public function logout(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
            Session::logout();
        }
        $this->redirect($this->loginUrl);
    }

    private function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}