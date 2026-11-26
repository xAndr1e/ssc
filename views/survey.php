<?php
/**
 * Survey view (fragment loaded inside <main> by the portal shell).
 * The only view file for this module: survey list, create/edit form, survey builder,
 * question form, preview, answering form, results and the confirmation prompt all live here.
 * No SQL; data comes from controllers/SurveyController.php.
 */
$svyCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/survey.css">

<section
    class="svy-page"
    id="svyModule"
    data-endpoint="controllers/SurveyController.php"
    data-csrf="<?= htmlspecialchars($svyCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="svy-header">
        <div class="svy-header__text">
            <h1 class="svy-title">Surveys</h1>
            <p class="svy-subtitle">Create surveys, collect feedback, and review the results.</p>
        </div>

        <button type="button" class="svy-btn svy-btn--primary" id="svyNewBtn">
            <i class="fa-solid fa-plus"></i>
            <span>Create Survey</span>
        </button>
    </header>

    <!-- Summary cards (filled by js/survey.js for the current tab) -->
    <div class="svy-stats" id="svyStats"></div>

    <!-- Manage / answer switch -->
    <div class="svy-tabs" role="tablist" aria-label="Survey lists">
        <button type="button" class="svy-tab is-active" data-view="manage" role="tab">Manage Surveys</button>
        <button type="button" class="svy-tab" data-view="available" role="tab">Available Surveys</button>
    </div>

    <!-- Search and filters -->
    <div class="svy-toolbar">
        <div class="svy-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="svySearch"
                class="svy-input"
                placeholder="Search by title"
                aria-label="Search surveys"
            >
        </div>

        <select id="svyFilterCategory" class="svy-select" aria-label="Filter by category">
            <option value="">All Categories</option>
        </select>

        <select id="svyFilterStatus" class="svy-select" aria-label="Filter by status">
            <option value="">All Statuses</option>
        </select>

        <div class="svy-daterange">
            <input type="date" id="svyDateFrom" class="svy-input" aria-label="Created from">
            <span>to</span>
            <input type="date" id="svyDateTo" class="svy-input" aria-label="Created until">
        </div>

        <select id="svySort" class="svy-select" aria-label="Sort surveys">
            <option value="newest">Newest First</option>
            <option value="oldest">Oldest First</option>
            <option value="title">Title A-Z</option>
            <option value="ending">Ending Soonest</option>
        </select>
    </div>

    <!-- Survey table (Manage tab) -->
    <div class="svy-card svy-table-card" id="svyTableCard">
        <div class="svy-table-wrap">
            <table class="svy-table">
                <thead>
                    <tr id="svyTableHead"></tr>
                </thead>
                <tbody id="svyTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Survey cards (Available tab) -->
    <div class="svy-cards" id="svyCards" hidden></div>

    <!-- Pagination -->
    <div class="svy-card">
        <footer class="svy-pagination">
            <span class="svy-pagination__info" id="svyPageInfo">No surveys</span>

            <div class="svy-pagination__controls">
                <button type="button" class="svy-btn svy-btn--outline" id="svyPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="svy-pagination__page" id="svyPageLabel">Page 1 of 1</span>

                <button type="button" class="svy-btn svy-btn--outline" id="svyNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Create / edit survey details -->
    <div class="svy-modal svy-modal--raised" id="svyFormModal" aria-hidden="true">
        <div class="svy-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="svyFormTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyFormTitle">Create Survey</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="svyForm" class="svy-form" novalidate>
                <div class="svy-modal__body">
                    <input type="hidden" name="survey_id" id="svyFId" value="">

                    <div class="svy-grid-2">
                        <div class="svy-field svy-field--full">
                            <label for="svyFTitle">Survey Title <span class="svy-req">*</span></label>
                            <input type="text" id="svyFTitle" name="survey_title" class="svy-input" maxlength="255">
                            <small class="svy-error" data-error-for="survey_title"></small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label for="svyFDescription">Description</label>
                            <textarea id="svyFDescription" name="survey_description" class="svy-input" rows="3" maxlength="2000" placeholder="Tell respondents what this survey is for."></textarea>
                            <small class="svy-error" data-error-for="survey_description"></small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label for="svyFCategory">Category <span class="svy-req">*</span></label>
                            <select id="svyFCategory" name="survey_category" class="svy-select">
                                <option value="">Select category</option>
                            </select>
                            <small class="svy-error" data-error-for="survey_category"></small>
                        </div>

                        <div class="svy-field">
                            <label for="svyFStart">Start Date</label>
                            <input type="datetime-local" id="svyFStart" name="start_date" class="svy-input">
                            <small class="svy-error" data-error-for="start_date"></small>
                        </div>

                        <div class="svy-field">
                            <label for="svyFEnd">End Date</label>
                            <input type="datetime-local" id="svyFEnd" name="end_date" class="svy-input">
                            <small class="svy-error" data-error-for="end_date"></small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label class="svy-check-row">
                                <input type="checkbox" id="svyFAnonymous" name="is_anonymous" value="1">
                                <span>Anonymous responses. Respondent identities are never stored, even for administrators. This cannot be changed after the survey is published.</span>
                            </label>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label class="svy-check-row">
                                <input type="checkbox" id="svyFMultiple" name="allow_multiple_responses" value="1">
                                <span>Allow multiple responses from the same person. This cannot be changed after the survey is published.</span>
                            </label>
                        </div>

                        <div class="svy-field svy-field--full">
                            <small class="svy-hint" id="svyFHint">Leave the dates empty for a survey with no time limit.</small>
                        </div>
                    </div>
                </div>

                <footer class="svy-modal__footer">
                    <button type="button" class="svy-btn svy-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="svy-btn svy-btn--primary" id="svyFSubmit">Save Survey</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Survey builder: details, lifecycle actions, questions, activity log -->
    <div class="svy-modal" id="svyBuilderModal" aria-hidden="true">
        <div class="svy-modal__dialog svy-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="svyBuilderTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyBuilderTitle">Survey</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="svy-modal__body" id="svyBuilderBody"></div>

            <footer class="svy-modal__footer">
                <button type="button" class="svy-btn svy-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Add / edit question -->
    <div class="svy-modal svy-modal--raised" id="svyQuestionModal" aria-hidden="true">
        <div class="svy-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="svyQTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyQTitle">Add Question</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="svyQForm" class="svy-form" novalidate>
                <div class="svy-modal__body">
                    <input type="hidden" name="question_id" id="svyQId" value="">

                    <div class="svy-grid-2">
                        <div class="svy-field svy-field--full">
                            <label for="svyQType">Question Type <span class="svy-req">*</span></label>
                            <select id="svyQType" name="question_type" class="svy-select"></select>
                            <small class="svy-error" data-error-for="question_type"></small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label for="svyQText">Question <span class="svy-req">*</span></label>
                            <textarea id="svyQText" name="question_text" class="svy-input" rows="3" maxlength="1000"></textarea>
                            <small class="svy-error" data-error-for="question_text"></small>
                        </div>

                        <div class="svy-field svy-field--full" id="svyQChoiceWrap" hidden>
                            <label for="svyQOptions">Options <span class="svy-req">*</span></label>
                            <textarea id="svyQOptions" class="svy-input" rows="5" placeholder="One option per line"></textarea>
                            <small class="svy-hint" id="svyQOptionsHint"></small>
                        </div>

                        <div class="svy-field svy-field--full" id="svyQRatingWrap" hidden>
                            <label for="svyQRatingMax">Rating Scale</label>
                            <select id="svyQRatingMax" class="svy-select"></select>
                            <small class="svy-hint">Respondents choose a whole number from 1 up to the number you pick.</small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <small class="svy-error" data-error-for="options"></small>
                        </div>

                        <div class="svy-field svy-field--full">
                            <label class="svy-check-row">
                                <input type="checkbox" id="svyQRequired" name="is_required" value="1">
                                <span>Required. Respondents must answer this question before submitting.</span>
                            </label>
                        </div>
                    </div>
                </div>

                <footer class="svy-modal__footer">
                    <button type="button" class="svy-btn svy-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="svy-btn svy-btn--primary" id="svyQSubmit">Save Question</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Preview (nothing is saved) -->
    <div class="svy-modal svy-modal--raised" id="svyPreviewModal" aria-hidden="true">
        <div class="svy-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="svyPreviewTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyPreviewTitle">Preview</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="svy-modal__body" id="svyPreviewBody"></div>

            <footer class="svy-modal__footer">
                <button type="button" class="svy-btn svy-btn--outline" data-close>Close Preview</button>
            </footer>
        </div>
    </div>

    <!-- Answer a survey -->
    <div class="svy-modal svy-modal--raised" id="svyTakeModal" aria-hidden="true">
        <div class="svy-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="svyTakeTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyTakeTitle">Survey</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="svy-modal__body" id="svyTakeBody"></div>

            <footer class="svy-modal__footer">
                <button type="button" class="svy-btn svy-btn--outline" data-close>Cancel</button>
                <button type="button" class="svy-btn svy-btn--primary" id="svyTakeSubmit" data-act="submit-take">
                    <i class="fa-solid fa-paper-plane"></i>
                    <span>Review and Submit</span>
                </button>
            </footer>
        </div>
    </div>

    <!-- Results -->
    <div class="svy-modal svy-modal--raised" id="svyResultsModal" aria-hidden="true">
        <div class="svy-modal__dialog svy-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="svyResultsTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyResultsTitle">Survey Results</h2>
                <button type="button" class="svy-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="svy-modal__body" id="svyResultsBody"></div>

            <footer class="svy-modal__footer">
                <a class="svy-btn svy-btn--outline" id="svyExport" href="#" hidden>
                    <i class="fa-solid fa-file-csv"></i>
                    <span>Export CSV</span>
                </a>
                <button type="button" class="svy-btn svy-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation prompt -->
    <div class="svy-modal svy-modal--top" id="svyConfirmModal" aria-hidden="true">
        <div class="svy-modal__dialog svy-modal__dialog--small" role="dialog" aria-modal="true" aria-labelledby="svyConfirmTitle">
            <header class="svy-modal__header">
                <h2 class="svy-modal__title" id="svyConfirmTitle">Confirm</h2>
            </header>

            <div class="svy-modal__body">
                <p class="svy-text" id="svyConfirmDesc"></p>
            </div>

            <footer class="svy-modal__footer">
                <button type="button" class="svy-btn svy-btn--outline" id="svyConfirmNo">Cancel</button>
                <button type="button" class="svy-btn svy-btn--primary" id="svyConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="svy-toasts" id="svyToasts" aria-live="polite"></div>

</section>

<script src="js/survey.js" defer></script>