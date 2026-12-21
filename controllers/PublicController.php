<?php
declare(strict_types=1);

/**
 * controllers/PublicController.php
 * Data for the public website pages rendered by site.php (no login needed).
 *
 * It only reads, through the existing models, and it hands the views a short
 * whitelist of fields. Student numbers, employee codes, contact details and
 * other private columns that the models return are never passed on.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Officer.php';
require_once __DIR__ . '/../models/Organization.php';
require_once __DIR__ . '/../includes/public-helpers.php';

class PublicController
{
    /** page slug => view file (views/public/<view>.php), default title and method. */
    private const ROUTES = [
        'officers'      => ['view' => 'officers',             'title' => 'Officer Directory',     'method' => 'officers'],
        'organizations' => ['view' => 'organizations',        'title' => 'Student Organizations', 'method' => 'organizations'],
        'organization'  => ['view' => 'organization-details', 'title' => 'Organization',          'method' => 'organization'],
    ];

    /** @return array{view: string, title: string, status: int, data: array} */
    public function handle(string $page): array
    {
        $page = strtolower(trim($page));
        if (!isset(self::ROUTES[$page])) {
            return $this->notice(404, 'Page not found', 'The page you are looking for does not exist.');
        }
        $route = self::ROUTES[$page];

        try {
            $db   = (new Database())->getConnection();
            $data = $this->{$route['method']}($db);
        } catch (Throwable $e) {
            error_log('SSC public page "' . $page . '": ' . $e->getMessage());
            return $this->notice(503, 'Temporarily unavailable', 'We could not load this page right now. Please try again later.');
        }

        if ($data === null) {
            return $this->notice(404, 'Not found', 'This record is not available.');
        }

        return [
            'view'   => $route['view'],
            'title'  => $data['page_title'] ?? $route['title'],
            'status' => 200,
            'data'   => $data,
        ];
    }

    private function notice(int $status, string $heading, string $text): array
    {
        return [
            'view'   => 'message',
            'title'  => $heading,
            'status' => $status,
            'data'   => ['heading' => $heading, 'text' => $text],
        ];
    }

    /** Query-string value as a trimmed string ('' when missing or an array). */
    private function param(string $key, int $max = 100): string
    {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /* ------------------------------------------------------------------
     * Officer Directory: published, active officers of one term
     * ---------------------------------------------------------------- */
    private function officers(PDO $db): array
    {
        $model  = new Officer($db);
        $terms  = $model->terms();
        $termId = (new Organization($db))->currentTermId();

        $requested = $this->param('term', 10);
        if (ctype_digit($requested) && in_array((int) $requested, array_map('intval', array_column($terms, 'term_id')), true)) {
            $termId = (int) $requested;
        }

        $rows      = $model->published($termId);
        $positions = array_values(array_unique(array_column($rows, 'position_name')));

        $position = $this->param('position');
        if (!in_array($position, $positions, true)) {
            $position = '';
        }
        $q = $this->param('q');

        $officers = [];
        foreach ($rows as $r) {
            if ($position !== '' && $r['position_name'] !== $position) {
                continue;
            }
            if ($q !== '' && mb_stripos($r['full_name'] . ' ' . $r['position_name'], $q) === false) {
                continue;
            }
            $officers[] = [
                'full_name'     => (string) $r['full_name'],
                'position_name' => (string) $r['position_name'],
                'photo_path'    => $r['photo_path'],
                'public_bio'    => (string) $r['public_bio'],
            ];
        }

        $termName = '';
        foreach ($terms as $t) {
            if ((int) $t['term_id'] === $termId) {
                $termName = (string) $t['term_name'];
            }
        }

        return [
            'officers'  => $officers,
            'published' => count($rows),
            'positions' => $positions,
            'terms'     => $terms,
            'term_id'   => $termId,
            'term_name' => $termName,
            'q'         => $q,
            'position'  => $position,
        ];
    }

    /* ------------------------------------------------------------------
     * Organizations: active ones only
     * ---------------------------------------------------------------- */
    private function organizations(PDO $db): array
    {
        $model  = new Organization($db);
        $termId = $model->currentTermId() ?? 0;

        $type = $this->param('type');
        if (!in_array($type, Organization::TYPES, true)) {
            $type = '';
        }
        $q = $this->param('q');

        $organizations = [];
        foreach ($model->listOrganizations(['q' => $q, 'type' => $type, 'status' => 'active'], $termId) as $r) {
            $organizations[] = [
                'organization_id' => (int) $r['organization_id'],
                'name'            => (string) $r['organization_name'],
                'type'            => (string) $r['organization_type'],
                'description'     => (string) $r['organization_description'],
            ];
        }

        return [
            'organizations' => $organizations,
            'types'         => Organization::TYPES,
            'q'             => $q,
            'type'          => $type,
        ];
    }

    /* ------------------------------------------------------------------
     * One organization with its current officers (null = not available)
     * ---------------------------------------------------------------- */
    private function organization(PDO $db): ?array
    {
        $id = $this->param('id', 10);
        if (!ctype_digit($id) || (int) $id < 1) {
            return null;
        }

        $model = new Organization($db);
        $org   = $model->getOrganization((int) $id);
        if (!$org || $org['organization_status'] !== 'active') {
            return null;   // missing and inactive look the same, like the list
        }

        $termId   = $model->currentTermId();
        $officers = [];
        $termName = '';
        foreach ($model->listOfficers((int) $id, $termId, 'active') as $r) {
            $termName   = (string) $r['term_name'];
            $officers[] = [
                'full_name'     => (string) $r['full_name'],
                'position_name' => (string) $r['position_name'],
            ];
        }

        return [
            'page_title'   => (string) $org['organization_name'],
            'organization' => [
                'name'        => (string) $org['organization_name'],
                'type'        => (string) $org['organization_type'],
                'description' => (string) $org['organization_description'],
            ],
            'officers'  => $officers,
            'term_name' => $termName,
        ];
    }
}