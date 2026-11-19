<?php
/**
 * views/announcement-and-news.php
 * Markup only. Loaded as a fragment inside <main> by portal.php?page=announcement-and-news
 * Logic: controllers/AnnouncementController.php | Data: models/Announcement.php
 * Styles: css/announcement-news.css            | Script: js/announcement-news.js
 */
require_once __DIR__ . '/../controllers/AnnouncementController.php';
require_once __DIR__ . '/../controllers/AnnouncementAdminController.php';

// ---- presentation helpers (formatting only) ----
$h = static function ($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};
$newsUrl = static function (array $params = []): string {
    return 'portal.php?' . http_build_query(array_merge(['page' => 'announcement-and-news'], $params));
};
$safeFile = static function (?string $p): ?string {
    if ($p === null || $p === '' || strpos($p, '..') !== false) return null;
    return preg_match('#^[A-Za-z0-9_\-./]+$#', $p) ? $p : null;
};
$fmtDate = static function (?string $d): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('M j, Y', $t) : '';
};
$fmtSize = static function (int $b): string {
    if ($b >= 1048576) return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024)    return round($b / 1024) . ' KB';
    return $b . ' B';
};
$plural = ['Announcement' => 'Announcements', 'Event' => 'Events', 'Advisory' => 'Advisories', 'News' => 'News'];
$renderCover = static function (?string $path) use ($h, $safeFile): string {
    $p = $safeFile($path);
    return $p
        ? '<img src="' . $h($p) . '" alt="" loading="lazy">'
        : '<span class="ssc-news-cover-ph"><i class="fa-solid fa-bullhorn"></i></span>';
};

$canManage = AnnouncementAdminController::canManage();

$data = (new AnnouncementController())->handle($_GET);
$newsError   = $data['error'];
$categories  = $data['categories'];
$featured    = $data['featured'];
$latest      = $data['latest'];
$detail      = $data['detail'];
$attachments = $data['attachments'];
$totalPages  = $data['totalPages'];
$search      = $data['search'];
$categoryId  = $data['categoryId'];
$pageNo      = $data['pageNo'];
$slug        = $data['slug'];

