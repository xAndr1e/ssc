<?php
declare(strict_types=1);

/**
 * Officer directory endpoint. Returns JSON only.
 *   GET  ?action=public                       (no login) published profiles
 *   GET  ?action=list|get|lookups|people      (staff, admin, superadmin)
 *   POST action=save|submit|publish|unpublish|set_status
 *
 * ASSUMPTIONS to confirm against your session.php / config:
 *   - config/database.php defines class Database with getConnection() (PDO)
 *   - $_SESSION['user_id'] and $_SESSION['role'] ('superadmin'|'admin'|'staff')
 *   - $_SESSION['csrf_token'] is the token your login already creates
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Officer.php';

$pdo = (new Database())->getConnection();

function respond(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $code = 400): never
{
    respond(['ok' => false, 'error' => $message], $code);
}

$officers = new Officer($pdo);
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ---- Public directory (no login) ----
if ($action === 'public') {
    $term = isset($_GET['term_id']) ? (int)$_GET['term_id'] : null;
    respond(['ok' => true, 'data' => $officers->published($term ?: null)]);
}

// ---- Everything else needs a logged-in staff/admin/superadmin ----
$role = $_SESSION['role'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 0);
if (!$userId || !in_array($role, ['staff', 'admin', 'superadmin'], true)) {
    fail('You do not have access to this page.', 403);
}
$isAdmin = in_array($role, ['admin', 'superadmin'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        fail('Your session expired. Refresh the page and try again.', 419);
    }
}

/** Staff may only change profiles they created. */
function canEdit(array $row, bool $isAdmin, int $userId): bool
{
    return $isAdmin || (int)$row['created_by'] === $userId;
}

function cleanPhoto(?array $file): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2 * 1024 * 1024) {
        fail('Photo must be an image under 2 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) {
        fail('Photo must be a JPG, PNG or WebP image.');
    }
    $dir = dirname(__DIR__) . '/uploads/officers';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        fail('Could not save the photo. Check folder permissions.', 500);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "$dir/$name")) {
        fail('Could not save the photo.', 500);
    }
    return 'uploads/officers/' . $name;
}

try {
    switch ($action) {
        case 'lookups':
            respond(['ok' => true, 'positions' => $officers->positions(), 'terms' => $officers->terms()]);

        case 'people':
            $type = ($_GET['type'] ?? '') === 'employee' ? 'employee' : 'student';
            $q = trim((string)($_GET['q'] ?? ''));
            respond(['ok' => true, 'data' => mb_strlen($q) < 2 ? [] : $officers->searchPeople($type, $q)]);

        case 'list':
            $rows = $officers->list($_GET);
            foreach ($rows as &$r) {
                $r['can_edit'] = canEdit($r, $isAdmin, $userId);
            }
            respond(['ok' => true, 'data' => $rows, 'is_admin' => $isAdmin]);

        case 'get':
            $row = $officers->find((int)($_GET['id'] ?? 0)) ?? fail('Officer not found.', 404);
            respond(['ok' => true, 'data' => $row]);

        case 'save':
            $id = (int)($_POST['officer_id'] ?? 0);
            $positionId = (int)($_POST['position_id'] ?? 0);
            $termId = (int)($_POST['term_id'] ?? 0);
            if (!$positionId || !$termId) {
                fail('Choose a position and a term.');
            }

            $email = trim((string)($_POST['contact_email'] ?? ''));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                fail('Enter a valid email address.');
            }
            $phone = trim((string)($_POST['contact_number'] ?? ''));
            if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
                fail('Enter a valid contact number.');
            }
            $bio = trim((string)($_POST['public_bio'] ?? ''));
            if (mb_strlen($bio) > 1000) {
                fail('Public bio must be 1,000 characters or fewer.');
            }

            $d = [
                'position_id' => $positionId,
                'term_id' => $termId,
                'contact_email' => $email ?: null,
                'contact_number' => $phone ?: null,
                'public_bio' => $bio ?: null,
                'photo_path' => cleanPhoto($_FILES['photo'] ?? null),
                'officer_status' => null,
            ];

            if ($id) {
                $row = $officers->find($id) ?? fail('Officer not found.', 404);
                if (!canEdit($row, $isAdmin, $userId)) {
                    fail('You can only edit profiles you encoded.', 403);
                }
                if ($isAdmin && in_array($_POST['officer_status'] ?? '', ['active', 'inactive'], true)) {
                    $d['officer_status'] = $_POST['officer_status'];
                }
                $officers->update($id, $d, !$isAdmin);
                respond(['ok' => true, 'id' => $id]);
            }

            $type = ($_POST['person_type'] ?? '') === 'employee' ? 'employee' : 'student';
            $d['student_number'] = $type === 'student' ? trim((string)($_POST['student_number'] ?? '')) : null;
            $d['employee_id'] = $type === 'employee' ? (int)($_POST['employee_id'] ?? 0) : null;
            if (($type === 'student' && !$d['student_number']) || ($type === 'employee' && !$d['employee_id'])) {
                fail('Search and pick the person to add.');
            }
            if ($officers->duplicateExists($d['student_number'], $d['employee_id'], $positionId, $termId)) {
                fail('This person already holds that position for the selected term.');
            }
            respond(['ok' => true, 'id' => $officers->create($d, $userId)], 201);

        case 'submit':
            $id = (int)($_POST['officer_id'] ?? 0);
            $row = $officers->find($id) ?? fail('Officer not found.', 404);
            if (!canEdit($row, $isAdmin, $userId)) {
                fail('You can only submit profiles you encoded.', 403);
            }
            if (!in_array($row['publish_status'], ['draft', 'unpublished'], true)) {
                fail('This profile is already submitted or published.');
            }
            $officers->setPublishStatus($id, 'pending', $userId);
            respond(['ok' => true]);

        case 'publish':
        case 'unpublish':
            if (!$isAdmin) {
                fail('Only admins can publish profiles.', 403);
            }
            $id = (int)($_POST['officer_id'] ?? 0);
            $officers->find($id) ?? fail('Officer not found.', 404);
            $officers->setPublishStatus($id, $action === 'publish' ? 'published' : 'unpublished', $userId);
            respond(['ok' => true]);

        case 'set_status':
            if (!$isAdmin) {
                fail('Only admins can change officer status.', 403);
            }
            $status = $_POST['officer_status'] ?? '';
            if (!in_array($status, ['active', 'inactive'], true)) {
                fail('Invalid status.');
            }
            $id = (int)($_POST['officer_id'] ?? 0);
            $officers->find($id) ?? fail('Officer not found.', 404);
            $officers->setOfficerStatus($id, $status);
            respond(['ok' => true]);

        default:
            fail('Unknown action.', 404);
    }
} catch (PDOException $e) {
    error_log('[officers] ' . $e->getMessage());
    fail('Something went wrong saving to the database.', 500);
}