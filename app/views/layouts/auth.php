<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e($title ?? 'Login') ?> | <?= e(site('name')) ?> Management Portal</title>
  <link rel="stylesheet" href="<?= asset_url('css/variables.css') ?>">
  <link rel="stylesheet" href="<?= asset_url('css/components.css') ?>">
  <link rel="stylesheet" href="<?= asset_url('css/login.css') ?>">
  <link rel="icon" href="<?= asset_url('img/bcp-logo.png') ?>" type="image/png">
</head>
<body class="ssc-login-body">
  <?= $content ?>
  <script src="<?= asset_url('js/login.js') ?>" defer></script>
</body>
</html>
