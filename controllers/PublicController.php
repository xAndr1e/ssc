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
require_once __DIR__ . '/../models/Announcement.php';
require_once __DIR__ . '/../models/Event.php';
require_once __DIR__ . '/../models/Document.php';
require_once __DIR__ . '/../includes/public-helpers.php';

class PublicController
{
    /** page slug => view file (views/public/<view>.php), default title and method. */
    private const ROUTES = [
        'officers'      => ['view' => 'officers',             'title' => 'Officer Directory',     'method' => 'officers'],
        'organizations' => ['view' => 'organizations',        'title' => 'Student Organizations', 'method' => 'organizations'],
        'organization'  => ['view' => 'organization-details', 'title' => 'Organization',          'method' => 'organization'],
        'announcements' => ['view' => 'announcements',        'title' => 'Announcements and News','method' => 'announcements'],
        'announcement'  => ['view' => 'announcement-details', 'title' => 'Announcement',          'method' => 'announcement'],
        'events'        => ['view' => 'events',               'title' => 'Events and Activities', 'method' => 'events'],
        'event'         => ['view' => 'event-details',        'title' => 'Event',                 'method' => 'event'],
        'documents'     => ['view' => 'documents',            'title' => 'Document Library',      'method' => 'documents'],
        'elections'     => ['view' => 'elections',            'title' => 'Elections',             'method' => 'elections'],
        'election'      => ['view' => 'election-details',     'title' => 'Election',              'method' => 'election'],
        'surveys'       => ['view' => 'surveys',              'title' => 'Surveys and Feedback',  'method' => 'surveys',  'db' => false],
        'concerns'      => ['view' => 'concerns',             'title' => 'Student Concerns',      'method' => 'concerns', 'db' => false],
        'permits'       => ['view' => 'permits',              'title' => 'Activity Permits',      'method' => 'permits',  'db' => false],
    ];

    /** What an anonymous visitor is, for DocumentModel: no role flags, no user id. */
    private const GUEST = ['user_id' => 0];

    /** Cards per page on the list pages. */
    private const PER_PAGE = 9;
    private const DOCS_PER_PAGE = 12;
    private const ELECTIONS_PER_PAGE = 6;

    /** Files the browser may show inline; everything else is sent as a download. */
    private const INLINE_TYPES = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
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
            // Information pages need no database (they read constants only).
            $db   = ($route['db'] ?? true) ? (new Database())->getConnection() : null;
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

    /* ------------------------------------------------------------------
     * Announcements and News: published, public-visibility posts
     * ---------------------------------------------------------------- */
    private function announcements(PDO $db): array
    {
        $model      = new Announcement($db);
        $categories = $model->getActiveCategories();

        $category = (int) $this->param('category', 10);
        if (!in_array($category, array_map('intval', array_column($categories, 'category_id')), true)) {
            $category = 0;
        }
        $q    = $this->param('q');
        $page = max(1, (int) $this->param('p', 6));

        [$rows, $total] = $model->getList($category, $q, $page, self::PER_PAGE, true);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
            [$rows, $total] = $model->getList($category, $q, $page, self::PER_PAGE, true);
        }

        $posts = [];
        foreach ($rows as $r) {
            $posts[] = [
                'slug'          => (string) $r['slug'],
                'title'         => (string) $r['title'],
                'summary'       => (string) $r['summary'],
                'cover_image'   => $r['cover_image'],
                'category_name' => (string) $r['category_name'],
                'display_date'  => (string) $r['display_date'],
            ];
        }

