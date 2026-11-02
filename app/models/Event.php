<?php
/**
 * TODO(database): SELECT ... FROM events WHERE status='published' AND is_public=1
 * AND starts_at >= NOW() ORDER BY starts_at ASC LIMIT :limit
 * Sample layout data only.
 */
class Event {
    public static function upcomingPublished(int $limit = 4): array {
        $sample = [];
        for ($i = 1; $i <= 4; $i++) {
            $sample[] = ['id' => $i, 'title' => 'Sample Event Title', 'starts_at' => "2026-01-0$i 09:00:00", 'time' => '9:00 AM - 5:00 PM', 'location' => 'Venue placeholder'];
        }
        return array_slice($sample, 0, $limit);
    }
}
