<?php
/**
 * PermitApprovalController
 *
 * Review workflow for permit requests. Answers with JSON. Called by js/permit-request.js:
 *     controllers/PermitApprovalController.php?action=assigned|history   (GET)
 *     controllers/PermitApprovalController.php?action=start|approve|reject|return   (POST + CSRF)
 *
 * Who may review which level is defined once in PermitApprovalModel::LEVEL_ROLES.
 * The model enforces sequence, assignment and "no reviewing your own request";
 * this controller handles authentication, CSRF, visibility and input validation.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Permit.php';
require_once dirname(__DIR__) . '/models/PermitApproval.php';

class PermitApprovalController
{
    private const VIEW_ALL_ROLES = ['superadmin', 'admin'];
    private const POST_ACTIONS   = ['start', 'approve', 'reject', 'return'];
    private const DECISIONS      = ['approve' => 'approved', 'reject' => 'rejected', 'return' => 'returned'];

    private PermitModel $permits;
    private PermitApprovalModel $approvals;
    private int $userId;
    private string $role;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->permits   = new PermitModel($db);
        $this->approvals = new PermitApprovalModel($db);
        $this->userId    = (int) ($_SESSION['user_id'] ?? 0);
        $this->role      = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
    }

    public function handle(): void
    {
        $action = (string) ($_REQUEST['action'] ?? '');

        try {
            if ($this->userId <= 0 || !in_array($this->role, ['superadmin', 'admin', 'staff'], true)) {
                $this->respond(false, 'Authentication required.', [], 401);
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'assigned': $this->actionAssigned(); break;
                case 'history':  $this->actionHistory(); break;
                case 'start':    $this->actionStart(); break;
                case 'approve':
                case 'reject':
                case 'return':   $this->actionDecide($action); break;
                default:         $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (Throwable $e) {
            error_log('[PermitApprovalController] ' . $e->getMessage());
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------- */

    private function scope(): array
    {
        return ['all' => in_array($this->role, self::VIEW_ALL_ROLES, true), 'user_id' => $this->userId];
    }

    private function assertCsrf(): void
    {
        $sent  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $valid = (string) ($_SESSION['csrf_token'] ?? '');
        if ($valid === '' || !hash_equals($valid, $sent)) {
            $this->respond(false, 'Your session has expired. Please refresh the page.', [], 419);
        }
    }

    private function respond(bool $success, string $message, array $data = [], int $status = 200, array $errors = []): void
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

    /** The permit must exist and be visible to this user, otherwise 404 (no information leak). */
    private function requireVisible(int $id): void
    {
        if ($id <= 0 || !$this->permits->isVisible($id, $this->scope())) {
            $this->respond(false, 'Permit request not found.', [], 404);
        }
    }

    /* ------------------------------------------------------------------
     * Actions
     * ---------------------------------------------------------------- */

    private function actionAssigned(): void
    {
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));

        $result = $this->approvals->getAssigned($this->userId, $this->role, $page, $perPage);
        foreach ($result['permits'] as &$permit) {
            $permit['needs_correction'] = false;
            $permit['actions']          = ['view'];
            $permit['awaiting_label']   = PermitApprovalModel::LEVEL_LABELS[(int) $permit['awaiting_level']] ?? null;
        }
        unset($permit);

        $count = count($result['permits']);
        $result['from'] = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']   = $count ? $result['from'] + $count - 1 : 0;

        $this->respond(true, 'OK', $result);
    }

    private function actionHistory(): void
    {
        $id = (int) ($_GET['id'] ?? 0);
        $this->requireVisible($id);
        $this->respond(true, 'OK', ['approvals' => $this->approvals->getHistory($id)]);
    }

    private function actionStart(): void
    {
        $id = (int) ($_POST['permit_id'] ?? 0);
        $this->requireVisible($id);

        [$ok, $message] = $this->approvals->startReview($id, $this->userId, $this->role);
        $this->respond($ok, $message);
    }

    private function actionDecide(string $action): void
    {
        $id = (int) ($_POST['permit_id'] ?? 0);
        $this->requireVisible($id);

        $remarks = trim((string) ($_POST['remarks'] ?? ''));
        if (mb_strlen($remarks) > 1000) {
            $this->respond(false, 'Remarks are limited to 1000 characters.', [], 422, ['remarks' => 'Remarks are limited to 1000 characters.']);
        }
        if ($action !== 'approve' && $remarks === '') {
            $label = $action === 'reject' ? 'rejecting' : 'returning';
            $this->respond(false, "Remarks are required when $label a request.", [], 422, ['remarks' => 'Remarks are required.']);
        }

        [$ok, $message] = $this->approvals->decide($id, $this->userId, self::DECISIONS[$action], $remarks !== '' ? $remarks : null);
        $this->respond($ok, $message);
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new PermitApprovalController($database->getConnection()))->handle();
}