<?php
/**
 * controllers/AnnouncementAdminController.php
 * Create / draft / publish announcements from the "New Announcement" modal.
 * No HTML output. POSTs are processed by /announcement-action.php (redirects need headers).
 *
 * Roles (from $_SESSION['role'], set by LoginController / auth/guard.php):
 *   superadmin, admin : save drafts, publish, schedule, feature, edit any announcement, archive, restore
 *   staff             : save drafts only, and edit only their own drafts
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Announcement.php';

class AnnouncementAdminController
{
    private const MANAGE_ROLES  = ['superadmin', 'admin', 'staff'];
    private const PUBLISH_ROLES = ['superadmin', 'admin'];

    private const COVER_MAX = 3145728;   // 3 MB
    private const FILE_MAX  = 5242880;   // 5 MB
    private const MAX_FILES = 5;         // per submission

    private const ACTION_URL = 'announcement-action.php';
    private const PAGE_URL   = 'portal.php?page=announcement-and-news';

    private const COVER_TYPES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp'],
    ];
    private const FILE_TYPES = [
        'pdf'  => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'jpg'  => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
    ];
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    /* ---------------- permissions / session ---------------- */

    public static function role(): string      { return (string) ($_SESSION['role'] ?? ''); }
    public static function userId(): int       { return (int) ($_SESSION['user_id'] ?? 0); }
    public static function canManage(): bool   { return in_array(self::role(), self::MANAGE_ROLES, true); }
    public static function canPublish(): bool  { return in_array(self::role(), self::PUBLISH_ROLES, true); }
    public static function actionUrl(): string { return self::ACTION_URL; }

    public static function canEdit(array $row): bool
    {
        if (self::canPublish()) return true;
        return self::role() === 'staff'
            && self::userId() > 0
            && (int) ($row['author_id'] ?? 0) === self::userId()
            && ($row['status'] ?? '') === 'draft';
    }

    /** Dedicated CSRF token for this module (does not interfere with the login token). */
    public static function csrfToken(): string
    {
        if (empty($_SESSION['ssc_ann_csrf'])) {
            $_SESSION['ssc_ann_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['ssc_ann_csrf'];
    }

    private static function verifyCsrf($t): bool
    {
        return !empty($_SESSION['ssc_ann_csrf']) && is_string($t) && hash_equals($_SESSION['ssc_ann_csrf'], $t);
    }

    private static function flash(string $type, string $msg): void
    {
        $_SESSION['ssc_ann_flash'] = ['type' => $type, 'msg' => $msg];
    }

    /** One-time message for the view: ['type' => 'success'|'error', 'msg' => string] or null. */
    public static function takeFlash(): ?array
    {
        $f = $_SESSION['ssc_ann_flash'] ?? null;
        unset($_SESSION['ssc_ann_flash']);
        return $f;
    }

    /** One-time form state after a failed save: ['id' => int, 'values' => array, 'errors' => string[]] or null. */
    public static function takeFormState(): ?array
    {
        $s = $_SESSION['ssc_ann_old'] ?? null;
        unset($_SESSION['ssc_ann_old']);
        return is_array($s) ? $s : null;
    }

    /** Display state of a row: [key, label]. */
    public static function stateOf(array $r): array
    {
        $status = $r['status'] ?? 'draft';
        if ($status === 'draft')    return ['draft', 'Draft'];
        if ($status === 'archived') return ['archived', 'Archived'];
        $now = time();
        if (!empty($r['publish_at']) && strtotime($r['publish_at']) > $now) return ['scheduled', 'Scheduled'];
        if (!empty($r['expires_at']) && strtotime($r['expires_at']) <= $now) return ['expired', 'Expired'];
        return ['published', 'Published'];
    }

    /* ---------------- POST handling ---------------- */

    public function handlePost(array $post, array $files): void
    {
        if (!self::canManage()) {
            $this->redirect(self::PAGE_URL);
        }
        if (empty($post) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->fail('The upload was too large for the server. Try smaller files.');
        }
        if (!self::verifyCsrf($post['csrf'] ?? null)) {
            $this->fail('Your session token expired. Please try again.');
        }

        try {
            $m = new Announcement((new Database())->getConnection());
            switch ((string) ($post['action'] ?? '')) {
                case 'save':    $this->save($m, $post, $files); break;
                case 'publish': $this->publish($m, $post); break;
                case 'archive': $this->archive($m, $post); break;
                case 'restore': $this->restore($m, $post); break;
                default:        $this->fail('Unknown action.');
            }
        } catch (Throwable $e) {
            error_log('[SSC announcements admin] ' . $e->getMessage());
            $this->fail('Something went wrong while saving. Please try again.');
        }
    }

    private function publish(Announcement $m, array $post): void
    {
        if (!self::canPublish()) $this->fail('Only admins can publish announcements.');
        $id  = (int) ($post['id'] ?? 0);
        $rec = $m->findById($id);
        if (!$rec || $rec['status'] !== 'draft') $this->fail('That draft could not be found.');
        $m->publishDraft($id);
        self::flash('success', 'Announcement published.');
        $this->redirect(self::PAGE_URL);
    }

    private function archive(Announcement $m, array $post): void
    {
        if (!self::canPublish()) $this->fail('Only admins can archive announcements.');
        $id  = (int) ($post['id'] ?? 0);
        $rec = $m->findById($id);
        if (!$rec || $rec['status'] !== 'published') $this->fail('That announcement could not be found.');
        $m->archive($id);
        self::flash('success', 'Announcement archived.');
        $this->redirect(self::PAGE_URL);
    }

    private function restore(Announcement $m, array $post): void
    {
        if (!self::canPublish()) $this->fail('Only admins can restore announcements.');
        $id  = (int) ($post['id'] ?? 0);
        $rec = $m->findById($id);
        if (!$rec || $rec['status'] !== 'archived') $this->fail('That announcement could not be found.');
        $m->restore($id);
        self::flash('success', 'Restored as a draft.');
        $this->redirect(self::PAGE_URL);
    }

    private function save(Announcement $m, array $post, array $files): void
    {
        $id = (int) ($post['announcement_id'] ?? 0);
        $existing = null;
        if ($id > 0) {
            $existing = $m->findById($id);
            if (!$existing || !self::canEdit($existing)) $this->fail('You do not have permission to edit this announcement.');
        }

        // Staff always save drafts; admins choose with the button they press.
        $intent = (string) ($post['intent'] ?? 'draft');
        if (!self::canPublish())                  $status = 'draft';
        elseif ($intent === 'publish')            $status = 'published';
        elseif ($intent === 'keep' && $existing)  $status = $existing['status'];
        else                                      $status = 'draft';

        [$raw, $db, $errors] = $this->validate($m, $post);

        // ---- inspect uploads (nothing is moved yet) ----
        $coverInfo = null;
        $cf = $files['cover'] ?? null;
        if ($cf && ($cf['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $r = $this->inspect($cf, self::COVER_TYPES, self::COVER_MAX);
            if (is_string($r)) $errors['cover'] = $r; else $coverInfo = $r;
        }
        $atts = [];
        foreach ($this->normalizeFiles($files['attachments'] ?? null) as $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $r = $this->inspect($f, self::FILE_TYPES, self::FILE_MAX);
            if (is_string($r)) { $errors['attachments'] = $r; break; }
            $atts[] = $r;
        }
        if (count($atts) > self::MAX_FILES) $errors['attachments'] = 'You can upload up to ' . self::MAX_FILES . ' files at a time.';

        if ($errors) {
            $_SESSION['ssc_ann_old'] = ['id' => $id, 'values' => $raw, 'errors' => array_values($errors)];
            $this->redirect(self::PAGE_URL);
        }

        // ---- cover ----
        $coverPath = $existing['cover_image'] ?? null;
        $oldCover  = null;
        $newCover  = null;
        if ($coverInfo) {
            $newCover = $this->moveUpload($coverInfo, 'covers');
            if (!$newCover) $this->fail('The cover image could not be saved.');
            $oldCover  = $coverPath;
            $coverPath = $newCover;
        }

        $data = $db + [
            'cover_image' => $coverPath,
            'status'      => $status,
            'is_featured' => self::canPublish() ? (isset($post['is_featured']) ? 1 : 0) : (int) ($existing['is_featured'] ?? 0),
        ];

        try {
            if ($existing) {
                $m->update($id, $data);
            } else {
                $data['author_id'] = self::userId() > 0 ? self::userId() : null;
                $data['slug']      = $this->makeSlug($m, $data['title']);
                $id = $m->create($data);
            }
        } catch (Throwable $e) {
            if ($newCover) $this->removeFile($newCover);
            throw $e;
        }
        if ($oldCover) $this->removeFile($oldCover);

        foreach ($atts as $info) {
            $path = $this->moveUpload($info, 'files');
            if ($path) {
                try {
                    $m->addAttachment($id, $info['name'], $path, $info['mime'], $info['size']);
                } catch (Throwable $e) {
                    $this->removeFile($path);
                    error_log('[SSC announcements admin] attachment: ' . $e->getMessage());
                }
            }
        }

        if ($status === 'published') {
            $scheduled = !empty($db['publish_at']) && strtotime($db['publish_at']) > time();
            self::flash('success', $scheduled ? 'Announcement scheduled.' : 'Announcement published.');
        } elseif ($status === 'draft') {
            self::flash('success', 'Draft saved.');
        } else {
            self::flash('success', 'Changes saved.');
        }
        $this->redirect(self::PAGE_URL);
    }

    /** @return array{0: array, 1: array, 2: array} [raw strings, db values, errors] */
    private function validate(Announcement $m, array $post): array
    {
        $errors = [];
        $raw = [
            'category_id' => (string) ($post['category_id'] ?? ''),
            'title'       => trim((string) ($post['title'] ?? '')),
            'summary'     => trim((string) ($post['summary'] ?? '')),
            'content'     => trim((string) ($post['content'] ?? '')),
            'location'    => trim((string) ($post['location'] ?? '')),
            'visibility'  => (string) ($post['visibility'] ?? 'public'),
            'event_date'  => trim((string) ($post['event_date'] ?? '')),
            'publish_at'  => trim((string) ($post['publish_at'] ?? '')),
            'expires_at'  => trim((string) ($post['expires_at'] ?? '')),
            'is_featured' => isset($post['is_featured']) ? '1' : '',
        ];

        $tl = mb_strlen($raw['title']);
        if ($tl < 3 || $tl > 200) $errors['title'] = 'Title must be 3 to 200 characters.';

        $sl = mb_strlen($raw['summary']);
        if ($sl < 1 || $sl > 500) $errors['summary'] = 'Summary is required (max 500 characters).';

        if ($raw['content'] === '' || mb_strlen($raw['content']) > 100000) $errors['content'] = 'Content is required.';
        if (mb_strlen($raw['location']) > 255) $errors['location'] = 'Location is too long (max 255 characters).';

        $cat = ctype_digit($raw['category_id']) ? (int) $raw['category_id'] : 0;
        if ($cat <= 0 || !$m->categoryIsActive($cat)) $errors['category_id'] = 'Please choose a category.';

        if (!in_array($raw['visibility'], ['public', 'officers'], true)) $raw['visibility'] = 'public';

        $dates = [];
        foreach (['event_date' => 'Event date', 'publish_at' => 'Publish date', 'expires_at' => 'Expiry date'] as $k => $label) {
            $v = $this->parseDt($raw[$k]);
            if ($v === false) { $errors[$k] = $label . ' is not valid.'; $v = null; }
            $dates[$k] = $v;
        }
        if ($dates['publish_at'] && $dates['expires_at'] && $dates['expires_at'] <= $dates['publish_at']) {
            $errors['expires_at'] = 'Expiry must be after the publish date.';
        }

        $db = [
            'category_id' => $cat, 'title' => $raw['title'], 'summary' => $raw['summary'],
            'content'     => $raw['content'], 'location' => $raw['location'] !== '' ? $raw['location'] : null,
            'visibility'  => $raw['visibility'], 'event_date' => $dates['event_date'],
            'publish_at'  => $dates['publish_at'], 'expires_at' => $dates['expires_at'],
        ];
        return [$raw, $db, $errors];
    }

    /** '' -> null, invalid -> false, else 'Y-m-d H:i:s' */
    private function parseDt(string $v)
    {
        if ($v === '') return null;
        $d = DateTime::createFromFormat('Y-m-d\TH:i', $v);
        return ($d && $d->format('Y-m-d\TH:i') === $v) ? $d->format('Y-m-d H:i:s') : false;
    }

    private function makeSlug(Announcement $m, string $title): string
    {
        $s = $title;
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
            if ($t !== false && $t !== '') $s = $t;
        }
        $s = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
        $s = substr($s, 0, 200);
        if ($s === '') $s = 'announcement';
        $base = $s;
        for ($i = 2; $m->slugExists($s); $i++) {
            $s = $base . '-' . $i;
        }
        return $s;
    }

    /* ---------------- uploads ---------------- */

    private function uploadsRoot(): string
    {
        return dirname(__DIR__) . '/uploads/announcements';
    }

    /** @return array|string  info array on success, error message on failure */
    private function inspect(array $f, array $types, int $max)
    {
        $err  = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $name = (string) ($f['name'] ?? 'file');
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return '"' . $name . '" is too large.';
        if ($err !== UPLOAD_ERR_OK) return '"' . $name . '" could not be uploaded.';
        $tmp = (string) ($f['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp)) return 'Invalid upload.';

        $size = (int) filesize($tmp);
        if ($size > $max) return '"' . $name . '" exceeds the ' . (int) ($max / 1048576) . ' MB limit.';

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($types[$ext])) return '"' . $name . '" is not an allowed file type.';

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, $types[$ext], true)) return '"' . $name . '" does not match its file type.';
        if (in_array($ext, self::IMAGE_EXT, true) && @getimagesize($tmp) === false) return '"' . $name . '" is not a valid image.';

        $clean = trim((string) preg_replace('/[^\p{L}\p{N}\s._()\-]/u', '', basename($name)));
        if ($clean === '') $clean = 'file.' . $ext;

        return ['tmp' => $tmp, 'ext' => $ext === 'jpeg' ? 'jpg' : $ext, 'mime' => $mime,
                'size' => $size, 'name' => mb_substr($clean, 0, 200)];
    }

    private function normalizeFiles($f): array
    {
        if (!is_array($f) || !isset($f['name'])) return [];
        if (!is_array($f['name'])) return [$f];
        $out = [];
        foreach ($f['name'] as $i => $n) {
            $out[] = ['name' => $n, 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i] ?? '',
                      'error' => $f['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $f['size'][$i] ?? 0];
        }
        return $out;
    }

    private function moveUpload(array $info, string $sub): ?string
    {
        $dir = $this->uploadsRoot() . '/' . $sub;
        if (!$this->ensureDir($dir)) return null;
        $file = bin2hex(random_bytes(16)) . '.' . $info['ext'];
        if (!move_uploaded_file($info['tmp'], $dir . '/' . $file)) return null;
        @chmod($dir . '/' . $file, 0644);
        return 'uploads/announcements/' . $sub . '/' . $file;
    }

    private function ensureDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
        // Block script execution and listing inside the uploads folder (Apache; needs AllowOverride).
        $ht = $this->uploadsRoot() . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht,
                "Options -Indexes -ExecCGI\n"
                . "<FilesMatch \"\\.(php[0-9]?|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
        }
        return true;
    }

    /** Deletes a stored upload only if it really lives inside uploads/announcements. */
    private function removeFile(string $relative): void
    {
        if ($relative === '' || strpos($relative, 'uploads/announcements/') !== 0) return;
        $root = realpath($this->uploadsRoot());
        $full = realpath(dirname(__DIR__) . '/' . $relative);
        if ($root && $full && strpos($full, $root . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
            @unlink($full);
        }
    }

    /* ---------------- helpers ---------------- */

    private function fail(string $msg): void
    {
        self::flash('error', $msg);
        $this->redirect(self::PAGE_URL);
    }

    private function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}