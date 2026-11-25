<?php
/**
 * PermitApprovalModel
 *
 * Approval records and the sequential approval rules.
 *
 * HOW APPROVAL LEVELS WORK (no extra configuration module, no hard-coded user IDs)
 *   LEVEL_ROLES below is the only configuration: which existing SSC roles may review each level.
 *   - Submitting a request creates one "pending" record per level (a new review round).
 *   - A user whose role is allowed for the current level "starts the review"; that assigns
 *     the record to them (reviewer_id). Only that reviewer can then approve / reject / return.
 *   - Levels are processed strictly in order. The request becomes "approved" only after
 *     every level of the round is approved. A rejection ends the request; a return sends
 *     it back to the requester as a draft, and resubmitting opens a new round.
 *   - Nobody can review their own request.
 */

require_once __DIR__ . '/Permit.php';

class PermitApprovalModel
{
    /** level => roles allowed to review it. Edit here to change the approval chain. */
    public const LEVEL_ROLES = [
        1 => ['admin', 'superadmin'],
        2 => ['superadmin'],
    ];

    public const LEVEL_LABELS = [
        1 => 'Level 1 - Admin Review',
        2 => 'Level 2 - Super Admin Approval',
    ];

    private PDO $db;
    private ?PermitModel $permits = null;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function permits(): PermitModel
    {
        return $this->permits ??= new PermitModel($this->db);
    }

    public static function levelsForRole(string $role): array
    {
        $levels = [];
        foreach (self::LEVEL_ROLES as $level => $roles) {
            if (in_array($role, $roles, true)) {
                $levels[] = $level;
            }
        }
        return $levels;
    }

    private static function levelLabel(int $level): string
    {
        return self::LEVEL_LABELS[$level] ?? ('Level ' . $level);
    }

    /* ------------------------------------------------------------------
     * Records
     * ---------------------------------------------------------------- */

    /** Opens a new review round (one pending record per level). Call inside the submit transaction. */
    public function createRound(int $permitId): int
    {
        $stmt = $this->db->prepare("SELECT COALESCE(MAX(review_round), 0) FROM ssc_permit_approvals WHERE permit_id = :id");
        $stmt->execute([':id' => $permitId]);
        $round = (int) $stmt->fetchColumn() + 1;

        $ins = $this->db->prepare(
            "INSERT INTO ssc_permit_approvals (permit_id, reviewer_id, approval_level, action, review_round)
             VALUES (:permit, NULL, :level, 'pending', :round)"
        );
        foreach (array_keys(self::LEVEL_ROLES) as $level) {
            $ins->execute([':permit' => $permitId, ':level' => $level, ':round' => $round]);
        }
        return $round;
    }

