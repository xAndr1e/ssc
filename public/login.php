<?php
/**
 * SSC Login Page  (public/login.php)
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Single file: logic and components (as functions) live here.
 * Styles: assets/css/login.css (all classes prefixed "lgn-", page wrapped in .lgn).
 * Paths are relative to /public, so shared assets use ../
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */
function lgn_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------------ */
/* Config                                                              */
/* ------------------------------------------------------------------ */
$site = [
    'school'     => 'Bestlink College of the Philippines',
    'campus'     => 'Bulacan Campus',
    'org'        => 'Supreme Student Council',
    'org_short'  => 'SSC',
    'logo'       => '../assets/img/bcp-logo.png',
    'hero_image' => '../assets/img/campus.jpg',
    'home_url'   => '../index.php',
];

$redirect_after_login = '../dashboard.php'; // change to your dashboard path
$forgot_password_url  = '#';                // change when the reset page exists

/* Already signed in? Skip the form. */
if (!empty($_SESSION['user_id'])) {
    header('Location: ' . $redirect_after_login);
    exit;
}

/* ------------------------------------------------------------------ */
/* Authentication                                                      */
/* ------------------------------------------------------------------ */
/**
 * Replace the body with your real lookup. Return the user row on success, or null.
 *
 * Example (PDO):
 *   $stmt = $pdo->prepare('SELECT id, name, role, password_hash FROM users WHERE email = ? OR student_id = ? LIMIT 1');
 *   $stmt->execute([$identifier, $identifier]);
 *   $user = $stmt->fetch(PDO::FETCH_ASSOC);
 *   if ($user && password_verify($password, $user['password_hash'])) { return $user; }
 */
function lgn_authenticate($identifier, $password)
{
    return null;
}

if (empty($_SESSION['lgn_csrf_token'])) {
    $_SESSION['lgn_csrf_token'] = bin2hex(random_bytes(32));
}

$error      = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $token      = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['lgn_csrf_token'], $token)) {
        $error = 'Your session expired. Please try again.';
    } elseif ($identifier === '' || $password === '') {
        $error = 'Enter your Student ID or email and your password.';
    } else {
        $user = lgn_authenticate($identifier, $password);
        if ($user) {
            session_regenerate_id(true);
            $_SESSION['user_id']   = $user['id'];
            $_SESSION['user_name'] = $user['name'] ?? '';
            $_SESSION['user_role'] = $user['role'] ?? '';
            unset($_SESSION['lgn_csrf_token']);
            header('Location: ' . $redirect_after_login);
            exit;
        }
        $error = 'The Student ID, email, or password is incorrect.';
    }
}

