<?php
/**
 * Expected table (adjust to your schema):
 *   users(id, email UNIQUE, password_hash, full_name, role, is_active TINYINT)
 * password_hash must be created with password_hash($plain, PASSWORD_DEFAULT).
 */
class User {
    public static function findActiveByEmail(string $email): ?array {
        $st = Database::connection()->prepare(
            'SELECT id, email, password_hash, full_name, role FROM users WHERE email = :email AND is_active = 1 LIMIT 1'
        );
        $st->execute([':email' => $email]);
        return $st->fetch() ?: null;
    }
}
