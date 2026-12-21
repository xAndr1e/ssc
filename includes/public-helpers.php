<?php
declare(strict_types=1);

/**
 * includes/public-helpers.php
 * Small display helpers shared by the public landing page and the public pages.
 * No database access and no session: safe to include without logging in.
 */

/** Escape for HTML output. */
function ssc_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** "Maria Santos" -> "MS" (placeholder shown when there is no photo). */
function ssc_initials(?string $name): string
{
    $words = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$words) {
        return 'SSC';
    }
    $first = mb_substr($words[0], 0, 1);
    $last  = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/** "2026-11-21 15:15:30" -> "Nov 21, 2026". */
function ssc_date(?string $value): string
{
    $time = $value ? strtotime($value) : false;
    return $time === false ? '' : date('M j, Y', $time);
}

/** Plain-text excerpt (tags removed, whitespace collapsed, cut at $max characters). */
function ssc_excerpt(?string $text, int $max): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
    if (mb_strlen($text) <= $max) {
        return $text;
    }
    return rtrim(mb_substr($text, 0, $max - 1)) . '…';
}

/** When an event happens, from its start/end date and time columns. */
function ssc_event_when(array $event): string
{
    $start = strtotime($event['start_date'] . ' ' . $event['start_time']);
    $end   = strtotime($event['end_date'] . ' ' . $event['end_time']);
    if ($start === false || $end === false) {
        return '';
    }
    if ($event['start_date'] === $event['end_date']) {
        return date('M j, Y', $start) . ', ' . date('g:i A', $start) . ' – ' . date('g:i A', $end);
    }
    return date('M j, Y g:i A', $start) . ' – ' . date('M j, Y g:i A', $end);
}

/**
 * A stored image path that is safe to put in <img src>: relative, inside /uploads,
 * an image extension, and the file really exists. Anything else returns null so the
 * page falls back to its placeholder instead of showing a broken image.
 */
function ssc_public_image(?string $path): ?string
{
    $path = ltrim(str_replace('\\', '/', trim((string) $path)), '/');
    if ($path === '' || strpos($path, '..') !== false || strpos($path, 'uploads/') !== 0) {
        return null;
    }
    if (!preg_match('/\.(jpe?g|png|gif|webp)$/i', $path)) {
        return null;
    }

    $root = realpath(dirname(__DIR__) . '/uploads');
    $file = realpath(dirname(__DIR__) . '/' . $path);
    if ($root === false || $file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
        return null;
    }
    return $path;
}