<?php
/**
 * SSC Login Page  (public/login.php)
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Single file: logic, components, CSS, and JS all live here.
 * Paths are relative to /public, so shared assets use ../
 */

session_start();

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */
function e($value)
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
function authenticate($identifier, $password)
{
    return null;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error      = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $token      = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'Your session expired. Please try again.';
    } elseif ($identifier === '' || $password === '') {
        $error = 'Enter your Student ID or email and your password.';
    } else {
        $user = authenticate($identifier, $password);
        if ($user) {
            session_regenerate_id(true);
            $_SESSION['user_id']   = $user['id'];
            $_SESSION['user_name'] = $user['name'] ?? '';
            $_SESSION['user_role'] = $user['role'] ?? '';
            unset($_SESSION['csrf_token']);
            header('Location: ' . $redirect_after_login);
            exit;
        }
        $error = 'The Student ID, email, or password is incorrect.';
    }
}

/* ------------------------------------------------------------------ */
/* Components (all in this file)                                       */
/* ------------------------------------------------------------------ */
function icon($name, $size = 20)
{
    $paths = [
        'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'lock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'eye'  => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M17.94 17.94A10.1 10.1 0 0 1 12 20c-7 0-11-8-11-8a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A9.1 9.1 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/>',
        'alert' => '<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>',
        'back' => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
    ];
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

function brand($site, $variant = 'panel')
{
    ob_start(); ?>
    <a class="brand brand--<?= e($variant) ?>" href="<?= e($site['home_url']) ?>">
        <span class="brand__logo">
            <span class="brand__fallback"><?= e($site['org_short']) ?></span>
            <img src="<?= e($site['logo']) ?>" alt="<?= e($site['school']) ?> logo" onerror="this.remove()">
        </span>
        <span class="brand__text">
            <strong><?= e($site['school']) ?> – <?= e($site['campus']) ?></strong>
            <span><?= e($site['org']) ?> (<?= e($site['org_short']) ?>)</span>
        </span>
    </a>
    <?php
    return ob_get_clean();
}

function form_field($id, $label, $type, $icon, $attrs = '', $value = '', $with_toggle = false)
{
    ob_start(); ?>
    <div class="field">
        <label for="<?= e($id) ?>"><?= e($label) ?></label>
        <div class="field__control">
            <span class="field__icon"><?= icon($icon) ?></span>
            <input id="<?= e($id) ?>" name="<?= e($id) ?>" type="<?= e($type) ?>" value="<?= e($value) ?>" <?= $attrs ?>>
            <?php if ($with_toggle): ?>
                <button class="field__toggle" type="button" aria-label="Show password" data-toggle-password="<?= e($id) ?>">
                    <span class="eye-on"><?= icon('eye') ?></span>
                    <span class="eye-off"><?= icon('eye-off') ?></span>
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
    <title>Login | <?= e($site['org']) ?> – <?= e($site['school']) ?></title>
    <meta name="robots" content="noindex">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/login.css">
    <link rel="icon" href="../assets/bcp-logo.png" type="image/png">
</head>
<body>

<div class="login">

    <!-- ========================= Branding panel ========================= -->
    <aside class="panel">
        <img class="panel__bg" src="<?= e($site['hero_image']) ?>" alt="" onerror="this.remove()">
        <div class="panel__overlay"></div>

        <?= brand($site, 'panel') ?>

        <div class="panel__body">
            <p class="panel__campus"><?= e($site['school']) ?> – <?= e($site['campus']) ?></p>
            <h1>Supreme Student Council System</h1>
            <p class="panel__tagline">“United for a stronger, more engaged, and empowered student community.”</p>
        </div>

        <p class="panel__foot">&copy; <?= date('Y') ?> <?= e($site['org']) ?>. All rights reserved.</p>
    </aside>

    <!-- ============================ Login form =========================== -->
    <main class="form-side">
        <div class="form-wrap">
            <a class="back-link" href="<?= e($site['home_url']) ?>"><?= icon('back', 18) ?>Back to website</a>

            <section class="card">
                <h2>Welcome back</h2>
                <p class="card__sub">Log in to your SSC account to continue.</p>

                <?php if ($error): ?>
                    <div class="alert" role="alert"><?= icon('alert', 18) ?><span><?= e($error) ?></span></div>
                <?php endif; ?>

                <form method="post" action="" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                    <?= form_field(
                        'identifier', 'Student ID or email', 'text', 'user',
                        'placeholder="Enter your Student ID or email" autocomplete="username" autofocus required',
                        $identifier
                    ) ?>

                    <?= form_field(
                        'password', 'Password', 'password', 'lock',
                        'placeholder="Enter your password" autocomplete="current-password" required',
                        '', true
                    ) ?>

                    <div class="row">
                        <label class="check">
                            <input type="checkbox" name="remember" value="1">
                            Remember me
                        </label>
                        <a class="text-link" href="<?= e($forgot_password_url) ?>">Forgot password?</a>
                    </div>

                    <button class="btn" type="submit">Login</button>
                </form>

                <p class="help">Having trouble signing in? Contact the SSC office.</p>
            </section>
        </div>
    </main>
</div>

<script>
    (function () {
        document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-toggle-password'));
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.classList.toggle('is-visible', show);
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        });
    })();
</script>
</body>
</html>