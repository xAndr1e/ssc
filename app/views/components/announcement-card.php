<article class="card announcement-card">
  <?= img('announcement', 'Announcement thumbnail', 'thumb', 'THUMBNAIL') ?>
  <div class="card-body">
    <time class="meta" datetime="<?= e($a['published_at']) ?>"><?= e(date('F j, Y', strtotime($a['published_at']))) ?></time>
    <h3><?= e($a['title']) ?></h3>
    <p><?= e($a['summary']) ?></p>
    <a class="link-arrow" href="<?= url('/announcements/' . (int)$a['id']) ?>">Read more <?= icon('arrow') ?></a>
  </div>
</article>
