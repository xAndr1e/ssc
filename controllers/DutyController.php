<?php
/**
 * DutyController - request handling for the SSC Duty Monitoring module.
 * Endpoint: DutyController.php?action=<name>   (GET = reads, POST = writes)
 * Every response is JSON: { success: bool, message: string, data: mixed }
 *
 * ADJUST the bootstrap block to match your project's session / DB includes.
 */

// ---- Bootstrap (adapt paths to the existing project) -------------------
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../config/database.php';   // ADJUST: your existing database include
require_once __DIR__ . '/../models/Duty.php';             // ADJUST: where the model lives

// Find the PDO connection created by the include above. If your project exposes it differently,
// set it explicitly on the next line instead, e.g.  $pdo = Database::getInstance()->getConnection();
if (!isset($pdo) || !($pdo instanceof PDO)) {
    $pdo = null;
    foreach (get_defined_vars() as $candidate) {          // any variable holding a PDO (e.g. $conn, $db)
        if ($candidate instanceof PDO) {
            $pdo = $candidate;
            break;
        }
    }
    if ($pdo === null) {                                   // common helper functions
        foreach (['getDB', 'getPDO', 'getConnection', 'get_db', 'db', 'connect'] as $fn) {
            if (function_exists($fn) && ($c = @$fn()) instanceof PDO) {
                $pdo = $c;
                break;
            }
        }
    }
    if ($pdo === null && class_exists('Database')) {       // common Database class patterns
        foreach ([['getInstance', 'getConnection'], ['getInstance', 'connect'], ['getConnection'], ['connect']] as $chain) {
            try {
                $o = in_array($chain[0], ['getConnection', 'connect'], true) && !is_callable(['Database', $chain[0]])
                    ? new Database() : 'Database';
                foreach ($chain as $m) {
                    $o = is_string($o) ? $o::$m() : $o->$m();
                }
                if ($o instanceof PDO) {
                    $pdo = $o;
                    break;
                }
            } catch (Throwable $e) {
                // try the next pattern
            }
        }
    }
}
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['success' => false, 'message' => 'Duty Monitoring: no database connection found. Set $pdo in the bootstrap block at the top of DutyController.php.', 'data' => null]));
}

class DutyController
{
    const PER_PAGE      = 10;
    const MAX_FILE_SIZE = 5 * 1024 * 1024;           // 5 MB
    const MAX_FILES     = 5;
    const STORAGE_DIR   = __DIR__ . '/../storage/duty_reports';  // keep outside the web root if possible

