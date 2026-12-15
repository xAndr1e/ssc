<?php
/**
 * views/dashboard.php
 * Dashboard interface. A fragment: portal.php shows it through controllers/Page.php.
 *
 * This file holds markup only. Every number, list and shortcut is loaded by js/dashboard.js from
 * controllers/DashboardController.php, which decides what the signed-in role may see, so nothing
 * sensitive is rendered here.
 */

if (!defined('SSC_PORTAL')) {
    http_response_code(403);
    exit('Direct access is not allowed.');
}

$csrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/dashboard.css">

<section
    class="dsh-page"
    id="dshRoot"
    data-endpoint="controllers/DashboardController.php"
    data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"
>
    <noscript>
        <div class="dsh-alert">The dashboard needs JavaScript. Please turn it on and reload the page.</div>
    </noscript>

    <header class="dsh-welcome">
        <div class="dsh-welcome-text">
            <h1 class="dsh-title" id="dshTitle">Dashboard</h1>
            <p class="dsh-subtitle" id="dshSubtitle">Loading your overview…</p>
        </div>
        <dl class="dsh-meta" id="dshMeta"></dl>
    </header>

    <div class="dsh-alert" id="dshError" role="alert" hidden></div>
    <div class="dsh-notice" id="dshNotice" hidden></div>

    <div class="dsh-cards" id="dshCards" aria-label="Summary" aria-live="polite"></div>

    <nav class="dsh-quick dsh-panel" id="dshQuick" aria-label="Quick actions" hidden>
        <h2 class="dsh-panel-title">Quick actions</h2>
        <div class="dsh-quick-list" id="dshQuickList"></div>
    </nav>

    <div class="dsh-sections" id="dshSections"></div>
</section>

<script src="js/dashboard.js" defer></script>