    /** Full approval history, oldest round first, levels in sequence. */
    public function getHistory(int $permitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.approval_id, a.approval_level, a.review_round, a.reviewer_id, a.action, a.remarks,
                    a.action_date, a.created_at, " . PermitModel::OFFICER_NAME . " AS reviewer_name
             FROM ssc_permit_approvals a
             LEFT JOIN ssc_users u ON u.user_id = a.reviewer_id
             LEFT JOIN ssc_officers o ON o.officer_id = u.officer_id " . PermitModel::OFFICER_JOINS . "
             WHERE a.permit_id = :id
             ORDER BY a.review_round ASC, a.approval_level ASC"
        );
        $stmt->execute([':id' => $permitId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $latest = $rows ? max(array_column($rows, 'review_round')) : 0;
        foreach ($rows as &$row) {
            $level = (int) $row['approval_level'];
            $row['level_label']   = self::levelLabel($level);
            $row['required_role'] = implode(' / ', self::LEVEL_ROLES[$level] ?? []);
            $row['is_current']    = (int) $row['review_round'] === (int) $latest;
            if ($row['reviewer_id'] === null) {
                $row['reviewer_name'] = null;
            }
        }
        return $rows;
    }

    /** The next unfinished record of the latest round (lowest pending level), or null. */
    public function currentStep(int $permitId, bool $forUpdate = false): ?array
    {
        $stmt = $this->db->prepare("SELECT MAX(review_round) FROM ssc_permit_approvals WHERE permit_id = :id");
        $stmt->execute([':id' => $permitId]);
        $round = (int) $stmt->fetchColumn();
        if ($round === 0) {
            return null;
        }

        $stmt = $this->db->prepare(
            "SELECT * FROM ssc_permit_approvals
             WHERE permit_id = :id AND review_round = :round AND action = 'pending'
             ORDER BY approval_level ASC LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $permitId, ':round' => $round]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** What this user may do on a permit right now (drives the review buttons). */
    public function reviewState(array $permit, int $userId, string $role): array
    {
        $state = ['can_start' => false, 'can_decide' => false, 'level' => null, 'level_label' => null];

        if (!in_array($permit['status'], ['pending', 'under_review'], true)
            || (int) $permit['requester_id'] === $userId) {
            return $state;
        }
        $step = $this->currentStep((int) $permit['permit_id']);
        if (!$step) {
            return $state;
        }

        $level = (int) $step['approval_level'];
        $state['level']       = $level;
        $state['level_label'] = self::levelLabel($level);

        if ($step['reviewer_id'] === null) {
            $state['can_start'] = in_array($role, self::LEVEL_ROLES[$level] ?? [], true);
        } elseif ((int) $step['reviewer_id'] === $userId) {
            $state['can_decide'] = $permit['status'] === 'under_review';
        }
        return $state;
    }

    /** Requests waiting on this user (their started reviews + unclaimed steps their role can take). */
    public function getAssigned(int $userId, string $role, int $page, int $perPage): array
    {
        $levels = self::levelsForRole($role);
        if (!$levels) {
            return ['permits' => [], 'page' => 1, 'per_page' => $perPage, 'total' => 0, 'total_pages' => 1];
        }

        $marks  = [];
        $params = [':uid' => $userId, ':uid2' => $userId];
        foreach ($levels as $i => $level) {
            $marks[] = ":lv$i";
            $params[":lv$i"] = $level;
        }

        $from = "FROM ssc_permit_requests p
                 JOIN ssc_permit_approvals a ON a.permit_id = p.permit_id " . PermitModel::REQUESTER_JOINS . "
                 WHERE p.status IN ('pending','under_review')
                   AND p.requester_id <> :uid
                   AND a.action = 'pending'
                   AND a.review_round = (SELECT MAX(m.review_round) FROM ssc_permit_approvals m WHERE m.permit_id = p.permit_id)
                   AND a.approval_level = (SELECT MIN(x.approval_level) FROM ssc_permit_approvals x
                                           WHERE x.permit_id = a.permit_id AND x.review_round = a.review_round AND x.action = 'pending')
                   AND (a.reviewer_id = :uid2 OR (a.reviewer_id IS NULL AND a.approval_level IN (" . implode(',', $marks) . ")))";

        $count = $this->db->prepare("SELECT COUNT(*) $from");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = min(max(1, $page), $totalPages);

        $stmt = $this->db->prepare(
            "SELECT p.permit_id, p.permit_reference, p.requester_id, p.activity_title, p.organization_name,
                    p.activity_date, p.status, p.submitted_at, a.approval_level AS awaiting_level,
                    " . PermitModel::OFFICER_NAME . " AS requester_name, 0 AS needs_correction
             $from ORDER BY p.submitted_at ASC, p.permit_id ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'permits'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /* ------------------------------------------------------------------
     * Review actions (each returns [ok, message])
     * ---------------------------------------------------------------- */

    private function lockPermit(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT status, requester_id FROM ssc_permit_requests WHERE permit_id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function abort(string $message): array
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        return [false, $message];
    }

    /** Assigns the current level to the reviewer and moves the request to "under review". */
    public function startReview(int $permitId, int $userId, string $role): array
    {
        $this->db->beginTransaction();
        try {
            $permit = $this->lockPermit($permitId);
            if (!$permit) {
                return $this->abort('Permit request not found.');
            }
            if (!in_array($permit['status'], ['pending', 'under_review'], true)) {
                return $this->abort('This request is not waiting for review.');
            }
            if ((int) $permit['requester_id'] === $userId) {
                return $this->abort('You cannot review your own request.');
            }

            $step = $this->currentStep($permitId, true);
            if (!$step) {
                return $this->abort('There is no approval step waiting on this request.');
            }
            $level = (int) $step['approval_level'];

            if ($step['reviewer_id'] !== null && (int) $step['reviewer_id'] !== $userId) {
                return $this->abort('This approval level is already assigned to another reviewer.');
            }

            if ($step['reviewer_id'] === null) {
                if (!in_array($role, self::LEVEL_ROLES[$level] ?? [], true)) {
                    return $this->abort('Your role cannot review ' . self::levelLabel($level) . '.');
                }
                $this->db->prepare("UPDATE ssc_permit_approvals SET reviewer_id = :user WHERE approval_id = :id AND reviewer_id IS NULL")
                    ->execute([':user' => $userId, ':id' => $step['approval_id']]);
                $this->permits()->log($permitId, $userId, 'review_started', 'Started ' . self::levelLabel($level) . '.');
            }

            $this->db->prepare("UPDATE ssc_permit_requests SET status = 'under_review' WHERE permit_id = :id")
                ->execute([':id' => $permitId]);

            $this->db->commit();
            return [true, 'Review started for ' . self::levelLabel($level) . '.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** $action: approved | rejected | returned */
    public function decide(int $permitId, int $userId, string $action, ?string $remarks): array
    {
        if (!in_array($action, ['approved', 'rejected', 'returned'], true)) {
            return [false, 'Invalid decision.'];
        }

        $this->db->beginTransaction();
        try {
            $permit = $this->lockPermit($permitId);
            if (!$permit) {
                return $this->abort('Permit request not found.');
            }
            if ($permit['status'] !== 'under_review') {
                return $this->abort('This request is not under review. Start the review first.');
            }
            if ((int) $permit['requester_id'] === $userId) {
                return $this->abort('You cannot review your own request.');
            }

            $step = $this->currentStep($permitId, true);
            if (!$step || (int) $step['reviewer_id'] !== $userId) {
                return $this->abort('Only the reviewer assigned to the current approval level can process this request.');
            }

            $level = (int) $step['approval_level'];
            $label = self::levelLabel($level);

            $this->db->prepare(
                "UPDATE ssc_permit_approvals SET action = :action, remarks = :remarks, action_date = NOW()
                 WHERE approval_id = :id"
            )->execute([':action' => $action, ':remarks' => $remarks, ':id' => $step['approval_id']]);

            $note = $remarks !== null && $remarks !== '' ? ' Remarks: ' . $remarks : '';

            if ($action === 'approved') {
                $stmt = $this->db->prepare(
                    "SELECT COUNT(*) FROM ssc_permit_approvals
                     WHERE permit_id = :id AND review_round = :round AND action = 'pending'"
                );
                $stmt->execute([':id' => $permitId, ':round' => $step['review_round']]);

                if ((int) $stmt->fetchColumn() === 0) {
                    $this->db->prepare("UPDATE ssc_permit_requests SET status = 'approved', reviewed_at = NOW() WHERE permit_id = :id")
                        ->execute([':id' => $permitId]);
                    $this->permits()->log($permitId, $userId, 'approved', $label . ' approved. All approval levels completed - request approved.' . $note);
                    $message = 'Request fully approved.';
                } else {
                    $this->db->prepare("UPDATE ssc_permit_requests SET status = 'pending' WHERE permit_id = :id")
                        ->execute([':id' => $permitId]);
                    $this->permits()->log($permitId, $userId, 'approved', $label . ' approved. Waiting for the next approval level.' . $note);
                    $message = $label . ' approved. The request now waits for the next level.';
                }
            } elseif ($action === 'rejected') {
                $this->db->prepare("UPDATE ssc_permit_requests SET status = 'rejected', reviewed_at = NOW() WHERE permit_id = :id")
                    ->execute([':id' => $permitId]);
                $this->permits()->log($permitId, $userId, 'rejected', 'Rejected at ' . $label . '.' . $note);
                $message = 'Request rejected.';
            } else {
                $this->db->prepare("UPDATE ssc_permit_requests SET status = 'draft', reviewed_at = NULL WHERE permit_id = :id")
                    ->execute([':id' => $permitId]);
                $this->permits()->log($permitId, $userId, 'returned', 'Returned for correction at ' . $label . '.' . $note);
                $message = 'Request returned to the requester for correction.';
            }

            $this->db->commit();
            return [true, $message];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}