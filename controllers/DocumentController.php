<?php
/**
 * DocumentController
 *
 * Handles every request for the Document Management module.
 *     controllers/DocumentController.php?action=meta|list|get                    (GET, JSON)
 *     controllers/DocumentController.php?action=download|preview                 (GET, file stream)
 *     controllers/DocumentController.php?action=upload|update|archive|restore    (POST + CSRF, JSON)
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * ADAPT-HERE
 *   - ROLE_ABILITIES is a role map, the same approach as TaskController. Staff are read-only
 *     by default; add 'upload' / 'edit' / 'archive' to the staff list to change that.
 *   - Storage: files go to <project>/storage/documents unless DOC_STORAGE_PATH is defined
 *     (for example in config/database.php) with an absolute path OUTSIDE the web root.
 *     The default folder is locked with a deny-all .htaccess, but a path outside the web
 *     root is the safer option.
 *   - DOC_MAX_FILE_SIZE (bytes) can also be defined; it defaults to 10 MB and is always
 *     capped by PHP's upload_max_filesize and post_max_size.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Document.php';

class DocumentController
{
    private const ROLE_ABILITIES = [
        'superadmin' => ['upload', 'edit', 'archive', 'restore', 'view_archive'],
        'admin'      => ['upload', 'edit', 'archive', 'restore', 'view_archive'],
        'staff'      => [],
    ];

    private const POST_ACTIONS = ['upload', 'update', 'archive', 'restore'];

    /** Allowed extensions and the MIME types accepted for each (checked against file content). */
    private const ALLOWED = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
    ];

    /** Types the browser may display inline, with the Content-Type we send (never the stored one). */
    private const PREVIEWABLE = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
    ];

    private const DEFAULT_MAX_BYTES = 10 * 1024 * 1024;

    private DocumentModel $model;
    private int $userId;
    private string $role;
    private ?int $officerId = null;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->model   = new DocumentModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->rootDir = dirname(__DIR__);

        if ($this->userId > 0) {
            $this->officerId = $this->model->getOfficerIdForUser($this->userId);
        }
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string) ($_REQUEST['action'] ?? '');

        try {
            if ($this->userId <= 0 || !isset(self::ROLE_ABILITIES[$this->role])) {
                $this->respond(false, 'Authentication required.', [], 401);
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                // A body over post_max_size arrives empty, which would otherwise look like a CSRF failure.
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $this->respond(false, 'The upload is larger than the server allows (' . $this->formatBytes($this->maxBytes()) . ' maximum).', [], 413);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':     $this->actionMeta(); break;
                case 'list':     $this->actionList(); break;
                case 'get':      $this->actionGet(); break;
                case 'download': $this->actionDownload(); break;
                case 'preview':  $this->actionPreview(); break;
                case 'upload':   $this->actionUpload(); break;
                case 'update':   $this->actionUpdate(); break;
                case 'archive':  $this->actionSetArchived(true); break;
                case 'restore':  $this->actionSetArchived(false); break;
                default:         $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (Throwable $e) {
            error_log('[DocumentController] ' . $e->getMessage());
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Permissions, CSRF and response helpers
     * ---------------------------------------------------------------- */

    private function can(string $ability): bool
    {
        return in_array($ability, self::ROLE_ABILITIES[$this->role] ?? [], true);
    }

    private function viewer(): array
    {
        $isSuper = $this->role === 'superadmin';
        $isAdmin = $isSuper || $this->role === 'admin';

        return [
            'user_id'    => $this->userId,
            'is_super'   => $isSuper,
            'is_admin'   => $isAdmin,
            'is_officer' => $isAdmin || $this->officerId !== null,
        ];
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
        header('Cache-Control: no-store');
        echo json_encode(
            ['success' => $success, 'message' => $message, 'data' => $data, 'errors' => $errors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    private function permissions(): array
    {
        return [
            'upload'       => $this->can('upload'),
            'edit'         => $this->can('edit'),
            'archive'      => $this->can('archive'),
            'restore'      => $this->can('restore'),
            'view_archive' => $this->can('view_archive'),
        ];
    }

    private function isPreviewable(string $ext): bool
    {
        return isset(self::PREVIEWABLE[strtolower($ext)]);
    }

    /** Row actions: document state AND this user's permissions. */
    private function actionsFor(array $doc): array
    {
        $actions = ['download'];
        if ($this->isPreviewable($doc['file_extension'])) {
            $actions[] = 'preview';
        }
        $actions[] = 'versions';

        if ($doc['status'] === DocumentModel::STATUS_ACTIVE) {
            if ($this->can('edit')) {
                $actions[] = 'edit';
            }
            if ($this->can('archive')) {
                $actions[] = 'archive';
            }
        } elseif ($this->can('restore')) {
            $actions[] = 'restore';
        }
        return $actions;
    }

    /** Fetches a document this user may see (archived ones only if they may view the archive), or answers 404. */
    private function requireDocument(int $id): array
    {
        $doc = $this->model->getDocument($id, $this->viewer(), $this->can('view_archive'));
        if (!$doc) {
            $this->respond(false, 'Document not found.', [], 404);
        }
        return $doc;
    }

    /** Removes the internal storage fields before a row is sent to the browser. */
    private function publicDoc(array $doc): array
    {
        unset($doc['stored_file_name'], $doc['file_path']);
        $doc['can_preview'] = $this->isPreviewable($doc['file_extension']);
        $doc['actions']     = $this->actionsFor($doc);
        return $doc;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->respond(true, 'OK', [
            'categories'    => $this->model->getCategories(),
            'access_levels' => DocumentModel::ACCESS_LEVELS,
            'permissions'   => $this->permissions(),
            'limits'        => [
                'max_bytes'  => $this->maxBytes(),
                'max_label'  => $this->formatBytes($this->maxBytes()),
                'extensions' => array_keys(self::ALLOWED),
            ],
        ]);
    }

    private function actionList(): void
    {
        $archived = ($_GET['archived'] ?? '') === '1';
        if ($archived && !$this->can('view_archive')) {
            $this->respond(false, 'You do not have permission to view archived documents.', [], 403);
        }

        $filters = [
            'search'       => $_GET['search'] ?? '',
            'category_id'  => $_GET['category_id'] ?? '',
            'access_level' => $_GET['access_level'] ?? '',
            'date_from'    => $_GET['date_from'] ?? '',
            'date_to'      => $_GET['date_to'] ?? '',
            'sort'         => $_GET['sort'] ?? 'newest',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(48, max(6, (int) ($_GET['per_page'] ?? 12)));
        $viewer  = $this->viewer();

        $result = $this->model->listDocuments($filters, $viewer, $archived, $page, $perPage);
        $result['documents'] = array_map(fn(array $d): array => $this->publicDoc($d), $result['documents']);

        $count = count($result['documents']);
        $result['from'] = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']   = $count ? $result['from'] + $count - 1 : 0;

        // Tab counts follow the current mode and filters; the stat cards always describe active documents.
        $tabCounts = $this->model->getCategoryCounts($filters, $viewer, $archived);
        $result['category_counts'] = (object) $tabCounts;
        $result['category_total']  = array_sum($tabCounts);

        $activeCounts = $this->model->getCategoryCounts([], $viewer, false);
        $stats = ['total' => array_sum($activeCounts), 'official' => 0, 'forms' => 0, 'reports' => 0];
        $keys  = ['Official Documents' => 'official', 'Forms & Templates' => 'forms', 'Reports' => 'reports'];
        foreach ($this->model->getCategories() as $cat) {
            if (isset($keys[$cat['category_name']])) {
                $stats[$keys[$cat['category_name']]] = $activeCounts[(int) $cat['category_id']] ?? 0;
            }
        }
        $result['stats']          = $stats;
        $result['archived_total'] = $this->can('view_archive') ? $this->model->countArchived($viewer) : 0;

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $doc      = $this->requireDocument((int) ($_GET['id'] ?? 0));
        $versions = $this->model->getVersions((int) $doc['document_id']);

        $doc = $this->publicDoc($doc);
        $doc['version_number'] = count($versions) + 1;

        $this->respond(true, 'OK', ['document' => $doc, 'versions' => $versions]);
    }

    /** Streams a document (or one of its preserved versions) as a download. */
    private function actionDownload(): void
    {
        $doc       = $this->requireDocument((int) ($_GET['id'] ?? 0));
        $versionId = (int) ($_GET['version_id'] ?? 0);

        if ($versionId > 0) {
            $row = $this->model->getVersion((int) $doc['document_id'], $versionId);
            if (!$row) {
                $this->respond(false, 'File not found.', [], 404);
            }
            $label = 'version ' . (int) $row['version_number'];
        } else {
            $row   = $doc;
            $label = 'current version';
        }

        $real = $this->resolveStoredPath((string) $row['file_path']);
        if (!$real) {
            $this->respond(false, 'The file is missing from storage.', [], 404);
        }

        $this->model->log((int) $doc['document_id'], $this->userId, 'Download',
            'Downloaded ' . $row['original_file_name'] . ' (' . $label . ').');

        $name     = (string) $row['original_file_name'];
        $safeName = preg_replace('/[^\w.\- ]+/u', '_', $name);
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($real));
        header("Content-Disposition: attachment; filename=\"$safeName\"; filename*=UTF-8''" . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($real);
        exit;
    }

    /** Streams the current file inline for PDFs and images only. */
    private function actionPreview(): void
    {
        $doc = $this->requireDocument((int) ($_GET['id'] ?? 0));
        $ext = strtolower((string) $doc['file_extension']);

        if (!$this->isPreviewable($ext)) {
            $this->respond(false, 'Preview is not available for this file type. Download it to view it.', [], 415);
        }
        $real = $this->resolveStoredPath((string) $doc['file_path']);
        if (!$real) {
            $this->respond(false, 'The file is missing from storage.', [], 404);
        }

        $this->model->log((int) $doc['document_id'], $this->userId, 'Preview',
            'Previewed ' . $doc['original_file_name'] . '.');

        $name = preg_replace('/[^\w.\- ]+/u', '_', (string) $doc['original_file_name']);
        header('Content-Type: ' . self::PREVIEWABLE[$ext]);
        header('Content-Length: ' . filesize($real));
        header("Content-Disposition: inline; filename=\"$name\"");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Cache-Control: private, no-store');
        readfile($real);
        exit;
    }

    /* ------------------------------------------------------------------
     * Write actions
     * ---------------------------------------------------------------- */

    private function actionUpload(): void
    {
        if (!$this->can('upload')) {
            $this->respond(false, 'You do not have permission to upload documents.', [], 403);
        }

        [$clean, $errors] = $this->validateMeta($_POST);

        $file = $_FILES['file'] ?? null;
        $info = null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $errors['file'] = 'Please choose a file to upload.';
        } else {
            [$info, $error] = $this->checkUpload($file);
            if ($error) {
                $errors['file'] = $error;
            }
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $stored = $this->storeUpload($file['tmp_name'], $info['extension']);
        if (!$stored) {
            $this->respond(false, 'The file could not be stored.', [], 500);
        }

        try {
            $id = $this->model->createDocument($clean, $info + $stored, $this->userId);
        } catch (Throwable $e) {
            $this->deleteStoredFile($stored['path']);
            throw $e;
        }
        $this->respond(true, 'Document uploaded.', ['document_id' => $id]);
    }

    private function actionUpdate(): void
    {
        if (!$this->can('edit')) {
            $this->respond(false, 'You do not have permission to edit documents.', [], 403);
        }

        $id  = (int) ($_POST['document_id'] ?? 0);
        $doc = $this->requireDocument($id);
        if ($doc['status'] !== DocumentModel::STATUS_ACTIVE) {
            $this->respond(false, 'Archived documents cannot be edited. Restore the document first.');
        }

        [$clean, $errors] = $this->validateMeta($_POST);

        $notes = trim((string) ($_POST['change_notes'] ?? ''));
        if (mb_strlen($notes) > 1000) {
            $errors['change_notes'] = 'Change notes are limited to 1000 characters.';
        }

        $file = $_FILES['file'] ?? null;
        $info = null;
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            [$info, $error] = $this->checkUpload($file);
            if ($error) {
                $errors['file'] = $error;
            }
        }

        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $newFile = null;
        if ($info) {
            $stored = $this->storeUpload($file['tmp_name'], $info['extension']);
            if (!$stored) {
                $this->respond(false, 'The file could not be stored.', [], 500);
            }
            $newFile = $info + $stored;
        }

        try {
            $this->model->updateDocument($id, $clean, $newFile, $notes !== '' ? $notes : null, $this->userId);
        } catch (RuntimeException $e) {
            if ($newFile) {
                $this->deleteStoredFile($newFile['path']);
            }
            $this->respond(false, $e->getMessage());
        } catch (Throwable $e) {
            if ($newFile) {
                $this->deleteStoredFile($newFile['path']);
            }
            throw $e;
        }

        $this->respond(true, $newFile ? 'Document updated with a new file version.' : 'Document updated.');
    }

    private function actionSetArchived(bool $archive): void
    {
        $ability = $archive ? 'archive' : 'restore';
        if (!$this->can($ability)) {
            $this->respond(false, 'You do not have permission to ' . $ability . ' documents.', [], 403);
        }
        $doc = $this->requireDocument((int) ($_POST['document_id'] ?? 0));

        [$ok, $message] = $this->model->setArchived((int) $doc['document_id'], $archive, $this->userId);
        $this->respond($ok, $message);
    }

    /* ------------------------------------------------------------------
     * Validation
     * ---------------------------------------------------------------- */

    /** @return array [cleanFields, errors] */
    private function validateMeta(array $in): array
    {
        $errors = [];

        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            $errors['title'] = 'Title is required.';
        } elseif (mb_strlen($title) > 255) {
            $errors['title'] = 'Title must be 255 characters or fewer.';
        }

        $description = trim((string) ($in['description'] ?? ''));
        if (mb_strlen($description) > 2000) {
            $errors['description'] = 'Description must be 2000 characters or fewer.';
        }

        $categoryId = (int) ($in['category_id'] ?? 0);
        if ($categoryId <= 0) {
            $errors['category_id'] = 'Category is required.';
        } elseif (!$this->model->categoryExists($categoryId)) {
            $errors['category_id'] = 'Selected category is not available.';
        }

        $access = trim((string) ($in['access_level'] ?? ''));
        if (!in_array($access, DocumentModel::ACCESS_LEVELS, true)) {
            $errors['access_level'] = 'Access level is required.';
        }

        $clean = [
            'title'        => $title,
            'description'  => $description !== '' ? $description : null,
            'category_id'  => $categoryId,
            'access_level' => $access,
        ];
        return [$clean, $errors];
    }

    /* ------------------------------------------------------------------
     * File handling
     * ---------------------------------------------------------------- */

    private function iniBytes(string $key): int
    {
        $v    = trim((string) ini_get($key));
        $unit = strtolower(substr($v, -1));
        $n    = (int) $v;
        switch ($unit) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return $n;
    }

    /** Effective size limit: the configured limit, capped by PHP's own limits. */
    private function maxBytes(): int
    {
        $max = defined('DOC_MAX_FILE_SIZE') ? (int) DOC_MAX_FILE_SIZE : self::DEFAULT_MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $limit = $this->iniBytes($key);
            if ($limit > 0) {
                $max = min($max, $limit);
            }
        }
        return $max;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
        }
        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /** @return array [info|null, errorOrNull] where info = original_name, extension, mime, size */
    private function checkUpload(array $file): array
    {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            return [null, 'The file is too large (' . $this->formatBytes($this->maxBytes()) . ' maximum).'];
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            return [null, 'The upload failed. Please try again.'];
        }
        if ($file['size'] <= 0) {
            return [null, 'The file is empty.'];
        }
        if ($file['size'] > $this->maxBytes()) {
            return [null, 'The file is too large (' . $this->formatBytes($this->maxBytes()) . ' maximum).'];
        }

        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) {
            return [null, 'Unsupported file type. Allowed: PDF, Word, Excel, PowerPoint, JPG, PNG.'];
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, self::ALLOWED[$ext], true)) {
            return [null, 'The file content does not match its extension.'];
        }

        return [[
            'original_name' => mb_substr(basename(str_replace('\\', '/', (string) $file['name'])), 0, 255),
            'extension'     => $ext,
            'mime'          => $mime,
            'size'          => (int) $file['size'],
        ], null];
    }

    /** Absolute storage folder; created (and locked down) on first use. */
    private function storageBase(): ?string
    {
        $dir = defined('DOC_STORAGE_PATH') ? (string) DOC_STORAGE_PATH : $this->rootDir . '/storage/documents';

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        // Deny direct web access and script execution, even if the folder ends up inside the web root.
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            );
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }

        $real = realpath($dir);
        return $real ?: null;
    }

    /**
     * Moves an upload into storage under a random name (never the client's filename).
     * @return array|null [stored_name, path] where path is relative to the storage folder
     */
    private function storeUpload(string $tmpPath, string $ext): ?array
    {
        $base = $this->storageBase();
        if (!$base) {
            return null;
        }

        $sub = date('Y') . '/' . date('m');
        $abs = $base . '/' . $sub;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            return null;
        }

        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmpPath, $abs . '/' . $name)) {
            return null;
        }
        return ['stored_name' => $name, 'path' => $sub . '/' . $name];
    }

    /** Resolves a stored relative path to a real file, only if it sits inside the storage folder. */
    private function resolveStoredPath(string $relative): ?string
    {
        $base = $this->storageBase();
        if (!$base) {
            return null;
        }
        $real = realpath($base . '/' . ltrim($relative, '/\\'));
        if (!$real || !is_file($real) || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $real;
    }

    private function deleteStoredFile(string $relative): void
    {
        $real = $this->resolveStoredPath($relative);
        if ($real) {
            @unlink($real);
        }
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new DocumentController($database->getConnection()))->handle();
}