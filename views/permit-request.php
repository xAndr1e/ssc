<?php
/**
 * Permit Request view (fragment loaded inside <main> by the portal shell).
 * Markup only: data is fetched by js/permit-request.js from
 * controllers/PermitController.php and controllers/PermitApprovalController.php.
 * Every interface (list, create/edit, details, review, history) lives in this one file.
 */
$prmCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/permit-request.css">

<section
    class="prm-page"
    id="prmModule"
    data-endpoint="controllers/PermitController.php"
    data-approval-endpoint="controllers/PermitApprovalController.php"
    data-csrf="<?= htmlspecialchars($prmCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="prm-header">
        <div class="prm-header__text">
            <h1 class="prm-title">Permit Requests</h1>
            <p class="prm-subtitle">Submit activity permits, track their status, and review approvals.</p>
        </div>

        <button type="button" class="prm-btn prm-btn--primary" id="prmCreateBtn" hidden>
            <i class="fa-solid fa-plus"></i>
            <span>New Permit Request</span>
        </button>
    </header>

    <!-- Summary cards -->
    <div class="prm-stats" id="prmStats">
        <div class="prm-stat">
            <span class="prm-stat__label">Total Permit Requests</span>
            <span class="prm-stat__value" data-stat="total">0</span>
        </div>

        <div class="prm-stat">
            <span class="prm-stat__label">Pending Requests</span>
            <span class="prm-stat__value" data-stat="pending">0</span>
        </div>

        <div class="prm-stat">
            <span class="prm-stat__label">Under Review</span>
            <span class="prm-stat__value" data-stat="under_review">0</span>
        </div>

        <div class="prm-stat prm-stat--success">
            <span class="prm-stat__label">Approved</span>
            <span class="prm-stat__value" data-stat="approved">0</span>
        </div>

        <div class="prm-stat prm-stat--danger">
            <span class="prm-stat__label">Rejected</span>
            <span class="prm-stat__value" data-stat="rejected">0</span>
        </div>
    </div>

    <!-- Tabs (the review tab is shown only to users who can review) -->
    <div class="prm-tabs" id="prmTabs" role="tablist">
        <button type="button" class="prm-tab is-active" data-tab="all" role="tab">All Requests</button>
        <button type="button" class="prm-tab" data-tab="assigned" role="tab" id="prmReviewTab" hidden>Awaiting My Review</button>
    </div>

    <!-- Search and filters -->
    <div class="prm-toolbar" id="prmToolbar">
        <div class="prm-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="prmSearch"
                class="prm-input"
                placeholder="Search reference, title, organization or requester"
                aria-label="Search permit requests"
            >
        </div>

        <select id="prmFilterStatus" class="prm-select" aria-label="Filter by status">
            <option value="">All Status</option>
            <option value="draft">Draft</option>
            <option value="pending">Pending</option>
            <option value="under_review">Under Review</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option>
            <option value="cancelled">Cancelled</option>
        </select>

        <label class="prm-date-filter">
            <span>From</span>
            <input type="date" id="prmDateFrom" class="prm-input" aria-label="Activity date from">
        </label>

        <label class="prm-date-filter">
            <span>To</span>
            <input type="date" id="prmDateTo" class="prm-input" aria-label="Activity date to">
        </label>

        <button type="button" class="prm-btn prm-btn--outline" id="prmClear">Clear</button>
    </div>

    <!-- Permit table -->
    <div class="prm-card">
        <div class="prm-table-wrap">
            <table class="prm-table">
                <thead>
                    <tr>
                        <th>Reference No.</th>
                        <th>Activity Title</th>
                        <th>Organization</th>
                        <th>Activity Date</th>
                        <th>Requester</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th class="prm-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody id="prmTableBody">
                    <tr>
                        <td colspan="8" class="prm-empty">Loading permit requests...</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="prm-pagination">
            <span class="prm-pagination__info" id="prmPageInfo">No requests</span>

            <div class="prm-pagination__controls">
                <button type="button" class="prm-btn prm-btn--outline" id="prmPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="prm-pagination__page" id="prmPageLabel">Page 1 of 1</span>

                <button type="button" class="prm-btn prm-btn--outline" id="prmNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Create / edit modal -->
    <div class="prm-modal" id="prmFormModal" aria-hidden="true">
        <div class="prm-modal__dialog prm-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="prmFormTitle">
            <header class="prm-modal__header">
                <h2 class="prm-modal__title" id="prmFormTitle">New Permit Request</h2>
                <button type="button" class="prm-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="prmForm" class="prm-form" novalidate enctype="multipart/form-data">
                <input type="hidden" name="permit_id" id="prmFId" value="">

                <div class="prm-modal__body">
                    <div class="prm-notice" id="prmFNotice" hidden></div>

                    <h3 class="prm-section-title">Activity Information</h3>

                    <div class="prm-grid">
                        <div class="prm-field prm-field--full">
                            <label for="prmFTitleInput">Activity Title <span class="prm-req">*</span></label>
                            <input type="text" id="prmFTitleInput" name="activity_title" class="prm-input" maxlength="255">
                            <small class="prm-error" data-error-for="activity_title"></small>
                        </div>

                        <div class="prm-field prm-field--full">
                            <label for="prmFDescription">Activity Description <span class="prm-req">*</span></label>
                            <textarea id="prmFDescription" name="activity_description" class="prm-input" rows="3"></textarea>
                            <small class="prm-error" data-error-for="activity_description"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFOrg">Organization Name <span class="prm-req">*</span></label>
                            <input type="text" id="prmFOrg" name="organization_name" class="prm-input" maxlength="255">
                            <small class="prm-error" data-error-for="organization_name"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFType">Activity Type <span class="prm-req">*</span></label>
                            <select id="prmFType" name="activity_type" class="prm-select">
                                <option value="">Select type</option>
                            </select>
                            <small class="prm-error" data-error-for="activity_type"></small>
                        </div>

                        <div class="prm-field prm-field--full">
                            <label for="prmFEvent">Related Event (optional)</label>
                            <select id="prmFEvent" name="event_id" class="prm-select">
                                <option value="">None</option>
                            </select>
                            <small class="prm-error" data-error-for="event_id"></small>
                        </div>

                        <div class="prm-field prm-field--full">
                            <label for="prmFVenue">Venue <span class="prm-req">*</span></label>
                            <input type="text" id="prmFVenue" name="venue" class="prm-input" maxlength="255">
                            <small class="prm-error" data-error-for="venue"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFDate">Activity Date <span class="prm-req">*</span></label>
                            <input type="date" id="prmFDate" name="activity_date" class="prm-input">
                            <small class="prm-error" data-error-for="activity_date"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFParticipants">Expected Participants <span class="prm-req">*</span></label>
                            <input type="number" id="prmFParticipants" name="expected_participants" class="prm-input" min="1" max="100000">
                            <small class="prm-error" data-error-for="expected_participants"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFStart">Start Time <span class="prm-req">*</span></label>
                            <input type="time" id="prmFStart" name="start_time" class="prm-input">
                            <small class="prm-error" data-error-for="start_time"></small>
                        </div>

                        <div class="prm-field">
                            <label for="prmFEnd">End Time <span class="prm-req">*</span></label>
                            <input type="time" id="prmFEnd" name="end_time" class="prm-input">
                            <small class="prm-error" data-error-for="end_time"></small>
                        </div>

                        <div class="prm-field prm-field--full">
                            <label for="prmFPurpose">Purpose <span class="prm-req">*</span></label>
                            <textarea id="prmFPurpose" name="purpose" class="prm-input" rows="3"></textarea>
                            <small class="prm-error" data-error-for="purpose"></small>
                        </div>

                        <div class="prm-field prm-field--full">
                            <label for="prmFSpecial">Special Requirements</label>
                            <textarea id="prmFSpecial" name="special_requirements" class="prm-input" rows="2"></textarea>
                        </div>
                    </div>

                    <h3 class="prm-section-title">Supporting Documents</h3>

                    <div class="prm-attachments">
                        <ul class="prm-file-list" id="prmFormFiles"></ul>

                        <input
                            type="file"
                            id="prmFFiles"
                            name="attachments[]"
                            class="prm-input"
                            multiple
                            accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                        >
                        <small class="prm-hint">PDF, DOC, DOCX, JPG or PNG. Up to 5 files at a time, 10 MB each.</small>
                        <small class="prm-error" data-error-for="attachments"></small>
                    </div>
                </div>

                <footer class="prm-modal__footer">
                    <button type="button" class="prm-btn prm-btn--outline" data-close>Cancel</button>
                    <button type="button" class="prm-btn prm-btn--outline" id="prmSaveDraft">Save as Draft</button>
                    <button type="button" class="prm-btn prm-btn--primary" id="prmSubmitRequest">Submit Request</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Details + review modal -->
    <div class="prm-modal" id="prmViewModal" aria-hidden="true">
        <div class="prm-modal__dialog prm-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="prmViewTitle">
            <header class="prm-modal__header">
                <h2 class="prm-modal__title" id="prmViewTitle">Permit Details</h2>
                <button type="button" class="prm-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="prm-modal__body" id="prmViewBody"></div>

            <footer class="prm-modal__footer" id="prmViewFooter">
                <button type="button" class="prm-btn prm-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation modal -->
    <div class="prm-modal prm-modal--top" id="prmConfirmModal" aria-hidden="true">
        <div class="prm-modal__dialog prm-modal__dialog--small" role="alertdialog" aria-modal="true" aria-labelledby="prmConfirmTitle">
            <header class="prm-modal__header">
                <h2 class="prm-modal__title" id="prmConfirmTitle">Confirm</h2>
            </header>

            <div class="prm-modal__body">
                <p id="prmConfirmMessage"></p>
            </div>

            <footer class="prm-modal__footer">
                <button type="button" class="prm-btn prm-btn--outline" id="prmConfirmNo">Cancel</button>
                <button type="button" class="prm-btn prm-btn--primary" id="prmConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="prm-toasts" id="prmToasts" aria-live="polite"></div>

</section>

<script src="js/permit-request.js" defer></script>