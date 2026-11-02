<header class="site-header">
  <nav class="navbar container" aria-label="Main navigation">
    <?php View::partial('partials/brand'); ?>
    <button class="nav-toggle" aria-expanded="false" aria-controls="nav-menu" aria-label="Toggle menu"><?= icon('menu') ?></button>
    <ul class="nav-menu" id="nav-menu">
      <?php foreach (site('nav') as [$label, $path]): ?>
        <li><a href="<?= url($path) ?>"<?= $path === '/' ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
      <?php endforeach; ?>
      <li><a class="btn btn-gold btn-sm" href="<?= url(site('login_url')) ?>">Login</a></li>
    </ul>
  </nav>
</header>
