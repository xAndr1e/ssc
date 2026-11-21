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
    private const PER_PAGE = 8;

    /**
     * @param array $query  Typically $_GET
     * @param bool  $manage True for admin/staff: the table lists every status and can be filtered by it
     * @return array View data
     */
    public function handle(array $query, bool $manage = false): array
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
            'statusTab'   => ($manage && in_array($query['status'] ?? '', ['draft', 'scheduled', 'published', 'archived'], true)) ? $query['status'] : '',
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
            if ($data['categoryId'] === 0 && $data['search'] === '' && $data['statusTab'] === '') {
                $data['featured'] = $model->getFeatured(3);
            }

            $fetch = function (int $page, int $per) use ($model, $data, $manage): array {
                return $manage
                    ? $model->listForManage($data['statusTab'] ?: 'all', $data['search'], $data['categoryId'], $page, $per)
                    : $model->getList($data['categoryId'], $data['search'], $page, $per);
            };

            // Total first so the requested page can be clamped
            [, $total] = $fetch(1, 1);
            $data['total']      = $total;
            $data['totalPages'] = max(1, (int) ceil($total / self::PER_PAGE));
            $data['pageNo']     = min($data['pageNo'], $data['totalPages']);

            [$data['latest']] = $fetch($data['pageNo'], self::PER_PAGE);
        } catch (Throwable $e) {
            error_log('[SSC announcements] ' . $e->getMessage());
            $data['error'] = 'We could not load announcements right now. Please try again later.';
        }

        return $data;
    }
}