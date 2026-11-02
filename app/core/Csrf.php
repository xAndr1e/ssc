<?php
class Csrf {
    public static function token(): string {
        return $_SESSION['_csrf'] ??= bin2hex(random_bytes(32));
    }
    public static function valid(?string $token): bool {
        return is_string($token) && isset($_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], $token);
    }
}
