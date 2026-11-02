<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title ?? 'Home') ?> | <?= e(site('name')) ?> - <?= e(site('school')) ?></title>
  <meta name="description" content="Official website of the <?= e(site('name')) ?> of <?= e(site('school')) ?>, <?= e(site('campus')) ?>.">
  <link rel="stylesheet" href="<?= url('/assets/css/variables.css') ?>">
  <link rel="stylesheet" href="<?= url('/assets/css/components.css') ?>">
  <link rel="stylesheet" href="<?= url('/assets/css/landing.css') ?>">
  <link rel="icon" href="<?= url('/assets/img/bcp-logo.png') ?>" type="image/x-icon">
</head>
<body>
  <a class="skip-link" href="#main">Skip to content</a>
  <?php View::partial('partials/navbar'); ?>
  <main id="main"><?= $content ?></main>
  <?php View::partial('partials/footer'); ?>
  <script src="<?= url('/assets/js/main.js') ?>" defer></script>
</body>
</html>
