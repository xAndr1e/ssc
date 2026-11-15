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
<link rel="stylesheet" href="css/officers.css">

<section class="ssc-off-page"
         id="sscOffPage"
         data-endpoint="controllers/OfficerController.php"
         data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
         data-role="<?= htmlspecialchars($sscRole, ENT_QUOTES, 'UTF-8') ?>">

    <div class="ssc-off-head">
        <div>
            <h2 class="ssc-off-title">Officer directory</h2>
            <p class="ssc-off-sub">Profiles of elected and appointed SSC officers, by term.</p>
        </div>
        <button type="button" class="ssc-off-btn ssc-off-btn-primary" id="sscOffAdd">
            <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Add officer
        </button>
    </div>

    <div class="ssc-off-filters">
        <label class="ssc-off-search">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" id="sscOffQ" placeholder="Search name, ID number or position" aria-label="Search officers">
        </label>
        <select id="sscOffTerm" aria-label="Filter by term"><option value="">All terms</option></select>
        <select id="sscOffPosition" aria-label="Filter by position"><option value="">All positions</option></select>
        <select id="sscOffStatus" aria-label="Filter by officer status">
            <option value="">Any status</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
        </select>
        <select id="sscOffPublish" aria-label="Filter by publish status">
            <option value="">Any publish state</option>
            <option value="draft">Draft</option>
            <option value="pending">Pending approval</option>
            <option value="published">Published</option>
            <option value="unpublished">Unpublished</option>
        </select>
    </div>

    <div class="ssc-off-alert" id="sscOffAlert" role="status" aria-live="polite" hidden></div>

    <div class="ssc-off-card">
        <table class="ssc-off-table">
            <thead>
                <tr>
                    <th>Officer</th>
                    <th>Position</th>
                    <th>Term</th>
                    <th>Status</th>
                    <th>Directory</th>
                    <th><span class="ssc-off-sr">Actions</span></th>
                </tr>
            </thead>
            <tbody id="sscOffBody"></tbody>
        </table>
        <p class="ssc-off-empty" id="sscOffEmpty" hidden>No officers match these filters. Clear a filter or add an officer.</p>
    </div>

    <!-- Add / edit modal -->
    <div class="ssc-off-overlay" id="sscOffModal" hidden>
        <div class="ssc-off-modal" role="dialog" aria-modal="true" aria-labelledby="sscOffModalTitle">
            <div class="ssc-off-modal-head">
                <h3 id="sscOffModalTitle">Add officer</h3>
                <button type="button" class="ssc-off-icon-btn" id="sscOffClose" aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <form id="sscOffForm" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="officer_id" id="sscOffId">
                <input type="hidden" name="student_number" id="sscOffStudent">
                <input type="hidden" name="employee_id" id="sscOffEmployee">

                <div class="ssc-off-error" id="sscOffError" hidden></div>

                <fieldset class="ssc-off-field" id="sscOffPersonSet">
                    <legend>Person</legend>
                    <div class="ssc-off-radios">
                        <label><input type="radio" name="person_type" value="student" checked> Student</label>
                        <label><input type="radio" name="person_type" value="employee"> Employee</label>
                    </div>
                    <input type="search" id="sscOffPerson" placeholder="Type a name or ID number" autocomplete="off" aria-label="Search person">
                    <ul class="ssc-off-results" id="sscOffResults" hidden></ul>
                    <p class="ssc-off-picked" id="sscOffPicked" hidden></p>
                </fieldset>

                <div class="ssc-off-grid">
                    <label class="ssc-off-field">Position
                        <select name="position_id" id="sscOffFormPosition" required></select>
                    </label>
                    <label class="ssc-off-field">Term
                        <select name="term_id" id="sscOffFormTerm" required></select>
                    </label>
                    <label class="ssc-off-field">Contact email
                        <input type="email" name="contact_email" maxlength="100">
                    </label>
                    <label class="ssc-off-field">Contact number
                        <input type="text" name="contact_number" maxlength="20" inputmode="tel">
                    </label>
                </div>

                <label class="ssc-off-field">Public bio
                    <textarea name="public_bio" rows="3" maxlength="1000" placeholder="Shown on the public directory once published."></textarea>
                </label>

                <label class="ssc-off-field">Photo
                    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
                    <span class="ssc-off-hint">JPG, PNG or WebP, up to 2 MB.</span>
                </label>

                <label class="ssc-off-field" id="sscOffStatusWrap" hidden>Officer status
                    <select name="officer_status">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </label>

                <div class="ssc-off-modal-foot">
                    <button type="button" class="ssc-off-btn" id="sscOffCancel">Cancel</button>
                    <button type="submit" class="ssc-off-btn ssc-off-btn-primary" id="sscOffSave">Save officer</button>
                </div>
            </form>
        </div>
    </div>
</section>

<script src="js/officers.js"></script>