// ---- management extras (admin/staff only) ----
$flash      = AnnouncementAdminController::takeFlash();
$formState  = $canManage ? AnnouncementAdminController::takeFormState() : null;
$canPublish = AnnouncementAdminController::canPublish();
$csrf       = $canManage ? AnnouncementAdminController::csrfToken() : '';
$drafts     = ($canManage && $slug === '') ? AnnouncementAdminController::draftsForUser() : [];
$toInputDt  = static function (?string $d): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('Y-m-d\TH:i', $t) : '';
};
$json = static function (array $a): string {
    return json_encode($a, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
};
?>
<link rel="stylesheet" href="css/announcement.css">

<div class="ssc-news">
  <div class="ssc-news-head">
    <div class="ssc-news-head-icon"><i class="fa-solid fa-bullhorn"></i></div>
    <div>
      <h1>Announcements and News</h1>
      <p>Stay updated with the latest announcements and news from the SSC.</p>
    </div>
    <?php if ($canManage): ?>
      <button type="button" class="ssc-news-new-btn" data-open-modal><i class="fa-solid fa-plus"></i> New Announcement</button>
    <?php endif; ?>
  </div>

  <?php if ($flash): ?>
    <div class="ssc-news-flash is-<?= $h($flash['type']) ?>" role="status">
      <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
      <?= $h($flash['msg']) ?>
    </div>
  <?php endif; ?>

  <div class="ssc-news-layout">
    <div class="ssc-news-main">

    <?php if ($newsError): ?>
      <div class="ssc-news-error"><i class="fa-solid fa-triangle-exclamation"></i><?= $h($newsError) ?></div>

    <?php elseif ($slug !== ''): ?>
      <a class="ssc-news-back" href="<?= $h($newsUrl()) ?>"><i class="fa-solid fa-arrow-left"></i> Back to all news</a>
      <?php if (!$detail): ?>
        <div class="ssc-news-empty"><i class="fa-regular fa-file-lines"></i>This announcement is not available or is no longer published.</div>
      <?php else: ?>
        <article class="ssc-news-article">
          <?php if ($safeFile($detail['cover_image'])): ?>
            <div class="ssc-news-article-cover"><img src="<?= $h($safeFile($detail['cover_image'])) ?>" alt=""></div>
          <?php endif; ?>
          <div class="ssc-news-article-body">
            <span class="ssc-news-cat"><?= $h($detail['category_name']) ?></span>
            <h1><?= $h($detail['title']) ?></h1>
            <div class="ssc-news-article-meta">
              <span><i class="fa-regular fa-calendar"></i>Published <?= $h($fmtDate($detail['display_date'])) ?></span>
              <?php if (!empty($detail['event_date'])): ?>
                <span><i class="fa-solid fa-clock"></i>Event: <?= $h(date('M j, Y g:i A', strtotime($detail['event_date']))) ?></span>
              <?php endif; ?>
              <?php if (!empty($detail['location'])): ?>
                <span><i class="fa-solid fa-location-dot"></i><?= $h($detail['location']) ?></span>
              <?php endif; ?>
            </div>
            <div class="ssc-news-content"><?= nl2br($h($detail['content'])) ?></div>

            <?php if ($attachments): ?>
              <div class="ssc-news-files">
                <h4><i class="fa-solid fa-paperclip"></i> Attachments</h4>
                <?php foreach ($attachments as $f): $fp = $safeFile($f['file_path']); if (!$fp) continue; ?>
                  <a class="ssc-news-file" href="<?= $h($fp) ?>" target="_blank" rel="noopener" download>
                    <i class="fa-solid fa-file-arrow-down"></i>
                    <span><?= $h($f['file_name']) ?><small><?= $h($fmtSize((int) $f['file_size'])) ?></small></span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </article>
      <?php endif; ?>

    <?php else: ?>

      <?php if ($drafts): ?>
        <section class="ssc-news-drafts">
          <div class="ssc-news-sec-head"><h2>Drafts</h2></div>
          <ul class="ssc-news-draft-list">
            <?php foreach ($drafts as $dr):
              $payload = $json([
                  'id' => (int) $dr['announcement_id'], 'title' => $dr['title'], 'category_id' => (int) $dr['category_id'],
                  'visibility' => $dr['visibility'], 'summary' => $dr['summary'], 'content' => $dr['content'],
                  'location' => (string) $dr['location'], 'event_date' => $toInputDt($dr['event_date']),
                  'publish_at' => $toInputDt($dr['publish_at']), 'expires_at' => $toInputDt($dr['expires_at']),
                  'is_featured' => (int) $dr['is_featured'], 'has_cover' => !empty($dr['cover_image']),
                  'attachment_count' => (int) $dr['attachment_count'],
              ]); ?>
              <li class="ssc-news-draft">
                <div>
                  <strong><?= $h($dr['title']) ?></strong>
                  <small><?= $h($dr['category_name']) ?> · Saved <?= $h($fmtDate($dr['created_at'])) ?></small>
                </div>
                <div class="ssc-news-draft-actions">
                  <button type="button" class="ssc-news-small-btn" data-open-modal data-announcement="<?= $h($payload) ?>"><i class="fa-solid fa-pen"></i> Edit</button>
                  <?php if ($canPublish): ?>
                    <form method="post" action="<?= $h(AnnouncementAdminController::actionUrl()) ?>">
                      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                      <input type="hidden" name="action" value="publish">
                      <input type="hidden" name="id" value="<?= (int) $dr['announcement_id'] ?>">
                      <button type="submit" class="ssc-news-small-btn is-primary"><i class="fa-solid fa-paper-plane"></i> Publish</button>
                    </form>
                  <?php endif; ?>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>

      <?php if ($featured): ?>
        <div class="ssc-news-featured-wrap">
          <div class="ssc-news-featured-track" id="sscNewsTrack">
            <?php foreach ($featured as $f): ?>
              <section class="ssc-news-featured">
                <div class="ssc-news-featured-cover"><?= $renderCover($f['cover_image']) ?></div>
                <div class="ssc-news-featured-body">
                  <span class="ssc-news-badge"><i class="fa-solid fa-star"></i> Featured Announcement</span>
                  <h2><?= $h($f['title']) ?></h2>
                  <p><?= $h($f['summary']) ?></p>
                  <div class="ssc-news-meta">
                    <span><i class="fa-regular fa-calendar"></i><?= $h($fmtDate($f['event_date'] ?: $f['display_date'])) ?></span>
                    <?php if (!empty($f['location'])): ?>
                      <span><i class="fa-solid fa-location-dot"></i><?= $h($f['location']) ?></span>
                    <?php endif; ?>
                  </div>
                  <a class="ssc-news-btn" href="<?= $h($newsUrl(['slug' => $f['slug']])) ?>">Read More <i class="fa-solid fa-arrow-right"></i></a>
                </div>
              </section>
            <?php endforeach; ?>
          </div>
          <?php if (count($featured) > 1): ?>
            <div class="ssc-news-nav">
              <button type="button" data-dir="-1" aria-label="Previous"><i class="fa-solid fa-chevron-left"></i></button>
              <button type="button" data-dir="1" aria-label="Next"><i class="fa-solid fa-chevron-right"></i></button>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="ssc-news-sec-head" id="latest-news">
        <h2>Latest News</h2>
        <a class="ssc-news-viewall" href="<?= $h($newsUrl()) ?>#latest-news">View All News <i class="fa-solid fa-arrow-right"></i></a>
      </div>

      <div class="ssc-news-toolbar">
        <div class="ssc-news-filters">
          <a class="ssc-news-chip <?= $categoryId === 0 ? 'is-active' : '' ?>"
             href="<?= $h($newsUrl($search !== '' ? ['q' => $search] : [])) ?>">All</a>
          <?php foreach ($categories as $c):
            $label = $plural[$c['category_name']] ?? $c['category_name'];
            $qs = ['category' => (int) $c['category_id']];
            if ($search !== '') $qs['q'] = $search; ?>
            <a class="ssc-news-chip <?= $categoryId === (int) $c['category_id'] ? 'is-active' : '' ?>"
               href="<?= $h($newsUrl($qs)) ?>"><?= $h($label) ?></a>
          <?php endforeach; ?>
        </div>
        <form class="ssc-news-search" method="get" action="portal.php" role="search">
          <input type="hidden" name="page" value="announcement-and-news">
          <?php if ($categoryId > 0): ?><input type="hidden" name="category" value="<?= (int) $categoryId ?>"><?php endif; ?>
          <i class="fa-solid fa-magnifying-glass"></i>
          <input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search announcements…" maxlength="100" aria-label="Search announcements">
        </form>
      </div>

      <?php if (!$latest): ?>
        <div class="ssc-news-empty">
          <i class="fa-regular fa-newspaper"></i>
          <?= ($search !== '' || $categoryId > 0)
              ? 'No announcements match your search or filter.'
              : 'There are no announcements yet. Please check back soon.' ?>
        </div>
      <?php else: ?>
        <div class="ssc-news-list">
          <?php foreach ($latest as $n): ?>
            <a class="ssc-news-card" href="<?= $h($newsUrl(['slug' => $n['slug']])) ?>">
              <div class="ssc-news-thumb"><?= $renderCover($n['cover_image']) ?></div>
              <div>
                <span class="ssc-news-cat"><?= $h($n['category_name']) ?></span>
                <h3><?= $h($n['title']) ?></h3>
                <p><?= $h($n['summary']) ?></p>
                <span class="ssc-news-date"><i class="fa-regular fa-calendar"></i><?= $h($fmtDate($n['display_date'])) ?></span>
              </div>
              <span class="ssc-news-go" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></span>
            </a>
          <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
          <nav class="ssc-news-pager" aria-label="Pagination">
            <?php for ($i = 1; $i <= $totalPages; $i++):
              $qs = ['p' => $i];
              if ($categoryId > 0) $qs['category'] = $categoryId;
              if ($search !== '')  $qs['q'] = $search; ?>
              <?php if ($i === $pageNo): ?>
                <span class="is-current"><?= $i ?></span>
              <?php else: ?>
                <a href="<?= $h($newsUrl($qs)) ?>#latest-news"><?= $i ?></a>
              <?php endif; ?>
            <?php endfor; ?>
          </nav>
        <?php endif; ?>
      <?php endif; ?>

    <?php endif; ?>
    </div>

    <aside class="ssc-news-side">
      <div class="ssc-news-concern">
        <i class="fa-solid fa-comments big"></i>
        <h3>Have a Concern?</h3>
        <p>Submit a ticket through the Student Concern and Grievance module.</p>
        <a class="ssc-news-btn" href="portal.php?page=student-concern">Submit a Concern <i class="fa-solid fa-arrow-right"></i></a>
      </div>
    </aside>
  </div>
  <?php if ($canManage): ?>
    <dialog class="ssc-news-modal" id="sscAnnModal"<?= $formState ? ' data-old="' . $h($json(['id' => (int) $formState['id']] + $formState['values'])) . '"' : '' ?>>
      <form id="sscAnnForm" class="ssc-news-modal-box" method="post" action="<?= $h(AnnouncementAdminController::actionUrl()) ?>" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="announcement_id" value="0">

        <div class="ssc-news-modal-head">
          <h2 id="sscAnnModalTitle">New Announcement</h2>
          <button type="button" class="ssc-news-modal-close" data-close-modal aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="ssc-news-modal-body">
          <?php if ($formState && !empty($formState['errors'])): ?>
            <div class="ssc-news-flash is-error" role="alert">
              <i class="fa-solid fa-circle-exclamation"></i>
              <ul>
                <?php foreach ($formState['errors'] as $msg): ?><li><?= $h($msg) ?></li><?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
          <?php if (!$canPublish): ?>
            <div class="ssc-news-flash is-info"><i class="fa-solid fa-circle-info"></i> Your account saves drafts only. An admin will review and publish.</div>
          <?php endif; ?>

          <label class="ssc-news-field">
            <span>Title</span>
            <input type="text" name="title" maxlength="200" required>
          </label>

          <div class="ssc-news-row">
            <label class="ssc-news-field">
              <span>Category</span>
              <select name="category_id" required>
                <option value="">Select…</option>
                <?php foreach ($categories as $c): ?>
                  <option value="<?= (int) $c['category_id'] ?>"><?= $h($c['category_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="ssc-news-field">
              <span>Audience</span>
              <select name="visibility">
                <option value="public">Everyone</option>
                <option value="officers">Officers only</option>
              </select>
            </label>
          </div>

          <label class="ssc-news-field">
            <span>Summary <em id="sscSummaryCount">0/500</em></span>
            <textarea name="summary" rows="2" maxlength="500" required id="sscSummary"></textarea>
          </label>

          <label class="ssc-news-field">
            <span>Content</span>
            <textarea name="content" rows="7" required></textarea>
          </label>

          <div class="ssc-news-row">
            <label class="ssc-news-field">
              <span>Location <em>optional</em></span>
              <input type="text" name="location" maxlength="255">
            </label>
            <label class="ssc-news-field">
              <span>Event date <em>optional</em></span>
              <input type="datetime-local" name="event_date">
            </label>
          </div>

          <?php if ($canPublish): ?>
            <div class="ssc-news-row">
              <label class="ssc-news-field">
                <span>Publish date <em>empty = now</em></span>
                <input type="datetime-local" name="publish_at">
              </label>
              <label class="ssc-news-field">
                <span>Expires <em>optional</em></span>
                <input type="datetime-local" name="expires_at">
              </label>
            </div>
            <label class="ssc-news-check">
              <input type="checkbox" name="is_featured" value="1">
              <span>Feature this announcement</span>
            </label>
          <?php endif; ?>

          <div class="ssc-news-field">
            <span>Cover image <em>JPG, PNG or WebP · max 3 MB</em></span>
            <img class="ssc-news-cover-preview" id="sscCoverPreview" alt="" hidden>
            <input type="file" name="cover" id="sscCover" accept="image/jpeg,image/png,image/webp">
          </div>

          <div class="ssc-news-field">
            <span>Attachments <em>PDF, Word, Excel, PowerPoint, JPG, PNG · max 5 MB each · up to 5</em></span>
            <input type="file" name="attachments[]" id="sscFiles" multiple accept=".pdf,.docx,.xlsx,.pptx,.jpg,.jpeg,.png">
          </div>

          <p class="ssc-news-modal-note" id="sscAnnExisting" hidden></p>
        </div>

        <div class="ssc-news-modal-foot">
          <button type="button" class="ssc-news-small-btn" data-close-modal>Cancel</button>
          <button type="submit" name="intent" value="draft" class="ssc-news-small-btn"><i class="fa-regular fa-floppy-disk"></i> <?= $canPublish ? 'Save as Draft' : 'Save Draft' ?></button>
          <?php if ($canPublish): ?>
            <button type="submit" name="intent" value="publish" class="ssc-news-small-btn is-primary"><i class="fa-solid fa-paper-plane"></i> Publish</button>
          <?php endif; ?>
        </div>
      </form>
    </dialog>
  <?php endif; ?>
</div>

<script src="js/announcement-news.js" defer></script>