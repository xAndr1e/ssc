<?php
class Database {
    private static ?PDO $pdo = null;
    /** @throws RuntimeException when database.php is not filled in */
    public static function connection(): PDO {
        if (self::$pdo) return self::$pdo;
        $c = require APP_PATH . '/config/database.php';
        if (empty($c['name']) || empty($c['user'])) throw new RuntimeException('Database not configured');
        self::$pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset={$c['charset']}", $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return self::$pdo;
    }
}
