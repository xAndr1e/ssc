<?php
/**
 * BallotModel
 *
 * Ballot configuration, ballot submission and vote counting for the SSC Election module.
 *
 * Ballot secrecy (read this before changing anything here)
 *   - A ballot and its votes never contain a user id or voter id, and there is no foreign key between
 *     ssc_election_voters and ssc_election_ballots.
 *   - submitBallot() records WHO voted only as has_voted = 1 / voted_at (day precision) on the voter row.
 *   - ballot and vote timestamps are written at DAY precision (CURDATE()), so they cannot be lined up with
 *     the voter's voted_at or with request times.
 *   - The ballot reference is a random value and is never returned to anyone.
 *   - Nothing here logs selections. Exceptions carry no selections. Do not add logging of $selections.
 *   - Practical limit: someone with direct database, binary log or backup access could still try to
 *     correlate records. This is a privacy-conscious design, not an end-to-end verifiable one.
 *
 * Submission steps (all in ONE transaction; any failure rolls everything back)
 *   1. election row locked in shared mode (a close or cancel waits for in-flight ballots)
 *   2. election must be ongoing AND inside its voting window
 *   3. the voter's row is locked (FOR UPDATE): must be eligible and must not have voted
 *   4. every position needs an explicit choice (candidates, or an empty list to abstain where allowed)
 *   5. each candidate must be approved, belong to that position and election, not repeated, within the limit
 *   6. anonymous ballot + votes inserted, then the voter row is marked as voted
 */

require_once __DIR__ . '/Election.php';
require_once __DIR__ . '/Candidate.php';

class BallotModel
{
    private PDO $db;
    private CandidateModel $candidates;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->candidates = new CandidateModel($db);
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

    /* ------------------------------------------------------------------
     * Ballot configuration (what a voter sees)
     * ---------------------------------------------------------------- */

    /** Positions with their approved candidates, in display order. */
    public function getBallot(int $electionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT position_id, position_title, position_description, max_winners, max_votes_per_voter, allow_abstain
             FROM ssc_election_positions WHERE election_id = :e ORDER BY display_order ASC, position_id ASC"
        );
        $stmt->execute([':e' => $electionId]);
        $positions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byPosition = [];
        foreach ($this->candidates->listCandidates($electionId, true, null) as $c) {
            $byPosition[$c['position_id']][] = [
                'candidate_id'       => $c['candidate_id'],
                'name'               => $c['name'],
                'officer_position'   => $c['officer_position'],
                'platform_statement' => $c['platform_statement'],
                'biography'          => $c['biography'],
                'has_photo'          => $c['has_photo'],
            ];
        }

