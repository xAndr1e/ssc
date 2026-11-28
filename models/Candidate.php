<?php
/**
 * CandidateModel
 *
 * Candidate records for the SSC Election module.
 *
 * Who may run: active users whose officer position is in ElectionModel::CANDIDATE_POSITION_IDS
 * (Senator, Governor). Names are never copied: they are read from the existing officer/student records.
 *
 * Rules
 *   - Administrators add candidates (status pending) and approve or reject them, only while the election is draft.
 *   - Nobody may review their own candidacy.
 *   - A person can run once per election (database unique key).
 *   - Profile text and photo can change while the election is draft or upcoming; they lock when voting begins.
 *   - Withdrawal is possible while the election is draft or upcoming. Once voting has started it is refused,
 *     because removing a candidate would change an election that already has ballots.
 *   - Only approved candidates appear on ballots.
 */

require_once __DIR__ . '/Election.php';

class CandidateModel
{
    public const MAX_TEXT = 3000;

    private PDO $db;
    private ElectionModel $elections;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->elections = new ElectionModel($db);
    }

    private function transaction(callable $work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return array [clean, errors] */
    public static function cleanProfile(array $in): array
    {
        $errors = [];

        $platform = trim(str_replace("\0", '', (string) ($in['platform_statement'] ?? '')));
        if (mb_strlen($platform) < 10) {
            $errors['platform_statement'] = 'Please write a platform statement of at least 10 characters.';
        } elseif (mb_strlen($platform) > self::MAX_TEXT) {
            $errors['platform_statement'] = 'Platform must be ' . self::MAX_TEXT . ' characters or fewer.';
        }

        $bio = trim(str_replace("\0", '', (string) ($in['biography'] ?? '')));
        if (mb_strlen($bio) > self::MAX_TEXT) {
            $errors['biography'] = 'Credentials must be ' . self::MAX_TEXT . ' characters or fewer.';
        }

        return [[
            'platform_statement' => $platform,
            'biography'          => $bio === '' ? null : $bio,
        ], $errors];
    }

    private function select(): string
    {
        return "c.candidate_id, c.election_id, c.position_id, c.user_id, c.platform_statement, c.biography,
                (c.photo_path IS NOT NULL) AS has_photo, c.status, c.rejection_reason, c.reviewed_at,
                c.created_at, c.updated_at, pos.position_title,
                " . ElectionModel::nameExpr('cn') . " AS name,
                sp_cn.position_name AS officer_position,
                " . ElectionModel::nameExpr('rv') . " AS reviewer_name";
    }

    private function joins(): string
    {
        return "FROM ssc_election_candidates c
                JOIN ssc_election_positions pos ON pos.position_id = c.position_id
                " . ElectionModel::nameJoins('cn', 'c.user_id') . ElectionModel::positionJoin('cn')
                  . ElectionModel::nameJoins('rv', 'c.reviewed_by');
    }

    private function shape(array $c): array
    {
        $c['candidate_id'] = (int) $c['candidate_id'];
        $c['election_id']  = (int) $c['election_id'];
        $c['position_id']  = (int) $c['position_id'];
        $c['user_id']      = (int) $c['user_id'];
        $c['has_photo']    = (bool) $c['has_photo'];
        return $c;
    }

    /**
     * Candidates of one election. $approvedOnly limits the list to approved candidates (plus the viewer's
     * own record, $ownUserId). The stored photo path is never returned.
     */
    public function listCandidates(int $electionId, bool $approvedOnly, ?int $ownUserId = null, ?int $positionId = null, ?string $status = null): array
    {
        $params = [':e' => $electionId];
        $where  = 'c.election_id = :e';

        if ($approvedOnly) {
            $where .= " AND (c.status = 'approved'" . ($ownUserId !== null ? ' OR c.user_id = :own' : '') . ')';
            if ($ownUserId !== null) {
                $params[':own'] = $ownUserId;
            }
        }
        if ($positionId !== null) {
            $where .= ' AND c.position_id = :pos';
            $params[':pos'] = $positionId;
        }
        if ($status !== null && in_array($status, ['pending', 'approved', 'rejected', 'withdrawn'], true)) {
            $where .= ' AND c.status = :status';
            $params[':status'] = $status;
        }

        $stmt = $this->db->prepare(
            "SELECT " . $this->select() . " " . $this->joins() . "
             WHERE $where
             ORDER BY pos.display_order ASC, pos.position_id ASC, name ASC, c.candidate_id ASC"
        );
        $stmt->execute($params);
        return array_map([$this, 'shape'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getCandidate(int $candidateId): ?array
    {
        $stmt = $this->db->prepare("SELECT " . $this->select() . " " . $this->joins() . " WHERE c.candidate_id = :id");
        $stmt->execute([':id' => $candidateId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->shape($row) : null;
    }

    /** Internal row including the stored photo path. For the controller's file handling only. */
    public function getCandidateRow(int $candidateId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM ssc_election_candidates WHERE candidate_id = :id");
        $stmt->execute([':id' => $candidateId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The viewer's own candidate record in an election, or null. */
    public function getOwnCandidacy(int $electionId, int $userId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT " . $this->select() . " " . $this->joins() . " WHERE c.election_id = :e AND c.user_id = :u"
        );
        $stmt->execute([':e' => $electionId, ':u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->shape($row) : null;
    }

    /** Active users in a candidate position (Senator, Governor) who are not yet candidates in this election. */
    public function getSources(int $electionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT au.user_id, " . ElectionModel::nameExpr('s') . " AS name, sp_s.position_name AS position_name
             FROM ssc_users au "
            . ElectionModel::nameJoins('s', 'au.user_id') . ElectionModel::positionJoin('s') . "
             WHERE au.status = 'active' AND o_s.position_id IN (" . ElectionModel::idList(ElectionModel::CANDIDATE_POSITION_IDS) . ")
               AND NOT EXISTS (SELECT 1 FROM ssc_election_candidates c
                               WHERE c.election_id = :e AND c.user_id = au.user_id)
             ORDER BY name ASC"
        );
        $stmt->execute([':e' => $electionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function isSource(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_users au JOIN ssc_officers o ON o.officer_id = au.officer_id
             WHERE au.user_id = :u AND au.status = 'active'
               AND o.position_id IN (" . ElectionModel::idList(ElectionModel::CANDIDATE_POSITION_IDS) . ")"
        );
        $stmt->execute([':u' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    /** "Name (Position)" for log text. Names are fine in logs; ballot information never is. */
    private function label(int $candidateId): string
    {
        $c = $this->getCandidate($candidateId);
        return $c ? $c['name'] . ' for ' . $c['position_title'] : 'candidate #' . $candidateId;
    }

    /**
     * Adds a candidate as pending.
     * @param array       $profile output of cleanProfile()
     * @param string|null $photoPath relative path of an already stored photo
     * @return int candidate_id
     */
    public function addCandidate(int $electionId, int $positionId, int $userId, array $profile, ?string $photoPath, int $actorId): int
    {
        return $this->transaction(function () use ($electionId, $positionId, $userId, $profile, $photoPath, $actorId): int {
            $e = $this->elections->lockElection($electionId);
            if ($e['status'] !== 'draft') {
                throw new ElectionException('Candidates can only be added while the election is a draft.', 409);
            }

            $pos = $this->elections->getPositionRow($positionId);
            if (!$pos || (int) $pos['election_id'] !== $electionId) {
                throw new ElectionException('Choose a position of this election.', 422, ['position_id' => 'Choose a position.']);
            }
            if (!$this->isSource($userId)) {
                throw new ElectionException('That person is not in a position that may run.', 422, ['user_id' => 'Choose a Senator or Governor.']);
            }

            try {
                $this->db->prepare(
                    "INSERT INTO ssc_election_candidates
                        (election_id, position_id, user_id, platform_statement, biography, photo_path, status)
                     VALUES (:e, :p, :u, :platform, :bio, :photo, 'pending')"
                )->execute([
                    ':e'        => $electionId,
                    ':p'        => $positionId,
                    ':u'        => $userId,
                    ':platform' => $profile['platform_statement'],
                    ':bio'      => $profile['biography'],
                    ':photo'    => $photoPath,
                ]);
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    throw new ElectionException('That person is already a candidate in this election.', 409, ['user_id' => 'Already a candidate.']);
                }
                throw $ex;
            }

            $id = (int) $this->db->lastInsertId();
            $this->elections->log($electionId, $actorId, 'candidate_submitted', 'Candidate submitted: ' . $this->label($id) . '.');
            return $id;
        });
    }

    /**
     * Changes the platform, credentials and (optionally) photo while the election is draft or upcoming.
     * @return string|null the previous photo path when a new photo replaced it (the caller deletes the file)
     */
    public function updateProfile(int $candidateId, array $profile, ?string $newPhotoPath, int $actorId): ?string
    {
        return $this->transaction(function () use ($candidateId, $profile, $newPhotoPath, $actorId): ?string {
            $c = $this->getCandidateRow($candidateId);
            if (!$c) {
                throw new ElectionException('Candidate not found.', 404);
            }
            $e = $this->elections->lockElection((int) $c['election_id']);
            if (!in_array($e['status'], ['draft', 'upcoming'], true)) {
                throw new ElectionException('Candidate details are locked once voting begins.', 409);
            }
            if (!in_array($c['status'], ['pending', 'approved'], true)) {
                throw new ElectionException('A ' . $c['status'] . ' candidate cannot be edited.', 409);
            }

            $sets   = 'platform_statement = :platform, biography = :bio';
            $params = [':platform' => $profile['platform_statement'], ':bio' => $profile['biography'], ':id' => $candidateId];
            if ($newPhotoPath !== null) {
                $sets .= ', photo_path = :photo';
                $params[':photo'] = $newPhotoPath;
            }
            $this->db->prepare("UPDATE ssc_election_candidates SET $sets WHERE candidate_id = :id")->execute($params);

            $this->elections->log((int) $c['election_id'], $actorId, 'candidate_updated', 'Candidate profile updated: ' . $this->label($candidateId) . '.');
            return $newPhotoPath !== null ? ($c['photo_path'] ?? null) : null;
        });
    }

    /**
     * Approves or rejects a candidate while the election is a draft.
     * @param string $decision 'approve' or 'reject'
     * @return int election_id
     */
    public function review(int $candidateId, string $decision, ?string $reason, int $actorId): int
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new ElectionException('Choose approve or reject.', 422);
        }
        if ($decision === 'reject' && mb_strlen(trim((string) $reason)) < 5) {
            throw new ElectionException('Please give a reason of at least 5 characters.', 422, ['reason' => 'A reason is required.']);
        }

        return $this->transaction(function () use ($candidateId, $decision, $reason, $actorId): int {
            $c = $this->getCandidateRow($candidateId);
            if (!$c) {
                throw new ElectionException('Candidate not found.', 404);
            }
            $electionId = (int) $c['election_id'];
            $e = $this->elections->lockElection($electionId);
            if ($e['status'] !== 'draft') {
                throw new ElectionException('Applications can only be reviewed while the election is a draft.', 409);
            }
            if ((int) $c['user_id'] === $actorId) {
                throw new ElectionException('You cannot review your own candidacy.', 403);
            }
            if ($c['status'] === 'withdrawn') {
                throw new ElectionException('A withdrawn candidate cannot be reviewed.', 409);
            }

            $status = $decision === 'approve' ? 'approved' : 'rejected';
            $this->db->prepare(
                "UPDATE ssc_election_candidates
                 SET status = :s, rejection_reason = :r, reviewed_by = :by, reviewed_at = NOW()
                 WHERE candidate_id = :id"
            )->execute([
                ':s'  => $status,
                ':r'  => $decision === 'reject' ? trim((string) $reason) : null,
                ':by' => $actorId,
                ':id' => $candidateId,
            ]);

            $this->elections->log($electionId, $actorId, 'candidate_' . $status, 'Candidate ' . $status . ': ' . $this->label($candidateId) . '.');
            return $electionId;
        });
    }

    /** @return int election_id */
    public function withdraw(int $candidateId, int $actorId): int
    {
        return $this->transaction(function () use ($candidateId, $actorId): int {
            $c = $this->getCandidateRow($candidateId);
            if (!$c) {
                throw new ElectionException('Candidate not found.', 404);
            }
            $electionId = (int) $c['election_id'];
            $e = $this->elections->lockElection($electionId);
            if (!in_array($e['status'], ['draft', 'upcoming'], true)) {
                throw new ElectionException('A candidate cannot be withdrawn once voting has started. Cancel the election instead if needed.', 409);
            }
            if ($c['status'] === 'withdrawn') {
                throw new ElectionException('This candidate is already withdrawn.', 409);
            }

            $this->db->prepare("UPDATE ssc_election_candidates SET status = 'withdrawn' WHERE candidate_id = :id")
                ->execute([':id' => $candidateId]);
            $this->elections->log($electionId, $actorId, 'candidate_withdrawn', 'Candidate withdrawn: ' . $this->label($candidateId) . '.');
            return $electionId;
        });
    }
}