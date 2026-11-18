<?php
declare(strict_types=1);

/**
 * Accounts live in ssc_users and are tied to an officer (ssc_officers.officer_id).
 * ssc_users has no username column, so people sign in with the ID or email of the
 * officer record: student number, employee code, officer contact email, or employee email.
 * (Named SscUser so it does not collide with your existing models/User.php.)
 */
class SscUser
{
    public const MAX_ATTEMPTS = 3;
    public const LOCK_MINUTES = 1;

    private const NAME_SQL = "CASE WHEN o.student_number IS NOT NULL
        THEN CONCAT_WS(' ', a.first_name, a.surname, a.suffix)
        ELSE CONCAT_WS(' ', e.first_name, e.last_name, e.suffix) END";

    private const PERSON_JOINS = "
        LEFT JOIN enr_students s   ON s.student_number = o.student_number
        LEFT JOIN enr_applicants a ON a.applicant_id = s.applicant_id
        LEFT JOIN em_employees e   ON e.employee_id = o.employee_id";

    public function __construct(private PDO $db) {}

    /** Maps whatever the role is called in ssc_roles to superadmin | admin | staff ('' if unknown). */
    public static function roleKey(?string $roleName): string
    {
        $n = strtolower(preg_replace('/[^a-z]/i', '', (string)$roleName));
        if (str_contains($n, 'super')) return 'superadmin';
        if (str_contains($n, 'admin')) return 'admin';
        if (str_contains($n, 'staff')) return 'staff';
        return '';
    }

    /* ---------------- login ---------------- */

    public function loginCandidates(string $identifier): array
    {
        // is_locked / lock_seconds come from the DATABASE clock, so PHP and MySQL
        // time zones can never disagree about whether an account is locked.
        $st = $this->db->prepare(
            "SELECT u.user_id, u.officer_id, u.password_hash, u.status, u.locked_until,
                    COALESCE(u.failed_attempts, 0) AS failed_attempts,
                    (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_locked,
                    COALESCE(GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), u.locked_until)), 0) AS lock_seconds,
                    r.role_name, " . self::NAME_SQL . " AS full_name
             FROM ssc_users u
             JOIN ssc_officers o ON o.officer_id = u.officer_id
             LEFT JOIN ssc_roles r ON r.role_id = u.role_id" . self::PERSON_JOINS . "
             WHERE o.student_number = :i1 OR e.employee_code = :i2
                OR o.contact_email = :i3 OR e.email = :i4
             LIMIT 5"
        );
        $st->execute([':i1' => $identifier, ':i2' => $identifier, ':i3' => $identifier, ':i4' => $identifier]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Records one failed password. Returns the account's state AFTER this failure:
     *   ['attempts_left' => int, 'locked' => bool, 'lock_seconds' => int]
     */
    public function recordFailure(int $userId): array
    {
        // SET assignments run left to right:
        //  1. failed_attempts: restart at 1 if an old lock has expired, else +1
        //  2. locked_until:    lock when the NEW count reaches the limit; clear an expired lock otherwise
        $st = $this->db->prepare(
            "UPDATE ssc_users
             SET failed_attempts = IF(locked_until IS NOT NULL AND locked_until <= NOW(), 1, COALESCE(failed_attempts, 0) + 1),
                 locked_until    = IF(failed_attempts >= :max,
                                      DATE_ADD(NOW(), INTERVAL :mins MINUTE),
                                      IF(locked_until <= NOW(), NULL, locked_until))
             WHERE user_id = :id"
        );
        $st->execute([':max' => self::MAX_ATTEMPTS, ':mins' => self::LOCK_MINUTES, ':id' => $userId]);

        $q = $this->db->prepare(
            "SELECT COALESCE(failed_attempts, 0) AS failed_attempts,
                    (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked,
                    COALESCE(GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), locked_until)), 0) AS lock_seconds
             FROM ssc_users WHERE user_id = :id"
        );
        $q->execute([':id' => $userId]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: ['failed_attempts' => 0, 'is_locked' => 0, 'lock_seconds' => 0];

        return [
            'attempts_left' => max(0, self::MAX_ATTEMPTS - (int)$row['failed_attempts']),
            'locked'        => (int)$row['is_locked'] === 1,
            'lock_seconds'  => (int)$row['lock_seconds'],
        ];
    }

    public function recordSuccess(int $userId, string $ip, ?string $newHash): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_users
             SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW(), last_login_ip = :ip,
                 password_hash = COALESCE(:hash, password_hash)
             WHERE user_id = :id"
        );
        $st->execute([':ip' => substr($ip, 0, 45), ':hash' => $newHash, ':id' => $userId]);
    }

    /* ---------------- user management ---------------- */

    public function roles(): array
    {
        return $this->db->query('SELECT role_id, role_name FROM ssc_roles ORDER BY role_id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findRole(int $id): ?array
    {
        $st = $this->db->prepare('SELECT role_id, role_name FROM ssc_roles WHERE role_id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function accounts(): array
    {
        return $this->db->query(
            "SELECT u.user_id, u.officer_id, u.status, u.last_login_at, u.created_at, r.role_name,
                    p.position_name, t.term_name, " . self::NAME_SQL . " AS full_name,
                    COALESCE(o.student_number, e.employee_code) AS person_ref
             FROM ssc_users u
             JOIN ssc_officers o ON o.officer_id = u.officer_id
             LEFT JOIN ssc_roles r ON r.role_id = u.role_id
             LEFT JOIN ssc_positions p ON p.position_id = o.position_id
             LEFT JOIN ssc_terms t ON t.term_id = o.term_id" . self::PERSON_JOINS . "
             ORDER BY u.created_at DESC, u.user_id DESC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Active officers that do not have an account yet. */
    public function eligibleOfficers(string $q): array
    {
        $like = '%' . $q . '%';
        $st = $this->db->prepare(
            "SELECT o.officer_id, p.position_name, t.term_name,
                    " . self::NAME_SQL . " AS full_name,
                    COALESCE(o.student_number, e.employee_code) AS person_ref
             FROM ssc_officers o
             LEFT JOIN ssc_positions p ON p.position_id = o.position_id
             LEFT JOIN ssc_terms t ON t.term_id = o.term_id" . self::PERSON_JOINS . "
             WHERE o.officer_status = 'active'
               AND NOT EXISTS (SELECT 1 FROM ssc_users u WHERE u.officer_id = o.officer_id)
               AND (" . self::NAME_SQL . " LIKE :q1 OR COALESCE(o.student_number, e.employee_code) LIKE :q2)
             ORDER BY t.start_date DESC, full_name ASC LIMIT 10"
        );
        $st->execute([':q1' => $like, ':q2' => $like]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function officerState(int $officerId): ?array
    {
        $st = $this->db->prepare(
            "SELECT o.officer_status, " . self::NAME_SQL . " AS full_name,
                    (SELECT COUNT(*) FROM ssc_users u WHERE u.officer_id = o.officer_id) AS has_account
             FROM ssc_officers o" . self::PERSON_JOINS . " WHERE o.officer_id = :id"
        );
        $st->execute([':id' => $officerId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function create(int $officerId, int $roleId, string $passwordHash, ?int $createdBy): int
    {
        $st = $this->db->prepare(
            "INSERT INTO ssc_users (officer_id, role_id, password_hash, status, created_by)
             VALUES (:o, :r, :h, 'active', :c)"
        );
        $st->execute([':o' => $officerId, ':r' => $roleId, ':h' => $passwordHash, ':c' => $createdBy]);
        return (int)$this->db->lastInsertId();
    }
}