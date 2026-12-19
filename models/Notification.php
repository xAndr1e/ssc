<?php
/**
 * Notification
 *
 * Two jobs in one class:
 *
 * 1. PRODUCING  Notification::notify() / notifyUsers() / notifyOfficers() are static one-liners
 *    the module models call INSIDE their own transaction, using the SAME PDO connection, so a
 *    rolled-back action leaves no notification behind. They never throw: a failed insert is written
 *    to the PHP error log and the user's action carries on.
 *      - The acting user is never notified (recipient id is compared with the actor id).
 *      - Duplicates are blocked by the unique key (recipient_user_id, event_key).
 *      - The recipient is always one user account, never a role.
 *
 * 2. READING    An instance serves the panel: list, unread count, mark read, mark all read.
 *               Every query is filtered by the signed-in user's id.
 *
 * An activity log says what happened in the system; a notification tells one person about it.
 */
class Notification
{
    /** module key => label. Keys match ActivityLog::MODULES where the module exists there. */
    public const MODULES = [
        'permits'       => 'Permit Request',
        'concerns'      => 'Student Concern',
        'documents'     => 'Document',
        'tasks'         => 'Task',
        'duty'          => 'Duty',
        'events'        => 'Event',
        'announcements' => 'Announcement',
    ];

    public const PER_PAGE = 20;

    private const TITLE_MAX   = 120;
    private const MESSAGE_MAX = 255;
    private const KEY_MAX     = 120;

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ==================================================================
     * Reading (always scoped to one user)
     * ================================================================ */

    public function countUnread(int $userId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM ssc_notifications WHERE recipient_user_id = :u AND is_read = 0');
        $st->bindValue(':u', $userId, PDO::PARAM_INT);
        $st->execute();
        return (int) $st->fetchColumn();
    }

