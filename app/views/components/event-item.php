<?php $t = strtotime($ev['starts_at']); ?>
<article class="card event-item">
  <div class="date-badge" aria-hidden="true"><span><?= strtoupper(date('M', $t)) ?></span><strong><?= date('j', $t) ?></strong></div>
  <div class="event-info">
    <h3><?= e($ev['title']) ?></h3>
    <p class="meta"><?= icon('clock') ?> <?= e($ev['time']) ?></p>
    <p class="meta"><?= icon('pin') ?> <?= e($ev['location']) ?></p>
    <a class="link-arrow" href="<?= url('/events/' . (int)$ev['id']) ?>">View details <?= icon('arrow') ?></a>
  </div>
</article>
