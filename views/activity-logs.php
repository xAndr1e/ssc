<?php
// Fragment: loaded inside <main> by portal.php. No <html>/<head>/<body> here.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$sscRole = $_SESSION['role'] ?? 'staff';
?>
<link rel="stylesheet" href="css/activity-logs.css">

<?php if ($sscRole !== 'superadmin'): ?>
<section class="ssc-act-page">
    <p class="ssc-act-empty">Only a Super Admin can view the activity logs.</p>
</section>
<?php else: ?>
<section class="ssc-act-page"
         id="sscActPage"
         data-endpoint="controllers/ActivityLogController.php"
         data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

    <div class="ssc-act-head">
        <div>
            <h2 class="ssc-act-title">Activity Logs</h2>
            <p class="ssc-act-sub">Monitor and review system activities and user actions.</p>
        </div>
        <button type="button" class="ssc-act-btn ssc-act-btn-primary" id="sscActExport">
            <i class="fa-solid fa-file-export" aria-hidden="true"></i> Export Logs
        </button>
    </div>

    <form class="ssc-act-filters" id="sscActFilters" novalidate>
        <label class="ssc-act-search">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" id="sscActQ" maxlength="100" placeholder="Search user, description or record number" aria-label="Search activity logs">
        </label>
        <select id="sscActModule" aria-label="Filter by module"><option value="">All Modules</option></select>
        <select id="sscActAction" aria-label="Filter by action"><option value="">All Actions</option></select>
        <select id="sscActUser" aria-label="Filter by user"><option value="">All Users</option></select>
        <select id="sscActRange" aria-label="Filter by date">
            <option value="all">All Time</option>
            <option value="today">Today</option>
            <option value="7d">Last 7 Days</option>
            <option value="30d">Last 30 Days</option>
            <option value="custom">Custom Date Range</option>
        </select>
        <div class="ssc-act-filter-buttons">
            <button type="submit" class="ssc-act-btn ssc-act-btn-primary" id="sscActApply">
                <i class="fa-solid fa-filter" aria-hidden="true"></i> Filter
            </button>
            <button type="button" class="ssc-act-btn" id="sscActReset">Reset</button>
        </div>

        <div class="ssc-act-custom" id="sscActCustom" hidden>
            <label class="ssc-act-inline">From
                <input type="date" id="sscActFrom" aria-label="From date">
            </label>
            <label class="ssc-act-inline">To
                <input type="date" id="sscActTo" aria-label="To date">
            </label>
        </div>
    </form>

    <div class="ssc-act-alert" id="sscActAlert" role="status" aria-live="polite" hidden></div>

    <div class="ssc-act-stats" id="sscActStats" aria-live="polite"></div>

    <div class="ssc-act-card" id="sscActCard">
        <table class="ssc-act-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Date &amp; Time</th>
                    <th>User</th>
                    <th>Role</th>
                    <th>Module</th>
                    <th>Action</th>
                    <th>Description</th>
                    <th>IP Address</th>
                    <th><span class="ssc-act-sr">Details</span></th>
                </tr>
            </thead>
            <tbody id="sscActBody"></tbody>
        </table>
        <p class="ssc-act-empty" id="sscActEmpty" hidden>No activity matches these filters. Clear a filter or choose a wider date range.</p>
        <p class="ssc-act-empty" id="sscActLoading">Loading activity…</p>
    </div>

    <div class="ssc-act-pagebar" id="sscActPagebar" hidden>
        <p class="ssc-act-count" id="sscActCount" aria-live="polite"></p>
        <nav class="ssc-act-pager" id="sscActPager" aria-label="Activity log pages"></nav>
        <label class="ssc-act-inline">Entries per page
            <select id="sscActPerPage" aria-label="Entries per page"></select>
        </label>
    </div>

    <!-- Activity details modal -->
    <div class="ssc-act-overlay" id="sscActModal" hidden>
        <div class="ssc-act-modal" role="dialog" aria-modal="true" aria-labelledby="sscActModalTitle">
            <div class="ssc-act-modal-head">
                <h3 id="sscActModalTitle">Activity details</h3>
                <button type="button" class="ssc-act-icon-btn" id="sscActClose" aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>
            <div class="ssc-act-error" id="sscActModalError" hidden></div>
            <dl class="ssc-act-dl" id="sscActDetails"></dl>
            <div class="ssc-act-modal-foot">
                <button type="button" class="ssc-act-btn" id="sscActCloseBtn">Close</button>
            </div>
        </div>
    </div>
</section>

<script src="js/activity-logs.js"></script>
<?php endif; ?>