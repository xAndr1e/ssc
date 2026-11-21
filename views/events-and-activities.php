<?php
/**
 * Event Management view (fragment loaded inside <main> by the portal shell).
 * Markup only: data is fetched by js/event-management.js from controllers/EventController.php.
 */
$evtCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/event-management.css">

<section
    class="evt-page"
    id="evtModule"
    data-endpoint="controllers/EventController.php"
    data-csrf="<?= htmlspecialchars($evtCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="evt-header">
        <div class="evt-header__text">
            <h1 class="evt-title">Event Management</h1>
            <p class="evt-subtitle">Manage SSC events and activities.</p>
        </div>

        <button type="button" class="evt-btn evt-btn--primary" id="evtCreateBtn" hidden>
            <i class="fa-solid fa-plus"></i>
            <span>Create Event</span>
        </button>
    </header>

    <!-- Summary counts -->
    <div class="evt-stats" id="evtStats">
        <div class="evt-stat">
            <span class="evt-stat__label">Total Events</span>
            <span class="evt-stat__value" data-stat="total">0</span>
        </div>

        <div class="evt-stat">
            <span class="evt-stat__label">Upcoming</span>
            <span class="evt-stat__value" data-stat="upcoming">0</span>
        </div>

        <div class="evt-stat">
            <span class="evt-stat__label">Ongoing</span>
            <span class="evt-stat__value" data-stat="ongoing">0</span>
        </div>

        <div class="evt-stat">
            <span class="evt-stat__label">Completed</span>
            <span class="evt-stat__value" data-stat="completed">0</span>
        </div>

        <div class="evt-stat">
            <span class="evt-stat__label">Drafts</span>
            <span class="evt-stat__value" data-stat="draft">0</span>
        </div>
    </div>

    <!-- Search and filters -->
    <div class="evt-card evt-toolbar">
        <div class="evt-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="evtSearch"
                class="evt-input"
                placeholder="Search by event title or organizer"
                aria-label="Search events"
            >
        </div>

        <select id="evtFilterStatus" class="evt-select" aria-label="Filter by status">
            <option value="">All Status</option>
            <option value="draft">Draft</option>
            <option value="upcoming">Upcoming</option>
            <option value="ongoing">Ongoing</option>
            <option value="completed">Completed</option>
            <option value="cancelled">Cancelled</option>
        </select>

        <select id="evtFilterCategory" class="evt-select" aria-label="Filter by category">
            <option value="">All Categories</option>
        </select>

        <select id="evtFilterTerm" class="evt-select" aria-label="Filter by academic term">
            <option value="">All Terms</option>
        </select>

        <select id="evtFilterDate" class="evt-select" aria-label="Filter by date">
            <option value="">All Events</option>
            <option value="upcoming">Upcoming Events</option>
            <option value="past">Past Events</option>
            <option value="range">Custom Range</option>
        </select>

        <div class="evt-range" id="evtRange" hidden>
            <input type="date" id="evtDateFrom" class="evt-input" aria-label="From date">
            <span class="evt-range__sep">to</span>
            <input type="date" id="evtDateTo" class="evt-input" aria-label="To date">
        </div>
    </div>

    <!-- Event table -->
    <div class="evt-card evt-table-card">
        <div class="evt-table-wrap">
            <table class="evt-table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Category</th>
                        <th>Date &amp; Time</th>
                        <th>Venue</th>
                        <th>Status</th>
                        <th class="evt-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody id="evtTableBody">
                    <tr>
                        <td colspan="6" class="evt-empty">Loading events...</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="evt-pagination">
            <span class="evt-pagination__info" id="evtPageInfo">No events</span>

            <div class="evt-pagination__controls">
                <button type="button" class="evt-btn evt-btn--ghost" id="evtPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="evt-pagination__page" id="evtPageLabel">Page 1 of 1</span>

                <button type="button" class="evt-btn evt-btn--ghost" id="evtNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Row "More" menu -->
    <div class="evt-menu" id="evtMenu" role="menu" hidden></div>

    <!-- Create / edit modal -->
    <div class="evt-modal" id="evtFormModal" aria-hidden="true">
        <div class="evt-modal__dialog evt-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="evtFormTitle">
            <header class="evt-modal__header">
                <h2 class="evt-modal__title" id="evtFormTitle">Create Event</h2>
                <button type="button" class="evt-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="evtForm" class="evt-form" novalidate enctype="multipart/form-data">
                <div class="evt-modal__body">

                    <h3 class="evt-section-title">Event Information</h3>

                    <div class="evt-grid">
                        <div class="evt-field evt-field--full">
                            <label for="evtFTitle">Event Title <span class="evt-req">*</span></label>
                            <input type="text" id="evtFTitle" name="event_title" class="evt-input" maxlength="255">
                            <small class="evt-error" data-error-for="event_title"></small>
                        </div>

                        <div class="evt-field evt-field--full">
                            <label for="evtFDescription">Event Description <span class="evt-req">*</span></label>
                            <textarea id="evtFDescription" name="event_description" class="evt-input" rows="3"></textarea>
                            <small class="evt-error" data-error-for="event_description"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFCategory">Event Category <span class="evt-req">*</span></label>
                            <select id="evtFCategory" name="category_id" class="evt-select">
                                <option value="">Select category</option>
                            </select>
                            <small class="evt-error" data-error-for="category_id"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFTerm">Academic Term <span class="evt-req">*</span></label>
                            <select id="evtFTerm" name="term_id" class="evt-select">
                                <option value="">Select term</option>
                            </select>
                            <small class="evt-error" data-error-for="term_id"></small>
                        </div>

                        <div class="evt-field evt-field--full">
                            <label for="evtFVenue">Venue <span class="evt-req">*</span></label>
                            <input type="text" id="evtFVenue" name="venue" class="evt-input" maxlength="255">
                            <small class="evt-error" data-error-for="venue"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFStartDate">Start Date <span class="evt-req">*</span></label>
                            <input type="date" id="evtFStartDate" name="start_date" class="evt-input">
                            <small class="evt-error" data-error-for="start_date"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFStartTime">Start Time <span class="evt-req">*</span></label>
                            <input type="time" id="evtFStartTime" name="start_time" class="evt-input">
                            <small class="evt-error" data-error-for="start_time"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFEndDate">End Date <span class="evt-req">*</span></label>
                            <input type="date" id="evtFEndDate" name="end_date" class="evt-input">
                            <small class="evt-error" data-error-for="end_date"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFEndTime">End Time <span class="evt-req">*</span></label>
                            <input type="time" id="evtFEndTime" name="end_time" class="evt-input">
                            <small class="evt-error" data-error-for="end_time"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFMax">Maximum Participants</label>
                            <input type="number" id="evtFMax" name="max_participants" class="evt-input" min="1" step="1">
                            <small class="evt-error" data-error-for="max_participants"></small>
                        </div>

                        <div class="evt-field">
                            <label for="evtFDeadline">Registration Deadline</label>
                            <input type="datetime-local" id="evtFDeadline" name="registration_deadline" class="evt-input">
                            <small class="evt-error" data-error-for="registration_deadline"></small>
                        </div>

                        <div class="evt-field evt-field--full">
                            <label for="evtFPoster">Event Thumbnail / Poster</label>
                            <div class="evt-poster-input">
                                <div class="evt-poster-preview" id="evtPosterPreview">
                                    <i class="fa-regular fa-image"></i>
                                </div>
                                <div class="evt-poster-meta">
                                    <input type="file" id="evtFPoster" name="poster" class="evt-input" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                    <small class="evt-hint">JPG, PNG or WEBP, up to 3 MB.</small>
                                </div>
                            </div>
                            <small class="evt-error" data-error-for="poster"></small>
                        </div>

                        <div class="evt-field evt-field--full">
                            <label for="evtFNotes">Additional Notes</label>
                            <textarea id="evtFNotes" name="additional_notes" class="evt-input" rows="2"></textarea>
                        </div>
                    </div>

                    <h3 class="evt-section-title">Event Organizers</h3>

                    <div class="evt-organizers">
                        <input type="search" id="evtOrgSearch" class="evt-input" placeholder="Search officers" aria-label="Search officers">
                        <div class="evt-organizer-list" id="evtOrgList"></div>
                        <small class="evt-error" data-error-for="organizers"></small>
                    </div>

                    <h3 class="evt-section-title">Program Schedule</h3>

                    <div class="evt-schedules">
                        <div id="evtScheduleList"></div>
                        <small class="evt-error" data-error-for="schedules"></small>
                        <button type="button" class="evt-btn evt-btn--ghost" id="evtAddSchedule">
                            <i class="fa-solid fa-plus"></i>
                            <span>Add Schedule Item</span>
                        </button>
                    </div>

                    <h3 class="evt-section-title">Attachments</h3>

                    <div class="evt-attachments" id="evtAttachments">
                        <p class="evt-hint" id="evtAttachHint">Save the event as a draft first, then you can attach files.</p>

                        <div id="evtAttachPanel" hidden>
                            <ul class="evt-attach-list" id="evtAttachList"></ul>
                            <label class="evt-btn evt-btn--ghost evt-upload-btn">
                                <i class="fa-solid fa-paperclip"></i>
                                <span>Upload File</span>
                                <input type="file" id="evtAttachInput" hidden accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png">
                            </label>
                            <small class="evt-hint">PDF, Word, Excel, PowerPoint, JPG or PNG, up to 10 MB.</small>
                        </div>
                    </div>
                </div>

                <footer class="evt-modal__footer">
                    <button type="button" class="evt-btn evt-btn--ghost" data-close>Cancel</button>
                    <button type="submit" class="evt-btn evt-btn--secondary" data-intent="draft" id="evtSaveDraft">Save as Draft</button>
                    <button type="submit" class="evt-btn evt-btn--primary" data-intent="publish" id="evtPublish">Publish Event</button>
                    <button type="submit" class="evt-btn evt-btn--primary" data-intent="update" id="evtUpdate" hidden>Update Event</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Details modal -->
    <div class="evt-modal" id="evtViewModal" aria-hidden="true">
        <div class="evt-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="evtViewTitle">
            <header class="evt-modal__header">
                <h2 class="evt-modal__title" id="evtViewTitle">Event Details</h2>
                <button type="button" class="evt-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="evt-modal__body" id="evtViewBody"></div>

            <footer class="evt-modal__footer">
                <button type="button" class="evt-btn evt-btn--ghost" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation modal -->
    <div class="evt-modal evt-modal--top" id="evtConfirmModal" aria-hidden="true">
        <div class="evt-modal__dialog evt-modal__dialog--small" role="alertdialog" aria-modal="true" aria-labelledby="evtConfirmTitle">
            <header class="evt-modal__header">
                <h2 class="evt-modal__title" id="evtConfirmTitle">Confirm</h2>
            </header>

            <div class="evt-modal__body">
                <p id="evtConfirmMessage"></p>
            </div>

            <footer class="evt-modal__footer">
                <button type="button" class="evt-btn evt-btn--ghost" id="evtConfirmNo">Cancel</button>
                <button type="button" class="evt-btn evt-btn--primary" id="evtConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="evt-toasts" id="evtToasts" aria-live="polite"></div>

</section>

<script src="js/event-management.js" defer></script>