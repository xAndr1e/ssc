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

/** 1536000 -> "1.5 MB". */
function ssc_file_size($bytes): string
{
    $bytes = (float) $bytes;
    foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
        if ($bytes < 1024 || $unit === 'GB') {
            return ($i === 0 ? (string) (int) $bytes : number_format($bytes, 1)) . ' ' . $unit;
        }
        $bytes /= 1024;
    }
    return '';
}

/** Font Awesome icon class for a file extension. */
function ssc_file_icon(?string $ext): string
{
    switch (strtolower((string) $ext)) {
        case 'pdf':                          return 'fa-file-pdf';
        case 'doc': case 'docx':             return 'fa-file-word';
        case 'xls': case 'xlsx': case 'csv': return 'fa-file-excel';
        case 'ppt': case 'pptx':             return 'fa-file-powerpoint';
        case 'jpg': case 'jpeg': case 'png': case 'gif': case 'webp': return 'fa-file-image';
        case 'zip': case 'rar':              return 'fa-file-zipper';
        default:                             return 'fa-file';
    }
}

/** Extensions the browser can show inline (the public file endpoint uses the same list). */
function ssc_is_previewable(?string $ext): bool
{
    return in_array(strtolower((string) $ext), ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'], true);
}

/** "Upcoming" / "Ongoing" / "Completed" label for an event's display_status. */
function ssc_event_status_label(?string $status): string
{
    return ['upcoming' => 'Upcoming', 'ongoing' => 'Ongoing', 'completed' => 'Completed'][(string) $status] ?? '';
}

/** "08:00:00" -> "8:00 AM". */
function ssc_time(?string $time): string
{
    $t = $time ? strtotime($time) : false;
    return $t === false ? '' : date('g:i A', $t);
}

/** Pagination links. $query = the current filters (without the page number). */
function ssc_pager(int $page, int $totalPages, array $query): string
{
    if ($totalPages < 2) {
        return '';
    }
    $url = function (int $n) use ($query): string {
        $q = array_filter($query, static fn($v) => $v !== '' && $v !== null && $v !== 0);
        if ($n > 1) {
            $q['p'] = $n;
        }
        return 'site.php?' . http_build_query($q);
    };
    $link = function (int $n, string $label, string $class = '', string $aria = '') use ($url): string {
        return '<a class="pub-pager__link' . $class . '" href="' . ssc_e($url($n)) . '"' . ($aria !== '' ? ' aria-label="' . ssc_e($aria) . '"' : '') . '>' . $label . '</a>';
    };

    $html = '<nav class="pub-pager" aria-label="Pagination">';
    if ($page > 1) {
        $html .= $link($page - 1, 'Previous', '', 'Previous page');
    }
    for ($n = max(1, $page - 2); $n <= min($totalPages, $page + 2); $n++) {
        $html .= $n === $page
            ? '<span class="pub-pager__link pub-pager__link--current" aria-current="page">' . $n . '</span>'
            : $link($n, (string) $n, '', 'Page ' . $n);
    }
    if ($page < $totalPages) {
        $html .= $link($page + 1, 'Next', '', 'Next page');
    }
    return $html . '</nav>';
}