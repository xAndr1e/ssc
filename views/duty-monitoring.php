<?php
/**
 * Duty Monitoring - VIEW (markup only; no SQL, no business logic).
 *
 * Include this inside the existing portal layout (portal.php?page=duty-monitoring)
 * so the existing sidebar and header wrap it. ADJUST the three paths below to match
 * where the controller and assets live in the project.
 */
$dutyEndpoint = 'controllers/DutyController.php';
$dutyCssPath  = 'css/duty-monitoring.css';
$dutyJsPath   = 'js/duty-monitoring.js';

// Use the project's existing CSRF helper if there is one; this is a safe fallback.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $h($dutyCssPath) ?>">

<section id="dutyApp" class="duty-page"
         data-endpoint="<?= $h($dutyEndpoint) ?>"
         data-csrf="<?= $h($_SESSION['csrf_token']) ?>">

    <!-- Page header -->
    <header class="duty-header">
        <div class="duty-header__text">
            <h1 class="duty-title">Duty Monitoring</h1>
            <p class="duty-subtitle">Monitor SSC officer attendance, duty schedules, and accomplishments.</p>
        </div>
        <!-- Shown by JS only when the server reports the manage permission -->
        <button type="button" class="duty-btn duty-btn--primary" id="dutyCreateBtn" hidden>
            <i class="fa-solid fa-plus" aria-hidden="true"></i> Create Duty Schedule
        </button>
    </header>

    <!-- Summary cards (filled from the database) -->
    <div class="duty-stats" id="dutySummary" aria-live="polite"></div>

    <!-- Search and filters -->
    <div class="duty-toolbar">
        <div class="duty-search">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" id="dutySearch" class="duty-input"
                   placeholder="Search duty, ID or assigned officer" aria-label="Search duties">
        </div>

        <select id="fAttendance" class="duty-select" aria-label="Attendance filter">
            <option value="">All Attendance</option>
            <option value="present">Present</option>
            <option value="late">Late</option>
            <option value="absent">Absent</option>
            <option value="excused">Excused</option>
            <option value="incomplete">Incomplete</option>
            <option value="not_recorded">Not Recorded</option>
        </select>

        <select id="fStatus" class="duty-select" aria-label="Duty status filter">
            <option value="">All Status</option>
            <option value="upcoming">Upcoming</option>
            <option value="ongoing">Ongoing</option>
            <option value="completed">Completed</option>
            <option value="cancelled">Cancelled</option>
        </select>

        <select id="fDate" class="duty-select" aria-label="Date filter">
            <option value="">All Dates</option>
            <option value="today">Today</option>
            <option value="week">This Week</option>
            <option value="month">This Month</option>
            <option value="custom">Custom Date Range</option>
        </select>

        <select id="fOfficer" class="duty-select" aria-label="Officer filter" hidden>
            <option value="">All Officers</option>
        </select>

        <select id="fCategory" class="duty-select" aria-label="Category filter">
            <option value="">All Categories</option>
        </select>

        <select id="fTerm" class="duty-select" aria-label="Academic term filter">
            <option value="">All Terms</option>
        </select>

        <div class="duty-toolbar__range" id="fRange" hidden>
            <input type="date" id="fFrom" class="duty-input" aria-label="From date">
            <span>to</span>
            <input type="date" id="fTo" class="duty-input" aria-label="To date">
        </div>
    </div>

    <!-- Duty table + pagination share one card -->
    <div class="duty-card duty-table-card">
        <div class="duty-table-wrap">
            <table class="duty-table">
                <thead>
                    <tr>
                        <th>Duty</th>
                        <th>Assigned Officers</th>
                        <th>Date &amp; Time</th>
                        <th>Venue</th>
                        <th>Attendance</th>
                        <th>Status</th>
                        <th class="duty-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody id="dutyRows">
                    <tr><td colspan="7" class="duty-empty">Loading duty schedules...</td></tr>
                </tbody>
            </table>
        </div>

        <footer class="duty-pagination">
            <span id="dutyPageInfo" class="duty-pagination__info"></span>
            <div class="duty-pagination__controls">
                <button type="button" class="duty-btn duty-btn--outline" id="dutyPrev">
                    <i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Previous
                </button>
                <span id="dutyPageNum" class="duty-pagination__page"></span>
                <button type="button" class="duty-btn duty-btn--outline" id="dutyNext">
                    Next <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- More-actions menu (positioned by JS) -->
    <div class="duty-menu" id="dutyMenu" role="menu" hidden></div>

    <!-- Create / edit modal -->
    <div class="duty-modal" id="dutyFormModal" hidden>
        <div class="duty-modal__dialog duty-modal__dialog--lg" role="dialog" aria-modal="true" aria-labelledby="dutyFormTitle">
            <div class="duty-modal__head">
                <h2 id="dutyFormTitle">Create Duty Schedule</h2>
                <button type="button" class="duty-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <form id="dutyForm" class="duty-form" novalidate>
                <div class="duty-modal__body">
                    <input type="hidden" name="duty_id" id="dutyId" value="0">
                    <div class="duty-form__error" id="dutyFormError" hidden></div>

                    <h3 class="duty-section-title">Duty Information</h3>
                    <div class="duty-grid">
                        <div class="duty-field duty-field--full">
                            <label for="fTitle">Duty Title <span class="duty-req">*</span></label>
                            <input type="text" id="fTitle" name="duty_title" class="duty-input" maxlength="255" required>
                        </div>

                        <div class="duty-field duty-field--full">
                            <label for="fDescription">Duty Description <span class="duty-req">*</span></label>
                            <textarea id="fDescription" name="duty_description" class="duty-input" rows="3" required></textarea>
                        </div>

                        <div class="duty-field">
                            <label for="formCategory">Duty Category <span class="duty-req">*</span></label>
                            <select name="category_id" id="formCategory" class="duty-select" required></select>
                        </div>

                        <div class="duty-field">
                            <label for="formTerm">Academic Term <span class="duty-req">*</span></label>
                            <select name="term_id" id="formTerm" class="duty-select" required></select>
                        </div>

                        <div class="duty-field">
                            <label for="fDutyDate">Duty Date <span class="duty-req">*</span></label>
                            <input type="date" id="fDutyDate" name="duty_date" class="duty-input" required>
                        </div>

                        <div class="duty-field">
                            <label for="fVenue">Venue / Assigned Location <span class="duty-req">*</span></label>
                            <input type="text" id="fVenue" name="venue" class="duty-input" maxlength="255" required>
                        </div>

                        <div class="duty-field">
                            <label for="fStart">Start Time <span class="duty-req">*</span></label>
                            <input type="time" id="fStart" name="start_time" class="duty-input" required>
                        </div>

                        <div class="duty-field">
                            <label for="fEnd">End Time <span class="duty-req">*</span></label>
                            <input type="time" id="fEnd" name="end_time" class="duty-input" required>
                        </div>

                        <div class="duty-field duty-field--full">
                            <label for="fInstructions">Additional Instructions</label>
                            <textarea id="fInstructions" name="additional_instructions" class="duty-input" rows="2"></textarea>
                        </div>
                    </div>

                    <h3 class="duty-section-title">Assigned Officers <span class="duty-req">*</span></h3>
                    <div class="duty-assign">
                        <div class="duty-assign__picker">
                            <select id="officerPicker" class="duty-select" aria-label="Select an officer"></select>
                            <button type="button" class="duty-btn duty-btn--outline" id="officerAddBtn">
                                <i class="fa-solid fa-plus" aria-hidden="true"></i> Add Officer
                            </button>
                        </div>
                        <div id="assignList" class="duty-assign__list"></div>
                    </div>
                </div>

                <div class="duty-modal__foot">
                    <button type="button" class="duty-btn duty-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="duty-btn duty-btn--primary" id="dutySubmitBtn">Create Duty</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Details modal -->
    <div class="duty-modal" id="dutyDetailModal" hidden>
        <div class="duty-modal__dialog duty-modal__dialog--xl" role="dialog" aria-modal="true" aria-labelledby="detailTitle">
            <div class="duty-modal__head">
                <h2 id="detailTitle">Duty Details</h2>
                <button type="button" class="duty-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>
            <div class="duty-tabs" id="detailTabs" role="tablist">
                <button type="button" class="duty-tab is-active" data-tab="overview" role="tab">Overview</button>
                <button type="button" class="duty-tab" data-tab="attendance" role="tab">Attendance</button>
                <button type="button" class="duty-tab" data-tab="reports" role="tab">Reports</button>
                <button type="button" class="duty-tab" data-tab="history" role="tab" id="historyTab" hidden>History</button>
            </div>
            <div class="duty-modal__body" id="detailBody"></div>
        </div>
    </div>

    <!-- Confirmation dialog -->
    <div class="duty-modal duty-modal--top" id="dutyConfirm" hidden>
        <div class="duty-modal__dialog duty-modal__dialog--sm" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle">
            <div class="duty-modal__head"><h2 id="confirmTitle">Confirm</h2></div>
            <div class="duty-modal__body">
                <p id="confirmMessage" class="duty-text"></p>
                <div class="duty-field" id="confirmReasonWrap" hidden>
                    <label for="confirmReason">Reason (optional)</label>
                    <textarea id="confirmReason" class="duty-input" rows="2"></textarea>
                </div>
            </div>
            <div class="duty-modal__foot">
                <button type="button" class="duty-btn duty-btn--outline" id="confirmNo">Cancel</button>
                <button type="button" class="duty-btn duty-btn--primary" id="confirmYes">Confirm</button>
            </div>
        </div>
    </div>

    <div class="duty-toast-wrap" id="dutyToasts" aria-live="assertive"></div>
</section>

<script src="<?= $h($dutyJsPath) ?>" defer></script>