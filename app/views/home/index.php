<?php $heroSrc = asset_file('hero'); ?>
<section class="hero"<?= $heroSrc ? ' style="background-image:url(\'' . e($heroSrc) . '\')"' : '' ?>>
  <div class="hero-overlay"></div>
  <div class="container hero-content">
    <span class="gold-bar"></span>
    <h1>One SSC.<br>One Voice.</h1>
    <p>Empowering the Student Body.<br>Building a Stronger BCP Community.</p>
    <div class="hero-actions">
      <a class="btn btn-gold" href="<?= url('/about') ?>">Explore Our Council</a>
      <a class="btn btn-outline-light" href="<?= url('/officers') ?>">View Officers</a>
    </div>
    <div class="carousel-dots" aria-hidden="true"><i class="on"></i><i></i><i></i></div>
  </div>
  <?php if (!$heroSrc): ?><span class="hero-label">school-campus.jpg placeholder</span><?php endif; ?>
</section>

<section class="quick-access" aria-label="Quick access">
  <div class="container quick-grid">
    <?php foreach ($quickLinks as [$ico, $label, $desc, $link]) View::partial('components/quick-card', compact('ico', 'label', 'desc', 'link')); ?>
  </div>
</section>

<section class="section">
  <div class="container home-grid">
    <div>
      <div class="section-head"><h2>Latest Announcements</h2><a class="link-arrow" href="<?= url('/announcements') ?>">View All <?= icon('arrow') ?></a></div>
      <div class="announcement-grid">
        <?php foreach ($announcements as $a) View::partial('components/announcement-card', ['a' => $a]); ?>
      </div>
    </div>
    <aside>
      <div class="section-head"><h2>Upcoming Events</h2><a class="link-arrow" href="<?= url('/events') ?>">View Calendar <?= icon('arrow') ?></a></div>
      <div class="event-list">
        <?php foreach ($events as $ev) View::partial('components/event-item', ['ev' => $ev]); ?>
      </div>
    </aside>
  </div>
</section>
