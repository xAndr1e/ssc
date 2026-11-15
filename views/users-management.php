<?php
// Fragment: loaded inside <main> by portal.php. No <html>/<head>/<body> here.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<link rel="stylesheet" href="css/users-management.css">

<section class="ssc-usr-page"
         id="sscUsrPage"
         data-endpoint="controllers/UserManagementController.php"
         data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

    <div class="ssc-usr-head">
        <div>
            <h2 class="ssc-usr-title">User accounts</h2>
            <p class="ssc-usr-sub">Give an officer a portal account and a role.</p>
        </div>
        <button type="button" class="ssc-usr-btn ssc-usr-btn-primary" id="sscUsrAdd">
            <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Create account
        </button>
    </div>

    <div class="ssc-usr-alert" id="sscUsrAlert" role="status" aria-live="polite" hidden></div>

    <!-- Shown once after an account is created, stays until dismissed -->
    <div class="ssc-usr-secret" id="sscUsrSecret" hidden>
        <p id="sscUsrSecretText"></p>
        <div class="ssc-usr-secret-row">
            <code id="sscUsrSecretPw"></code>
            <button type="button" class="ssc-usr-btn ssc-usr-btn-sm" id="sscUsrCopy">Copy password</button>
            <button type="button" class="ssc-usr-btn ssc-usr-btn-sm" id="sscUsrDismiss">Dismiss</button>
        </div>
    </div>

    <div class="ssc-usr-card">
        <table class="ssc-usr-table">
            <thead>
                <tr>
                    <th>Officer</th>
                    <th>Position and term</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last sign-in</th>
                </tr>
            </thead>
            <tbody id="sscUsrBody"></tbody>
        </table>
        <p class="ssc-usr-empty" id="sscUsrEmpty" hidden>No accounts yet. Create the first one.</p>
    </div>

    <div class="ssc-usr-overlay" id="sscUsrModal" hidden>
        <div class="ssc-usr-modal" role="dialog" aria-modal="true" aria-labelledby="sscUsrModalTitle">
            <div class="ssc-usr-modal-head">
                <h3 id="sscUsrModalTitle">Create account</h3>
                <button type="button" class="ssc-usr-icon-btn" id="sscUsrClose" aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <form id="sscUsrForm" novalidate>
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="officer_id" id="sscUsrOfficerId">

                <div class="ssc-usr-error" id="sscUsrError" hidden></div>

                <div class="ssc-usr-field">
                    <label for="sscUsrOfficer">Officer</label>
                    <input type="search" id="sscUsrOfficer" placeholder="Type a name or ID number" autocomplete="off">
                    <ul class="ssc-usr-results" id="sscUsrResults" hidden></ul>
                    <p class="ssc-usr-picked" id="sscUsrPicked" hidden></p>
                    <span class="ssc-usr-hint">Only active officers without an account are listed.</span>
                </div>

                <div class="ssc-usr-field">
                    <label for="sscUsrRole">Role</label>
                    <select name="role_id" id="sscUsrRole" required></select>
                </div>

                <div class="ssc-usr-field">
                    <label for="sscUsrPassword">Temporary password</label>
                    <div class="ssc-usr-pw-row">
                        <input type="password" name="password" id="sscUsrPassword" autocomplete="new-password" minlength="8" maxlength="72" required>
                        <button type="button" class="ssc-usr-btn" id="sscUsrGen">Generate</button>
                    </div>
                    <label class="ssc-usr-check"><input type="checkbox" id="sscUsrShow"> Show password</label>
                    <span class="ssc-usr-hint">At least 8 characters. Share it with the officer yourself.</span>
                </div>

                <div class="ssc-usr-modal-foot">
                    <button type="button" class="ssc-usr-btn" id="sscUsrCancel">Cancel</button>
                    <button type="submit" class="ssc-usr-btn ssc-usr-btn-primary" id="sscUsrSave">Create account</button>
                </div>
            </form>
        </div>
    </div>
</section>

<script src="js/users-management.js"></script>