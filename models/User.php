<?php
/**
 * User model for the SSC system (table: ssc_users).
 * All queries use prepared statements. Passwords are only ever stored hashed.
 */
class User
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ---------------------------------------------------------------
     * Lookups
     * ------------------------------------------------------------- */

    public function findById(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM ssc_users WHERE user_id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Find a user by username OR email (used by the login form). */
    public function findByLogin(string $login): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM ssc_users WHERE username = :login1 OR email = :login2 LIMIT 1'
        );
        $stmt->execute([':login1' => $login, ':login2' => $login]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function usernameExists(string $username): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ssc_users WHERE username = :u LIMIT 1');
        $stmt->execute([':u' => $username]);
        return (bool) $stmt->fetchColumn();
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ssc_users WHERE email = :e LIMIT 1');
        $stmt->execute([':e' => $email]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return string[] role names, e.g. ['Admin', 'Officer'] */
    public function getRoles(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.role_name
               FROM ssc_user_roles ur
               JOIN ssc_roles r ON r.role_id = ur.role_id
              WHERE ur.user_id = :id
              ORDER BY r.role_name'
        );
        $stmt->execute([':id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Who owns this account? Returns null if the account isn't linked to anyone.
     * @return array{type:string,id:int,number:?string,name:string}|null
     */
    public function getOwner(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.employee_id, u.student_id,
                    e.employee_code, e.first_name AS emp_first, e.last_name AS emp_last,
                    s.student_number, a.first_name AS stu_first, a.surname AS stu_last
               FROM ssc_users u
          LEFT JOIN em_employees   e ON e.employee_id  = u.employee_id
          LEFT JOIN enr_students   s ON s.student_id   = u.student_id
          LEFT JOIN enr_applicants a ON a.applicant_id = s.applicant_id
              WHERE u.user_id = :id'
        );
        $stmt->execute([':id' => $userId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        if ($r['employee_id'] !== null) {
            return ['type' => 'employee', 'id' => (int) $r['employee_id'],
                    'number' => $r['employee_code'],
                    'name' => trim($r['emp_first'] . ' ' . $r['emp_last'])];
        }
        if ($r['student_id'] !== null) {
            return ['type' => 'student', 'id' => (int) $r['student_id'],
                    'number' => $r['student_number'],
                    'name' => trim($r['stu_first'] . ' ' . $r['stu_last'])];
        }
        return null;
    }

    /* ---------------------------------------------------------------
     * Create
     * ------------------------------------------------------------- */

    /**
     * Create a brand new user.
     *
     * Required keys: username, email, password, first_name, last_name
     * Optional keys: middle_name, status, role_id, created_by,
     *                 employee_id OR student_id (the person who owns this account)
     *
     * @return int the new user_id
     * @throws InvalidArgumentException on validation problems
     */
    public function create(array $data): int
    {
        foreach (['username', 'email', 'password', 'first_name', 'last_name'] as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                throw new InvalidArgumentException("The {$field} field is required.");
            }
        }

        $username  = trim($data['username']);
        $email     = strtolower(trim($data['email']));
        $password  = (string) $data['password'];
        $status    = $data['status'] ?? 'active';

        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            throw new InvalidArgumentException(
                'Username must be 3-50 characters: letters, numbers, dot, underscore or dash.'
            );
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            throw new InvalidArgumentException('Please provide a valid email address.');
        }
        // bcrypt (PASSWORD_DEFAULT) ignores anything past 72 bytes, so cap it.
        if (strlen($password) < 8 || strlen($password) > 72) {
            throw new InvalidArgumentException('Password must be between 8 and 72 characters.');
        }
        if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
            throw new InvalidArgumentException('Invalid account status.');
        }
        $employeeId = !empty($data['employee_id']) ? (int) $data['employee_id'] : null;
        $studentId  = !empty($data['student_id'])  ? (int) $data['student_id']  : null;
        if ($employeeId !== null && $studentId !== null) {
            throw new InvalidArgumentException('An account can belong to an employee or a student, not both.');
        }
        if ($this->usernameExists($username)) {
            throw new InvalidArgumentException('That username is already taken.');
        }
        if ($this->emailExists($email)) {
            throw new InvalidArgumentException('That email is already registered.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO ssc_users
                    (employee_id, student_id, username, email, password_hash, first_name,
                     middle_name, last_name, status, password_changed_at, created_by)
                 VALUES
                    (:employee_id, :student_id, :username, :email, :hash, :first,
                     :middle, :last, :status, NOW(), :created_by)'
            );
            $stmt->execute([
                ':employee_id' => $employeeId,
                ':student_id'  => $studentId,
                ':username'   => $username,
                ':email'      => $email,
                ':hash'       => $hash,
                ':first'      => trim($data['first_name']),
                ':middle'     => isset($data['middle_name']) && trim($data['middle_name']) !== ''
                                    ? trim($data['middle_name']) : null,
                ':last'       => trim($data['last_name']),
                ':status'     => $status,
                ':created_by' => $data['created_by'] ?? null,
            ]);
            $userId = (int) $this->db->lastInsertId();

            if (!empty($data['role_id'])) {
                $roleStmt = $this->db->prepare(
                    'INSERT INTO ssc_user_roles (user_id, role_id, assigned_by)
                     VALUES (:user_id, :role_id, :assigned_by)'
                );
                $roleStmt->execute([
                    ':user_id'     => $userId,
                    ':role_id'     => (int) $data['role_id'],
                    ':assigned_by' => $data['created_by'] ?? null,
                ]);
            }

            $this->db->commit();
            return $userId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /* ---------------------------------------------------------------
     * Login bookkeeping
     * ------------------------------------------------------------- */

    public function isLocked(array $user): bool
    {
        return !empty($user['locked_until']) && strtotime($user['locked_until']) > time();
    }

    /**
     * Count a failed attempt and lock the account once $maxAttempts is reached.
     * MySQL evaluates SET assignments left to right, so the locked_until
     * expression already sees the incremented failed_attempts value.
     * If an earlier lock has expired, the count restarts at 1.
     */
    public function recordFailedLogin(int $userId, int $maxAttempts, int $lockMinutes): void
    {
        $stmt = $this->db->prepare(
            'UPDATE ssc_users
                SET failed_attempts = IF(locked_until IS NOT NULL AND locked_until <= NOW(),
                                         1, failed_attempts + 1),
                    locked_until    = IF(failed_attempts >= :max,
                                         DATE_ADD(NOW(), INTERVAL :mins MINUTE), NULL)
              WHERE user_id = :id'
        );
        $stmt->bindValue(':max', $maxAttempts, PDO::PARAM_INT);
        $stmt->bindValue(':mins', $lockMinutes, PDO::PARAM_INT);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function recordSuccessfulLogin(int $userId, string $ip): void
    {
        $stmt = $this->db->prepare(
            'UPDATE ssc_users
                SET failed_attempts = 0, locked_until = NULL,
                    last_login_at = NOW(), last_login_ip = :ip
              WHERE user_id = :id'
        );
        $stmt->execute([':ip' => substr($ip, 0, 45), ':id' => $userId]);
    }

    /** Re-hash a password (used when PHP's default algorithm/cost changes). */
    public function updatePasswordHash(int $userId, string $plainPassword): void
    {
        $stmt = $this->db->prepare(
            'UPDATE ssc_users SET password_hash = :hash, password_changed_at = NOW() WHERE user_id = :id'
        );
        $stmt->execute([':hash' => password_hash($plainPassword, PASSWORD_DEFAULT), ':id' => $userId]);
    }
}