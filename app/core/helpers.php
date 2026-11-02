<?php
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function url(string $path = '/'): string { return BASE_URL . $path; }
function site(string $key = null) {
    static $c; $c ??= require APP_PATH . '/config/site.php';
    return $key === null ? $c : ($c[$key] ?? null);
}
function asset_file(string $key): ?string {
    static $m; $m ??= require APP_PATH . '/config/assets.php';
    $f = $m[$key] ?? null;
    return ($f && is_file(PUBLIC_PATH . '/assets/img/' . $f)) ? BASE_URL . '/assets/img/' . $f : null;
}
// Renders the real image if it exists, otherwise a labelled placeholder.
function img(string $key, string $alt, string $class = '', string $label = ''): string {
    $src = asset_file($key);
    if ($src) return '<img class="' . e($class) . '" src="' . e($src) . '" alt="' . e($alt) . '" loading="lazy">';
    return '<div class="ph ' . e($class) . '" role="img" aria-label="' . e($alt) . '"><span>' . e($label ?: $key) . '</span></div>';
}
function icon(string $name): string {
    $p = [
        'users'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
        'flag'   => '<path d="M4 22V4M4 4h13l-2 4 2 4H4"/>',
        'bell'   => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0"/>',
        'cal'    => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'info'   => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
        'pin'    => '<path d="M21 10c0 7-9 13-9 13S3 17 3 10a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'clock'  => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'mail'   => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
        'phone'  => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
        'arrow'  => '<path d="M5 12h14M12 5l7 7-7 7"/>',
        'share'  => '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
        'menu'   => '<path d="M3 6h18M3 12h18M3 18h18"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}
