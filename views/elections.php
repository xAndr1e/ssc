<?php
/**
 * Elections view (fragment loaded inside <main> by the portal shell).
 * The only view file for this module: election list, election form, election details (positions,
 * candidates, voter eligibility, activity), candidate and position forms, the voting ballot,
 * results and the confirmation prompt all live here. No SQL; data comes from
 * controllers/ElectionController.php.
 */
$elcCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/elections.css">

<section
    class="elc-page"
    id="elcModule"
    data-endpoint="controllers/ElectionController.php"
    data-csrf="<?= htmlspecialchars($elcCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="elc-header">
        <div class="elc-header__text">
            <h1 class="elc-title">Elections</h1>
            <p class="elc-subtitle">Manage SSC elections, review candidates, and cast your ballot.</p>
        </div>

        <button type="button" class="elc-btn elc-btn--primary" id="elcNewBtn" hidden>
            <i class="fa-solid fa-plus"></i>
            <span>Create Election</span>
        </button>
    </header>

    <!-- Summary cards (filled by js/elections.js for the current role) -->
    <div class="elc-stats" id="elcStats"></div>

    <!-- Search and filters -->
    <div class="elc-toolbar">
        <div class="elc-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="elcSearch"
                class="elc-input"
                placeholder="Search by election title"
                aria-label="Search elections"
            >
        </div>

        <select id="elcFilterStatus" class="elc-select" aria-label="Filter by status">
            <option value="">All Statuses</option>
        </select>

        <select id="elcFilterType" class="elc-select" aria-label="Filter by type">
            <option value="">All Types</option>
        </select>

        <select id="elcFilterTerm" class="elc-select" aria-label="Filter by academic term">
            <option value="">All Terms</option>
        </select>

        <select id="elcSort" class="elc-select" aria-label="Sort elections">
            <option value="newest">Newest First</option>
            <option value="oldest">Oldest First</option>
            <option value="title">Title A-Z</option>
        </select>
    </div>

    <!-- Election table -->
    <div class="elc-card elc-table-card">
        <div class="elc-table-wrap">
            <table class="elc-table">
                <thead>
                    <tr id="elcTableHead"></tr>
                </thead>
                <tbody id="elcTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <div class="elc-card">
        <footer class="elc-pagination">
            <span class="elc-pagination__info" id="elcPageInfo">No elections</span>

            <div class="elc-pagination__controls">
                <button type="button" class="elc-btn elc-btn--outline" id="elcPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="elc-pagination__page" id="elcPageLabel">Page 1 of 1</span>

                <button type="button" class="elc-btn elc-btn--outline" id="elcNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Create / edit election -->
    <div class="elc-modal elc-modal--raised" id="elcFormModal" aria-hidden="true">
        <div class="elc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="elcFormTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcFormTitle">Create Election</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="elcForm" class="elc-form" novalidate>
                <div class="elc-modal__body">
                    <input type="hidden" name="election_id" id="elcFId" value="">

                    <div class="elc-grid-2">
                        <div class="elc-field elc-field--full">
                            <label for="elcFTitle">Election Title <span class="elc-req">*</span></label>
                            <input type="text" id="elcFTitle" name="election_title" class="elc-input" maxlength="255">
                            <small class="elc-error" data-error-for="election_title"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label for="elcFDescription">Description</label>
                            <textarea id="elcFDescription" name="election_description" class="elc-input" rows="3" maxlength="2000"></textarea>
                            <small class="elc-error" data-error-for="election_description"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcFType">Election Type <span class="elc-req">*</span></label>
                            <select id="elcFType" name="election_type" class="elc-select">
                                <option value="">Select type</option>
                            </select>
                            <small class="elc-error" data-error-for="election_type"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcFTerm">Academic Term</label>
                            <select id="elcFTerm" name="academic_term_id" class="elc-select">
                                <option value="">None</option>
                            </select>
                            <small class="elc-error" data-error-for="academic_term_id"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcFStart">Voting Starts <span class="elc-req">*</span></label>
                            <input type="datetime-local" id="elcFStart" name="start_datetime" class="elc-input">
                            <small class="elc-error" data-error-for="start_datetime"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcFEnd">Voting Ends <span class="elc-req">*</span></label>
                            <input type="datetime-local" id="elcFEnd" name="end_datetime" class="elc-input">
                            <small class="elc-error" data-error-for="end_datetime"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <small class="elc-hint">The election starts as a draft. Add positions, candidates and voters, then publish it. Voting only works inside this window.</small>
                        </div>
                    </div>
                </div>

                <footer class="elc-modal__footer">
                    <button type="button" class="elc-btn elc-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="elc-btn elc-btn--primary" id="elcFSubmit">Save Election</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Election details: overview, actions, positions, candidates, voters, activity -->
    <div class="elc-modal" id="elcDetailModal" aria-hidden="true">
        <div class="elc-modal__dialog elc-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="elcDetailTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcDetailTitle">Election</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="elc-modal__body" id="elcDetailBody"></div>

            <footer class="elc-modal__footer">
                <button type="button" class="elc-btn elc-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Add / edit position -->
    <div class="elc-modal elc-modal--raised" id="elcPositionModal" aria-hidden="true">
        <div class="elc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="elcPTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcPTitle">Add Position</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="elcPositionForm" class="elc-form" novalidate>
                <div class="elc-modal__body">
                    <input type="hidden" name="position_id" id="elcPId" value="">

                    <div class="elc-grid-2">
                        <div class="elc-field elc-field--full">
                            <label for="elcPName">Position Name <span class="elc-req">*</span></label>
                            <input type="text" id="elcPName" name="position_title" class="elc-input" maxlength="150" placeholder="For example: SSC President">
                            <small class="elc-error" data-error-for="position_title"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label for="elcPDescription">Details</label>
                            <textarea id="elcPDescription" name="position_description" class="elc-input" rows="2" maxlength="1000"></textarea>
                            <small class="elc-error" data-error-for="position_description"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcPWinners">Number of Winners <span class="elc-req">*</span></label>
                            <input type="number" id="elcPWinners" name="max_winners" class="elc-input" min="1" max="10" value="1">
                            <small class="elc-error" data-error-for="max_winners"></small>
                        </div>

                        <div class="elc-field">
                            <label for="elcPVotes">Votes Per Voter <span class="elc-req">*</span></label>
                            <input type="number" id="elcPVotes" name="max_votes_per_voter" class="elc-input" min="1" max="10" value="1">
                            <small class="elc-error" data-error-for="max_votes_per_voter"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label class="elc-check-row">
                                <input type="checkbox" id="elcPAbstain" name="allow_abstain" value="1" checked>
                                <span>Allow voters to abstain on this position.</span>
                            </label>
                        </div>
                    </div>
                </div>

                <footer class="elc-modal__footer">
                    <button type="button" class="elc-btn elc-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="elc-btn elc-btn--primary" id="elcPSubmit">Save Position</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Add / edit candidate -->
    <div class="elc-modal elc-modal--raised" id="elcCandidateModal" aria-hidden="true">
        <div class="elc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="elcCTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcCTitle">Add Candidate</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="elcCandidateForm" class="elc-form" novalidate enctype="multipart/form-data">
                <div class="elc-modal__body">
                    <input type="hidden" name="candidate_id" id="elcCId" value="">

                    <div class="elc-grid-2">
                        <div class="elc-field" id="elcCUserWrap">
                            <label for="elcCUser">Candidate <span class="elc-req">*</span></label>
                            <select id="elcCUser" name="user_id" class="elc-select">
                                <option value="">Select a Senator or Governor</option>
                            </select>
                            <small class="elc-error" data-error-for="user_id"></small>
                        </div>

                        <div class="elc-field" id="elcCPositionWrap">
                            <label for="elcCPosition">Running For <span class="elc-req">*</span></label>
                            <select id="elcCPosition" name="position_id" class="elc-select">
                                <option value="">Select position</option>
                            </select>
                            <small class="elc-error" data-error-for="position_id"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label for="elcCPlatform">Platform Statement <span class="elc-req">*</span></label>
                            <textarea id="elcCPlatform" name="platform_statement" class="elc-input" rows="5" maxlength="3000"></textarea>
                            <small class="elc-error" data-error-for="platform_statement"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label for="elcCBio">Credentials</label>
                            <textarea id="elcCBio" name="biography" class="elc-input" rows="4" maxlength="3000" placeholder="Achievements, experience, and background."></textarea>
                            <small class="elc-error" data-error-for="biography"></small>
                        </div>

                        <div class="elc-field elc-field--full">
                            <label for="elcCPhoto">Photo</label>
                            <input type="file" id="elcCPhoto" name="photo" class="elc-input" accept="image/jpeg,image/png">
                            <small class="elc-hint" id="elcCPhotoHint"></small>
                            <small class="elc-error" data-error-for="photo"></small>
                        </div>
                    </div>
                </div>

                <footer class="elc-modal__footer">
                    <button type="button" class="elc-btn elc-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="elc-btn elc-btn--primary" id="elcCSubmit">Save Candidate</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Candidate profile and review -->
    <div class="elc-modal elc-modal--raised" id="elcProfileModal" aria-hidden="true">
        <div class="elc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="elcProfileTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcProfileTitle">Candidate</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="elc-modal__body" id="elcProfileBody"></div>

            <footer class="elc-modal__footer" id="elcProfileFooter">
                <button type="button" class="elc-btn elc-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Ballot (voting, review, confirmation, preview) -->
    <div class="elc-modal elc-modal--raised" id="elcBallotModal" aria-hidden="true">
        <div class="elc-modal__dialog elc-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="elcBallotTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcBallotTitle">Ballot</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="elc-modal__body" id="elcBallotBody"></div>

            <footer class="elc-modal__footer" id="elcBallotFooter"></footer>
        </div>
    </div>

    <!-- Results -->
    <div class="elc-modal elc-modal--raised" id="elcResultsModal" aria-hidden="true">
        <div class="elc-modal__dialog elc-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="elcResultsTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcResultsTitle">Election Results</h2>
                <button type="button" class="elc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="elc-modal__body" id="elcResultsBody"></div>

            <footer class="elc-modal__footer">
                <button type="button" class="elc-btn elc-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation prompt (optional reason field) -->
    <div class="elc-modal elc-modal--top" id="elcConfirmModal" aria-hidden="true">
        <div class="elc-modal__dialog elc-modal__dialog--small" role="dialog" aria-modal="true" aria-labelledby="elcConfirmTitle">
            <header class="elc-modal__header">
                <h2 class="elc-modal__title" id="elcConfirmTitle">Confirm</h2>
            </header>

            <div class="elc-modal__body">
                <p class="elc-text" id="elcConfirmDesc"></p>

                <div class="elc-field" id="elcConfirmField" hidden>
                    <label for="elcConfirmInput" id="elcConfirmLabel">Reason</label>
                    <textarea id="elcConfirmInput" class="elc-input" rows="3" maxlength="1000"></textarea>
                    <small class="elc-error" id="elcConfirmError"></small>
                </div>
            </div>

            <footer class="elc-modal__footer">
                <button type="button" class="elc-btn elc-btn--outline" id="elcConfirmNo">Cancel</button>
                <button type="button" class="elc-btn elc-btn--primary" id="elcConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="elc-toasts" id="elcToasts" aria-live="polite"></div>

</section>

<script src="js/elections.js" defer></script>