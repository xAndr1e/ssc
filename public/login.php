<?php
// Must use the same cookie settings as controllers/LoginController.php,
// otherwise the two scripts end up with different sessions.
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$loginError  = $_SESSION['login_error'] ?? null;
$lockSeconds = (int)($_SESSION['login_lock_seconds'] ?? 0);
unset($_SESSION['login_error'], $_SESSION['login_lock_seconds']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | Supreme Student Council – Bestlink College of the Philippines</title>
    <meta name="robots" content="noindex">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <link rel="icon" href="../assets/img/bcp-logo.png" type="image/png">
</head>
<body>
<div class="lgn">

    <!-- ========================= Branding panel ========================= -->
    <aside class="lgn-panel">
        <img class="lgn-panel__bg" src="../assets/img/campus.jpg" alt="" onerror="this.remove()">
        <div class="lgn-panel__overlay"></div>

        <a class="lgn-brand" href="../index.php">
            <span class="lgn-brand__logo">
                <span class="lgn-brand__fallback">SSC</span>
                <img src="../assets/img/bcp-logo.png" alt="Bestlink College of the Philippines logo" onerror="this.remove()">
            </span>
            <span class="lgn-brand__text">
                <span class="lgn-brand__name">Bestlink College of the Philippines – Bulacan Campus</span>
                <span class="lgn-brand__org">Supreme Student Council (SSC)</span>
            </span>
        </a>

        <div class="lgn-panel__body">
            <p class="lgn-panel__campus">Bestlink College of the Philippines – Bulacan Campus</p>
            <h1 class="lgn-panel__title">Supreme Student Council System</h1>
            <p class="lgn-panel__tagline">“United for a stronger, more engaged, and empowered student community.”</p>
        </div>

        <p class="lgn-panel__foot">&copy; 2026 Supreme Student Council. All rights reserved.</p>
    </aside>

    <!-- ============================ Login form =========================== -->
    <main class="lgn-side">
        <div class="lgn-wrap">
            <a class="lgn-back" href="../index.php">
                <svg class="lgn-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>Back to website
            </a>

            <section class="lgn-card">
                <h2 class="lgn-card__title">Welcome back</h2>
                <p class="lgn-card__sub">Log in to your SSC account to continue.</p>

                <?php if ($loginError): ?>
                <div class="lgn-alert" role="alert">
                    <svg class="lgn-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                    <span>
                        <?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($lockSeconds > 0): ?>
                            <span class="lgn-alert__countdown" data-seconds="<?= $lockSeconds ?>">Try again in <?= sprintf('%02d:%02d', intdiv($lockSeconds, 60), $lockSeconds % 60) ?>.</span>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>

                <form method="post" action="../controllers/LoginController.php" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                    <!-- Student ID or email -->
                    <div class="lgn-field">
                        <label class="lgn-field__label" for="lgn-identifier">Student ID or email</label>
                        <div class="lgn-field__control">
                            <span class="lgn-field__icon">
                                <svg class="lgn-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            </span>
                            <input class="lgn-field__input" id="lgn-identifier" name="identifier" type="text" placeholder="Enter your Student ID or email" autocomplete="username" autofocus required>
                        </div>
                    </div>

                    <!-- Password -->
                    <div class="lgn-field">
                        <label class="lgn-field__label" for="lgn-password">Password</label>
                        <div class="lgn-field__control">
                            <span class="lgn-field__icon">
                                <svg class="lgn-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            </span>
                            <input class="lgn-field__input lgn-field__input--toggle" id="lgn-password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" required>
                            <button class="lgn-field__toggle" type="button" aria-label="Show password" data-lgn-toggle="lgn-password">
                                <span class="lgn-field__eye-on">
                                    <svg class="lgn-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                </span>
                                <span class="lgn-field__eye-off">
                                    <svg class="lgn-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.1 10.1 0 0 1 12 20c-7 0-11-8-11-8a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A9.1 9.1 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>
                                </span>
                            </button>
                        </div>
                    </div>

                    <div class="lgn-row">
                        <label class="lgn-check">
                            <input class="lgn-check__box" type="checkbox" name="remember" value="1">
                            Remember me
                        </label>
                        <a class="lgn-link" href="#">Forgot password?</a>
                    </div>

                    <button class="lgn-btn" type="submit">Login</button>
                </form>

                <p class="lgn-help">Having trouble signing in? Contact the SSC office.</p>
            </section>
        </div>
    </main>
</div>

<script src="../js/login.js" defer></script>
</body>
</html>