        foreach ($positions as &$p) {
            $p['position_id']         = (int) $p['position_id'];
            $p['max_winners']         = (int) $p['max_winners'];
            $p['max_votes_per_voter'] = (int) $p['max_votes_per_voter'];
            $p['allow_abstain']       = (bool) $p['allow_abstain'];
            $p['candidates']          = $byPosition[$p['position_id']] ?? [];
        }
        unset($p);
        return $positions;
    }

    /* ------------------------------------------------------------------
     * Submission
     * ---------------------------------------------------------------- */

    /**
     * Normalises the browser's selections to [position_id => [candidate_id, ...]] or fails with 422.
     * @param array $raw decoded JSON object
     */
    private function normalize(array $raw): array
    {
        $clean = [];
        foreach ($raw as $positionId => $picks) {
            if (!ctype_digit((string) $positionId) || !is_array($picks)) {
                throw new ElectionException('Your ballot is not valid. Please reload and try again.', 422);
            }
            $ids = [];
            foreach ($picks as $candidateId) {
                if (!is_int($candidateId) && !(is_string($candidateId) && ctype_digit($candidateId))) {
                    throw new ElectionException('Your ballot is not valid. Please reload and try again.', 422);
                }
                $ids[] = (int) $candidateId;
            }
            $clean[(int) $positionId] = $ids;
        }
        return $clean;
    }

    /**
     * Records one anonymous ballot for the signed-in voter. Returns nothing: the voter is never given
     * their ballot reference or a copy of their choices.
     * @param array $selections [position_id => [candidate_id, ...]]; an empty list means "abstain"
     */
    public function submitBallot(int $electionId, int $userId, array $selections): void
    {
        $selections = $this->normalize($selections);

        $this->transaction(function () use ($electionId, $userId, $selections): void {
            // 1-2. Election state, held in shared mode until this ballot is committed.
            $stmt = $this->db->prepare(
                "SELECT e.election_id, e.status,
                        (e.status = 'ongoing' AND e.start_datetime <= NOW() AND e.end_datetime >= NOW()) AS voting_open
                 FROM ssc_elections e WHERE e.election_id = :id LOCK IN SHARE MODE"
            );
            $stmt->execute([':id' => $electionId]);
            $e = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$e) {
                throw new ElectionException('Election not found.', 404);
            }
            if (!(int) $e['voting_open']) {
                throw new ElectionException('Voting is not open for this election.', 409);
            }

            // 3. The voter's row, locked: this is what makes "one ballot per voter" safe under concurrency.
            $stmt = $this->db->prepare(
                "SELECT voter_id, eligibility_status, has_voted FROM ssc_election_voters
                 WHERE election_id = :e AND user_id = :u FOR UPDATE"
            );
            $stmt->execute([':e' => $electionId, ':u' => $userId]);
            $voter = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$voter || $voter['eligibility_status'] !== 'eligible') {
                throw new ElectionException('You are not eligible to vote in this election.', 403);
            }
            if ((int) $voter['has_voted'] === 1) {
                throw new ElectionException('You have already voted in this election.', 409);
            }

            // 4-5. Validate every selection against the database, never against the browser.
            $stmt = $this->db->prepare(
                "SELECT position_id, max_votes_per_voter, allow_abstain FROM ssc_election_positions WHERE election_id = :e"
            );
            $stmt->execute([':e' => $electionId]);
            $positions = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $positions[(int) $p['position_id']] = $p;
            }

            $stmt = $this->db->prepare(
                "SELECT candidate_id, position_id FROM ssc_election_candidates WHERE election_id = :e AND status = 'approved'"
            );
            $stmt->execute([':e' => $electionId]);
            $approved = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $approved[(int) $c['candidate_id']] = (int) $c['position_id'];
            }

            if (array_diff(array_keys($selections), array_keys($positions))) {
                throw new ElectionException('Your ballot does not match this election. Please reload and try again.', 422);
            }

            $errors = [];
            foreach ($positions as $positionId => $p) {
                $key = 'p_' . $positionId;
                if (!array_key_exists($positionId, $selections)) {
                    $errors[$key] = 'Choose a candidate or abstain.';
                    continue;
                }
                $picks = $selections[$positionId];
                if (count($picks) !== count(array_unique($picks))) {
                    $errors[$key] = 'The same candidate was selected twice.';
                } elseif (count($picks) > (int) $p['max_votes_per_voter']) {
                    $errors[$key] = 'You can choose at most ' . (int) $p['max_votes_per_voter'] . '.';
                } elseif (!$picks && !(int) $p['allow_abstain']) {
                    $errors[$key] = 'Abstaining is not allowed for this position.';
                } else {
                    foreach ($picks as $candidateId) {
                        if (!isset($approved[$candidateId]) || $approved[$candidateId] !== $positionId) {
                            $errors[$key] = 'One of the choices is not a valid candidate for this position.';
                            break;
                        }
                    }
                }
            }
            if ($errors) {
                throw new ElectionException('Please check your ballot.', 422, $errors);
            }

            // 6. Anonymous ballot and votes (day-precision timestamps, random reference, no user id).
            $this->db->prepare(
                "INSERT INTO ssc_election_ballots (election_id, ballot_reference, submitted_at)
                 VALUES (:e, :ref, CURDATE())"
            )->execute([':e' => $electionId, ':ref' => bin2hex(random_bytes(16))]);
            $ballotId = (int) $this->db->lastInsertId();

            $insert = $this->db->prepare(
                "INSERT INTO ssc_election_votes (ballot_id, election_id, position_id, candidate_id, created_at)
                 VALUES (:b, :e, :p, :c, CURDATE())"
            );
            foreach ($selections as $positionId => $picks) {
                foreach ($picks as $candidateId) {
                    $insert->execute([':b' => $ballotId, ':e' => $electionId, ':p' => $positionId, ':c' => $candidateId]);
                }
            }

            // Only participation is recorded against the voter, at day precision.
            $this->db->prepare("UPDATE ssc_election_voters SET has_voted = 1, voted_at = CURDATE() WHERE voter_id = :id")
                ->execute([':id' => (int) $voter['voter_id']]);
        });
    }

    /* ------------------------------------------------------------------
     * Counting and results (aggregate only)
     * ---------------------------------------------------------------- */

    /**
     * Totals, per-position tallies and winners from the anonymous ballot tables.
     * The controller decides who may call this and when (closed or completed, or published).
     * Ties are flagged, never decided automatically.
     */
    public function getResults(int $electionId): array
    {
        $count = function (string $sql, array $params): int {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        };

        $eligible = $count("SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :e AND eligibility_status = 'eligible'", [':e' => $electionId]);
        $voted    = $count("SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :e AND has_voted = 1", [':e' => $electionId]);
        $ballots  = $count("SELECT COUNT(*) FROM ssc_election_ballots WHERE election_id = :e", [':e' => $electionId]);

        $stmt = $this->db->prepare(
            "SELECT candidate_id, COUNT(*) AS votes FROM ssc_election_votes WHERE election_id = :e GROUP BY candidate_id"
        );
        $stmt->execute([':e' => $electionId]);
        $votesByCandidate = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $votesByCandidate[(int) $r['candidate_id']] = (int) $r['votes'];
        }

        // How many ballots chose at least one candidate for each position (the rest abstained).
        $stmt = $this->db->prepare(
            "SELECT position_id, COUNT(DISTINCT ballot_id) AS voters FROM ssc_election_votes WHERE election_id = :e GROUP BY position_id"
        );
        $stmt->execute([':e' => $electionId]);
        $participating = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $participating[(int) $r['position_id']] = (int) $r['voters'];
        }

        $stmt = $this->db->prepare(
            "SELECT position_id, position_title, max_winners, max_votes_per_voter
             FROM ssc_election_positions WHERE election_id = :e ORDER BY display_order ASC, position_id ASC"
        );
        $stmt->execute([':e' => $electionId]);
        $positions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byPosition = [];
        foreach ($this->candidates->listCandidates($electionId, true, null) as $c) {
            $byPosition[$c['position_id']][] = $c;
        }

        $out = [];
        foreach ($positions as $p) {
            $positionId = (int) $p['position_id'];
            $rows = [];
            $totalVotes = 0;
            foreach ($byPosition[$positionId] ?? [] as $c) {
                $v = $votesByCandidate[$c['candidate_id']] ?? 0;
                $totalVotes += $v;
                $rows[] = [
                    'candidate_id'     => $c['candidate_id'],
                    'name'             => $c['name'],
                    'officer_position' => $c['officer_position'],
                    'has_photo'        => $c['has_photo'],
                    'votes'            => $v,
                    'percent'          => 0.0,
                    'result'           => '',
                ];
            }

            usort($rows, static function (array $a, array $b): int {
                return [$b['votes'], $a['name']] <=> [$a['votes'], $b['name']];
            });

            // Fill the winner slots group by group; a group that does not fit is a tie, not a win.
            $remaining = (int) $p['max_winners'];
            $tie = false;
            $i = 0;
            $n = count($rows);
            while ($i < $n && $remaining > 0 && $rows[$i]['votes'] > 0) {
                $j = $i;
                while ($j < $n && $rows[$j]['votes'] === $rows[$i]['votes']) {
                    $j++;
                }
                $size = $j - $i;
                if ($size <= $remaining) {
                    for ($k = $i; $k < $j; $k++) {
                        $rows[$k]['result'] = 'winner';
                    }
                    $remaining -= $size;
                } else {
                    for ($k = $i; $k < $j; $k++) {
                        $rows[$k]['result'] = 'tied';
                    }
                    $tie = true;
                    break;
                }
                $i = $j;
            }

            foreach ($rows as $idx => &$r) {
                $r['rank']    = $idx + 1;
                $r['percent'] = $totalVotes > 0 ? round($r['votes'] / $totalVotes * 100, 1) : 0.0;
            }
            unset($r);

            $out[] = [
                'position_id'    => $positionId,
                'position_title' => $p['position_title'],
                'max_winners'    => (int) $p['max_winners'],
                'total_votes'    => $totalVotes,
                'abstained'      => max(0, $ballots - ($participating[$positionId] ?? 0)),
                'tie'            => $tie,
                'candidates'     => $rows,
            ];
        }

        return [
            'summary' => [
                'eligible_voters'  => $eligible,
                'ballots'          => $ballots,
                'turnout'          => $eligible > 0 ? round($ballots / $eligible * 100, 1) : 0.0,
                // Every participation flag should be backed by exactly one anonymous ballot.
                'integrity_ok'     => $ballots === $voted,
                'voted_flags'      => $voted,
            ],
            'positions' => $out,
        ];
    }
}