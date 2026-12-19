<?php
/**
 * views/notifications.php
 * Notification PANEL markup. It is NOT a page: portal.php includes it once, next to the sidebar, so it
 * survives sidebar navigation (which only swaps <main>). Opened by the Notifications item in the sidebar.
 * Data and behavior: js/notifications.js + controllers/NotificationController.php. Styles: css/notifications.css.
 * Visiting portal.php?page=notifications is redirected to the dashboard (see portal.php).
 */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$sscNotifCsrf = (string) $_SESSION['csrf_token'];
?>
<div class="ssc-notif-backdrop" id="sscNotifBackdrop" hidden></div>

<aside
    class="ssc-notif"
    id="sscNotifPanel"
    role="dialog"
    aria-modal="false"
    aria-labelledby="sscNotifTitle"
    aria-hidden="true"
    data-endpoint="controllers/NotificationController.php"
    data-csrf="<?= htmlspecialchars($sscNotifCsrf, ENT_QUOTES, 'UTF-8') ?>"
>
    <header class="ssc-notif__head">
        <div class="ssc-notif__title-wrap">
            <h2 class="ssc-notif__title" id="sscNotifTitle">Notifications</h2>
            <span class="ssc-notif__count" id="sscNotifCount" hidden>0</span>
        </div>
        <div class="ssc-notif__head-actions">
            <button type="button" class="ssc-notif__link-btn" id="sscNotifMarkAll" hidden>
                <i class="fa-solid fa-check-double" aria-hidden="true"></i>
                <span>Mark all as read</span>
            </button>
            <button type="button" class="ssc-notif__close" id="sscNotifClose" aria-label="Close notifications">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
    </header>

    <div class="ssc-notif__filters" role="tablist" aria-label="Filter notifications">
        <button type="button" class="ssc-notif__pill is-active" data-filter="all" role="tab" aria-selected="true">All</button>
        <button type="button" class="ssc-notif__pill" data-filter="unread" role="tab" aria-selected="false">Unread</button>
        <button type="button" class="ssc-notif__pill" data-filter="read" role="tab" aria-selected="false">Read</button>
    </div>

    <div class="ssc-notif__body" id="sscNotifBody" tabindex="-1">
        <ul class="ssc-notif__list" id="sscNotifList"></ul>

        <div class="ssc-notif__state" id="sscNotifState" hidden>
            <i class="fa-regular fa-bell" aria-hidden="true"></i>
            <strong id="sscNotifStateTitle"></strong>
            <span id="sscNotifStateText"></span>
            <button type="button" class="ssc-notif__link-btn" id="sscNotifRetry" hidden>Try again</button>
        </div>

        <div class="ssc-notif__loading" id="sscNotifLoading" hidden aria-hidden="true">
            <span></span><span></span><span></span>
        </div>
    </div>

    <div class="ssc-notif__notice" id="sscNotifNotice" role="status" aria-live="polite" hidden></div>
</aside>