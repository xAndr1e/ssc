<?php
/**
 * Student Concern view (fragment loaded inside <main> by the portal shell).
 * The only view file for this module: the submit form, ticket details, response form,
 * and the confirmation prompt all live here. No SQL; data comes from
 * controllers/ConcernController.php.
 */
$scnCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/student-concern.css">

<section
    class="scn-page"
    id="scnModule"
    data-endpoint="controllers/ConcernController.php"
    data-csrf="<?= htmlspecialchars($scnCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="scn-header">
        <div class="scn-header__text">
            <h1 class="scn-title">Student Concerns</h1>
            <p class="scn-subtitle">Submit concerns and grievances, and follow their progress.</p>
        </div>

        <button type="button" class="scn-btn scn-btn--primary" id="scnNewBtn">
            <i class="fa-solid fa-plus"></i>
            <span>Submit Concern</span>
        </button>
    </header>

    <!-- Summary counts -->
    <div class="scn-stats" id="scnStats">
        <div class="scn-stat">
            <span class="scn-stat__label">Total Tickets</span>
            <span class="scn-stat__value" data-stat="total">0</span>
        </div>

        <div class="scn-stat">
            <span class="scn-stat__label">Open Tickets</span>
            <span class="scn-stat__value" data-stat="open">0</span>
        </div>

        <div class="scn-stat">
            <span class="scn-stat__label">In Progress</span>
            <span class="scn-stat__value" data-stat="in_progress">0</span>
        </div>

        <div class="scn-stat">
            <span class="scn-stat__label">Awaiting Response</span>
            <span class="scn-stat__value" data-stat="awaiting_response">0</span>
        </div>

        <div class="scn-stat">
            <span class="scn-stat__label">Resolved</span>
            <span class="scn-stat__value" data-stat="resolved">0</span>
        </div>

        <div class="scn-stat">
            <span class="scn-stat__label">Closed</span>
            <span class="scn-stat__value" data-stat="closed">0</span>
        </div>
    </div>

    <!-- My tickets / staff queue switch -->
    <div class="scn-tabs" role="tablist" aria-label="Ticket lists">
        <button type="button" class="scn-tab is-active" data-view="mine" role="tab">My Tickets</button>
        <button type="button" class="scn-tab" data-view="manage" role="tab">Ticket Queue</button>
    </div>

    <!-- Search and filters -->
    <div class="scn-toolbar">
        <div class="scn-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="scnSearch"
                class="scn-input"
                placeholder="Search by reference or subject"
                aria-label="Search tickets"
            >
        </div>

        <select id="scnFilterCategory" class="scn-select" aria-label="Filter by category">
            <option value="">All Categories</option>
        </select>

        <select id="scnFilterStatus" class="scn-select" aria-label="Filter by status">
            <option value="">All Statuses</option>
        </select>

        <select id="scnFilterPriority" class="scn-select" aria-label="Filter by priority">
            <option value="">All Priorities</option>
        </select>

        <select id="scnFilterAssigned" class="scn-select" aria-label="Filter by assigned staff" hidden>
            <option value="">Any Assignee</option>
            <option value="me">Assigned to Me</option>
            <option value="unassigned">Unassigned</option>
        </select>

        <div class="scn-daterange">
            <input type="date" id="scnDateFrom" class="scn-input" aria-label="Submitted from">
            <span>to</span>
            <input type="date" id="scnDateTo" class="scn-input" aria-label="Submitted until">
        </div>

        <select id="scnSort" class="scn-select" aria-label="Sort tickets">
            <option value="newest">Newest First</option>
            <option value="oldest">Oldest First</option>
            <option value="updated">Recently Updated</option>
            <option value="priority">Highest Priority</option>
        </select>

        <label class="scn-check" id="scnOverdueWrap" hidden>
            <input type="checkbox" id="scnOverdue">
            <span>Overdue only (<span id="scnOverdueCount">0</span>)</span>
        </label>
    </div>

    <!-- Ticket table -->
    <div class="scn-card scn-table-card">
        <div class="scn-table-wrap">
            <table class="scn-table">
                <thead>
                    <tr id="scnTableHead"></tr>
                </thead>
                <tbody id="scnTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <div class="scn-card">
        <footer class="scn-pagination">
            <span class="scn-pagination__info" id="scnPageInfo">No tickets</span>

            <div class="scn-pagination__controls">
                <button type="button" class="scn-btn scn-btn--outline" id="scnPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="scn-pagination__page" id="scnPageLabel">Page 1 of 1</span>

                <button type="button" class="scn-btn scn-btn--outline" id="scnNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Submit concern modal -->
    <div class="scn-modal" id="scnFormModal" aria-hidden="true">
        <div class="scn-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="scnFormTitle">
            <header class="scn-modal__header">
                <h2 class="scn-modal__title" id="scnFormTitle">Submit a Concern</h2>
                <button type="button" class="scn-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="scnForm" class="scn-form" novalidate enctype="multipart/form-data">
                <div class="scn-modal__body">
                    <div class="scn-grid-2">
                        <div class="scn-field scn-field--full">
                            <label for="scnFSubject">Subject <span class="scn-req">*</span></label>
                            <input type="text" id="scnFSubject" name="subject" class="scn-input" maxlength="255">
                            <small class="scn-error" data-error-for="subject"></small>
                        </div>

                        <div class="scn-field scn-field--full">
                            <label for="scnFCategory">Category <span class="scn-req">*</span></label>
                            <select id="scnFCategory" name="category" class="scn-select">
                                <option value="">Select category</option>
                            </select>
                            <small class="scn-error" data-error-for="category"></small>
                        </div>

                        <div class="scn-field scn-field--full">
                            <label for="scnFDescription">Description <span class="scn-req">*</span></label>
                            <textarea id="scnFDescription" name="description" class="scn-input" rows="5" maxlength="5000" placeholder="Tell us what happened and what help you need."></textarea>
                            <small class="scn-error" data-error-for="description"></small>
                        </div>

                        <div class="scn-field scn-field--full">
                            <small class="scn-hint">Priority is set automatically by the SSC team.</small>
                        </div>

                        <div class="scn-field scn-field--full">
                            <label class="scn-check-row">
                                <input type="checkbox" id="scnFConfidential" name="is_confidential" value="1">
                                <span>Mark as confidential. Only you, the staff member assigned to it, and Super Admins can see this ticket.</span>
                            </label>
                        </div>

                        <div class="scn-field scn-field--full">
                            <label for="scnFFiles">Attachments</label>
                            <input type="file" id="scnFFiles" name="attachments[]" class="scn-input" multiple>
                            <small class="scn-hint" id="scnFHint"></small>
                            <small class="scn-error" data-error-for="attachments"></small>
                        </div>
                    </div>
                </div>

                <footer class="scn-modal__footer">
                    <button type="button" class="scn-btn scn-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="scn-btn scn-btn--primary" id="scnSubmit">Submit Concern</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Ticket details modal: information, conversation, attachments, timeline, response form -->
    <div class="scn-modal" id="scnViewModal" aria-hidden="true">
        <div class="scn-modal__dialog scn-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="scnViewTitle">
            <header class="scn-modal__header">
                <h2 class="scn-modal__title" id="scnViewTitle">Ticket Details</h2>
                <button type="button" class="scn-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="scn-modal__body" id="scnViewBody"></div>

            <footer class="scn-modal__footer">
                <button type="button" class="scn-btn scn-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Prompt modal: optional message or required reason before a status change -->
    <div class="scn-modal scn-modal--top" id="scnPromptModal" aria-hidden="true">
        <div class="scn-modal__dialog scn-modal__dialog--small" role="dialog" aria-modal="true" aria-labelledby="scnPromptTitle">
            <header class="scn-modal__header">
                <h2 class="scn-modal__title" id="scnPromptTitle">Confirm</h2>
            </header>

            <div class="scn-modal__body">
                <p class="scn-text" id="scnPromptDesc"></p>

                <div class="scn-field">
                    <label for="scnPromptInput" id="scnPromptLabel">Message</label>
                    <textarea id="scnPromptInput" class="scn-input" rows="4" maxlength="2000"></textarea>
                    <small class="scn-error" id="scnPromptError"></small>
                </div>
            </div>

            <footer class="scn-modal__footer">
                <button type="button" class="scn-btn scn-btn--outline" id="scnPromptNo">Cancel</button>
                <button type="button" class="scn-btn scn-btn--primary" id="scnPromptYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="scn-toasts" id="scnToasts" aria-live="polite"></div>

</section>

<script src="js/student-concern.js" defer></script>