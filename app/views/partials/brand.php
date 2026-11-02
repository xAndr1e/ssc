<a class="brand" href="<?= url('/') ?>">
  <?= img('logo', 'SSC logo', 'brand-logo', 'LOGO') ?>
  <span class="brand-text">
    <strong><?= e(strtoupper(site('name'))) ?></strong>
    <small><?= e(site('school')) ?></small>
    <small><?= e(site('campus')) ?></small>
  </span>
</a>
