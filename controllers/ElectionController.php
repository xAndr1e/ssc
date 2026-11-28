<?php
/**
 * ElectionController
 *
 * Handles every request for the SSC Election module.
 *   GET  (JSON)   controllers/ElectionController.php?action=meta|list|get|ballot|candidates|voters|
 *                     voter_sources|candidate_sources|results|logs
 *   GET  (stream) controllers/ElectionController.php?action=photo&id=<candidate_id>
 *   POST (+CSRF)  create|update|position_add|position_update|position_remove|positions_reorder|
 *                     candidate_add|candidate_update|candidate_review|candidate_withdraw|
 *                     voters_import|voter_add|voter_status|voter_remove|
 *                     publish|open|close|complete|cancel|publish_results|submit_ballot
 *
 * Response format (same as the other modules): {success, message, data, errors}.
 * Status codes: 401 not signed in, 403 not allowed, 404 not found OR not visible to you,
 * 405 wrong method, 409 workflow conflict, 413 body too large, 419 bad CSRF token,
 * 422 validation, 500 unexpected error (details go to the PHP error log only).
 *
 * Session keys used (from auth/guard.php): user_id, role, csrf_token.
 *
 * Who may do what (checked on every request, nothing is trusted from the browser)
 *   Manager (admin, superadmin) : create and edit elections, positions, candidates and voter eligibility,
 *       publish, open, close, finalize, publish results, view logs and participation counts.
 *   Staff (for example Section Mayors) : see only elections where they are an eligible voter or a candidate.
 *       Voters see the ballot and cast ONE ballot. Candidates see their own record and can edit their
 *       platform and photo while the election is draft or upcoming. Staff never see counts, tallies or
 *       ballots before results are published.
 *   Conflict of interest : someone who is a candidate in an election (pending or approved) cannot publish,
 *       open, close, finalize or publish results for it, and cannot review their own candidacy.
 *   Nobody, at any role, can see any individual ballot: no such view exists.
 *
 * ADAPT-HERE
 *   - SUPERADMIN_ONLY lists lifecycle actions that admins may not perform.
 *   - Candidate photos go to <project>/uploads/elections/candidates unless ELECTION_STORAGE_PATH is defined
 *     with an absolute path OUTSIDE the web root (safer). The default folder gets a deny-all .htaccess and
 *     photos are always served through the "photo" action after a permission check.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/Election.php';
require_once dirname(__DIR__) . '/models/Candidate.php';
require_once dirname(__DIR__) . '/models/Ballot.php';

class ElectionController
{
    private const ROLES = ['superadmin', 'admin', 'staff'];

    /** Lifecycle actions only a superadmin may perform. */
    private const SUPERADMIN_ONLY = ['cancel'];

    private const POST_ACTIONS = [
        'create', 'update',
        'position_add', 'position_update', 'position_remove', 'positions_reorder',
        'candidate_add', 'candidate_update', 'candidate_review', 'candidate_withdraw',
        'voters_import', 'voter_add', 'voter_status', 'voter_remove',
        'publish', 'open', 'close', 'complete', 'cancel', 'publish_results',
        'submit_ballot',
    ];

    private const LIFECYCLE_MESSAGES = [
        'publish'  => 'Election published. It is now upcoming.',
        'open'     => 'Voting opened.',
        'close'    => 'Voting closed.',
        'complete' => 'Election finalized.',
        'cancel'   => 'Election cancelled.',
    ];

    /** Photo rules: extension => accepted MIME types (checked against the file content). */
    private const PHOTO_TYPES = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
    ];

    private const PHOTO_MIME_OUT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    private const DEFAULT_PHOTO_BYTES = 2 * 1024 * 1024;
    private const MAX_JSON_BYTES      = 50000;

    private ElectionModel $elections;
    private CandidateModel $candidates;
    private BallotModel $ballots;
    private int $userId;
    private string $role;
    private bool $isSuper;
    private bool $isAdmin;
    private string $rootDir;

    public function __construct(PDO $db)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->elections  = new ElectionModel($db);
        $this->candidates = new CandidateModel($db);
        $this->ballots    = new BallotModel($db);
        $this->userId  = (int) ($_SESSION['user_id'] ?? 0);
        $this->role    = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) ($_SESSION['role'] ?? ''))));
        $this->isSuper = $this->role === 'superadmin';
        $this->isAdmin = $this->isSuper || $this->role === 'admin';
        $this->rootDir = dirname(__DIR__);
    }

    /* ------------------------------------------------------------------
     * Entry point
     * ---------------------------------------------------------------- */

    public function handle(): void
    {
        $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

        try {
            if ($this->userId <= 0) {
                $this->respond(false, 'Authentication required.', [], 401);
            }
            if (!in_array($this->role, self::ROLES, true)) {
                $this->respond(false, 'You do not have permission to use elections.', [], 403);
            }
            // A suspended or deactivated account loses access even if its session is still alive.
            if (!$this->elections->isActiveUser($this->userId)) {
                $this->respond(false, 'Your account is not active.', [], 403);
            }

            // Close elections whose voting period ended. A failure here must not block the request.
            try {
                $this->elections->autoCloseExpired();
            } catch (Throwable $e) {
                error_log('[ElectionController] auto close: ' . get_class($e));
            }

            if (in_array($action, self::POST_ACTIONS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $this->respond(false, 'Invalid request method.', [], 405);
                }
                // A body over post_max_size arrives empty, which would otherwise look like a CSRF failure.
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $this->respond(false, 'The request is larger than the server allows.', [], 413);
                }
                $this->assertCsrf();
            }

            switch ($action) {
                case 'meta':              $this->actionMeta(); break;
                case 'list':              $this->actionList(); break;
                case 'get':               $this->actionGet(); break;
                case 'ballot':            $this->actionBallot(); break;
                case 'candidates':        $this->actionCandidates(); break;
                case 'voters':            $this->actionVoters(); break;
                case 'voter_sources':     $this->actionVoterSources(); break;
                case 'candidate_sources': $this->actionCandidateSources(); break;
                case 'results':           $this->actionResults(); break;
                case 'logs':              $this->actionLogs(); break;
                case 'photo':             $this->actionPhoto(); break;
                case 'create':            $this->actionCreate(); break;
                case 'update':            $this->actionUpdate(); break;
                case 'position_add':      $this->actionPositionSave(false); break;
                case 'position_update':   $this->actionPositionSave(true); break;
                case 'position_remove':   $this->actionPositionRemove(); break;
                case 'positions_reorder': $this->actionPositionsReorder(); break;
                case 'candidate_add':     $this->actionCandidateAdd(); break;
                case 'candidate_update':  $this->actionCandidateUpdate(); break;
                case 'candidate_review':  $this->actionCandidateReview(); break;
                case 'candidate_withdraw': $this->actionCandidateWithdraw(); break;
                case 'voters_import':     $this->actionVotersImport(); break;
                case 'voter_add':         $this->actionVoterAdd(); break;
                case 'voter_status':      $this->actionVoterStatus(); break;
                case 'voter_remove':      $this->actionVoterRemove(); break;
                case 'publish':
                case 'open':
                case 'close':
                case 'complete':
                case 'cancel':            $this->actionLifecycle($action); break;
                case 'publish_results':   $this->actionPublishResults(); break;
                case 'submit_ballot':     $this->actionSubmitBallot(); break;
                default:                  $this->respond(false, 'Unknown action.', [], 400);
            }
        } catch (ElectionException $e) {
            $code = in_array($e->getCode(), [403, 404, 409, 422], true) ? $e->getCode() : 409;
            $this->respond(false, $e->getMessage(), [], $code, $e->getErrors());
        } catch (Throwable $e) {
            // Never log request data. For ballots, not even the exception message (it could echo values).
            error_log('[ElectionController] ' . get_class($e) . ($action === 'submit_ballot' ? '' : ': ' . $e->getMessage()));
            $this->respond(false, 'Something went wrong. Please try again.', [], 500);
        }
    }

    /* ------------------------------------------------------------------
     * Permissions, CSRF and response helpers
     * ---------------------------------------------------------------- */

    private function viewer(): array
    {
        return ['user_id' => $this->userId, 'is_super' => $this->isSuper, 'is_admin' => $this->isAdmin];
    }

    private function assertCsrf(): void
    {
        $sent  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
        $valid = (string) ($_SESSION['csrf_token'] ?? '');
        if ($valid === '' || !hash_equals($valid, $sent)) {
            $this->respond(false, 'Your session has expired. Please refresh the page.', [], 419);
        }
    }

    private function respond(bool $success, string $message, array $data = [], int $status = 200, array $errors = []): never
    {
        if (!$success && $status === 200) {
            $status = 422;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo json_encode(
            ['success' => $success, 'message' => $message, 'data' => $data, 'errors' => $errors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    private function requireManager(): void
    {
        if (!$this->isAdmin) {
            $this->respond(false, 'You do not have permission to manage elections.', [], 403);
        }
    }

    private function requireElection(int $id): array
    {
        $election = $id > 0 ? $this->elections->getElection($id, $this->viewer()) : null;
        if (!$election) {
            $this->respond(false, 'Election not found.', [], 404);
        }
        return $election;
    }

    /** True when the signed-in user is a pending or approved candidate in this election. */
    private function isRunning(array $e): bool
    {
        return in_array((string) ($e['my_candidacy'] ?? ''), ['pending', 'approved'], true);
    }

    private function canViewResults(array $e): bool
    {
        if ($this->isAdmin) {
            return in_array($e['status'], ['closed', 'completed'], true);
        }
        return $e['status'] === 'completed' && $e['results_published_at'] !== null;
    }

    /** What the signed-in user may do with this election right now. */
    private function capabilities(array $e): array
    {
        $manage  = $this->isAdmin;
        $status  = (string) $e['status'];
        $running = $this->isRunning($e);

        return [
            'edit'               => $manage && in_array($status, ['draft', 'upcoming'], true),
            'edit_positions'     => $manage && $status === 'draft',
            'manage_candidates'  => $manage && $status === 'draft',
            'edit_voters'        => $manage && $status === 'draft',
            'publish'            => $manage && !$running && $status === 'draft',
            'open'               => $manage && !$running && $status === 'upcoming',
            'close'              => $manage && !$running && $status === 'ongoing',
            'complete'           => $manage && !$running && $status === 'closed',
            'publish_results'    => $manage && !$running && $status === 'completed' && $e['results_published_at'] === null,
            'cancel'             => $manage && in_array($status, ['draft', 'upcoming', 'ongoing', 'closed'], true)
                                    && (!in_array('cancel', self::SUPERADMIN_ONLY, true) || $this->isSuper),
            'preview'            => $manage,
            'view_results'       => $this->canViewResults($e),
            'view_logs'          => $manage,
            'view_participation' => $manage,
            'vote'               => $e['is_voter'] && !$e['has_voted'] && $e['voting_open'],
            'view_ballot'        => $e['is_voter'] && in_array($status, ['upcoming', 'ongoing'], true),
            'edit_own_candidacy' => $running && in_array($status, ['draft', 'upcoming'], true),
        ];
    }

    /** Removes everything a non-manager must not see. */
    private function scrub(array $e): array
    {
        if (!$this->isAdmin) {
            unset($e['created_by'], $e['creator_name'], $e['eligible_count'], $e['voted_count'], $e['pending_count'], $e['participation_rate']);
        }
        return $e;
    }

    private function publicRow(array $e): array
    {
        $caps = $this->capabilities($e);
        $row  = $this->scrub($e);
        $row['capabilities'] = $caps;
        return $row;
    }

    private function intParam(string $key, bool $post = false): int
    {
        $source = $post ? $_POST : $_GET;
        return (int) ($source[$key] ?? 0);
    }

    /** Decodes a JSON field sent as text. */
    private function jsonField(string $key, string $label)
    {
        $raw = $_POST[$key] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_JSON_BYTES) {
            $this->respond(false, $label . ' is not valid.', [], 422, [$key => $label . ' is not valid.']);
        }
        $data = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            $this->respond(false, $label . ' is not valid.', [], 422, [$key => $label . ' is not valid.']);
        }
        return $data;
    }

    private function electionInput(): array
    {
        return [
            'election_title'       => $_POST['election_title'] ?? '',
            'election_description' => $_POST['election_description'] ?? '',
            'election_type'        => $_POST['election_type'] ?? '',
            'academic_term_id'     => $_POST['academic_term_id'] ?? '',
            'start_datetime'       => $_POST['start_datetime'] ?? '',
            'end_datetime'         => $_POST['end_datetime'] ?? '',
        ];
    }

    private function labels(array $map): array
    {
        $out = [];
        foreach ($map as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function actionMeta(): void
    {
        $this->respond(true, 'OK', [
            'role'           => $this->role,
            'current_user'   => ['user_id' => $this->userId, 'name' => $this->elections->getUserName($this->userId)],
            'election_types' => ElectionModel::ELECTION_TYPES,
            'statuses'       => $this->labels(ElectionModel::STATUS_LABELS),
            'terms'          => $this->elections->getTerms(),
            'permissions'    => [
                'can_manage' => $this->isAdmin,
                'can_cancel' => $this->isSuper || !in_array('cancel', self::SUPERADMIN_ONLY, true),
            ],
            'limits'         => [
                'max_positions'  => ElectionModel::MAX_POSITIONS,
                'max_winners'    => ElectionModel::MAX_WINNERS,
                'max_text'       => CandidateModel::MAX_TEXT,
                'photo_bytes'    => $this->maxPhotoBytes(),
                'photo_label'    => $this->formatBytes($this->maxPhotoBytes()),
                'photo_types'    => array_keys(self::PHOTO_TYPES),
            ],
        ]);
    }

    private function actionList(): void
    {
        $filters = [
            'search'        => $_GET['search'] ?? '',
            'status'        => $_GET['status'] ?? '',
            'election_type' => $_GET['election_type'] ?? '',
            'term'          => $_GET['term'] ?? '',
            'sort'          => $_GET['sort'] ?? 'newest',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($_GET['per_page'] ?? 10)));
        $viewer  = $this->viewer();

        $result = $this->elections->listElections($filters, $viewer, $page, $perPage);
        $result['elections'] = array_map(fn(array $e): array => $this->publicRow($e), $result['elections']);

        $count = count($result['elections']);
        $result['from']  = $count ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
        $result['to']    = $count ? $result['from'] + $count - 1 : 0;
        $result['stats'] = $this->elections->getStats($viewer);

        $this->respond(true, 'OK', $result);
    }

    private function actionGet(): void
    {
        $e = $this->requireElection($this->intParam('id'));
        $id = (int) $e['election_id'];

        $data = [
            'election'     => $this->publicRow($e),
            'positions'    => $this->elections->getPositions($id),
            'candidates'   => $this->candidates->listCandidates($id, !$this->isAdmin, $this->userId),
            'my_candidacy' => $this->candidates->getOwnCandidacy($id, $this->userId),
            'capabilities' => $this->capabilities($e),
        ];
        if ($this->isAdmin) {
            $data['participation'] = $this->elections->getParticipation($id);
        }
        $this->respond(true, 'OK', $data);
    }

    /**
     * The ballot for an eligible voter (upcoming: read only; ongoing: can vote), or a preview for managers.
     * Nothing about previous choices exists to return.
     */
    private function actionBallot(): void
    {
        $e  = $this->requireElection($this->intParam('id'));
        $id = (int) $e['election_id'];
        $caps = $this->capabilities($e);

        if (!$caps['view_ballot'] && !$caps['preview']) {
            $this->respond(false, $e['is_voter'] ? 'The ballot is not available right now.' : 'You are not eligible to vote in this election.', [], $e['is_voter'] ? 409 : 403);
        }

        $this->respond(true, 'OK', [
            'election'  => $this->publicRow($e),
            'positions' => $this->ballots->getBallot($id),
            'can_vote'  => $caps['vote'],
            'has_voted' => $e['has_voted'],
            'preview'   => !$e['is_voter'],
        ]);
    }

    private function actionCandidates(): void
    {
        $e  = $this->requireElection($this->intParam('id'));
        $position = isset($_GET['position_id']) && ctype_digit((string) $_GET['position_id']) ? (int) $_GET['position_id'] : null;
        $status   = $this->isAdmin ? (string) ($_GET['status'] ?? '') : '';

        $this->respond(true, 'OK', [
            'candidates' => $this->candidates->listCandidates(
                (int) $e['election_id'], !$this->isAdmin, $this->userId, $position, $status !== '' ? $status : null
            ),
        ]);
    }

    private function actionVoters(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('id'));

        $filters = [
            'search'      => $_GET['search'] ?? '',
            'eligibility' => $_GET['eligibility'] ?? '',
            'voted'       => $_GET['voted'] ?? '',
        ];
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($_GET['per_page'] ?? 20)));

        $result = $this->elections->listVoters((int) $e['election_id'], $filters, $page, $perPage);
        $result['participation'] = $this->elections->getParticipation((int) $e['election_id']);
        $this->respond(true, 'OK', $result);
    }

    private function actionVoterSources(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('id'));
        $this->respond(true, 'OK', ['sources' => $this->elections->getVoterSources((int) $e['election_id'])]);
    }

    private function actionCandidateSources(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('id'));
        $this->respond(true, 'OK', ['sources' => $this->candidates->getSources((int) $e['election_id'])]);
    }

    /**
     * Results come only from the anonymous ballot tables.
     * Managers: once voting is closed. Everyone else: only after the results are published.
     * While voting is ongoing nobody gets tallies, whatever their role.
     */
    private function actionResults(): void
    {
        $e = $this->requireElection($this->intParam('id'));
        if (!$this->canViewResults($e)) {
            $this->respond(false, 'Results are not available yet.', [], 403);
        }

        $results = $this->ballots->getResults((int) $e['election_id']);
        if (!$this->isAdmin) {
            unset($results['summary']['integrity_ok'], $results['summary']['voted_flags']);
        }
        $this->respond(true, 'OK', [
            'election'  => $this->publicRow($e),
            'summary'   => $results['summary'],
            'positions' => $results['positions'],
        ]);
    }

    private function actionLogs(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('id'));
        $this->respond(true, 'OK', ['logs' => $this->elections->getLogs((int) $e['election_id'])]);
    }

    /** Streams a candidate photo after checking that the viewer may see this candidate. */
    private function actionPhoto(): void
    {
        $row = $this->candidates->getCandidateRow($this->intParam('id'));
        $election = $row ? $this->elections->getElection((int) $row['election_id'], $this->viewer()) : null;

        if (!$row || !$election || $row['photo_path'] === null) {
            $this->respond(false, 'Photo not found.', [], 404);
        }
        $visible = $this->isAdmin || $row['status'] === 'approved' || (int) $row['user_id'] === $this->userId;
        if (!$visible) {
            $this->respond(false, 'Photo not found.', [], 404);
        }

        $real = $this->resolveStoredPath((string) $row['photo_path']);
        if (!$real) {
            $this->respond(false, 'Photo not found.', [], 404);
        }
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));

        header('Content-Type: ' . (self::PHOTO_MIME_OUT[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($real));
        header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=300');
        readfile($real);
        exit;
    }

    /* ------------------------------------------------------------------
     * Election write actions
     * ---------------------------------------------------------------- */

    private function actionCreate(): void
    {
        $this->requireManager();
        [$clean, $errors] = ElectionModel::cleanElection($this->electionInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $id = $this->elections->createElection($clean, $this->userId);
        $this->respond(true, 'Election created as a draft.', ['election_id' => $id], 201);
    }

    private function actionUpdate(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));
        if (!$this->capabilities($e)['edit']) {
            $this->respond(false, 'A ' . $e['status'] . ' election cannot be edited.', [], 409);
        }

        [$clean, $errors] = ElectionModel::cleanElection($this->electionInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }
        $this->elections->updateElection((int) $e['election_id'], $clean, $this->userId);
        $this->respond(true, 'Election updated.');
    }

    /** publish, open, close, complete and cancel all land here; the model validates each step under a lock. */
    private function actionLifecycle(string $step): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));

        if (in_array($step, self::SUPERADMIN_ONLY, true) && !$this->isSuper) {
            $this->respond(false, 'Only a Super Admin can do this.', [], 403);
        }
        if ($step !== 'cancel' && $this->isRunning($e)) {
            $this->respond(false, 'You are a candidate in this election, so another administrator must do this.', [], 403);
        }

        $reason = null;
        if ($step === 'cancel') {
            $reason = trim(str_replace("\0", '', (string) ($_POST['reason'] ?? '')));
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
                $this->respond(false, 'Please give a reason (5 to 1000 characters) for cancelling.', [], 422, ['reason' => 'A reason is required.']);
            }
        }

        $status = $this->elections->transition((int) $e['election_id'], $step, $this->userId, $reason);
        $this->respond(true, self::LIFECYCLE_MESSAGES[$step], ['status' => $status]);
    }

    private function actionPublishResults(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));
        if ($this->isRunning($e)) {
            $this->respond(false, 'You are a candidate in this election, so another administrator must do this.', [], 403);
        }
        $this->elections->publishResults((int) $e['election_id'], $this->userId);
        $this->respond(true, 'Results published.');
    }

    /* ------------------------------------------------------------------
     * Positions
     * ---------------------------------------------------------------- */

    private function positionInput(): array
    {
        return [
            'position_title'       => $_POST['position_title'] ?? '',
            'position_description' => $_POST['position_description'] ?? '',
            'max_winners'          => $_POST['max_winners'] ?? '1',
            'max_votes_per_voter'  => $_POST['max_votes_per_voter'] ?? '1',
            'allow_abstain'        => $_POST['allow_abstain'] ?? '',
        ];
    }

    private function assertPositionsEditable(array $e): void
    {
        if (!$this->capabilities($e)['edit_positions']) {
            $this->respond(false, 'Positions can only be changed while the election is a draft.', [], 409);
        }
    }

    private function actionPositionSave(bool $update): void
    {
        $this->requireManager();

        if ($update) {
            $p = $this->elections->getPositionRow($this->intParam('position_id', true));
            if (!$p) {
                $this->respond(false, 'Position not found.', [], 404);
            }
            $e = $this->requireElection((int) $p['election_id']);
        } else {
            $e = $this->requireElection($this->intParam('election_id', true));
        }
        $this->assertPositionsEditable($e);

        [$clean, $errors] = ElectionModel::cleanPosition($this->positionInput());
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        if ($update) {
            $this->elections->updatePosition((int) $p['position_id'], $clean, $this->userId);
        } else {
            $this->elections->addPosition((int) $e['election_id'], $clean, $this->userId);
        }
        $this->respond(true, $update ? 'Position updated.' : 'Position added.', [
            'positions' => $this->elections->getPositions((int) $e['election_id']),
        ], $update ? 200 : 201);
    }

    private function actionPositionRemove(): void
    {
        $this->requireManager();
        $p = $this->elections->getPositionRow($this->intParam('position_id', true));
        if (!$p) {
            $this->respond(false, 'Position not found.', [], 404);
        }
        $e = $this->requireElection((int) $p['election_id']);
        $this->assertPositionsEditable($e);

        $this->elections->removePosition((int) $p['position_id'], $this->userId);
        $this->respond(true, 'Position removed.', ['positions' => $this->elections->getPositions((int) $e['election_id'])]);
    }

    private function actionPositionsReorder(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));
        $this->assertPositionsEditable($e);

        $order = $this->jsonField('order', 'Position order');
        foreach ($order as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                $this->respond(false, 'Position order is not valid.', [], 422);
            }
        }
        $this->elections->reorderPositions((int) $e['election_id'], array_values($order), $this->userId);
        $this->respond(true, 'Position order saved.', ['positions' => $this->elections->getPositions((int) $e['election_id'])]);
    }

    /* ------------------------------------------------------------------
     * Candidates
     * ---------------------------------------------------------------- */

    private function profileInput(): array
    {
        return [
            'platform_statement' => $_POST['platform_statement'] ?? '',
            'biography'          => $_POST['biography'] ?? '',
        ];
    }

    private function actionCandidateAdd(): void
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));
        if (!$this->capabilities($e)['manage_candidates']) {
            $this->respond(false, 'Candidates can only be added while the election is a draft.', [], 409);
        }

        [$clean, $errors] = CandidateModel::cleanProfile($this->profileInput());
        $positionId = $this->intParam('position_id', true);
        $userId     = $this->intParam('user_id', true);
        if ($positionId <= 0) {
            $errors['position_id'] = 'Choose a position.';
        }
        if ($userId <= 0) {
            $errors['user_id'] = 'Choose a candidate.';
        }
        $photo = $this->collectPhoto($errors);
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $stored = $photo ? $this->storePhoto($photo) : null;
        try {
            $id = $this->candidates->addCandidate((int) $e['election_id'], $positionId, $userId, $clean, $stored ? $stored['path'] : null, $this->userId);
        } catch (Throwable $ex) {
            $this->discardPhoto($stored ? $stored['path'] : null);
            throw $ex;
        }
        $this->respond(true, 'Candidate added for review.', ['candidate_id' => $id], 201);
    }

    /** A manager or the candidate themselves, while the election is draft or upcoming. */
    private function actionCandidateUpdate(): void
    {
        $row = $this->candidates->getCandidateRow($this->intParam('candidate_id', true));
        $e   = $row ? $this->elections->getElection((int) $row['election_id'], $this->viewer()) : null;
        if (!$row || !$e) {
            $this->respond(false, 'Candidate not found.', [], 404);
        }
        $own = (int) $row['user_id'] === $this->userId;
        if (!$this->isAdmin && !$own) {
            $this->respond(false, 'You do not have permission to edit this candidate.', [], 403);
        }
        if (!in_array($e['status'], ['draft', 'upcoming'], true)) {
            $this->respond(false, 'Candidate details are locked once voting begins.', [], 409);
        }

        [$clean, $errors] = CandidateModel::cleanProfile($this->profileInput());
        $photo = $this->collectPhoto($errors);
        if ($errors) {
            $this->respond(false, 'Please correct the highlighted fields.', [], 422, $errors);
        }

        $stored = $photo ? $this->storePhoto($photo) : null;
        try {
            $old = $this->candidates->updateProfile((int) $row['candidate_id'], $clean, $stored ? $stored['path'] : null, $this->userId);
        } catch (Throwable $ex) {
            $this->discardPhoto($stored ? $stored['path'] : null);
            throw $ex;
        }
        $this->discardPhoto($old);
        $this->respond(true, 'Candidate profile updated.');
    }

    private function actionCandidateReview(): void
    {
        $this->requireManager();
        $row = $this->candidates->getCandidateRow($this->intParam('candidate_id', true));
        $e   = $row ? $this->elections->getElection((int) $row['election_id'], $this->viewer()) : null;
        if (!$row || !$e) {
            $this->respond(false, 'Candidate not found.', [], 404);
        }
        if (!$this->capabilities($e)['manage_candidates']) {
            $this->respond(false, 'Applications can only be reviewed while the election is a draft.', [], 409);
        }

        $decision = (string) ($_POST['decision'] ?? '');
        $reason   = trim(str_replace("\0", '', (string) ($_POST['reason'] ?? '')));
        if (mb_strlen($reason) > 1000) {
            $this->respond(false, 'The reason must be 1000 characters or fewer.', [], 422, ['reason' => 'Too long.']);
        }

        $this->candidates->review((int) $row['candidate_id'], $decision, $reason, $this->userId);
        $this->respond(true, $decision === 'approve' ? 'Candidate approved.' : 'Candidate rejected.');
    }

    private function actionCandidateWithdraw(): void
    {
        $this->requireManager();
        $row = $this->candidates->getCandidateRow($this->intParam('candidate_id', true));
        $e   = $row ? $this->elections->getElection((int) $row['election_id'], $this->viewer()) : null;
        if (!$row || !$e) {
            $this->respond(false, 'Candidate not found.', [], 404);
        }
        $this->candidates->withdraw((int) $row['candidate_id'], $this->userId);
        $this->respond(true, 'Candidate withdrawn.');
    }

    /* ------------------------------------------------------------------
     * Voter eligibility
     * ---------------------------------------------------------------- */

    private function votersEditableElection(): array
    {
        $this->requireManager();
        $e = $this->requireElection($this->intParam('election_id', true));
        if (!$this->capabilities($e)['edit_voters']) {
            $this->respond(false, 'Voter eligibility can only be changed while the election is a draft.', [], 409);
        }
        return $e;
    }

    private function actionVotersImport(): void
    {
        $e = $this->votersEditableElection();
        $added = $this->elections->importVoters((int) $e['election_id'], $this->userId);
        $this->respond(true, $added === 1 ? '1 voter added.' : $added . ' voters added.', ['added' => $added]);
    }

    private function actionVoterAdd(): void
    {
        $e = $this->votersEditableElection();
        $userId = $this->intParam('user_id', true);
        if ($userId <= 0) {
            $this->respond(false, 'Choose a voter.', [], 422, ['user_id' => 'Choose a voter.']);
        }
        $this->elections->addVoter((int) $e['election_id'], $userId, $this->userId);
        $this->respond(true, 'Voter added.', [], 201);
    }

    private function actionVoterStatus(): void
    {
        $this->requireManager();
        $this->elections->setVoterStatus($this->intParam('voter_id', true), (string) ($_POST['status'] ?? ''), $this->userId);
        $this->respond(true, 'Eligibility updated.');
    }

    private function actionVoterRemove(): void
    {
        $this->requireManager();
        $this->elections->removeVoter($this->intParam('voter_id', true), $this->userId);
        $this->respond(true, 'Voter removed.');
    }

    /* ------------------------------------------------------------------
     * Ballot submission
     * ---------------------------------------------------------------- */

    /**
     * selections = JSON object {"<position_id>": [<candidate_id>, ...]}; an empty list abstains.
     * The reply says only that the ballot was recorded: no choices, no ballot reference.
     */
    private function actionSubmitBallot(): void
    {
        $e = $this->requireElection($this->intParam('election_id', true));

        // Friendly checks; the model repeats every one of them under locks.
        if (!$e['is_voter']) {
            $this->respond(false, 'You are not eligible to vote in this election.', [], 403);
        }
        if ($e['has_voted']) {
            $this->respond(false, 'You have already voted in this election.', [], 409);
        }
        if (!$e['voting_open']) {
            $this->respond(false, 'Voting is not open for this election.', [], 409);
        }

        $selections = $this->jsonField('selections', 'Ballot');
        $this->ballots->submitBallot((int) $e['election_id'], $this->userId, $selections);

        $this->respond(true, 'Your ballot has been recorded. Thank you for voting.', ['submitted' => true], 201);
    }

    /* ------------------------------------------------------------------
     * Candidate photo handling
     * ---------------------------------------------------------------- */

    private function iniBytes(string $key): int
    {
        $v    = trim((string) ini_get($key));
        $unit = strtolower(substr($v, -1));
        $n    = (int) $v;
        switch ($unit) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return $n;
    }

    private function maxPhotoBytes(): int
    {
        $max = defined('ELECTION_MAX_PHOTO_SIZE') ? (int) ELECTION_MAX_PHOTO_SIZE : self::DEFAULT_PHOTO_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $limit = $this->iniBytes($key);
            if ($limit > 0) {
                $max = min($max, $limit);
            }
        }
        return $max;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
        }
        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Validates $_FILES['photo'] (optional). Checks size, extension, MIME type from the file content and
     * that it is a real image. Problems go to $errors['photo'].
     * @return array|null tmp, extension
     */
    private function collectPhoto(array &$errors): ?array
    {
        $f = $_FILES['photo'] ?? null;
        if (!$f || is_array($f['name']) || (int) $f['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $limit = $this->formatBytes($this->maxPhotoBytes());
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
            $errors['photo'] = 'The photo is too large (' . $limit . ' maximum).';
            return null;
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            $errors['photo'] = 'The upload failed. Please try again.';
            return null;
        }
        if ($f['size'] <= 0 || $f['size'] > $this->maxPhotoBytes()) {
            $errors['photo'] = 'The photo must not be empty or larger than ' . $limit . '.';
            return null;
        }

        $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
        if (!isset(self::PHOTO_TYPES[$ext])) {
            $errors['photo'] = 'Unsupported photo type. Use a JPG or PNG image.';
            return null;
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!in_array($mime, self::PHOTO_TYPES[$ext], true)) {
            $errors['photo'] = 'The file content does not match its extension.';
            return null;
        }
        if (@getimagesize($f['tmp_name']) === false) {
            $errors['photo'] = 'The image is damaged or not a real image.';
            return null;
        }

        return ['tmp' => $f['tmp_name'], 'extension' => $ext];
    }

    /** Absolute storage folder; created (and locked down) on first use. */
    private function storageBase(): ?string
    {
        $dir = defined('ELECTION_STORAGE_PATH') ? (string) ELECTION_STORAGE_PATH : $this->rootDir . '/uploads/elections/candidates';

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        // Deny direct web access, even if the folder ends up inside the web root.
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            );
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }

        $real = realpath($dir);
        return $real ?: null;
    }

    /**
     * Moves the upload into storage under a random name (never the client's filename).
     * @return array [path] where path is relative to the storage folder
     */
    private function storePhoto(array $photo): array
    {
        $base = $this->storageBase();
        if (!$base) {
            $this->respond(false, 'The photo could not be stored.', [], 500);
        }
        $sub = date('Y') . '/' . date('m');
        $abs = $base . '/' . $sub;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            $this->respond(false, 'The photo could not be stored.', [], 500);
        }

        $name = bin2hex(random_bytes(16)) . '.' . $photo['extension'];
        if (!move_uploaded_file($photo['tmp'], $abs . '/' . $name)) {
            $this->respond(false, 'The photo could not be stored.', [], 500);
        }
        return ['path' => $sub . '/' . $name];
    }

    private function discardPhoto(?string $relative): void
    {
        if ($relative === null || $relative === '') {
            return;
        }
        $real = $this->resolveStoredPath($relative);
        if ($real) {
            @unlink($real);
        }
    }

    /** Resolves a stored relative path to a real file, only if it sits inside the storage folder. */
    private function resolveStoredPath(string $relative): ?string
    {
        $base = $this->storageBase();
        if (!$base) {
            return null;
        }
        $real = realpath($base . '/' . ltrim($relative, '/\\'));
        if (!$real || !is_file($real) || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $real;
    }
}

/* Run only when this file is requested directly (not when included by another script). */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $database = new Database();
    (new ElectionController($database->getConnection()))->handle();
}