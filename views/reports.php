<?php
/**
 * views/reports.php
 * Reports module interface. A fragment: portal.php shows it through controllers/Page.php.
 *
 * This file holds markup only. Report data, filter options and the dashboard counts are
 * loaded by js/reports.js from controllers/ReportController.php, and role checks happen
 * there (and in Page.php), so nothing sensitive is rendered here.
 */

if (!defined('SSC_PORTAL')) {
    http_response_code(403);
    exit('Direct access is not allowed.');
}

$csrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/reports.css">

<section
    class="rpt-page"
    id="rptRoot"
    data-endpoint="controllers/ReportController.php"
    data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"
>
    <header class="rpt-header">
        <h1 class="rpt-title">Reports</h1>
        <p class="rpt-subtitle">Build, print and export reports from live Supreme Student Council records.</p>
    </header>

    <noscript>
        <div class="rpt-alert">Reports need JavaScript. Please turn it on and reload the page.</div>
    </noscript>

    <div class="rpt-alert" id="rptPageError" role="alert" hidden></div>

    <!-- Overview: real counts only -->
    <div class="rpt-stats" id="rptStats" aria-live="polite" aria-label="Overview"></div>

    <div class="rpt-layout">

        <!-- Report picker -->
        <aside class="rpt-picker rpt-card" aria-label="Report categories">
            <h2 class="rpt-panel-title">Choose a report</h2>
            <nav class="rpt-nav" id="rptNav"></nav>
        </aside>

        <div class="rpt-main">

            <div class="rpt-card rpt-welcome" id="rptWelcome">
                <i class="fa-solid fa-chart-line" aria-hidden="true"></i>
                <h2>Pick a report to get started</h2>
                <p>Choose a category on the left, then a report. You can filter it, print it, or export it to PDF or Excel.</p>
            </div>

            <div class="rpt-viewer" id="rptViewer" hidden>

                <div class="rpt-card rpt-viewer-head">
                    <div class="rpt-viewer-text">
                        <p class="rpt-section-tag" id="rptSectionTag"></p>
                        <h2 class="rpt-report-title" id="rptReportTitle"></h2>
                        <p class="rpt-report-desc" id="rptReportDesc"></p>
                    </div>
                    <div class="rpt-actions">
                        <button type="button" class="rpt-btn rpt-btn-ghost" id="rptPrintBtn" disabled>
                            <i class="fa-solid fa-print" aria-hidden="true"></i>
                            <span>Print</span>
                        </button>
                        <button type="button" class="rpt-btn rpt-btn-ghost" id="rptPdfBtn" disabled>
                            <i class="fa-solid fa-file-pdf" aria-hidden="true"></i>
                            <span>PDF</span>
                        </button>
                        <button type="button" class="rpt-btn rpt-btn-ghost" id="rptXlsxBtn" disabled>
                            <i class="fa-solid fa-file-excel" aria-hidden="true"></i>
                            <span>Excel</span>
                        </button>
                    </div>
                </div>

                <form class="rpt-card rpt-filters" id="rptFilterForm" novalidate>
                    <div class="rpt-filter-grid" id="rptFilterFields"></div>
                    <div class="rpt-filter-actions">
                        <button type="submit" class="rpt-btn rpt-btn-primary" id="rptApplyBtn">
                            <i class="fa-solid fa-filter" aria-hidden="true"></i>
                            <span>Apply filters</span>
                        </button>
                        <button type="button" class="rpt-btn rpt-btn-ghost" id="rptResetBtn">Reset filters</button>
                        <button type="button" class="rpt-btn rpt-btn-ghost" id="rptClearSearchBtn" hidden>Clear search</button>
                    </div>
                </form>

                <div class="rpt-alert" id="rptError" role="alert" hidden></div>

                <!-- Everything inside the sheet is what gets printed -->
                <div class="rpt-sheet" id="rptSheet">

                    <div class="rpt-card rpt-report-header">
                        <p class="rpt-institution" id="rptInstitution"></p>
                        <p class="rpt-body-name" id="rptBodyName"></p>
                        <p class="rpt-sheet-title" id="rptSheetTitle"></p>
                        <dl class="rpt-meta" id="rptMeta"></dl>
                    </div>

                    <div class="rpt-summary" id="rptSummary"></div>

                    <ul class="rpt-notes" id="rptNotes"></ul>

                    <div class="rpt-card rpt-table-card" id="rptTableCard">
                        <div class="rpt-table-meta">
                            <p class="rpt-count" id="rptCount" aria-live="polite"></p>
                            <label class="rpt-per-page">
                                <span>Rows per page</span>
                                <select id="rptPerPage"></select>
                            </label>
                        </div>

                        <div class="rpt-table-wrap">
                            <table class="rpt-table" id="rptTable">
                                <thead></thead>
                                <tbody></tbody>
                            </table>
                        </div>

                        <div class="rpt-empty" id="rptEmpty" hidden>
                            <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                            <p id="rptEmptyText">No records match the selected filters.</p>
                        </div>

                        <nav class="rpt-pager" id="rptPager" aria-label="Report pages"></nav>

                        <div class="rpt-loading" id="rptLoading" hidden>
                            <span class="rpt-spinner" aria-hidden="true"></span>
                            <span>Loading report…</span>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
</section>

<script src="js/reports.js" defer></script>