/* ------------------------------------------------------------------ */
/* Components (all in this file)                                       */
/* ------------------------------------------------------------------ */
function lgn_icon($name, $size = 20)
{
    $paths = [
        'user'    => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'lock'    => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'eye'     => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M17.94 17.94A10.1 10.1 0 0 1 12 20c-7 0-11-8-11-8a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A9.1 9.1 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/>',
        'alert'   => '<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>',
        'back'    => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
    ];
    return '<svg class="lgn-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

function lgn_brand($site)
{
    ob_start(); ?>
    <a class="lgn-brand" href="<?= lgn_e($site['home_url']) ?>">
        <span class="lgn-brand__logo">
            <span class="lgn-brand__fallback"><?= lgn_e($site['org_short']) ?></span>
            <img src="<?= lgn_e($site['logo']) ?>" alt="<?= lgn_e($site['school']) ?> logo" onerror="this.remove()">
        </span>
        <span class="lgn-brand__text">
            <span class="lgn-brand__name"><?= lgn_e($site['school']) ?> – <?= lgn_e($site['campus']) ?></span>
            <span class="lgn-brand__org"><?= lgn_e($site['org']) ?> (<?= lgn_e($site['org_short']) ?>)</span>
        </span>
    </a>
    <?php
    return ob_get_clean();
}

function lgn_field($id, $label, $type, $icon, $attrs = '', $value = '', $with_toggle = false)
{
    $input_class = 'lgn-field__input' . ($with_toggle ? ' lgn-field__input--toggle' : '');
    ob_start(); ?>
    <div class="lgn-field">
        <label class="lgn-field__label" for="lgn-<?= lgn_e($id) ?>"><?= lgn_e($label) ?></label>
        <div class="lgn-field__control">
            <span class="lgn-field__icon"><?= lgn_icon($icon) ?></span>
            <input class="<?= $input_class ?>" id="lgn-<?= lgn_e($id) ?>" name="<?= lgn_e($id) ?>" type="<?= lgn_e($type) ?>" value="<?= lgn_e($value) ?>" <?= $attrs ?>>
            <?php if ($with_toggle): ?>
                <button class="lgn-field__toggle" type="button" aria-label="Show password" data-lgn-toggle="lgn-<?= lgn_e($id) ?>">
                    <span class="lgn-field__eye-on"><?= lgn_icon('eye') ?></span>
                    <span class="lgn-field__eye-off"><?= lgn_icon('eye-off') ?></span>
                </button>
            <?php endif; ?>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | <?= lgn_e($site['org']) ?> – <?= lgn_e($site['school']) ?></title>
    <meta name="robots" content="noindex">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/style.css">
    <link rel="icon" href="../assets/bcp-logo.png" type="image/png">
    <!-- Styles: assets/css/login.css (loaded from the stylesheet already linked in your header) -->
</head>
<body>
<div class="lgn">

    <!-- ========================= Branding panel ========================= -->
    <aside class="lgn-panel">
        <img class="lgn-panel__bg" src="<?= lgn_e($site['hero_image']) ?>" alt="" onerror="this.remove()">
        <div class="lgn-panel__overlay"></div>

        <?= lgn_brand($site) ?>

        <div class="lgn-panel__body">
            <p class="lgn-panel__campus"><?= lgn_e($site['school']) ?> – <?= lgn_e($site['campus']) ?></p>
            <h1 class="lgn-panel__title">Supreme Student Council System</h1>
            <p class="lgn-panel__tagline">“United for a stronger, more engaged, and empowered student community.”</p>
        </div>

        <p class="lgn-panel__foot">&copy; <?= date('Y') ?> <?= lgn_e($site['org']) ?>. All rights reserved.</p>
    </aside>

    <!-- ============================ Login form =========================== -->
    <main class="lgn-side">
        <div class="lgn-wrap">
            <a class="lgn-back" href="<?= lgn_e($site['home_url']) ?>"><?= lgn_icon('back', 18) ?>Back to website</a>

            <section class="lgn-card">
                <h2 class="lgn-card__title">Welcome back</h2>
                <p class="lgn-card__sub">Log in to your SSC account to continue.</p>

                <?php if ($error): ?>
                    <div class="lgn-alert" role="alert"><?= lgn_icon('alert', 18) ?><span><?= lgn_e($error) ?></span></div>
                <?php endif; ?>

                <form method="post" action="" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= lgn_e($_SESSION['lgn_csrf_token']) ?>">

                    <?= lgn_field(
                        'identifier', 'Student ID or email', 'text', 'user',
                        'placeholder="Enter your Student ID or email" autocomplete="username" autofocus required',
                        $identifier
                    ) ?>

                    <?= lgn_field(
                        'password', 'Password', 'password', 'lock',
                        'placeholder="Enter your password" autocomplete="current-password" required',
                        '', true
                    ) ?>

                    <div class="lgn-row">
                        <label class="lgn-check">
                            <input class="lgn-check__box" type="checkbox" name="remember" value="1">
                            Remember me
                        </label>
                        <a class="lgn-link" href="<?= lgn_e($forgot_password_url) ?>">Forgot password?</a>
                    </div>

                    <button class="lgn-btn" type="submit">Login</button>
                </form>

                <p class="lgn-help">Having trouble signing in? Contact the SSC office.</p>
            </section>
        </div>
    </main>
</div>

<script>
    (function () {
        document.querySelectorAll('[data-lgn-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-lgn-toggle'));
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.classList.toggle('lgn-field__toggle--visible', show);
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        });
    })();
</script>
</body>
</html>