<?php
declare(strict_types=1);

/**
 * OrganizationController
 *
 * Handles every request for the Organization Management module and answers
 * with JSON. Called directly by js/organization-management.js:
 *
 *   GET  controllers/OrganizationController.php?action=
 *          meta | list | get | members | officers | history | people | directory
 *   POST controllers/OrganizationController.php  (X-CSRF-Token header) action=
 *          save_org | set_org_status | save_position | set_position_status |
 *          add_member | update_member | assign | change_position | end_assignment
 *
 * Session keys (from auth/guard.php): user_id, role, csrf_token.
 * Response shape matches EventController: {success, message, data, errors}.
 *
 * Staff are read-only. Admin and Super Admin have full write access. Every
 * write action is checked here on the server, whatever the page shows.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/sidebar-menu.php';
require_once dirname(__DIR__) . '/models/Officer.php';
require_once dirname(__DIR__) . '/models/Organization.php';

class OrganizationController
{
    private const WRITE = [
        'create_org', 'edit_org', 'set_org_status',
        'manage_positions', 'manage_members', 'manage_officers',
    ];

    /** ADAPT-HERE: replace can() with your permission system if you add one. */
    private const ROLE_ABILITIES = [
        'superadmin' => ['view', ...self::WRITE],
        'admin'      => ['view', ...self::WRITE],
        'staff'      => ['view'],
    ];

    private const POST_ACTIONS = [
        'save_org', 'set_org_status', 'save_position', 'set_position_status',
        'add_member', 'update_member', 'assign', 'change_position', 'end_assignment',
    ];

    private Organization $model;
    private Officer $officers;
    private int $userId;
    private string $role;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model    = new Organization($db);
        $this->officers = new Officer($db);
        $this->userId   = (int)($_SESSION['user_id'] ?? 0);
        $this->role     = ssc_normalize_role($_SESSION['role'] ?? '');
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string)($_REQUEST['action'] ?? '');

        try {
            if ($this->userId <= 0 || !isset(self::ROLE_ABILITIES[$this->role])) {
                $this->respond(false, 'Authentication required.', [], 401);
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':                $this->actionMeta(); break;
                case 'list':                $this->actionList(); break;
                case 'get':                 $this->actionGet(); break;
                case 'members':             $this->actionMembers(); break;
                case 'officers':            $this->actionOfficers(); break;
                case 'history':             $this->actionHistory(); break;
                case 'people':              $this->actionPeople(); break;
                case 'directory':           $this->actionDirectory(); break;
                case 'save_org':            $this->actionSaveOrg(); break;
                case 'set_org_status':      $this->actionSetOrgStatus(); break;
                case 'save_position':       $this->actionSavePosition(); break;
                case 'set_position_status': $this->actionSetPositionStatus(); break;
                case 'add_member':          $this->actionAddMember(); break;
                case 'update_member':       $this->actionUpdateMember(); break;
                case 'assign':              $this->actionAssign(); break;
                case 'change_position':     $this->actionChangePosition(); break;
                case 'end_assignment':      $this->actionEndAssignment(); break;
                default:                    $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (OrganizationRuleException $e) {
            $this->respond(false, $e->getMessage(), [], 422);
        } catch (PDOException $e) {
            error_log('[OrganizationController] ' . $e->getMessage());
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $this->respond(false, 'That record already exists. Refresh the page and try again.', [], 409);
            }
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        } catch (Throwable $e) {
            error_log('[OrganizationController] ' . $e->getMessage());
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Permissions, CSRF, responses
     * ---------------------------------------------------------------- */

    private function can(string $ability): bool
    {
        return in_array($ability, self::ROLE_ABILITIES[$this->role] ?? [], true);
    }

    private function requireAbility(string $ability): void
    {
        if (!$this->can($ability)) {
            $this->respond(false, 'You do not have permission to do that.', [], 403);
        }
    }

    private function assertCsrf(): void
    {
        $sent  = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $valid = (string)($_SESSION['csrf_token'] ?? '');
        if ($valid === '' || !hash_equals($valid, $sent)) {
            $this->respond(false, 'Your session has expired. Please refresh the page.', [], 419);
        }
    }

    private function respond(bool $success, string $message, array $data = [], int $status = 200, array $errors = []): never
    {
        if (!$success && $status === 200) {
            $status = 422;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            ['success' => $success, 'message' => $message, 'data' => $data, 'errors' => $errors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    private function permissions(): array
    {
        return [
            'create_org'       => $this->can('create_org'),
            'edit_org'         => $this->can('edit_org'),
            'set_org_status'   => $this->can('set_org_status'),
            'manage_positions' => $this->can('manage_positions'),
            'manage_members'   => $this->can('manage_members'),
            'manage_officers'  => $this->can('manage_officers'),
        ];
    }

    /* ------------------------------------------------------------------
     * Small helpers
     * ---------------------------------------------------------------- */

    private function validDate(string $value): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private function today(): string
    {
        return date('Y-m-d');
    }

    private function clean(string $key, ?array $src = null): string
    {
        $src ??= $_POST;
        return trim(preg_replace('/\s+/u', ' ', (string)($src[$key] ?? '')) ?? '');
    }

    /** '' = current term, 'all' = every term (when allowed), otherwise a term id. */
    private function resolveTerm(string $raw, bool $allowAll): ?int
    {
        $raw = trim($raw);
        if ($allowAll && $raw === 'all') {
            return null;
        }
        if ($raw === '') {
            $current = $this->model->currentTermId();
            if ($current === null) {
                $this->respond(false, 'No academic term has been set up yet.', [], 422);
            }
            return $current;
        }
        if (!ctype_digit($raw) || !$this->model->termExists((int)$raw)) {
            $this->respond(false, 'That academic term does not exist.', [], 422);
        }
        return (int)$raw;
    }

    private function organizationOr404(int $id): array
    {
        $org = $id > 0 ? $this->model->getOrganization($id) : null;
        if (!$org) {
            $this->respond(false, 'Organization not found.', [], 404);
        }
        return $org;
    }

    private function requireActiveOrganization(array $org): void
    {
        if ($org['organization_status'] !== 'active') {
            throw new OrganizationRuleException('This organization is inactive. Reactivate it first.');
        }
    }

    /* ------------------------------------------------------------------
     * Read actions (every role)
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->requireAbility('view');
        $this->respond(true, 'OK', [
            'terms'           => $this->officers->terms(),
            'current_term_id' => $this->model->currentTermId(),
            'types'           => Organization::TYPES,
            'permissions'     => $this->permissions(),
        ]);
    }

    private function actionList(): void
    {
        $this->requireAbility('view');
        $termId = (int)$this->resolveTerm((string)($_GET['term_id'] ?? ''), false);
        $rows = $this->model->listOrganizations([
            'q'      => trim((string)($_GET['q'] ?? '')),
            'type'   => trim((string)($_GET['type'] ?? '')),
            'status' => (string)($_GET['status'] ?? ''),
        ], $termId);

        $this->respond(true, 'OK', [
            'organizations' => $rows,
            'stats'         => $this->model->stats(),
            'term_id'       => $termId,
        ]);
    }

    private function actionGet(): void
    {
        $this->requireAbility('view');
        $org    = $this->organizationOr404((int)($_GET['organization_id'] ?? 0));
        $termId = (int)$this->resolveTerm((string)($_GET['term_id'] ?? ''), false);

        $this->respond(true, 'OK', [
            'organization' => $org,
            'positions'    => $this->model->listPositions((int)$org['organization_id'], $termId),
            'counts'       => $this->model->counts((int)$org['organization_id'], $termId),
            'term_id'      => $termId,
        ]);
    }

    private function actionMembers(): void
    {
        $this->requireAbility('view');
        $org    = $this->organizationOr404((int)($_GET['organization_id'] ?? 0));
        $termId = $this->resolveTerm((string)($_GET['term_id'] ?? ''), true);

        $rows = $this->model->listMembers(
            (int)$org['organization_id'],
            $termId,
            (string)($_GET['status'] ?? ''),
            trim((string)($_GET['q'] ?? ''))
        );
        $this->respond(true, 'OK', ['members' => $rows, 'term_id' => $termId]);
    }

    private function actionOfficers(): void
    {
        $this->requireAbility('view');
        $org    = $this->organizationOr404((int)($_GET['organization_id'] ?? 0));
        $termId = $this->resolveTerm((string)($_GET['term_id'] ?? ''), true);

        $rows = $this->model->listOfficers((int)$org['organization_id'], $termId, (string)($_GET['status'] ?? ''));
        $this->respond(true, 'OK', ['officers' => $rows, 'term_id' => $termId]);
    }

    private function actionHistory(): void
    {
        $this->requireAbility('view');
        $memberId = (int)($_GET['member_id'] ?? 0);
        if ($memberId <= 0 || $this->model->findMember($memberId) === null) {
            $this->respond(false, 'Member not found.', [], 404);
        }
        $this->respond(true, 'OK', $this->model->memberHistory($memberId));
    }

    /** Person picker for any active student or employee (reuses the Officer model). */
    private function actionPeople(): void
    {
        $this->requireAbility('view');
        $type = ($_GET['type'] ?? '') === 'employee' ? 'employee' : 'student';
        $q    = trim((string)($_GET['q'] ?? ''));
        $this->respond(true, 'OK', [
            'people' => mb_strlen($q) < 2 ? [] : $this->officers->searchPeople($type, $q),
        ]);
    }

    /** Officer Directory people who could be added as members for a term. */
    private function actionDirectory(): void
    {
        $this->requireAbility('view');
        $org    = $this->organizationOr404((int)($_GET['organization_id'] ?? 0));
        $termId = (int)$this->resolveTerm((string)($_GET['term_id'] ?? ''), false);
        $this->respond(true, 'OK', [
            'people' => $this->model->directoryOfficers(
                (int)$org['organization_id'], $termId, trim((string)($_GET['q'] ?? ''))
            ),
        ]);
    }

    /* ------------------------------------------------------------------
     * Organizations
     * ---------------------------------------------------------------- */

    private function actionSaveOrg(): void
    {
        $id = (int)($_POST['organization_id'] ?? 0);
        $this->requireAbility($id > 0 ? 'edit_org' : 'create_org');

        $existing = $id > 0 ? $this->organizationOr404($id) : null;
        $errors   = [];

        $code = strtoupper($this->clean('organization_code'));
        if ($code === '') {
            $errors['organization_code'] = 'Organization code is required.';
        } elseif (!preg_match('/^[A-Z0-9-]{2,20}$/', $code)) {
            $errors['organization_code'] = 'Use 2 to 20 letters, numbers or hyphens.';
        } elseif ($this->model->codeExists($code, $id ?: null)) {
            $errors['organization_code'] = 'That code is already used by another organization.';
        }

        $name = $this->clean('organization_name');
        if ($name === '') {
            $errors['organization_name'] = 'Organization name is required.';
        } elseif (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            $errors['organization_name'] = 'Name must be 2 to 150 characters.';
        } elseif ($this->model->nameExists($name, $id ?: null)) {
            $errors['organization_name'] = 'An organization with that name already exists.';
        }

        $type = $this->clean('organization_type');
        if (!in_array($type, Organization::TYPES, true)) {
            $errors['organization_type'] = 'Choose an organization type.';
        }

        $description = trim((string)($_POST['organization_description'] ?? ''));
        if (mb_strlen($description) > 2000) {
            $errors['organization_description'] = 'Description must be 2,000 characters or fewer.';
        }

        $status = (string)($_POST['organization_status'] ?? 'active');
        if ($existing === null && !in_array($status, ['active', 'inactive'], true)) {
            $errors['organization_status'] = 'Choose a valid status.';
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $data = [
            'code' => $code, 'name' => $name, 'type' => $type,
            'description' => $description !== '' ? $description : null,
            'status' => $status,
        ];

        if ($existing !== null) {
            $this->model->updateOrganization($id, $data);
            $this->respond(true, 'Organization updated.', ['organization_id' => $id]);
        }
        $newId = $this->model->createOrganization($data, $this->userId);
        $this->respond(true, 'Organization registered.', ['organization_id' => $newId]);
    }

    private function actionSetOrgStatus(): void
    {
        $this->requireAbility('set_org_status');
        $org    = $this->organizationOr404((int)($_POST['organization_id'] ?? 0));
        $status = (string)($_POST['organization_status'] ?? '');
        if (!in_array($status, ['active', 'inactive'], true)) {
            $this->respond(false, 'Invalid status.', [], 400);
        }
        if ($org['organization_status'] === $status) {
            $this->respond(true, 'No change.');
        }
        $this->model->setOrganizationStatus((int)$org['organization_id'], $status);
        $this->respond(true, $status === 'inactive'
            ? 'Organization deactivated. Existing members and officers were kept.'
            : 'Organization reactivated.');
    }

    /* ------------------------------------------------------------------
     * Positions
     * ---------------------------------------------------------------- */

    private function actionSavePosition(): void
    {
        $this->requireAbility('manage_positions');

        $id = (int)($_POST['org_position_id'] ?? 0);
        if ($id > 0) {
            $existing = $this->model->getPosition($id);
            if (!$existing) {
                $this->respond(false, 'Position not found.', [], 404);
            }
            $orgId = (int)$existing['organization_id'];
        } else {
            $orgId = (int)$this->organizationOr404((int)($_POST['organization_id'] ?? 0))['organization_id'];
        }

        $errors = [];

        $name = $this->clean('position_name');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['position_name'] = 'Position name must be 2 to 100 characters.';
        } elseif ($this->model->positionNameExists($orgId, $name, $id ?: null)) {
            $errors['position_name'] = 'This organization already has a position with that name.';
        }

        $description = trim((string)($_POST['position_description'] ?? ''));
        if (mb_strlen($description) > 500) {
            $errors['position_description'] = 'Description must be 500 characters or fewer.';
        }

        $maxRaw = trim((string)($_POST['max_holders'] ?? '1'));
        $max = 1;
        if (!ctype_digit($maxRaw) || (int)$maxRaw < 1 || (int)$maxRaw > 50) {
            $errors['max_holders'] = 'Seats must be a whole number from 1 to 50.';
        } else {
            $max = (int)$maxRaw;
            if ($id > 0) {
                $held = $this->model->maxActiveHolders($id);
                if ($max < $held) {
                    $errors['max_holders'] = "$held people currently hold this position, so seats cannot go below $held.";
                }
            }
        }

        $orderRaw = trim((string)($_POST['display_order'] ?? ''));
        if ($orderRaw === '') {
            $order = $id > 0 ? (int)$existing['display_order'] : $this->model->nextPositionOrder($orgId);
        } elseif (!ctype_digit($orderRaw) || (int)$orderRaw > 999) {
            $errors['display_order'] = 'Order must be a whole number from 0 to 999.';
            $order = 0;
        } else {
            $order = (int)$orderRaw;
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $data = [
            'name' => $name, 'description' => $description !== '' ? $description : null,
            'max_holders' => $max, 'display_order' => $order,
        ];

        if ($id > 0) {
            $this->model->updatePosition($id, $data);
            $this->respond(true, 'Position updated.', ['org_position_id' => $id]);
        }
        $newId = $this->model->createPosition($orgId, $data);
        $this->respond(true, 'Position added.', ['org_position_id' => $newId]);
    }

    private function actionSetPositionStatus(): void
    {
        $this->requireAbility('manage_positions');
        $id = (int)($_POST['org_position_id'] ?? 0);
        if ($this->model->getPosition($id) === null) {
            $this->respond(false, 'Position not found.', [], 404);
        }
        $status = (string)($_POST['position_status'] ?? '');
        if (!in_array($status, ['active', 'inactive'], true)) {
            $this->respond(false, 'Invalid status.', [], 400);
        }
        $this->model->setPositionStatus($id, $status);
        $this->respond(true, $status === 'inactive'
            ? 'Position deactivated. Current holders keep it; no new assignments.'
            : 'Position reactivated.');
    }

    /* ------------------------------------------------------------------
     * Members
     * ---------------------------------------------------------------- */

    private function actionAddMember(): void
    {
        $this->requireAbility('manage_members');

        $org = $this->organizationOr404((int)($_POST['organization_id'] ?? 0));
        $this->requireActiveOrganization($org);

        $termRaw = trim((string)($_POST['term_id'] ?? ''));
        if (!ctype_digit($termRaw) || !$this->model->termExists((int)$termRaw)) {
            $this->respond(false, 'Choose a valid academic term.', [], 422, ['term_id' => 'Choose a valid academic term.']);
        }
        $termId = (int)$termRaw;

        $start = trim((string)($_POST['start_date'] ?? '')) ?: $this->today();
        if (!$this->validDate($start)) {
            $this->respond(false, 'Enter a valid start date.', [], 422, ['start_date' => 'Enter a valid start date.']);
        }

        $type = ($_POST['person_type'] ?? '') === 'employee' ? 'employee' : 'student';
        $student = null;
        $employee = null;

        if ($type === 'student') {
            $student = trim((string)($_POST['student_number'] ?? ''));
            if ($student === '' || mb_strlen($student) > 20) {
                $this->respond(false, 'Search and pick the person to add.');
            }
            if (!$this->model->studentIsActive($student)) {
                $this->respond(false, 'That student is not an active student.');
            }
        } else {
            $employeeRaw = trim((string)($_POST['employee_id'] ?? ''));
            if (!ctype_digit($employeeRaw) || (int)$employeeRaw <= 0) {
                $this->respond(false, 'Search and pick the person to add.');
            }
            $employee = (int)$employeeRaw;
            if (!$this->model->employeeIsActive($employee)) {
                $this->respond(false, 'That employee is not active.');
            }
        }

        if ($this->model->memberExists((int)$org['organization_id'], $termId, $student, $employee)) {
            $this->respond(false, 'This person is already a member of this organization for that term.');
        }

        $id = $this->model->addMember([
            'organization_id' => (int)$org['organization_id'], 'term_id' => $termId,
            'student_number' => $student, 'employee_id' => $employee, 'start_date' => $start,
        ], $this->userId);

        $this->respond(true, 'Member added.', ['member_id' => $id], 201);
    }

    private function actionUpdateMember(): void
    {
        $this->requireAbility('manage_members');

        $id = (int)($_POST['member_id'] ?? 0);
        $member = $id > 0 ? $this->model->findMember($id) : null;
        if (!$member) {
            $this->respond(false, 'Member not found.', [], 404);
        }

        $status = (string)($_POST['membership_status'] ?? '');
        if (!in_array($status, ['active', 'inactive'], true)) {
            $this->respond(false, 'Invalid status.', [], 400);
        }

        $start = trim((string)($_POST['start_date'] ?? '')) ?: (string)$member['start_date'];
        if (!$this->validDate($start)) {
            $this->respond(false, 'Enter a valid start date.', [], 422, ['start_date' => 'Enter a valid start date.']);
        }

        $minAssignment = $this->model->minAssignmentStart($id);
        if ($minAssignment !== null && $start > $minAssignment) {
            $this->respond(false, "The start date cannot be later than the member's first position ($minAssignment).",
                [], 422, ['start_date' => "Cannot be later than $minAssignment."]);
        }

        if ($status === 'active') {
            if ($member['membership_status'] === 'inactive') {
                $org = $this->organizationOr404((int)$member['organization_id']);
                $this->requireActiveOrganization($org);
            }
            $end = null;
        } else {
            $end = trim((string)($_POST['end_date'] ?? ''));
            if ($end === '') {
                $end = max($start, $this->today());
            } elseif (!$this->validDate($end) || $end < $start) {
                $this->respond(false, 'The end date must be a valid date on or after the start date.',
                    [], 422, ['end_date' => 'Must be on or after the start date.']);
            }
        }

        $this->model->updateMember($id, ['membership_status' => $status, 'start_date' => $start, 'end_date' => $end]);
        $this->respond(true, $status === 'inactive'
            ? 'Membership ended. Any active position was ended with it.'
            : 'Member updated.');
    }

    /* ------------------------------------------------------------------
     * Officers (positions held by members)
     * ---------------------------------------------------------------- */

    private function parseStartDate(): string
    {
        $start = trim((string)($_POST['start_date'] ?? '')) ?: $this->today();
        if (!$this->validDate($start)) {
            $this->respond(false, 'Enter a valid start date.', [], 422, ['start_date' => 'Enter a valid start date.']);
        }
        return $start;
    }

    private function actionAssign(): void
    {
        $this->requireAbility('manage_officers');
        $memberId   = (int)($_POST['member_id'] ?? 0);
        $positionId = (int)($_POST['org_position_id'] ?? 0);
        if ($memberId <= 0 || $positionId <= 0) {
            $this->respond(false, 'Choose a member and a position.');
        }
        $id = $this->model->assign($memberId, $positionId, $this->parseStartDate(), $this->userId);
        $this->respond(true, 'Position assigned.', ['assignment_id' => $id], 201);
    }

    private function actionChangePosition(): void
    {
        $this->requireAbility('manage_officers');
        $assignmentId = (int)($_POST['assignment_id'] ?? 0);
        $positionId   = (int)($_POST['org_position_id'] ?? 0);
        if ($assignmentId <= 0 || $positionId <= 0) {
            $this->respond(false, 'Choose the new position.');
        }
        $id = $this->model->changePosition($assignmentId, $positionId, $this->parseStartDate(), $this->userId);
        $this->respond(true, 'Position changed. The previous one was ended.', ['assignment_id' => $id]);
    }

    private function actionEndAssignment(): void
    {
        $this->requireAbility('manage_officers');
        $id = (int)($_POST['assignment_id'] ?? 0);
        $row = $id > 0 ? $this->model->findAssignment($id) : null;
        if (!$row) {
            $this->respond(false, 'Assignment not found.', [], 404);
        }
        if ($row['assignment_status'] !== 'active') {
            $this->respond(false, 'This assignment has already ended.');
        }

        $end = trim((string)($_POST['end_date'] ?? ''));
        if ($end === '') {
            $end = max((string)$row['start_date'], $this->today());
        } elseif (!$this->validDate($end) || $end < (string)$row['start_date']) {
            $this->respond(false, 'The end date must be a valid date on or after the start date.',
                [], 422, ['end_date' => 'Must be on or after the start date.']);
        }

        $this->model->endAssignment($id, $end);
        $this->respond(true, 'Assignment ended. It stays in the history.');
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new OrganizationController($database->getConnection()))->handle();
}