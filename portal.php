<?php

require_once __DIR__ . '/auth/guard.php';          // must start the session / redirect guests
require_once __DIR__ . '/controllers/Page.php';

// Notifications is a panel opened from the sidebar, not a page.
if (strtolower((string) ($_GET['page'] ?? '')) === 'notifications') {
    header('Location: portal.php?page=dashboard');
    exit;
}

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
include __DIR__ . '/views/notifications.php';      // notification panel (opens beside the sidebar)
?>

<div class="ssc-main">
    <?php include __DIR__ . '/includes/topbar.php'; ?>

    <main class="ssc-content">
        <?php $pageController->render(); ?>
    </main>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>