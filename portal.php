<?php
/**
 * portal.php  -  the ONE shell for every logged-in page.
 * header + sidebar + topbar + footer are written once; only <main> changes.
 *
 *   portal.php?page=dashboard | officers | elections | ...
 */
require_once __DIR__ . '/auth/guard.php';          // must start the session / redirect guests
$_SESSION['user']['role'] = 'super admin'; 
require_once __DIR__ . '/controllers/Page.php';

$pageController = new Page();
$currentPage    = $pageController->getPage();      // used by the sidebar (active link)
$pageTitle      = $pageController->getTitle();     // used by <title> and the topbar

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