        return [
            'posts' => $posts, 'categories' => $categories, 'category' => $category, 'q' => $q,
            'page' => $page, 'total_pages' => $totalPages, 'total' => $total,
        ];
    }

    private function announcement(PDO $db): ?array
    {
        $slug = $this->param('slug', 220);
        if ($slug === '') {
            return null;
        }
        $model = new Announcement($db);
        $a     = $model->findVisibleBySlug($slug, true);
        if (!$a) {
            return null;   // draft, archived, scheduled, expired and officer-only all look the same
        }

        $attachments = [];
        foreach ($model->getAttachments((int) $a['announcement_id']) as $f) {
            $attachments[] = [
                'attachment_id' => (int) $f['attachment_id'],
                'file_name'     => (string) $f['file_name'],
                'file_size'     => (int) $f['file_size'],
                'extension'     => strtolower(pathinfo((string) $f['file_name'], PATHINFO_EXTENSION)),
            ];
        }

        return [
            'page_title' => (string) $a['title'],
            'slug'       => (string) $a['slug'],
            'title'      => (string) $a['title'],
            'summary'    => (string) $a['summary'],
            'content'    => (string) $a['content'],
            'cover_image'=> $a['cover_image'],
            'category'   => (string) $a['category_name'],
            'date'       => (string) $a['display_date'],
            'location'   => (string) ($a['location'] ?? ''),
            'event_date' => $a['event_date'],
            'attachments'=> $attachments,
        ];
    }

    /* ------------------------------------------------------------------
     * Events: published and completed, never drafts or cancelled ones
     * ---------------------------------------------------------------- */
    private function events(PDO $db): array
    {
        $model      = new EventModel($db);
        $categories = $model->getCategories();

        $when = $this->param('when', 10) === 'past' ? 'past' : 'upcoming';
        $cat  = (int) $this->param('category', 10);
        if (!in_array($cat, array_map('intval', array_column($categories, 'category_id')), true)) {
            $cat = 0;
        }
        $q    = $this->param('q');
        $page = max(1, (int) $this->param('p', 6));

        $filters = ['public_only' => 1, 'search' => $q, 'category_id' => $cat];
        if ($when === 'past') {
            $filters['date_filter'] = 'past';                          // newest first
        } else {
            $filters['date_filter'] = 'current';                       // soonest first
            $filters['sort']        = 'asc';
        }

        $res = $model->listEvents($filters, $page, self::PER_PAGE, false);

        $events = [];
        foreach ($res['events'] as $r) {
            $events[] = [
                'event_id'      => (int) $r['event_id'],
                'title'         => (string) $r['event_title'],
                'description'   => (string) $r['event_description'],
                'venue'         => (string) $r['venue'],
                'start_date'    => $r['start_date'], 'start_time' => $r['start_time'],
                'end_date'      => $r['end_date'],   'end_time'   => $r['end_time'],
                'poster_path'   => $r['poster_path'],
                'category_name' => (string) $r['category_name'],
                'status'        => (string) $r['display_status'],
            ];
        }

        return [
            'events' => $events, 'categories' => $categories, 'category' => $cat, 'q' => $q, 'when' => $when,
            'page' => $res['page'], 'total_pages' => $res['total_pages'], 'total' => $res['total'],
        ];
    }

    private function event(PDO $db): ?array
    {
        $id = $this->param('id', 10);
        if (!ctype_digit($id) || (int) $id < 1) {
            return null;
        }
        $e = (new EventModel($db))->getEvent((int) $id);
        if (!$e || !in_array($e['event_status'], ['published', 'completed'], true)) {
            return null;   // creator name, attachments and internal notes are never passed on
        }

        $schedules = [];
        foreach ($e['schedules'] as $s) {
            $schedules[] = [
                'title'       => (string) $s['activity_title'],
                'description' => (string) $s['activity_description'],
                'start_time'  => $s['start_time'], 'end_time' => $s['end_time'],
                'person'      => (string) $s['assigned_person'],
            ];
        }
        $organizers = [];
        foreach ($e['organizers'] as $o) {
            $organizers[] = [
                'full_name'     => (string) $o['full_name'],
                'position_name' => (string) $o['position_name'],
                'role'          => (string) $o['assignment_role'],
            ];
        }

        return [
            'page_title' => (string) $e['event_title'],
            'event'      => [
                'title' => (string) $e['event_title'], 'description' => (string) $e['event_description'],
                'venue' => (string) $e['venue'], 'category' => (string) $e['category_name'],
                'start_date' => $e['start_date'], 'start_time' => $e['start_time'],
                'end_date'   => $e['end_date'],   'end_time'   => $e['end_time'],
                'poster_path'=> $e['poster_path'], 'status' => (string) $e['display_status'],
            ],
            'schedules'  => $schedules,
            'organizers' => $organizers,
        ];
    }

    /* ------------------------------------------------------------------
     * Document Library: Active documents with access level "Public"
     * ---------------------------------------------------------------- */
    private function documents(PDO $db): array
    {
        $model      = new DocumentModel($db);
        $categories = $model->getCategories();

        $category = (int) $this->param('category', 10);
        if (!in_array($category, array_map('intval', array_column($categories, 'category_id')), true)) {
            $category = 0;
        }
        $sort = $this->param('sort', 10);
        if (!in_array($sort, ['newest', 'oldest', 'az', 'za'], true)) {
            $sort = 'newest';
        }
        $q    = $this->param('q');
        $page = max(1, (int) $this->param('p', 6));

        // access_level is deliberately not a filter here: the model's guest rule decides.
        $res = $model->listDocuments(
            ['search' => $q, 'category_id' => $category, 'sort' => $sort],
            self::GUEST, false, $page, self::DOCS_PER_PAGE
        );

        $documents = [];
        foreach ($res['documents'] as $r) {
            if ($r['access_level'] !== 'Public') {
                continue;   // defence in depth
            }
            $documents[] = [
                'document_id'   => (int) $r['document_id'],
                'title'         => (string) $r['title'],
                'description'   => (string) $r['description'],
                'category_name' => (string) $r['category_name'],
                'created_at'    => (string) $r['created_at'],
                'extension'     => strtolower((string) $r['file_extension']),
                'file_size'     => (int) $r['file_size'],
            ];
        }

        return [
            'documents' => $documents, 'categories' => $categories, 'category' => $category,
            'sort' => $sort, 'q' => $q,
            'page' => $res['page'], 'total_pages' => $res['total_pages'], 'total' => $res['total'],
        ];
    }

    /* ------------------------------------------------------------------
     * Elections: published elections, approved candidates and PUBLISHED results only.
     * Voting itself stays inside the portal (signed-in, eligible voters).
     * ---------------------------------------------------------------- */
    private function electionPhase(array $e): string
    {
        $fmt = static fn(string $dt): string => date('M j, Y g:i A', strtotime($dt));

        switch ($e['status']) {
            case 'upcoming':
                return 'Voting opens ' . $fmt($e['start_datetime']) . '.';
            case 'ongoing':
                return (int) $e['voting_open'] === 1
                    ? 'Voting is open until ' . $fmt($e['end_datetime']) . '.'
                    : 'The voting period has ended.';
            case 'closed':
                return 'Voting has closed. Results will be announced after they are verified.';
            default:   // completed
                return $e['results_published_at'] !== null
                    ? 'Official results were published on ' . date('M j, Y', strtotime($e['results_published_at'])) . '.'
                    : 'Voting is complete. The official results have not been published yet.';
        }
    }

    private function elections(?PDO $db): array
    {
        require_once __DIR__ . '/../models/Election.php';

        $page = max(1, (int) $this->param('p', 6));
        $res  = (new ElectionModel($db))->listPublic($page, self::ELECTIONS_PER_PAGE);

        $elections = [];
        foreach ($res['elections'] as $r) {
            $elections[] = [
                'election_id'     => (int) $r['election_id'],
                'title'           => (string) $r['election_title'],
                'description'     => (string) $r['election_description'],
                'type'            => (string) $r['election_type'],
                'term_name'       => (string) $r['term_name'],
                'start'           => (string) $r['start_datetime'],
                'end'             => (string) $r['end_datetime'],
                'status'          => (string) $r['status'],
                'status_label'    => ElectionModel::STATUS_LABELS[$r['status']] ?? '',
                'voting_open'     => (int) $r['voting_open'] === 1,
                'results_public'  => $r['results_published_at'] !== null,
                'position_count'  => (int) $r['position_count'],
                'candidate_count' => (int) $r['candidate_count'],
                'phase'           => $this->electionPhase($r),
            ];
        }

        return ['elections' => $elections, 'page' => $res['page'], 'total_pages' => $res['total_pages'], 'total' => $res['total']];
    }

    private function election(?PDO $db): ?array
    {
        require_once __DIR__ . '/../models/Election.php';
        require_once __DIR__ . '/../models/Candidate.php';
        require_once __DIR__ . '/../models/Ballot.php';

        $id = $this->param('id', 10);
        if (!ctype_digit($id) || (int) $id < 1) {
            return null;
        }

        $model = new ElectionModel($db);
        $e     = $model->getPublic((int) $id);
        if (!$e) {
            return null;   // draft, cancelled and missing elections all look the same
        }

        $byPosition = [];
        foreach ((new CandidateModel($db))->listCandidates((int) $id, true, null) as $c) {
            $byPosition[$c['position_id']][] = [
                'candidate_id'       => (int) $c['candidate_id'],
                'name'               => (string) $c['name'],
                'officer_position'   => (string) $c['officer_position'],
                'platform_statement' => (string) $c['platform_statement'],
                'biography'          => (string) $c['biography'],
                'has_photo'          => (bool) $c['has_photo'],
            ];
        }

        $positions = [];
        foreach ($model->getPositions((int) $id) as $p) {
            $positions[] = [
                'title'       => (string) $p['position_title'],
                'description' => (string) $p['position_description'],
                'max_winners' => (int) $p['max_winners'],
                'candidates'  => $byPosition[$p['position_id']] ?? [],
            ];
        }

        // Tallies exist in the data from the moment voting starts, but they are shown only once
        // an administrator has published the results of a finalized election.
        $results = null;
        if ($e['status'] === 'completed' && $e['results_published_at'] !== null) {
            $r = (new BallotModel($db))->getResults((int) $id);
            $results = [
                'ballots'   => (int) $r['summary']['ballots'],
                'eligible'  => (int) $r['summary']['eligible_voters'],
                'turnout'   => (float) $r['summary']['turnout'],
                'positions' => [],
            ];
            foreach ($r['positions'] as $p) {
                $rows = [];
                foreach ($p['candidates'] as $c) {
                    $rows[] = [
                        'name' => (string) $c['name'], 'officer_position' => (string) $c['officer_position'],
                        'votes' => (int) $c['votes'], 'percent' => (float) $c['percent'], 'result' => (string) $c['result'],
                    ];
                }
                $results['positions'][] = [
                    'title' => (string) $p['position_title'], 'max_winners' => (int) $p['max_winners'],
                    'total_votes' => (int) $p['total_votes'], 'abstained' => (int) $p['abstained'],
                    'tie' => (bool) $p['tie'], 'candidates' => $rows,
                ];
            }
        }

        return [
            'page_title' => (string) $e['election_title'],
            'election'   => [
                'title'        => (string) $e['election_title'],
                'description'  => (string) $e['election_description'],
                'type'         => (string) $e['election_type'],
                'term_name'    => (string) $e['term_name'],
                'start'        => (string) $e['start_datetime'],
                'end'          => (string) $e['end_datetime'],
                'status'       => (string) $e['status'],
                'status_label' => ElectionModel::STATUS_LABELS[$e['status']] ?? '',
                'voting_open'  => (int) $e['voting_open'] === 1,
                'phase'        => $this->electionPhase($e),
            ],
            'positions'  => $positions,
            'results'    => $results,
        ];
    }

    /* ------------------------------------------------------------------
     * Information pages. They list rules taken from the models' own constants,
     * so the text cannot drift from what the portal really does.
     * ---------------------------------------------------------------- */
    private function surveys(?PDO $db): array
    {
        require_once __DIR__ . '/../models/Survey.php';
        return ['categories' => SurveyModel::CATEGORIES, 'min_group' => SurveyModel::MIN_ANON_GROUP];
    }

    private function concerns(?PDO $db): array
    {
        require_once __DIR__ . '/../models/Concern.php';
        return ['categories' => ConcernModel::CATEGORIES, 'statuses' => ConcernModel::STATUS_LABELS];
    }

    private function permits(?PDO $db): array
    {
        require_once __DIR__ . '/../models/PermitApproval.php';
        return ['levels' => PermitApprovalModel::LEVEL_LABELS];
    }

    /* ------------------------------------------------------------------
     * File endpoint (public-file.php): public documents and public
     * announcement attachments only. The same visibility rules as the pages.
     * ---------------------------------------------------------------- */
    public function serveFile(): void
    {
        $type     = $this->param('type', 20);
        $id       = $this->param('id', 10);
        $download = $this->param('download', 1) === '1';

        try {
            $db = (new Database())->getConnection();
            $file = null;

            if ($type === 'document' && ctype_digit($id)) {
                $doc = (new DocumentModel($db))->getDocument((int) $id, self::GUEST, false);
                if ($doc && $doc['access_level'] === 'Public' && $doc['status'] === 'Active') {
                    $file = ['path' => (string) $doc['file_path'], 'name' => (string) $doc['original_file_name']];
                }
            } elseif ($type === 'candidate' && ctype_digit($id)) {
                require_once __DIR__ . '/../models/Election.php';
                require_once __DIR__ . '/../models/Candidate.php';
                $cand = (new CandidateModel($db))->getCandidateRow((int) $id);
                if ($cand && $cand['status'] === 'approved' && !empty($cand['photo_path'])
                    && (new ElectionModel($db))->getPublic((int) $cand['election_id'])) {
                    $file = ['path' => (string) $cand['photo_path'], 'name' => 'candidate-' . (int) $id . '.' . pathinfo((string) $cand['photo_path'], PATHINFO_EXTENSION)];
                }
            } elseif ($type === 'attachment' && ctype_digit($id)) {
                $model = new Announcement($db);
                $post  = $model->findVisibleBySlug($this->param('slug', 220), true);
                if ($post) {
                    foreach ($model->getAttachments((int) $post['announcement_id']) as $f) {
                        if ((int) $f['attachment_id'] === (int) $id) {
                            $file = ['path' => (string) $f['file_path'], 'name' => (string) $f['file_name']];
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('SSC public file: ' . $e->getMessage());
            $file = null;
        }

        $real = $file ? $this->resolveUpload($file['path']) : null;
        if ($real === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'This file is not available.';
            return;
        }

        $ext    = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $inline = !$download && isset(self::INLINE_TYPES[$ext]);
        $name   = preg_replace('/[\x00-\x1F"\\\\\/]+/', '_', $file['name']) ?: 'download';

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . ($inline ? self::INLINE_TYPES[$ext] : 'application/octet-stream'));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
            . '; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $name), '"\\') . '"'
            . "; filename*=UTF-8''" . rawurlencode($name));
        header('Content-Length: ' . (string) filesize($real));
        header('Cache-Control: private, max-age=300');
        readfile($real);
    }

    /** Real path of a stored file, only if it is a regular file inside /uploads. */
    private function resolveUpload(string $stored): ?string
    {
        $root = realpath(dirname(__DIR__) . '/uploads');
        if ($root === false || $stored === '') {
            return null;
        }
        $candidates = [$stored, dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $stored), '/')];
        foreach ($candidates as $c) {
            $real = realpath($c);
            if ($real !== false && is_file($real) && strpos($real, $root . DIRECTORY_SEPARATOR) === 0) {
                return $real;
            }
        }
        return null;
    }
}