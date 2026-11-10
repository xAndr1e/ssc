<?php /** includes/topbar.php - header bar inside .ssc-main */ ?>
<header class="ssc-topbar">
    <button type="button" class="ssc-topbar__burger" data-sidebar-toggle aria-label="Toggle sidebar">
        <i class="fa-solid fa-bars" aria-hidden="true"></i>
    </button>
    <h1 class="ssc-topbar__title"><?= htmlspecialchars($pageTitle ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
</header>