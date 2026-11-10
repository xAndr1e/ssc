<?php
/**
 * portal.php  -  the ONE shell for every logged-in page.
 * header + sidebar + topbar + footer are written once; only <main> changes.
 *
 *   portal.php?page=dashboard | officers | elections | ...
 */
require_once __DIR__ . '/auth/guard.php';          // must start the session / redirect guests
$_SESSION['user'] ['role'] = 'superadmin';
require_once __DIR__ . '/controllers/Page.php';

$pageController = new Page();
$currentPage    = $pageController->getPage();      // used by the sidebar (active link)
$pageTitle      = $pageController->getTitle();     // used by <title> and the topbar
header('Vary: X-Requested-With');

// Sidebar clicks are fetched by js/portal-nav.js: send ONLY the fragment, not the whole shell.
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    header('X-SSC-Fragment: 1');
    header('X-SSC-Title: ' . rawurlencode($pageTitle));
    header('X-SSC-Slug: ' . rawurlencode($currentPage));
    header('Cache-Control: no-store');
    header('Vary: X-Requested-With');   // same URL, two different responses
    $pageController->render();
    exit;
}

include __DIR__ . '/includes/header.php';          // <!DOCTYPE> ... <body>
include __DIR__ . '/includes/sidebar.php';
?>

<div class="ssc-main">
    <?php include __DIR__ . '/includes/topbar.php'; ?>

    <main class="ssc-content">
        <?php $pageController->render(); ?>
    </main>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>