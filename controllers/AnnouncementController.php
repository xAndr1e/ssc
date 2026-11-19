<?php
/**
 * controllers/AnnouncementController.php
 * Reads/validates request input, calls the model, returns plain data for the view.
 * No HTML output here.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Announcement.php';

class AnnouncementController
{
    private const PER_PAGE = 6;

    /**
     * @param array $query Typically $_GET
     * @return array View data
     */
    public function handle(array $query): array
    {
        $data = [
            'error'       => null,
            'categories'  => [],
            'featured'    => [],
            'latest'      => [],
            'detail'      => null,
            'attachments' => [],
            'total'       => 0,
            'totalPages'  => 1,
            'search'      => mb_substr(trim((string) ($query['q'] ?? '')), 0, 100),
            'categoryId'  => (isset($query['category']) && ctype_digit((string) $query['category'])) ? (int) $query['category'] : 0,
            'pageNo'      => max(1, (int) ($query['p'] ?? 1)),
            'slug'        => trim((string) ($query['slug'] ?? '')),
        ];

        try {
            $model = new Announcement((new Database())->getConnection());
            $data['categories'] = $model->getActiveCategories();

            if ($data['slug'] !== '') {
                $data['detail'] = $model->findVisibleBySlug($data['slug']);
                if ($data['detail']) {
                    $data['attachments'] = $model->getAttachments((int) $data['detail']['announcement_id']);
                }
                return $data;
            }

            // Featured banners only on the unfiltered landing state
            if ($data['categoryId'] === 0 && $data['search'] === '') {
                $data['featured'] = $model->getFeatured(3);
            }

            // Total first so the requested page can be clamped
            [, $total] = $model->getList($data['categoryId'], $data['search'], 1, 1);
            $data['total']      = $total;
            $data['totalPages'] = max(1, (int) ceil($total / self::PER_PAGE));
            $data['pageNo']     = min($data['pageNo'], $data['totalPages']);

            [$data['latest']] = $model->getList($data['categoryId'], $data['search'], $data['pageNo'], self::PER_PAGE);
        } catch (Throwable $e) {
            error_log('[SSC announcements] ' . $e->getMessage());
            $data['error'] = 'We could not load announcements right now. Please try again later.';
        }

        return $data;
    }
}