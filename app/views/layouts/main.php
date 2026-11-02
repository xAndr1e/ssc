<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title ?? 'Home') ?> | <?= e(site('name')) ?> - <?= e(site('school')) ?></title>
  <meta name="description" content="Official website of the <?= e(site('name')) ?> of <?= e(site('school')) ?>, <?= e(site('campus')) ?>.">
  <link rel="stylesheet" href="<?= asset_url('css/variables.css') ?>">
  <link rel="stylesheet" href="<?= asset_url('css/components.css') ?>">
  <link rel="stylesheet" href="<?= asset_url('css/landing.css') ?>">
  <link rel="icon" href="<?= asset_url('img/bcp-logo.png') ?>" type="image/png">
</head>
<body>
  <a class="skip-link" href="#main">Skip to content</a>
  <?php View::partial('partials/navbar'); ?>
  <main id="main"><?= $content ?></main>
  <?php View::partial('partials/footer'); ?>
  <script src="<?= asset_url('js/main.js') ?>" defer></script>
</body>
</html>
