<?php
/**
 * TODO(database): replace with a PDO query, e.g.
 *   SELECT id, title, summary, published_at FROM announcements
 *   WHERE status = 'published' AND is_public = 1
 *   ORDER BY published_at DESC LIMIT :limit
 * The array below is clearly-labelled SAMPLE layout data, not a DB connection.
 */
class Announcement {
    public static function latestPublished(int $limit = 3): array {
        $sample = [
            ['id' => 1, 'title' => 'Sample Announcement Title', 'summary' => 'Short description of the announcement will appear here.', 'published_at' => '2026-01-01'],
            ['id' => 2, 'title' => 'Sample Announcement Title', 'summary' => 'Short description of the announcement will appear here.', 'published_at' => '2026-01-01'],
            ['id' => 3, 'title' => 'Sample Announcement Title', 'summary' => 'Short description of the announcement will appear here.', 'published_at' => '2026-01-01'],
        ];
        return array_slice($sample, 0, $limit);
    }
}
