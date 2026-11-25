<?php
/**
 * Document Management view (fragment loaded inside <main> by the portal shell).
 * The only view file for this module: every modal, the archive section, the preview
 * and the version history live here. No SQL; data comes from controllers/DocumentController.php.
 */
$docCsrf = (string) ($_SESSION['csrf_token'] ?? '');
?>
<link rel="stylesheet" href="css/document-management.css">

<section
    class="doc-page"
    id="docModule"
    data-endpoint="controllers/DocumentController.php"
    data-csrf="<?= htmlspecialchars($docCsrf, ENT_QUOTES, 'UTF-8') ?>"
>

    <!-- Page header -->
    <header class="doc-header">
        <div class="doc-header__text">
            <h1 class="doc-title">Document Management</h1>
            <p class="doc-subtitle">Upload, organize, and manage official SSC documents.</p>
        </div>

        <button type="button" class="doc-btn doc-btn--primary" id="docUploadBtn" hidden>
            <i class="fa-solid fa-plus"></i>
            <span>Upload Document</span>
        </button>
    </header>

    <!-- Summary counts -->
    <div class="doc-stats" id="docStats">
        <div class="doc-stat">
            <span class="doc-stat__label">Total Documents</span>
            <span class="doc-stat__value" data-stat="total">0</span>
        </div>

        <div class="doc-stat">
            <span class="doc-stat__label">Official Documents</span>
            <span class="doc-stat__value" data-stat="official">0</span>
        </div>

        <div class="doc-stat">
            <span class="doc-stat__label">Forms &amp; Templates</span>
            <span class="doc-stat__value" data-stat="forms">0</span>
        </div>

        <div class="doc-stat">
            <span class="doc-stat__label">Reports</span>
            <span class="doc-stat__value" data-stat="reports">0</span>
        </div>
    </div>

    <!-- Search and filters -->
    <div class="doc-toolbar">
        <div class="doc-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input
                type="search"
                id="docSearch"
                class="doc-input"
                placeholder="Search by title or description"
                aria-label="Search documents"
            >
        </div>

        <select id="docFilterCategory" class="doc-select" aria-label="Filter by category">
            <option value="">All Categories</option>
        </select>

        <select id="docFilterAccess" class="doc-select" aria-label="Filter by access level">
            <option value="">All Access Levels</option>
        </select>

        <div class="doc-daterange">
            <input type="date" id="docDateFrom" class="doc-input" aria-label="Uploaded from">
            <span>to</span>
            <input type="date" id="docDateTo" class="doc-input" aria-label="Uploaded until">
        </div>

        <select id="docSort" class="doc-select" aria-label="Sort documents">
            <option value="newest">Newest First</option>
            <option value="oldest">Oldest First</option>
            <option value="az">A-Z</option>
            <option value="za">Z-A</option>
        </select>

        <div class="doc-switch" role="group" aria-label="Display mode">
            <button type="button" class="doc-switch__btn is-active" data-view="grid">
                <i class="fa-solid fa-table-cells-large"></i>
                <span>Grid</span>
            </button>
            <button type="button" class="doc-switch__btn" data-view="table">
                <i class="fa-solid fa-list"></i>
                <span>Table</span>
            </button>
        </div>
    </div>

    <!-- Category tabs (rendered by script) and archive switch -->
    <div class="doc-tabs" id="docTabs" role="tablist" aria-label="Document categories"></div>

    <!-- Grid view -->
    <div class="doc-grid" id="docGrid"></div>

    <!-- Table view -->
    <div class="doc-card doc-table-card" id="docTableCard" hidden>
        <div class="doc-table-wrap">
            <table class="doc-table">
                <thead>
                    <tr>
                        <th>Document</th>
                        <th>Category</th>
                        <th>Access Level</th>
                        <th>Uploaded By</th>
                        <th>Date Uploaded</th>
                        <th class="doc-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody id="docTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <div class="doc-card">
        <footer class="doc-pagination">
            <span class="doc-pagination__info" id="docPageInfo">No documents</span>

            <div class="doc-pagination__controls">
                <button type="button" class="doc-btn doc-btn--outline" id="docPrev" disabled>
                    <i class="fa-solid fa-chevron-left"></i>
                    <span>Previous</span>
                </button>

                <span class="doc-pagination__page" id="docPageLabel">Page 1 of 1</span>

                <button type="button" class="doc-btn doc-btn--outline" id="docNext" disabled>
                    <span>Next</span>
                    <i class="fa-solid fa-chevron-right"></i>
                </button>
            </div>
        </footer>
    </div>

    <!-- Row "more" menu -->
    <div class="doc-menu" id="docMenu" role="menu" hidden></div>

    <!-- Upload / edit modal -->
    <div class="doc-modal" id="docFormModal" aria-hidden="true">
        <div class="doc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="docFormTitle">
            <header class="doc-modal__header">
                <h2 class="doc-modal__title" id="docFormTitle">Upload Document</h2>
                <button type="button" class="doc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <form id="docForm" class="doc-form" novalidate enctype="multipart/form-data">
                <input type="hidden" name="document_id" id="docFId" value="">

                <div class="doc-modal__body">
                    <div class="doc-grid-2">
                        <div class="doc-field doc-field--full">
                            <label for="docFTitle">Title <span class="doc-req">*</span></label>
                            <input type="text" id="docFTitle" name="title" class="doc-input" maxlength="255">
                            <small class="doc-error" data-error-for="title"></small>
                        </div>

                        <div class="doc-field doc-field--full">
                            <label for="docFDescription">Description</label>
                            <textarea id="docFDescription" name="description" class="doc-input" rows="3" maxlength="2000"></textarea>
                            <small class="doc-error" data-error-for="description"></small>
                        </div>

                        <div class="doc-field">
                            <label for="docFCategory">Category <span class="doc-req">*</span></label>
                            <select id="docFCategory" name="category_id" class="doc-select">
                                <option value="">Select category</option>
                            </select>
                            <small class="doc-error" data-error-for="category_id"></small>
                        </div>

                        <div class="doc-field">
                            <label for="docFAccess">Access Level <span class="doc-req">*</span></label>
                            <select id="docFAccess" name="access_level" class="doc-select">
                                <option value="">Select access level</option>
                            </select>
                            <small class="doc-error" data-error-for="access_level"></small>
                        </div>

                        <div class="doc-field doc-field--full" id="docFCurrentWrap" hidden>
                            <label>Current file</label>
                            <div class="doc-currentfile" id="docFCurrent"></div>
                        </div>

                        <div class="doc-field doc-field--full">
                            <label for="docFFile" id="docFFileLabel">File <span class="doc-req">*</span></label>
                            <input type="file" id="docFFile" name="file" class="doc-input">
                            <small class="doc-hint" id="docFFileHint"></small>
                            <small class="doc-error" data-error-for="file"></small>
                        </div>

                        <div class="doc-field doc-field--full" id="docFNotesWrap" hidden>
                            <label for="docFNotes">Change Notes</label>
                            <textarea id="docFNotes" name="change_notes" class="doc-input" rows="2" maxlength="1000" placeholder="What changed in the new file?"></textarea>
                            <small class="doc-error" data-error-for="change_notes"></small>
                        </div>
                    </div>
                </div>

                <footer class="doc-modal__footer">
                    <button type="button" class="doc-btn doc-btn--outline" data-close>Cancel</button>
                    <button type="submit" class="doc-btn doc-btn--primary" id="docSubmit">Upload Document</button>
                </footer>
            </form>
        </div>
    </div>

    <!-- Details modal: information, preview and version history -->
    <div class="doc-modal" id="docViewModal" aria-hidden="true">
        <div class="doc-modal__dialog doc-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="docViewTitle">
            <header class="doc-modal__header">
                <h2 class="doc-modal__title" id="docViewTitle">Document Details</h2>
                <button type="button" class="doc-icon-btn" data-close aria-label="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>

            <div class="doc-modal__body" id="docViewBody"></div>

            <footer class="doc-modal__footer">
                <button type="button" class="doc-btn doc-btn--outline" id="docViewEdit" hidden>
                    <i class="fa-solid fa-pen"></i>
                    <span>Edit</span>
                </button>
                <button type="button" class="doc-btn doc-btn--primary" id="docViewDownload">
                    <i class="fa-solid fa-download"></i>
                    <span>Download</span>
                </button>
                <button type="button" class="doc-btn doc-btn--outline" data-close>Close</button>
            </footer>
        </div>
    </div>

    <!-- Confirmation modal -->
    <div class="doc-modal doc-modal--top" id="docConfirmModal" aria-hidden="true">
        <div class="doc-modal__dialog doc-modal__dialog--small" role="alertdialog" aria-modal="true" aria-labelledby="docConfirmTitle">
            <header class="doc-modal__header">
                <h2 class="doc-modal__title" id="docConfirmTitle">Confirm</h2>
            </header>

            <div class="doc-modal__body">
                <p id="docConfirmMessage"></p>
            </div>

            <footer class="doc-modal__footer">
                <button type="button" class="doc-btn doc-btn--outline" id="docConfirmNo">Cancel</button>
                <button type="button" class="doc-btn doc-btn--primary" id="docConfirmYes">Confirm</button>
            </footer>
        </div>
    </div>

    <!-- Toasts -->
    <div class="doc-toasts" id="docToasts" aria-live="polite"></div>

</section>

<script src="js/document-management.js" defer></script>