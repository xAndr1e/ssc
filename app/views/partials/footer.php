<footer class="site-footer">
  <div class="container footer-grid">
    <div>
      <?php View::partial('partials/brand'); ?>
      <p class="slogan"><?= e(site('slogan')) ?></p>
      <div class="social" aria-label="Social media">
        <?php foreach (['Facebook', 'Instagram', 'YouTube'] as $s): ?>
          <a href="#" aria-label="<?= $s ?> (placeholder)"><?= icon('share') ?></a>
        <?php endforeach; ?>
      </div>
    </div>
    <div>
      <h3>Quick Links</h3>
      <ul class="footer-links">
        <?php foreach (site('nav') as [$label, $path]): ?>
          <li><a href="<?= url($path) ?>"><?= e($label) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div>
      <h3>Contact Us</h3>
      <ul class="footer-contact">
        <li><?= icon('pin') ?> <?= e(site('contact')['address']) ?></li>
        <li><?= icon('mail') ?> <?= e(site('contact')['email']) ?></li>
        <li><?= icon('phone') ?> <?= e(site('contact')['phone']) ?></li>
      </ul>
    </div>
  </div>
  <div class="footer-bottom">
    <div class="container">
      <span>&copy; <?= date('Y') ?> <?= e(site('name')) ?> - <?= e(site('school')) ?>, <?= e(site('campus')) ?>. All rights reserved.</span>
      <span><a href="<?= url('/privacy') ?>">Privacy Policy</a> &middot; <a href="<?= url('/terms') ?>">Terms of Service</a></span>
    </div>
  </div>
</footer>
