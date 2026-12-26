<?php
/**
 * models/Announcement.php
 * Data access for ssc_announcements, ssc_announcement_categories, ssc_announcement_attachments.
 * Prepared statements only. No HTML, no request handling.
 */
class Announcement
{
    /** Shared visibility rule: published, schedule arrived, not expired, active category. */
    private const VISIBLE_BASE = "a.status = 'published'
        AND (a.publish_at IS NULL OR a.publish_at <= NOW())
        AND (a.expires_at IS NULL OR a.expires_at > NOW())
        AND c.status = 'active'";

    /** Portal rule (unchanged): public and officer-only announcements. */
    private const VISIBLE = self::VISIBLE_BASE . "
        AND a.visibility IN ('public','officers')";

    /** Public website rule: same as above, but never officer-only announcements. */
    private const VISIBLE_PUBLIC = self::VISIBLE_BASE . "
        AND a.visibility = 'public'";

    private const LIST_COLS = "a.announcement_id, a.title, a.slug, a.summary, a.cover_image, a.location,
        a.event_date, a.is_featured, c.category_id, c.category_name,
        COALESCE(a.publish_at, a.created_at) AS display_date";

    private const FROM = "FROM ssc_announcements a
        JOIN ssc_announcement_categories c ON c.category_id = a.category_id";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function getActiveCategories(): array
    {
        return $this->db->query(
            "SELECT category_id, category_name FROM ssc_announcement_categories
             WHERE status = 'active' ORDER BY category_id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getFeatured(int $limit = 3): array
    {
        $st = $this->db->prepare(
            "SELECT " . self::LIST_COLS . " " . self::FROM . "
             WHERE " . self::VISIBLE . " AND a.is_featured = 1
             ORDER BY display_date DESC LIMIT :lim"
        );
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Public website: newest announcements and news that anyone may read. */
    public function getLatestPublic(int $limit = 3): array
    {
        $st = $this->db->prepare(
            "SELECT " . self::LIST_COLS . " " . self::FROM . "
             WHERE " . self::VISIBLE_PUBLIC . "
             ORDER BY display_date DESC, a.announcement_id DESC LIMIT :lim"
        );
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0: array, 1: int} [rows, totalMatching] */
    public function getList(int $categoryId, string $search, int $page, int $perPage, bool $publicOnly = false): array
    {
        $where  = $publicOnly ? self::VISIBLE_PUBLIC : self::VISIBLE;
        $params = [];

        if ($categoryId > 0) {
            $where .= ' AND a.category_id = :cat';
            $params[':cat'] = $categoryId;
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (a.title LIKE :q1 OR a.summary LIKE :q2 OR a.content LIKE :q3)';
            $params[':q1'] = $params[':q2'] = $params[':q3'] = $like;
        }

        $st = $this->db->prepare("SELECT COUNT(*) " . self::FROM . " WHERE $where");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        $st = $this->db->prepare(
            "SELECT " . self::LIST_COLS . " " . self::FROM . "
             WHERE $where
             ORDER BY display_date DESC, a.announcement_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $st->bindValue(':off', max(0, ($page - 1) * $perPage), PDO::PARAM_INT);
        $st->execute();

        return [$st->fetchAll(PDO::FETCH_ASSOC), $total];
    }

    public function findVisibleBySlug(string $slug, bool $publicOnly = false): ?array
    {
        $st = $this->db->prepare(
            "SELECT a.*, c.category_name, COALESCE(a.publish_at, a.created_at) AS display_date
             " . self::FROM . "
             WHERE a.slug = :slug AND " . ($publicOnly ? self::VISIBLE_PUBLIC : self::VISIBLE) . " LIMIT 1"
        );
        $st->execute([':slug' => $slug]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getAttachments(int $announcementId): array
    {
        $st = $this->db->prepare(
            "SELECT attachment_id, file_name, file_path, file_type, file_size
             FROM ssc_announcement_attachments
             WHERE announcement_id = :id ORDER BY attachment_id"
        );
        $st->execute([':id' => $announcementId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /* =====================================================================
     * MANAGEMENT METHODS (used by the "New Announcement" modal)
     * ===================================================================== */

    /**
     * Every announcement regardless of status, for the admin/staff table.
     * $tab: all | draft | scheduled | published | archived
     * @return array{0: array, 1: int} [rows, total]
     */
    public function listForManage(string $tab, string $search, int $categoryId, int $page, int $perPage): array
    {
        $where = '1=1';
        switch ($tab) {
            case 'draft':     $where = "a.status = 'draft'"; break;
            case 'archived':  $where = "a.status = 'archived'"; break;
            case 'scheduled': $where = "a.status = 'published' AND a.publish_at IS NOT NULL AND a.publish_at > NOW()"; break;
            case 'published': $where = "a.status = 'published' AND (a.publish_at IS NULL OR a.publish_at <= NOW())"; break;
        }
        $params = [];
        if ($categoryId > 0) {
            $where .= ' AND a.category_id = :cat';
            $params[':cat'] = $categoryId;
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (a.title LIKE :q1 OR a.summary LIKE :q2)';
            $params[':q1'] = $params[':q2'] = $like;
        }

        $st = $this->db->prepare("SELECT COUNT(*) " . self::FROM . " WHERE $where");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        $st = $this->db->prepare(
            "SELECT a.announcement_id, a.title, a.slug, a.summary, a.content, a.cover_image, a.location,
                    a.event_date, a.is_featured, a.status, a.visibility, a.author_id, a.publish_at,
                    a.expires_at, a.created_at, c.category_id, c.category_name,
                    COALESCE(a.publish_at, a.created_at) AS display_date,
                    (SELECT COUNT(*) FROM ssc_announcement_attachments t
                      WHERE t.announcement_id = a.announcement_id) AS attachment_count
             " . self::FROM . "
             WHERE $where
             ORDER BY a.created_at DESC, a.announcement_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $st->bindValue(':off', max(0, ($page - 1) * $perPage), PDO::PARAM_INT);
        $st->execute();
        return [$st->fetchAll(PDO::FETCH_ASSOC), $total];
    }

    /** Any status (for editing). */
    public function findById(int $id): ?array
    {
        $st = $this->db->prepare(
            "SELECT a.*, c.category_name " . self::FROM . " WHERE a.announcement_id = :id LIMIT 1"
        );
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function categoryIsActive(int $categoryId): bool
    {
        $st = $this->db->prepare(
            "SELECT 1 FROM ssc_announcement_categories WHERE category_id = :id AND status = 'active'"
        );
        $st->execute([':id' => $categoryId]);
        return (bool) $st->fetchColumn();
    }

    public function slugExists(string $slug): bool
    {
        $st = $this->db->prepare("SELECT 1 FROM ssc_announcements WHERE slug = :s LIMIT 1");
        $st->execute([':s' => $slug]);
        return (bool) $st->fetchColumn();
    }

    /**
     * @param array $d category_id, author_id, title, slug, summary, content, cover_image,
     *                 location, event_date, is_featured, status, visibility, publish_at, expires_at
     */
    public function create(array $d): int
    {
        // Publishing with no date means "now" (DB clock, so it matches the visibility check).
        $pubExpr = ($d['status'] === 'published' && $d['publish_at'] === null) ? 'NOW()' : ':publish_at';

        $params = [
            ':category_id' => $d['category_id'], ':author_id' => $d['author_id'],
            ':title' => $d['title'], ':slug' => $d['slug'], ':summary' => $d['summary'],
            ':content' => $d['content'], ':cover_image' => $d['cover_image'],
            ':location' => $d['location'], ':event_date' => $d['event_date'],
            ':is_featured' => (int) $d['is_featured'], ':status' => $d['status'],
            ':visibility' => $d['visibility'], ':expires_at' => $d['expires_at'],
        ];
        if ($pubExpr !== 'NOW()') $params[':publish_at'] = $d['publish_at'];

        $st = $this->db->prepare(
            "INSERT INTO ssc_announcements
               (category_id, author_id, title, slug, summary, content, cover_image, location,
                event_date, is_featured, status, visibility, publish_at, expires_at)
             VALUES
               (:category_id, :author_id, :title, :slug, :summary, :content, :cover_image, :location,
                :event_date, :is_featured, :status, :visibility, $pubExpr, :expires_at)"
        );
        $st->execute($params);
        return (int) $this->db->lastInsertId();
    }

    /** Slug and author are never changed on update (keeps links stable). */
    public function update(int $id, array $d): void
    {
        $pubExpr = ($d['status'] === 'published' && $d['publish_at'] === null) ? 'NOW()' : ':publish_at';

        $params = [
            ':id' => $id, ':category_id' => $d['category_id'], ':title' => $d['title'],
            ':summary' => $d['summary'], ':content' => $d['content'], ':cover_image' => $d['cover_image'],
            ':location' => $d['location'], ':event_date' => $d['event_date'],
            ':is_featured' => (int) $d['is_featured'], ':status' => $d['status'],
            ':visibility' => $d['visibility'], ':expires_at' => $d['expires_at'],
        ];
        if ($pubExpr !== 'NOW()') $params[':publish_at'] = $d['publish_at'];

        $st = $this->db->prepare(
            "UPDATE ssc_announcements SET
               category_id = :category_id, title = :title, summary = :summary, content = :content,
               cover_image = :cover_image, location = :location, event_date = :event_date,
               is_featured = :is_featured, status = :status, visibility = :visibility,
               publish_at = $pubExpr, expires_at = :expires_at
             WHERE announcement_id = :id"
        );
        $st->execute($params);
    }

    /** Used by the "Publish" button on a draft. */
    public function publishDraft(int $id): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_announcements
             SET status = 'published', publish_at = COALESCE(publish_at, NOW())
             WHERE announcement_id = :id AND status = 'draft'"
        );
        $st->execute([':id' => $id]);
    }

    public function addAttachment(int $announcementId, string $name, string $path, string $type, int $size): void
    {
        $st = $this->db->prepare(
            "INSERT INTO ssc_announcement_attachments (announcement_id, file_name, file_path, file_type, file_size)
             VALUES (:a, :n, :p, :t, :s)"
        );
        $st->execute([':a' => $announcementId, ':n' => $name, ':p' => $path, ':t' => $type, ':s' => $size]);
    }

    /** Archive a published announcement (hidden from the public list; kept in the database). */
    public function archive(int $id): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_announcements
             SET status = 'archived', archived_at = NOW()
             WHERE announcement_id = :id AND status = 'published'"
        );
        $st->execute([':id' => $id]);
    }

    /** Archived -> draft, so it can be reviewed and published again. */
    public function restore(int $id): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_announcements SET status = 'draft', archived_at = NULL
             WHERE announcement_id = :id AND status = 'archived'"
        );
        $st->execute([':id' => $id]);
    }
}