    const ALLOWED_FILES = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    ];

    /** Normalised ssc_roles.role_name ("Super Admin" -> "superadmin") -> internal role key. */
    const ROLE_ALIASES = [
        'superadmin'         => 'superadmin',
        'superadministrator' => 'superadmin',
        'admin'              => 'admin',
        'administrator'      => 'admin',
        'staff'              => 'staff',
    ];

    /** Role -> permission map. Replace can() internals if the project has a granular permission system. */
    const PERMISSIONS = [
        'superadmin' => ['view_all', 'manage', 'attendance', 'review', 'history'],
        'admin'      => ['view_all', 'manage', 'attendance', 'review', 'history'],
        'staff'      => [],
    ];

    private $model;
    private $userId;
    private $role;
    private $officerId;

    public function __construct(PDO $pdo)
    {
        $this->model = new DutyModel($pdo);
        $this->userId = (int) ($_SESSION['user_id'] ?? 0);
        // The role is always read from the database (ssc_users.role_id -> ssc_roles.role_name),
        // never trusted from the session, so a stale or tampered session value cannot grant access.
        $key = $this->userId > 0 ? $this->model->roleForUser($this->userId) : '';
        $this->role = self::ROLE_ALIASES[$key] ?? '';
        if ($this->userId <= 0 || !isset(self::PERMISSIONS[$this->role])) {
            $this->respond(false, 'Your session has expired. Please log in again.', null, 401);
        }
        $this->officerId = $this->model->officerIdForUser($this->userId);
    }

    /* ---------------------------------------------------------------
     * Routing
     * ------------------------------------------------------------- */
    public function handle(): void
    {
        $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        $reads  = ['list', 'summary', 'get', 'lookups', 'download'];
        $writes = ['save', 'cancel', 'complete', 'attendance', 'report', 'review'];

        try {
            if ($isPost) {
                if (!in_array($action, $writes, true)) {
                    $this->respond(false, 'Unknown action.', null, 404);
                }
                $this->verifyCsrf();
            } elseif (!in_array($action, $reads, true)) {
                $this->respond(false, 'Unknown action.', null, 404);
            }
            $this->{'do' . ucfirst($action)}();
        } catch (PDOException $e) {
            // Database errors: always logged; the real message is shown to Super Admins only (for setup/debugging).
            error_log('[DutyController] ' . $e);
            $detail = $this->role === 'superadmin' ? ' (' . $e->getMessage() . ')' : '';
            $this->respond(false, 'A database error occurred.' . $detail, null, 500);
        } catch (RuntimeException $e) {
            $code = (int) $e->getCode();
            $this->respond(false, $e->getMessage(), null, $code >= 400 && $code < 600 ? $code : 422);
        } catch (Throwable $e) {
            error_log('[DutyController] ' . $e);
            $this->respond(false, 'Something went wrong. Please try again.', null, 500);
        }
    }

    /* ---------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------- */
    private function respond(bool $ok, string $message, $data = null, int $status = 200): void
    {
        http_response_code($ok ? 200 : $status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['success' => $ok, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function verifyCsrf(): void
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $real = $_SESSION['csrf_token'] ?? '';
        if ($real === '' || !hash_equals($real, (string) $sent)) {
            $this->respond(false, 'Invalid security token. Please refresh the page.', null, 403);
        }
    }

    private function can(string $perm): bool
    {
        return in_array($perm, self::PERMISSIONS[$this->role] ?? [], true);
    }

    private function requirePerm(string $perm): void
    {
        if (!$this->can($perm)) {
            $this->respond(false, 'You do not have permission to perform this action.', null, 403);
        }
    }

    /** Non-null officer id means "restrict to this officer's own duties" (Staff). */
    private function scope(): ?int
    {
        return $this->can('view_all') ? null : $this->officerId;
    }

    private function int(string $key): int
    {
        return (int) ($_POST[$key] ?? $_GET[$key] ?? 0);
    }

    private function str(string $key): string
    {
        return trim((string) ($_POST[$key] ?? $_GET[$key] ?? ''));
    }

    private function validDate(string $d): bool
    {
        $x = DateTime::createFromFormat('Y-m-d', $d);
        return $x && $x->format('Y-m-d') === $d;
    }

    private function validTime(string $t): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
    }

    private function assertDutyAccess(int $dutyId): void
    {
        if (!$this->model->dutyExists($dutyId)) {
            $this->respond(false, 'Duty schedule not found.', null, 404);
        }
        if (!$this->can('view_all') && !$this->model->isAssignedToDuty($dutyId, $this->officerId)) {
            $this->respond(false, 'You are not assigned to this duty.', null, 403);
        }
    }

    /* ---------------------------------------------------------------
     * Reads
     * ------------------------------------------------------------- */
    private function filters(): array
    {
        $f = [];
        foreach (['q', 'attendance', 'status', 'date', 'from', 'to'] as $k) {
            $f[$k] = $this->str($k);
        }
        foreach (['officer', 'category', 'term'] as $k) {
            $f[$k] = $this->int($k);
        }
        foreach (['from', 'to'] as $k) {
            if ($f[$k] !== '' && !$this->validDate($f[$k])) {
                $f[$k] = '';
            }
        }
        return $f;
    }

    private function doLookups(): void
    {
        $data = $this->model->lookups();
        $data['me'] = ['user_id' => $this->userId, 'officer_id' => $this->officerId, 'role' => $this->role];
        $data['permissions'] = [
            'manage'     => $this->can('manage'),
            'attendance' => $this->can('attendance'),
            'review'     => $this->can('review'),
            'history'    => $this->can('history'),
            'view_all'   => $this->can('view_all'),
        ];
        // Staff do not need the full officer list.
        if (!$this->can('view_all')) {
            $data['officers'] = array_values(array_filter($data['officers'], fn($o) => (int) $o['officer_id'] === $this->officerId));
        }
        $this->respond(true, 'OK', $data);
    }

    private function doList(): void
    {
        $page = max(1, $this->int('page'));
        $res = $this->model->listDuties($this->filters(), $page, self::PER_PAGE, $this->scope());
        $res['page'] = $page;
        $res['per_page'] = self::PER_PAGE;
        $this->respond(true, 'OK', $res);
    }

    private function doSummary(): void
    {
        $this->respond(true, 'OK', $this->model->summary($this->filters(), $this->scope()));
    }

    private function doGet(): void
    {
        $id = $this->int('id');
        $this->assertDutyAccess($id);
        $data = $this->model->getDuty($id, $this->userId, $this->can('history'), $this->scope());
        if (!$data) {
            $this->respond(false, 'Duty schedule not found.', null, 404);
        }
        $data['permissions'] = [
            'manage'     => $this->can('manage'),
            'attendance' => $this->can('attendance'),
            'review'     => $this->can('review'),
            'history'    => $this->can('history'),
        ];
        $data['officer_id'] = $this->officerId;
        $this->respond(true, 'OK', $data);
    }

    private function doDownload(): void
    {
        $att = $this->model->attachment($this->int('id'));
        if (!$att) {
            $this->respond(false, 'File not found.', null, 404);
        }
        $own = (int) $att['officer_user_id'] === $this->userId;
        if (!$this->can('view_all') && !$own) {
            $this->respond(false, 'You do not have access to this file.', null, 403);
        }
        $path = self::STORAGE_DIR . '/' . basename($att['file_path']);
        if (!is_file($path)) {
            $this->respond(false, 'The file is missing from storage.', null, 404);
        }
        header('Content-Type: ' . $att['file_type']);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . rawurlencode($att['file_name']) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /* ---------------------------------------------------------------
     * Writes
     * ------------------------------------------------------------- */
    private function doSave(): void
    {
        $this->requirePerm('manage');
        $id = $this->int('duty_id');

        $d = [
            'title'        => $this->str('duty_title'),
            'description'  => $this->str('duty_description'),
            'instructions' => $this->str('additional_instructions'),
            'category_id'  => $this->int('category_id'),
            'term_id'      => $this->int('term_id'),
            'date'         => $this->str('duty_date'),
            'start_time'   => $this->str('start_time'),
            'end_time'     => $this->str('end_time'),
            'venue'        => $this->str('venue'),
        ];

        $errors = [];
        if ($d['title'] === '' || mb_strlen($d['title']) > 255) { $errors[] = 'Duty title is required (max 255 characters).'; }
        if ($d['description'] === '') { $errors[] = 'Duty description is required.'; }
        if ($d['venue'] === '' || mb_strlen($d['venue']) > 255) { $errors[] = 'Venue is required (max 255 characters).'; }
        if (!$this->model->categoryExists($d['category_id'])) { $errors[] = 'Please choose a valid duty category.'; }
        if (!$this->model->termExists($d['term_id'])) { $errors[] = 'Please choose a valid academic term.'; }
        if (!$this->validDate($d['date'])) { $errors[] = 'Please enter a valid duty date.'; }
        if (!$this->validTime($d['start_time']) || !$this->validTime($d['end_time'])) {
            $errors[] = 'Please enter valid start and end times.';
        } elseif (substr($d['end_time'], 0, 5) <= substr($d['start_time'], 0, 5)) {
            $errors[] = 'End time must be later than start time.';
        }

        $raw = json_decode((string) ($_POST['officers'] ?? '[]'), true);
        $officers = [];
        $seen = [];
        if (!is_array($raw) || !$raw) {
            $errors[] = 'Assign at least one officer.';
        } else {
            foreach ($raw as $o) {
                $oid = (int) ($o['officer_id'] ?? 0);
                if ($oid <= 0) { $errors[] = 'Invalid officer selected.'; break; }
                if (isset($seen[$oid])) { $errors[] = 'An officer cannot be assigned twice to the same duty.'; break; }
                $seen[$oid] = true;
                $resp = trim((string) ($o['responsibility'] ?? ''));
                if (mb_strlen($resp) > 255) { $errors[] = 'Responsibility must be 255 characters or fewer.'; break; }
                $officers[] = ['officer_id' => $oid, 'responsibility' => $resp, 'remarks' => trim((string) ($o['remarks'] ?? ''))];
            }
            if (!$errors && !$this->model->officersExist(array_keys($seen))) {
                $errors[] = 'One or more selected officers do not exist.';
            }
        }

        if ($id > 0) {
            $row = $this->model->dutyStatusRow($id);
            if (!$row) { $this->respond(false, 'Duty schedule not found.', null, 404); }
            if (in_array($row['derived_status'], ['cancelled', 'completed'], true) && $this->role !== 'superadmin') {
                $errors[] = 'Completed or cancelled duties can only be edited by a Super Admin.';
            }
        }

        if ($errors) {
            $this->respond(false, implode(' ', $errors), $errors, 422);
        }

        $saved = $this->model->saveDuty($id, $d, $officers, $this->userId);
        $this->respond(true, $id > 0 ? 'Duty schedule updated.' : 'Duty schedule created.', ['duty_id' => $saved]);
    }

    private function doCancel(): void
    {
        $this->requirePerm('manage');
        $this->model->cancelDuty($this->int('duty_id'), $this->userId, $this->str('reason'));
        $this->respond(true, 'Duty cancelled.');
    }

    private function doComplete(): void
    {
        $this->requirePerm('manage');
        $this->model->completeDuty($this->int('duty_id'), $this->userId);
        $this->respond(true, 'Duty marked as completed.');
    }

    private function doAttendance(): void
    {
        $this->requirePerm('attendance');
        $status = $this->model->recordAttendance($this->int('assignment_id'), [
            'status'   => $this->str('status'),
            'time_in'  => $this->str('time_in'),
            'time_out' => $this->str('time_out'),
            'remarks'  => $this->str('remarks'),
        ] , $this->userId);
        $this->respond(true, 'Attendance saved.', ['status' => $status]);
    }

    private function doReport(): void
    {
        $aid = $this->int('assignment_id');
        $ctx = $this->model->assignmentContext($aid);
        if (!$ctx) {
            $this->respond(false, 'Assignment not found.', null, 404);
        }
        $mine = (int) $ctx['officer_user_id'] === $this->userId;
        if (!$mine && !$this->can('manage')) {
            $this->respond(false, 'You can only submit reports for your own assignments.', null, 403);
        }

        $desc = $this->str('accomplishment_description');
        $chal = $this->str('challenges_encountered');
        if ($desc === '') {
            $this->respond(false, 'Please describe what was accomplished.', null, 422);
        }

        $files = $this->collectFiles();   // validates before anything is saved

        $reportId = $this->model->saveReport($aid, $desc, $chal !== '' ? $chal : null, $this->userId);

        if ($files) {
            if ($this->model->countAttachments($reportId) + count($files) > self::MAX_FILES) {
                $this->respond(false, 'A report can have at most ' . self::MAX_FILES . ' attachments.', null, 422);
            }
            if (!is_dir(self::STORAGE_DIR)) {
                mkdir(self::STORAGE_DIR, 0750, true);
                file_put_contents(self::STORAGE_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
            }
            foreach ($files as $f) {
                $safe = bin2hex(random_bytes(16)) . '.' . $f['ext'];
                if (!move_uploaded_file($f['tmp'], self::STORAGE_DIR . '/' . $safe)) {
                    $this->respond(false, 'Could not store "' . $f['name'] . '".', null, 500);
                }
                $this->model->addAttachment($reportId, $f['name'], $safe, $f['mime'], $this->userId);
            }
        }
        $this->respond(true, 'Accomplishment report saved.', ['report_id' => $reportId]);
    }

    /** Validate uploaded files by size, extension and real MIME type. */
    private function collectFiles(): array
    {
        $out = [];
        if (empty($_FILES['attachments']['name'])) {
            return $out;
        }
        $f = $_FILES['attachments'];
        $names = (array) $f['name'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);

        foreach ($names as $i => $name) {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) { continue; }
            if ($f['error'][$i] !== UPLOAD_ERR_OK) {
                $this->respond(false, 'Upload failed for "' . $name . '".', null, 422);
            }
            if ($f['size'][$i] > self::MAX_FILE_SIZE) {
                $this->respond(false, '"' . $name . '" exceeds the 5 MB limit.', null, 422);
            }
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = $finfo->file($f['tmp_name'][$i]);
            if (!isset(self::ALLOWED_FILES[$ext]) || !in_array($mime, self::ALLOWED_FILES[$ext], true)) {
                $this->respond(false, '"' . $name . '" is not an allowed file type (PDF, JPG, PNG, DOC, DOCX).', null, 422);
            }
            $out[] = ['name' => mb_substr(basename($name), 0, 255), 'tmp' => $f['tmp_name'][$i], 'ext' => $ext, 'mime' => $mime];
        }
        if (count($out) > self::MAX_FILES) {
            $this->respond(false, 'You can upload at most ' . self::MAX_FILES . ' files at once.', null, 422);
        }
        return $out;
    }

    private function doReview(): void
    {
        $this->requirePerm('review');
        $this->model->reviewReport(
            $this->int('report_id'),
            $this->str('status'),
            $this->str('remarks'),
            $this->userId
        );
        $this->respond(true, 'Review saved.');
    }
}

// ---- Entry point --------------------------------------------------------
try {
    (new DutyController($pdo))->handle();
} catch (Throwable $e) {
    error_log('[DutyController] ' . $e);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'The Duty Monitoring service could not start.', 'data' => null]);
}