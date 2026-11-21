<?php
/**
 * views/announcement-and-news.php
 * Fragment loaded inside <main> by portal.php?page=announcement-and-news (no <html>/<head>/<body>).
 * Markup only. Logic: controllers/AnnouncementController.php (reading) and
 * controllers/AnnouncementAdminController.php (create/publish/archive, posted to announcement-action.php).
 * Data: models/Announcement.php | Styles: css/announcement-news.css | Script: js/announcement-news.js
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
$toInputDt = static function (?string $d): string {
    $t = $d ? strtotime($d) : false;
    return $t ? date('Y-m-d\TH:i', $t) : '';
};
$json = static function (array $a): string {
    return json_encode($a, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
};
$renderThumb = static function (?string $path) use ($h, $safeFile): string {
    $p = $safeFile($path);
    return $p
        ? '<img src="' . $h($p) . '" alt="" loading="lazy">'
        : '<span class="ssc-ann-thumb-ph"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i></span>';
};
$badgeFor = ['published' => 'success', 'scheduled' => 'info', 'draft' => 'muted', 'archived' => 'warning', 'expired' => 'danger'];

// ---- data ----
$canManage  = AnnouncementAdminController::canManage();
$canPublish = AnnouncementAdminController::canPublish();
$csrf       = $canManage ? AnnouncementAdminController::csrfToken() : '';
$actionUrl  = AnnouncementAdminController::actionUrl();
$flash      = AnnouncementAdminController::takeFlash();
$formState  = $canManage ? AnnouncementAdminController::takeFormState() : null;

$data = (new AnnouncementController())->handle($_GET, $canManage);

$newsError   = $data['error'];
$categories  = $data['categories'];
$featured    = $data['featured'];
$latest      = $data['latest'];
$detail      = $data['detail'];
$attachments = $data['attachments'];
$totalPages  = $data['totalPages'];
$search      = $data['search'];
$categoryId  = $data['categoryId'];
$statusTab   = $data['statusTab'];
$pageNo      = $data['pageNo'];
$slug        = $data['slug'];

/** Small POST form button used for row actions. */
$postBtn = static function (string $action, int $id, string $label, string $icon, string $confirm = '') use ($h, $csrf, $actionUrl): string {
    return '<form method="post" action="' . $h($actionUrl) . '" class="ssc-ann-inline">'
        . '<input type="hidden" name="csrf" value="' . $h($csrf) . '">'
        . '<input type="hidden" name="action" value="' . $h($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" class="ssc-ann-btn ssc-ann-btn-sm"'
        . ($confirm !== '' ? ' data-confirm="' . $h($confirm) . '"' : '') . '>'
        . '<i class="fa-solid ' . $h($icon) . '" aria-hidden="true"></i> ' . $h($label) . '</button></form>';
};
?>
<link rel="stylesheet" href="css/announcement.css">

<section class="ssc-ann-page" id="sscAnnPage">

    <div class="ssc-ann-head">
        <div>
            <h2 class="ssc-ann-title">Announcements and News</h2>
            <p class="ssc-ann-sub">Stay updated with the latest announcements and news from the SSC.</p>
        </div>
        <?php if ($canManage): ?>
            <button type="button" class="ssc-ann-btn ssc-ann-btn-primary" data-open-modal>
                <i class="fa-solid fa-plus" aria-hidden="true"></i> New announcement
            </button>
        <?php endif; ?>
    </div>

    <?php if ($flash): ?>
        <div class="ssc-ann-alert<?= $flash['type'] === 'error' ? ' is-error' : '' ?>" role="status"><?= $h($flash['msg']) ?></div>
    <?php endif; ?>

    <?php if ($newsError): ?>
        <div class="ssc-ann-card"><p class="ssc-ann-empty"><?= $h($newsError) ?></p></div>

    <?php elseif ($slug !== ''): ?>
        <!-- ===== Announcement page ===== -->
        <div>
            <a class="ssc-ann-back" href="<?= $h($newsUrl()) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to all announcements</a>
        </div>
        <?php if (!$detail): ?>
            <div class="ssc-ann-card"><p class="ssc-ann-empty">This announcement is not available or is no longer published.</p></div>
        <?php else: ?>
            <article class="ssc-ann-card ssc-ann-article">
                <?php if ($safeFile($detail['cover_image'])): ?>
                    <div class="ssc-ann-article-cover"><img src="<?= $h($safeFile($detail['cover_image'])) ?>" alt=""></div>
                <?php endif; ?>
                <div class="ssc-ann-article-body">
                    <span class="ssc-ann-cat"><?= $h($detail['category_name']) ?></span>
                    <h3 class="ssc-ann-article-title"><?= $h($detail['title']) ?></h3>
                    <div class="ssc-ann-article-meta">
                        <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> Published <?= $h($fmtDate($detail['display_date'])) ?></span>
                        <?php if (!empty($detail['event_date'])): ?>
                            <span><i class="fa-solid fa-clock" aria-hidden="true"></i> Event: <?= $h(date('M j, Y g:i A', strtotime($detail['event_date']))) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($detail['location'])): ?>
                            <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= $h($detail['location']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($canPublish): ?>
                        <div class="ssc-ann-article-actions">
                            <?= $postBtn('archive', (int) $detail['announcement_id'], 'Archive', 'fa-box-archive', 'Archive this announcement? It will no longer be visible to anyone.') ?>
                        </div>
                    <?php endif; ?>
                    <div class="ssc-ann-content"><?= nl2br($h($detail['content'])) ?></div>

                    <?php if ($attachments): ?>
                        <div class="ssc-ann-files">
                            <h4><i class="fa-solid fa-paperclip" aria-hidden="true"></i> Attachments</h4>
                            <?php foreach ($attachments as $f): $fp = $safeFile($f['file_path']); if (!$fp) continue; ?>
                                <a class="ssc-ann-file" href="<?= $h($fp) ?>" target="_blank" rel="noopener" download>
                                    <i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i>
                                    <span><?= $h($f['file_name']) ?><small><?= $h($fmtSize((int) $f['file_size'])) ?></small></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </article>
        <?php endif; ?>

    <?php else: ?>
        <!-- ===== Filters ===== -->
        <form class="ssc-ann-filters<?= $canManage ? '' : ' is-public' ?>" method="get" action="portal.php" role="search">
            <input type="hidden" name="page" value="announcement-and-news">
            <label class="ssc-ann-search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" value="<?= $h($search) ?>" maxlength="100" placeholder="Search title or keywords" aria-label="Search announcements">
            </label>
            <select name="category" data-autosubmit aria-label="Filter by category">
                <option value="">All categories</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int) $c['category_id'] ?>" <?= $categoryId === (int) $c['category_id'] ? 'selected' : '' ?>><?= $h($c['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($canManage): ?>
                <select name="status" data-autosubmit aria-label="Filter by status">
                    <option value="">Any status</option>
                    <?php foreach (['published' => 'Published', 'scheduled' => 'Scheduled', 'draft' => 'Draft', 'archived' => 'Archived'] as $k => $label): ?>
                        <option value="<?= $h($k) ?>" <?= $statusTab === $k ? 'selected' : '' ?>><?= $h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </form>

        <!-- ===== Featured ===== -->
        <?php if ($featured): ?>
            <div class="ssc-ann-featured-wrap">
                <div class="ssc-ann-featured-track" id="sscAnnTrack">
                    <?php foreach ($featured as $f): ?>
                        <section class="ssc-ann-featured">
                            <div class="ssc-ann-featured-cover"><?= $renderThumb($f['cover_image']) ?></div>
                            <div class="ssc-ann-featured-body">
                                <span class="ssc-ann-badge ssc-ann-badge-light"><i class="fa-solid fa-star" aria-hidden="true"></i> Featured announcement</span>
                                <h3><?= $h($f['title']) ?></h3>
                                <p><?= $h($f['summary']) ?></p>
                                <div class="ssc-ann-featured-meta">
                                    <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= $h($fmtDate($f['event_date'] ?: $f['display_date'])) ?></span>
                                    <?php if (!empty($f['location'])): ?>
                                        <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= $h($f['location']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <a class="ssc-ann-btn ssc-ann-btn-light" href="<?= $h($newsUrl(['slug' => $f['slug']])) ?>">Read more <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
                <?php if (count($featured) > 1): ?>
                    <div class="ssc-ann-nav">
                        <button type="button" data-dir="-1" aria-label="Previous"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
                        <button type="button" data-dir="1" aria-label="Next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- ===== List ===== -->
        <div class="ssc-ann-card">
            <?php if (!$latest): ?>
                <p class="ssc-ann-empty">
                    <?= ($search !== '' || $categoryId > 0 || $statusTab !== '')
                        ? 'No announcements match these filters. Clear a filter or add an announcement.'
                        : 'There are no announcements yet. Please check back soon.' ?>
                </p>
            <?php else: ?>
                <table class="ssc-ann-table">
                    <thead>
                        <tr>
                            <th>Announcement</th>
                            <th>Category</th>
                            <th>Date</th>
                            <?php if ($canManage): ?><th>Status</th><?php endif; ?>
                            <th><span class="ssc-ann-sr">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($latest as $n):
                        $id = (int) $n['announcement_id'];
                        [$stateKey, $stateLabel] = $canManage ? AnnouncementAdminController::stateOf($n) : ['published', 'Published'];
                        $isLive = $stateKey === 'published';
                        $payload = $canManage ? $json([
                            'id' => $id, 'status' => $n['status'], 'title' => $n['title'], 'category_id' => (int) $n['category_id'],
                            'visibility' => $n['visibility'], 'summary' => $n['summary'], 'content' => $n['content'],
                            'location' => (string) $n['location'], 'event_date' => $toInputDt($n['event_date']),
                            'publish_at' => $toInputDt($n['publish_at']), 'expires_at' => $toInputDt($n['expires_at']),
                            'is_featured' => (int) $n['is_featured'], 'has_cover' => !empty($n['cover_image']),
                            'attachment_count' => (int) $n['attachment_count'],
                        ]) : ''; ?>
                        <tr>
                            <td class="ssc-ann-cell-item">
                                <div class="ssc-ann-item">
                                    <div class="ssc-ann-thumb"><?= $renderThumb($n['cover_image']) ?></div>
                                    <div class="ssc-ann-item-text">
                                        <?php if ($isLive): ?>
                                            <a class="ssc-ann-name" href="<?= $h($newsUrl(['slug' => $n['slug']])) ?>"><?= $h($n['title']) ?></a>
                                        <?php else: ?>
                                            <span class="ssc-ann-name"><?= $h($n['title']) ?></span>
                                        <?php endif; ?>
                                        <div class="ssc-ann-meta"><?= $h($n['summary']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td data-label="Category"><span class="ssc-ann-cat"><?= $h($n['category_name']) ?></span></td>
                            <td data-label="Date"><?= $h($fmtDate($n['display_date'])) ?></td>
                            <?php if ($canManage): ?>
                                <td data-label="Status"><span class="ssc-ann-badge ssc-ann-badge-<?= $h($badgeFor[$stateKey] ?? 'muted') ?>"><?= $h($stateLabel) ?></span></td>
                            <?php endif; ?>
                            <td class="ssc-ann-actions-cell">
                                <div class="ssc-ann-actions">
                                    <?php if ($isLive): ?>
                                        <a class="ssc-ann-btn ssc-ann-btn-sm" href="<?= $h($newsUrl(['slug' => $n['slug']])) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i> View</a>
                                    <?php endif; ?>
                                    <?php if ($canManage && AnnouncementAdminController::canEdit($n)): ?>
                                        <button type="button" class="ssc-ann-btn ssc-ann-btn-sm" data-open-modal data-announcement="<?= $h($payload) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i> Edit</button>
                                    <?php endif; ?>
                                    <?php if ($canPublish): ?>
                                        <?php if ($n['status'] === 'draft')     echo $postBtn('publish', $id, 'Publish', 'fa-paper-plane'); ?>
                                        <?php if ($n['status'] === 'published') echo $postBtn('archive', $id, 'Archive', 'fa-box-archive', 'Archive this announcement? It will no longer be visible to anyone.'); ?>
                                        <?php if ($n['status'] === 'archived')  echo $postBtn('restore', $id, 'Restore', 'fa-rotate-left'); ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="ssc-ann-pager" aria-label="Pagination">
                <?php for ($i = 1; $i <= $totalPages; $i++):
                    $qs = ['p' => $i];
                    if ($categoryId > 0)  $qs['category'] = $categoryId;
                    if ($statusTab !== '') $qs['status'] = $statusTab;
                    if ($search !== '')   $qs['q'] = $search; ?>
                    <?php if ($i === $pageNo): ?>
                        <span class="is-current"><?= $i ?></span>
                    <?php else: ?>
                        <a href="<?= $h($newsUrl($qs)) ?>"><?= $i ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ===== Student concern shortcut ===== -->
    <div class="ssc-ann-concern">
        <div class="ssc-ann-concern-text">
            <h3><i class="fa-solid fa-comments" aria-hidden="true"></i> Have a Concern?</h3>
            <p>Submit a ticket through the Student Concern and Grievance module.</p>
        </div>
        <a class="ssc-ann-btn ssc-ann-btn-light" href="portal.php?page=student-concern">Submit a concern <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>

    <?php if ($canManage): ?>
    <!-- ===== New / edit modal ===== -->
    <div class="ssc-ann-overlay" id="sscAnnModal" hidden<?= $formState ? ' data-old="' . $h($json(['id' => (int) $formState['id']] + $formState['values'])) . '"' : '' ?>>
        <div class="ssc-ann-modal" role="dialog" aria-modal="true" aria-labelledby="sscAnnModalTitle">
            <div class="ssc-ann-modal-head">
                <h3 id="sscAnnModalTitle">New announcement</h3>
                <button type="button" class="ssc-ann-icon-btn" data-close-modal aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <form id="sscAnnForm" method="post" action="<?= $h($actionUrl) ?>" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="announcement_id" value="0">

                <?php if ($formState && !empty($formState['errors'])): ?>
                    <div class="ssc-ann-error" role="alert">
                        <?php foreach ($formState['errors'] as $msg): ?><div><?= $h($msg) ?></div><?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if (!$canPublish): ?>
                    <p class="ssc-ann-note">Your account saves drafts only. An admin will review and publish.</p>
                <?php endif; ?>

                <label class="ssc-ann-field">Title
                    <input type="text" name="title" maxlength="200" required>
                </label>

                <div class="ssc-ann-grid">
                    <label class="ssc-ann-field">Category
                        <select name="category_id" required>
                            <option value="">Select…</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= (int) $c['category_id'] ?>"><?= $h($c['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="ssc-ann-field">Audience
                        <select name="visibility">
                            <option value="public">Everyone</option>
                            <option value="officers">Officers only</option>
                        </select>
                    </label>
                </div>

                <label class="ssc-ann-field">Summary <span class="ssc-ann-hint" id="sscSummaryCount">0/500</span>
                    <textarea name="summary" rows="2" maxlength="500" required id="sscSummary"></textarea>
                </label>

                <label class="ssc-ann-field">Content
                    <textarea name="content" rows="6" required></textarea>
                </label>

                <div class="ssc-ann-grid">
                    <label class="ssc-ann-field">Location
                        <input type="text" name="location" maxlength="255">
                        <span class="ssc-ann-hint">Optional</span>
                    </label>
                    <label class="ssc-ann-field">Event date
                        <input type="datetime-local" name="event_date">
                        <span class="ssc-ann-hint">Optional</span>
                    </label>
                </div>

                <?php if ($canPublish): ?>
                    <div class="ssc-ann-grid">
                        <label class="ssc-ann-field">Publish date
                            <input type="datetime-local" name="publish_at">
                            <span class="ssc-ann-hint">Leave empty to publish now.</span>
                        </label>
                        <label class="ssc-ann-field">Expires
                            <input type="datetime-local" name="expires_at">
                            <span class="ssc-ann-hint">Optional</span>
                        </label>
                    </div>
                    <label class="ssc-ann-check">
                        <input type="checkbox" name="is_featured" value="1"> Feature this announcement
                    </label>
                <?php endif; ?>

                <div class="ssc-ann-field">Cover image
                    <img class="ssc-ann-cover-preview" id="sscCoverPreview" alt="" hidden>
                    <input type="file" name="cover" id="sscCover" accept="image/jpeg,image/png,image/webp">
                    <span class="ssc-ann-hint">JPG, PNG or WebP, up to 3 MB.</span>
                </div>

                <div class="ssc-ann-field">Attachments
                    <input type="file" name="attachments[]" id="sscFiles" multiple accept=".pdf,.docx,.xlsx,.pptx,.jpg,.jpeg,.png">
                    <span class="ssc-ann-hint">PDF, Word, Excel, PowerPoint, JPG or PNG. Up to 5 files, 5 MB each.</span>
                </div>

                <p class="ssc-ann-note" id="sscAnnExisting" hidden></p>

                <div class="ssc-ann-modal-foot">
                    <button type="button" class="ssc-ann-btn" data-close-modal>Cancel</button>
                    <button type="submit" name="intent" value="draft" class="ssc-ann-btn" id="sscBtnDraft">
                        <i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> <?= $canPublish ? 'Save as draft' : 'Save draft' ?>
                    </button>
                    <?php if ($canPublish): ?>
                        <button type="submit" name="intent" value="publish" class="ssc-ann-btn ssc-ann-btn-primary" id="sscBtnPublish">
                            <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Publish
                        </button>
                        <button type="submit" name="intent" value="keep" class="ssc-ann-btn ssc-ann-btn-primary" id="sscBtnKeep" hidden>
                            <i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> Save changes
                        </button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</section>

<script src="js/announcement-news.js"></script>