    /**
     * One page of a user's notifications, newest first.
     * @param string $filter all | unread | read
     * @param int    $beforeId return only rows older than this id (0 = first page)
     * @return array ['items' => array, 'has_more' => bool]
     */
    public function feed(int $userId, string $filter, int $beforeId = 0, int $limit = self::PER_PAGE): array
    {
        $where  = ['recipient_user_id = :u'];
        $params = [':u' => $userId];

        if ($filter === 'unread') {
            $where[] = 'is_read = 0';
        } elseif ($filter === 'read') {
            $where[] = 'is_read = 1';
        }
        if ($beforeId > 0) {
            $where[]           = 'notification_id < :before';
            $params[':before'] = $beforeId;
        }

        $st = $this->db->prepare(
            "SELECT notification_id, module, type, title, message, related_record_id, is_read,
                    DATE_FORMAT(created_at, '%b %e, %Y') AS created_label,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds,
                    CASE
                        WHEN DATE(created_at) = CURDATE() THEN 'today'
                        WHEN DATE(created_at) = CURDATE() - INTERVAL 1 DAY THEN 'yesterday'
                        WHEN DATE(created_at) >= CURDATE() - INTERVAL 6 DAY THEN 'week'
                        ELSE 'earlier'
                    END AS grp
             FROM ssc_notifications
             WHERE " . implode(' AND ', $where) . "
             ORDER BY notification_id DESC
             LIMIT :lim"
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, PDO::PARAM_INT);
        }
        $st->bindValue(':lim', $limit + 1, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'id'            => (int) $r['notification_id'],
                'module'        => (string) $r['module'],
                'module_label'  => self::MODULES[$r['module']] ?? ucfirst((string) $r['module']),
                'type'          => (string) $r['type'],
                'title'         => (string) $r['title'],
                'message'       => (string) $r['message'],
                'record_id'     => $r['related_record_id'] !== null ? (int) $r['related_record_id'] : null,
                'is_read'       => (bool) $r['is_read'],
                'created_label' => (string) $r['created_label'],
                'age_seconds'   => max(0, (int) $r['age_seconds']),
                'group'         => (string) $r['grp'],
            ];
        }
        return ['items' => $items, 'has_more' => $hasMore];
    }

    /** One notification, only if it belongs to this user. */
    public function find(int $userId, int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT notification_id, module, related_record_id, is_read
             FROM ssc_notifications WHERE notification_id = :id AND recipient_user_id = :u'
        );
        $st->bindValue(':id', $id, PDO::PARAM_INT);
        $st->bindValue(':u', $userId, PDO::PARAM_INT);
        $st->execute();
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function markRead(int $userId, int $id): bool
    {
        $st = $this->db->prepare(
            'UPDATE ssc_notifications SET is_read = 1, read_at = NOW()
             WHERE notification_id = :id AND recipient_user_id = :u AND is_read = 0'
        );
        $st->bindValue(':id', $id, PDO::PARAM_INT);
        $st->bindValue(':u', $userId, PDO::PARAM_INT);
        $st->execute();
        return $st->rowCount() > 0;
    }

    public function markAllRead(int $userId): int
    {
        $st = $this->db->prepare(
            'UPDATE ssc_notifications SET is_read = 1, read_at = NOW() WHERE recipient_user_id = :u AND is_read = 0'
        );
        $st->bindValue(':u', $userId, PDO::PARAM_INT);
        $st->execute();
        return $st->rowCount();
    }

    /* ==================================================================
     * Producing (static; call inside the module's transaction)
     * ================================================================ */

    /** Random per-event token. Pass it as $ref so one action's notifications never collide with another's. */
    public static function token(): string
    {
        return bin2hex(random_bytes(6));
    }

    /** Shortens user-entered text (titles) so messages stay within their column. */
    public static function short(string $text, int $max = 60): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    private static function clean(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_substr($text, 0, $max);
    }

    /**
     * Notifies ONE user account.
     *
     * @param int|null $recipientUserId the person to tell (a user_id, never a role)
     * @param int|null $actorUserId     who performed the action; the same id is skipped (no self-notification)
     * @param string   $ref             part of the duplicate key, for example an approval id or Notification::token()
     * @return bool true when a new notification row was created
     */
    public static function notify(
        PDO $db,
        ?int $recipientUserId,
        ?int $actorUserId,
        string $module,
        string $type,
        string $title,
        string $message,
        ?int $recordId,
        string $ref
    ): bool {
        try {
            if ($recipientUserId === null || $recipientUserId <= 0) {
                return false;
            }
            if ($actorUserId !== null && $actorUserId > 0 && $recipientUserId === $actorUserId) {
                return false; // never notify someone about their own action
            }
            if (!isset(self::MODULES[$module])) {
                error_log('[Notification] unknown module: ' . $module);
                return false;
            }

            $key = mb_substr($module . ':' . $type . ':' . (int) $recordId . ':' . $ref, 0, self::KEY_MAX);
            $st  = $db->prepare(
                'INSERT INTO ssc_notifications
                    (recipient_user_id, module, type, title, message, related_record_id, event_key)
                 VALUES (:user, :module, :type, :title, :message, :record, :ekey)
                 ON DUPLICATE KEY UPDATE notification_id = notification_id'
            );
            $st->execute([
                ':user'    => $recipientUserId,
                ':module'  => $module,
                ':type'    => self::clean($type, 40),
                ':title'   => self::clean($title, self::TITLE_MAX),
                ':message' => self::clean($message, self::MESSAGE_MAX),
                ':record'  => $recordId !== null && $recordId > 0 ? $recordId : null,
                ':ekey'    => $key,
            ]);
            return $st->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('[Notification] could not create notification: ' . $e->getMessage());
            return false;
        }
    }

    /** Same message to several user accounts (each one individually; the actor and duplicates are skipped). */
    public static function notifyUsers(
        PDO $db,
        array $userIds,
        ?int $actorUserId,
        string $module,
        string $type,
        string $title,
        string $message,
        ?int $recordId,
        string $ref
    ): void {
        foreach (array_unique(array_map('intval', $userIds)) as $uid) {
            self::notify($db, $uid, $actorUserId, $module, $type, $title, $message, $recordId, $ref);
        }
    }

    /**
     * Same message to the user accounts behind some officers. Officers without an active account are skipped.
     * Tasks, duties and event organizers are assigned to officers, so this is the bridge to a user.
     */
    public static function notifyOfficers(
        PDO $db,
        array $officerIds,
        ?int $actorUserId,
        string $module,
        string $type,
        string $title,
        string $message,
        ?int $recordId,
        string $ref
    ): void {
        $map = self::usersForOfficers($db, $officerIds);
        self::notifyUsers($db, array_values($map), $actorUserId, $module, $type, $title, $message, $recordId, $ref);
    }

    /** @return array [officer_id => user_id] for active accounts only (ssc_users.officer_id is unique). */
    public static function usersForOfficers(PDO $db, array $officerIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $officerIds), static fn(int $i): bool => $i > 0)));
        if (!$ids) {
            return [];
        }
        try {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $st    = $db->prepare("SELECT officer_id, user_id FROM ssc_users WHERE status = 'active' AND officer_id IN ($marks)");
            $st->execute($ids);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['officer_id']] = (int) $r['user_id'];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('[Notification] officer lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    public static function userForOfficer(PDO $db, int $officerId): ?int
    {
        return self::usersForOfficers($db, [$officerId])[$officerId] ?? null;
    }
}