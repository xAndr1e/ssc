<?php /** includes/topbar.php - header bar inside .ssc-main */ ?>
<header class="ssc-topbar">
    <button type="button" class="ssc-topbar__burger" data-sidebar-toggle aria-label="Toggle sidebar">
        <i class="fa-solid fa-bars" aria-hidden="true"></i>
        <!-- Unread dot: shown on mobile only (the sidebar and its badge are hidden there). Toggled by js/notifications.js -->
        <span class="ssc-notif-dot" id="sscNotifDot" hidden></span>
    </button>
</header>