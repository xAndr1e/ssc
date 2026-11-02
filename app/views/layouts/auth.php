<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e($title ?? 'Login') ?> | <?= e(site('name')) ?> Management Portal</title>
  <link rel="stylesheet" href="<?= url('/assets/css/variables.css') ?>">
  <link rel="stylesheet" href="<?= url('/assets/css/components.css') ?>">
  <link rel="stylesheet" href="<?= url('/assets/css/login.css') ?>">
  <link rel="icon" href="<?= url('/assets/img/bcp-logo.png') ?>" type="image/png">
</head>
<body class="ssc-login-body">
  <?= $content ?>
  <script src="<?= url('/assets/js/login.js') ?>" defer></script>
</body>
</html>
