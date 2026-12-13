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
<link rel="stylesheet" href="css/organization.css">

<section class="ssc-org-page"
         id="sscOrgPage"
         data-endpoint="controllers/OrganizationController.php"
         data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
         data-role="<?= htmlspecialchars($sscRole, ENT_QUOTES, 'UTF-8') ?>">

    <div class="ssc-org-alert" id="sscOrgAlert" role="status" aria-live="polite" hidden></div>

    <!-- ============================ Directory ============================ -->
    <div class="ssc-org-screen" id="sscOrgDirectory">
        <div class="ssc-org-head">
            <div>
                <h2 class="ssc-org-title">Organizations</h2>
                <p class="ssc-org-sub">Student organizations recognized by the Supreme Student Council.</p>
            </div>
            <button type="button" class="ssc-org-btn ssc-org-btn-primary" id="sscOrgAdd" hidden>
                <i class="fa-solid fa-plus" aria-hidden="true"></i> Register organization
            </button>
        </div>

        <div class="ssc-org-stats" aria-label="Organization totals">
            <span class="ssc-org-stat"><strong id="sscOrgStatTotal">0</strong> total</span>
            <span class="ssc-org-stat"><strong id="sscOrgStatActive">0</strong> active</span>
            <span class="ssc-org-stat"><strong id="sscOrgStatInactive">0</strong> inactive</span>
        </div>

        <div class="ssc-org-filters">
            <label class="ssc-org-search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="sscOrgQ" placeholder="Search by name or code" aria-label="Search organizations">
            </label>
            <select id="sscOrgType" aria-label="Filter by type"><option value="">All types</option></select>
            <select id="sscOrgStatus" aria-label="Filter by status">
                <option value="">Any status</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
            </select>
            <select id="sscOrgListTerm" aria-label="Academic term for member counts"></select>
            <div class="ssc-org-switch" role="group" aria-label="Layout">
                <button type="button" id="sscOrgViewCards" aria-pressed="true" title="Card view">
                    <i class="fa-solid fa-table-cells-large" aria-hidden="true"></i><span class="ssc-org-sr">Cards</span>
                </button>
                <button type="button" id="sscOrgViewTable" aria-pressed="false" title="Table view">
                    <i class="fa-solid fa-list" aria-hidden="true"></i><span class="ssc-org-sr">Table</span>
                </button>
            </div>
        </div>

        <div class="ssc-org-grid" id="sscOrgCards"></div>

        <div class="ssc-org-card" id="sscOrgTableWrap" hidden>
            <table class="ssc-org-table">
                <thead>
                    <tr>
                        <th>Organization</th><th>Type</th><th>Status</th>
                        <th>Members</th><th>Officers</th><th>Positions</th>
                        <th><span class="ssc-org-sr">Actions</span></th>
                    </tr>
                </thead>
                <tbody id="sscOrgBody"></tbody>
            </table>
        </div>

        <p class="ssc-org-empty" id="sscOrgEmpty" hidden>No organizations match these filters.</p>
    </div>

    <!-- ============================= Profile ============================= -->
    <div class="ssc-org-screen" id="sscOrgProfile" hidden>
        <button type="button" class="ssc-org-btn ssc-org-btn-sm ssc-org-back" id="sscOrgBack">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All organizations
        </button>

        <div class="ssc-org-head">
            <div>
                <h2 class="ssc-org-title" id="sscOrgName"></h2>
                <div class="ssc-org-badges" id="sscOrgBadges"></div>
            </div>
            <div class="ssc-org-actions">
                <button type="button" class="ssc-org-btn" id="sscOrgEdit" hidden>
                    <i class="fa-solid fa-pen" aria-hidden="true"></i> Edit
                </button>
                <button type="button" class="ssc-org-btn" id="sscOrgToggleStatus" hidden></button>
            </div>
        </div>

        <div class="ssc-org-termbar">
            <label class="ssc-org-inline">Academic term
                <select id="sscOrgTerm" aria-label="Academic term"></select>
            </label>
            <span class="ssc-org-stat"><strong id="sscOrgCountMembers">0</strong> active members</span>
            <span class="ssc-org-stat"><strong id="sscOrgCountOfficers">0</strong> officers</span>
            <span class="ssc-org-stat"><strong id="sscOrgCountPositions">0</strong> positions</span>
        </div>

        <div class="ssc-org-tabs" role="tablist" aria-label="Organization sections">
            <button type="button" role="tab" data-tab="overview" aria-selected="true">Overview</button>
            <button type="button" role="tab" data-tab="positions" aria-selected="false">Positions</button>
            <button type="button" role="tab" data-tab="members" aria-selected="false">Members</button>
            <button type="button" role="tab" data-tab="officers" aria-selected="false">Officers</button>
        </div>

        <!-- Overview -->
        <div class="ssc-org-panel" data-panel="overview">
            <div class="ssc-org-card ssc-org-pad">
                <dl class="ssc-org-dl" id="sscOrgInfo"></dl>
            </div>
            <div class="ssc-org-card ssc-org-pad">
                <h3 class="ssc-org-h3">Leadership this term</h3>
                <ul class="ssc-org-leaders" id="sscOrgLeaders"></ul>
                <p class="ssc-org-empty ssc-org-empty-sm" id="sscOrgLeadersEmpty" hidden>No officers assigned for this term yet.</p>
            </div>
        </div>

        <!-- Positions -->
        <div class="ssc-org-panel" data-panel="positions" hidden>
            <div class="ssc-org-toolbar">
                <p class="ssc-org-hint">Seats show how many people hold the position in the selected term.</p>
                <button type="button" class="ssc-org-btn ssc-org-btn-primary ssc-org-btn-sm" id="sscOrgAddPosition" hidden>
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> Add position
                </button>
            </div>
            <div class="ssc-org-card">
                <table class="ssc-org-table">
                    <thead><tr><th>Position</th><th>Seats</th><th>Status</th><th><span class="ssc-org-sr">Actions</span></th></tr></thead>
                    <tbody id="sscOrgPosBody"></tbody>
                </table>
                <p class="ssc-org-empty" id="sscOrgPosEmpty" hidden>No positions yet. Add the first one.</p>
            </div>
        </div>

        <!-- Members -->
        <div class="ssc-org-panel" data-panel="members" hidden>
            <div class="ssc-org-toolbar">
                <div class="ssc-org-toolfilters">
                    <label class="ssc-org-search">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="sscOrgMemQ" placeholder="Search name or ID" aria-label="Search members">
                    </label>
                    <select id="sscOrgMemStatus" aria-label="Member status">
                        <option value="">Any status</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                    <label class="ssc-org-check"><input type="checkbox" id="sscOrgMemAll"> All terms</label>
                </div>
                <button type="button" class="ssc-org-btn ssc-org-btn-primary ssc-org-btn-sm" id="sscOrgAddMember" hidden>
                    <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Add member
                </button>
            </div>
            <div class="ssc-org-card">
                <table class="ssc-org-table">
                    <thead><tr><th>Member</th><th>Term</th><th>Status</th><th>Position</th><th>Membership</th><th><span class="ssc-org-sr">Actions</span></th></tr></thead>
                    <tbody id="sscOrgMemBody"></tbody>
                </table>
                <p class="ssc-org-empty" id="sscOrgMemEmpty" hidden>No members match.</p>
            </div>
        </div>

        <!-- Officers -->
        <div class="ssc-org-panel" data-panel="officers" hidden>
            <div class="ssc-org-toolbar">
                <div class="ssc-org-toolfilters">
                    <select id="sscOrgOffStatus" aria-label="Assignment status">
                        <option value="">Any status</option>
                        <option value="active">Active</option>
                        <option value="ended">Ended</option>
                    </select>
                    <label class="ssc-org-check"><input type="checkbox" id="sscOrgOffAll"> All terms (history)</label>
                </div>
                <button type="button" class="ssc-org-btn ssc-org-btn-primary ssc-org-btn-sm" id="sscOrgAssign" hidden>
                    <i class="fa-solid fa-user-tie" aria-hidden="true"></i> Assign officer
                </button>
            </div>
            <div class="ssc-org-card">
                <table class="ssc-org-table">
                    <thead><tr><th>Officer</th><th>Position</th><th>Term</th><th>Status</th><th>Held</th><th><span class="ssc-org-sr">Actions</span></th></tr></thead>
                    <tbody id="sscOrgOffBody"></tbody>
                </table>
                <p class="ssc-org-empty" id="sscOrgOffEmpty" hidden>No officer assignments match.</p>
            </div>
        </div>
    </div>

    <!-- ============================== Modals ============================= -->

    <!-- Register / edit organization -->
    <div class="ssc-org-overlay" id="sscOrgModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgModalTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgModalTitle">Register organization</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgForm" novalidate>
                <input type="hidden" name="organization_id">
                <div class="ssc-org-error" hidden></div>
                <div class="ssc-org-grid2">
                    <label class="ssc-org-field">Organization name
                        <input type="text" name="organization_name" maxlength="150" required>
                        <span class="ssc-org-fielderr" data-err="organization_name"></span>
                    </label>
                    <label class="ssc-org-field">Code
                        <input type="text" name="organization_code" maxlength="20" class="ssc-org-upper" placeholder="e.g. ITSOC" required>
                        <span class="ssc-org-fielderr" data-err="organization_code"></span>
                    </label>
                    <label class="ssc-org-field">Type
                        <select name="organization_type" id="sscOrgFormType" required></select>
                        <span class="ssc-org-fielderr" data-err="organization_type"></span>
                    </label>
                    <label class="ssc-org-field" id="sscOrgStatusField">Initial status
                        <select name="organization_status">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                        <span class="ssc-org-fielderr" data-err="organization_status"></span>
                    </label>
                </div>
                <label class="ssc-org-field">Description
                    <textarea name="organization_description" rows="3" maxlength="2000"></textarea>
                    <span class="ssc-org-fielderr" data-err="organization_description"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Save organization</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Add / edit position -->
    <div class="ssc-org-overlay" id="sscOrgPosModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgPosTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgPosTitle">Add position</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgPosForm" novalidate>
                <input type="hidden" name="organization_id">
                <input type="hidden" name="org_position_id">
                <div class="ssc-org-error" hidden></div>
                <label class="ssc-org-field">Position name
                    <input type="text" name="position_name" maxlength="100" required>
                    <span class="ssc-org-fielderr" data-err="position_name"></span>
                </label>
                <div class="ssc-org-grid2">
                    <label class="ssc-org-field">Seats
                        <input type="number" name="max_holders" min="1" max="50" value="1">
                        <span class="ssc-org-hint">How many people can hold it at once (for example 1 for a President).</span>
                        <span class="ssc-org-fielderr" data-err="max_holders"></span>
                    </label>
                    <label class="ssc-org-field">Display order
                        <input type="number" name="display_order" min="0" max="999" placeholder="Auto">
                        <span class="ssc-org-fielderr" data-err="display_order"></span>
                    </label>
                </div>
                <label class="ssc-org-field">Description
                    <textarea name="position_description" rows="2" maxlength="500"></textarea>
                    <span class="ssc-org-fielderr" data-err="position_description"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Save position</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Add member -->
    <div class="ssc-org-overlay" id="sscOrgMemModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgMemTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgMemTitle">Add member</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgMemForm" novalidate>
                <input type="hidden" name="organization_id">
                <input type="hidden" name="person_type" value="student">
                <input type="hidden" name="student_number">
                <input type="hidden" name="employee_id">
                <div class="ssc-org-error" hidden></div>

                <div class="ssc-org-grid2">
                    <label class="ssc-org-field">Academic term
                        <select name="term_id" id="sscOrgMemTerm"></select>
                        <span class="ssc-org-fielderr" data-err="term_id"></span>
                    </label>
                    <label class="ssc-org-field">Start date
                        <input type="date" name="start_date">
                        <span class="ssc-org-fielderr" data-err="start_date"></span>
                    </label>
                </div>

                <fieldset class="ssc-org-field">
                    <legend>Person</legend>
                    <div class="ssc-org-radios">
                        <label><input type="radio" name="source" value="directory" checked> Officer Directory</label>
                        <label><input type="radio" name="source" value="student"> Any student</label>
                        <label><input type="radio" name="source" value="employee"> Employee</label>
                    </div>
                    <input type="search" id="sscOrgMemSearch" placeholder="Type a name or ID number" autocomplete="off" aria-label="Search person">
                    <p class="ssc-org-hint" id="sscOrgMemHint"></p>
                    <ul class="ssc-org-results" id="sscOrgMemResults" hidden></ul>
                    <p class="ssc-org-picked" id="sscOrgMemPicked" hidden></p>
                </fieldset>

                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Add member</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit member -->
    <div class="ssc-org-overlay" id="sscOrgMemEditModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgMemEditTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgMemEditTitle">Edit membership</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgMemEditForm" novalidate>
                <input type="hidden" name="member_id">
                <div class="ssc-org-error" hidden></div>
                <p class="ssc-org-picked" id="sscOrgMemEditWho"></p>
                <div class="ssc-org-grid2">
                    <label class="ssc-org-field">Status
                        <select name="membership_status" id="sscOrgMemEditStatus">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive (ended)</option>
                        </select>
                        <span class="ssc-org-fielderr" data-err="membership_status"></span>
                    </label>
                    <label class="ssc-org-field">Start date
                        <input type="date" name="start_date">
                        <span class="ssc-org-fielderr" data-err="start_date"></span>
                    </label>
                </div>
                <label class="ssc-org-field" id="sscOrgMemEditEndWrap" hidden>End date
                    <input type="date" name="end_date">
                    <span class="ssc-org-hint">Ending a membership also ends any position the member holds.</span>
                    <span class="ssc-org-fielderr" data-err="end_date"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Assign officer -->
    <div class="ssc-org-overlay" id="sscOrgAssignModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgAssignTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgAssignTitle">Assign officer</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgAssignForm" novalidate>
                <div class="ssc-org-error" hidden></div>
                <p class="ssc-org-hint">Only active members who do not hold a position yet are listed, for the selected term.</p>
                <label class="ssc-org-field">Member
                    <select name="member_id" id="sscOrgAssignMember"></select>
                </label>
                <label class="ssc-org-field">Position
                    <select name="org_position_id" id="sscOrgAssignPosition"></select>
                </label>
                <label class="ssc-org-field">Start date
                    <input type="date" name="start_date">
                    <span class="ssc-org-fielderr" data-err="start_date"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Assign</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Change position -->
    <div class="ssc-org-overlay" id="sscOrgChangeModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgChangeTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgChangeTitle">Change position</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgChangeForm" novalidate>
                <input type="hidden" name="assignment_id">
                <div class="ssc-org-error" hidden></div>
                <p class="ssc-org-picked" id="sscOrgChangeWho"></p>
                <label class="ssc-org-field">New position
                    <select name="org_position_id" id="sscOrgChangePosition"></select>
                </label>
                <label class="ssc-org-field">Starts on
                    <input type="date" name="start_date">
                    <span class="ssc-org-hint">The current position ends the day before.</span>
                    <span class="ssc-org-fielderr" data-err="start_date"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-primary">Change position</button>
                </div>
            </form>
        </div>
    </div>

    <!-- End assignment -->
    <div class="ssc-org-overlay" id="sscOrgEndModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgEndTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgEndTitle">End position</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="sscOrgEndForm" novalidate>
                <input type="hidden" name="assignment_id">
                <div class="ssc-org-error" hidden></div>
                <p class="ssc-org-picked" id="sscOrgEndWho"></p>
                <label class="ssc-org-field">End date
                    <input type="date" name="end_date">
                    <span class="ssc-org-hint">The assignment stays in the history.</span>
                    <span class="ssc-org-fielderr" data-err="end_date"></span>
                </label>
                <div class="ssc-org-modal-foot">
                    <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                    <button type="submit" class="ssc-org-btn ssc-org-btn-danger">End position</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Membership history -->
    <div class="ssc-org-overlay" id="sscOrgHistoryModal" hidden>
        <div class="ssc-org-modal" role="dialog" aria-modal="true" aria-labelledby="sscOrgHistoryTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgHistoryTitle">Membership history</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div id="sscOrgHistoryBody"></div>
            <div class="ssc-org-modal-foot">
                <button type="button" class="ssc-org-btn" data-close>Close</button>
            </div>
        </div>
    </div>

    <!-- Confirm -->
    <div class="ssc-org-overlay" id="sscOrgConfirmModal" hidden>
        <div class="ssc-org-modal ssc-org-modal-sm" role="dialog" aria-modal="true" aria-labelledby="sscOrgConfirmTitle">
            <div class="ssc-org-modal-head">
                <h3 id="sscOrgConfirmTitle">Please confirm</h3>
                <button type="button" class="ssc-org-icon-btn" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <p id="sscOrgConfirmMsg" class="ssc-org-confirm-msg"></p>
            <div class="ssc-org-modal-foot">
                <button type="button" class="ssc-org-btn" data-close>Cancel</button>
                <button type="button" class="ssc-org-btn ssc-org-btn-primary" id="sscOrgConfirmOk">Confirm</button>
            </div>
        </div>
    </div>
</section>

<script src="js/organization.js"></script>