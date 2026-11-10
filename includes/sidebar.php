<?php
/**
 * includes/sidebar.php
 * Included once by portal.php (the shell), right after <body>.
 *
 * Expects session.php to have started the session and filled:
 *     $_SESSION['user'] = ['full_name' => '...', 'role' => 'superadmin|admin|staff'];
 */

require_once __DIR__ . '/../config/sidebar-menu.php';

$sscUser    = $_SESSION['user'] ?? [];
$sscRole    = ssc_normalize_role($sscUser['role'] ?? '');
$sscName    = trim((string) ($sscUser['full_name'] ?? $sscUser['name'] ?? 'User'));
$sscCurrent = ($currentPage ?? 'dashboard') . '.php'; // $currentPage is set by portal.php
$sscMenu    = ssc_sidebar_for_role($sscRole); // unknown role => empty menu (safe default)
$sscInitialSrc = $sscName !== '' ? $sscName : 'U';
$sscInitial    = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($sscInitialSrc, 0, 1))   // works with non-ASCII names
    : strtoupper(substr($sscInitialSrc, 0, 1));        // fallback if mbstring is disabled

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
                            <a class="ssc-sidebar__link<?= $isActive ? ' is-active' : '' ?>"
                               href="portal.php?page=<?= $e(basename($item['page'], '.php')) ?>"
                               data-tooltip="<?= $e($item['label']) ?>"
                               <?= $isActive ? 'aria-current="page"' : '' ?>>
                                <i class="fa-solid <?= $e($item['icon']) ?> ssc-sidebar__icon" aria-hidden="true"></i>
                                <span class="ssc-sidebar__text"><?= $e($item['label']) ?></span>
                            </a>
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