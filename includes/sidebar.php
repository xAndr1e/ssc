<?php
/**
 * includes/sidebar.php
 * Included once by portal.php (the shell), right after <body>.
 *
 * Expects session.php to have started the session and filled:
 *     $_SESSION['user'] = ['full_name' => '...', 'role' => 'superadmin|admin|staff'];
 *
 * CHANGE (notifications): the Notifications item is a <button> that opens the panel beside the sidebar
 * instead of a link to a page. Its unread count comes from the database (ssc_notifications).
 */

require_once __DIR__ . '/../config/sidebar-menu.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Notification.php';

$sscUser    = $_SESSION['user'] ?? [];
$sscRole    = ssc_normalize_role($sscUser['role'] ?? '');
$sscName    = trim((string) ($sscUser['full_name'] ?? $sscUser['name'] ?? 'User'));
$sscCurrent = ($currentPage ?? 'dashboard') . '.php'; // $currentPage is set by portal.php
$sscMenu    = ssc_sidebar_for_role($sscRole); // unknown role => empty menu (safe default)
$sscInitialSrc = $sscName !== '' ? $sscName : 'U';
$sscInitial    = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($sscInitialSrc, 0, 1))   // works with non-ASCII names
    : strtoupper(substr($sscInitialSrc, 0, 1));        // fallback if mbstring is disabled

// Unread count for the signed-in user only. A missing table or database error must never break the page.
$sscNotifUnread = 0;
try {
    $sscUid = (int) ($_SESSION['user_id'] ?? 0);
    if ($sscUid > 0) {
        $sscNotifUnread = (new Notification((new Database())->getConnection()))->countUnread($sscUid);
    }
} catch (Throwable $e) {
    error_log('[sidebar] notification count failed: ' . $e->getMessage());
}
$sscNotifText = $sscNotifUnread > 99 ? '99+' : (string) $sscNotifUnread;

$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<script>
    /* Restore collapsed state before first paint (prevents layout flash) */
    try {
        if (localStorage.getItem('sscSidebarCollapsed') === '1' && window.innerWidth > 991) {
            document.documentElement.classList.add('ssc-sidebar-collapsed');
        }
    } catch (err) {}
</script>

<aside class="ssc-sidebar" id="sscSidebar" aria-label="Main navigation" data-role="<?= $e($sscRole) ?>">

    <a class="ssc-sidebar__brand" href="portal.php?page=dashboard">
        <img class="ssc-sidebar__logo" src="assets/img/bcp-logo.png" alt="BCP logo">
        <span class="ssc-sidebar__brand-text">
            <strong>Supreme Student Council</strong>
            <small>Management Portal</small>
        </span>
    </a>

    <nav class="ssc-sidebar__nav">
        <?php foreach ($sscMenu as $section): ?>
            <div class="ssc-sidebar__section">
                <p class="ssc-sidebar__section-label"><?= $e($section['label']) ?></p>
                <ul class="ssc-sidebar__list">
                    <?php foreach ($section['items'] as $item):
                        $isActive = ($item['page'] === $sscCurrent);
                    ?>
                        <li>
                            <?php if ($item['page'] === 'notifications.php'): ?>
                                <button type="button"
                                        class="ssc-sidebar__link"
                                        id="sscNotifBtn"
                                        data-tooltip="<?= $e($item['label']) ?>"
                                        aria-haspopup="dialog"
                                        aria-expanded="false"
                                        aria-controls="sscNotifPanel"
                                        aria-label="<?= $e($item['label']) ?><?= $sscNotifUnread > 0 ? ', ' . $sscNotifUnread . ' unread' : '' ?>">
                                    <i class="fa-solid <?= $e($item['icon']) ?> ssc-sidebar__icon" aria-hidden="true"></i>
                                    <span class="ssc-sidebar__text"><?= $e($item['label']) ?></span>
                                    <span class="ssc-notif-badge" id="sscNotifBadge"
                                          data-count="<?= (int) $sscNotifUnread ?>"
                                          <?= $sscNotifUnread > 0 ? '' : 'hidden' ?>><?= $e($sscNotifText) ?></span>
                                </button>
                            <?php else: ?>
                                <a class="ssc-sidebar__link<?= $isActive ? ' is-active' : '' ?>"
                                   href="portal.php?page=<?= $e(basename($item['page'], '.php')) ?>"
                                   data-tooltip="<?= $e($item['label']) ?>"
                                   <?= $isActive ? 'aria-current="page"' : '' ?>>
                                    <i class="fa-solid <?= $e($item['icon']) ?> ssc-sidebar__icon" aria-hidden="true"></i>
                                    <span class="ssc-sidebar__text"><?= $e($item['label']) ?></span>
                                </a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </nav>

    <div class="ssc-sidebar__footer">
        <div class="ssc-sidebar__user">
            <span class="ssc-sidebar__avatar" aria-hidden="true"><?= $e($sscInitial) ?></span>
            <span class="ssc-sidebar__user-info">
                <strong><?= $e($sscName) ?></strong>
                <small class="ssc-sidebar__role"><?= $e(ssc_role_label($sscRole)) ?></small>
            </span>
        </div>
        <a class="ssc-sidebar__link ssc-sidebar__logout"
           href="auth/logout.php"
           data-tooltip="Log out">
            <i class="fa-solid fa-right-from-bracket ssc-sidebar__icon" aria-hidden="true"></i>
            <span class="ssc-sidebar__text">Log out</span>
        </a>
    </div>
</aside>

<div class="ssc-sidebar-overlay" id="sscSidebarOverlay" hidden></div>
<div class="ssc-sidebar-tooltip" id="sscSidebarTooltip" role="tooltip" hidden></div>