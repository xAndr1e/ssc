<?php
declare(strict_types=1);

/**
 * Raised for business-rule failures (seat limit reached, inactive organization,
 * and so on). The controller turns the message into a 422 response.
 */
class OrganizationRuleException extends RuntimeException
{
}

/**
 * Organization model.
 *
 * Tables: ssc_organizations, ssc_organization_positions,
 *         ssc_organization_members, ssc_organization_officers.
 * People are never copied: a member is a reference to enr_students
 * (student_number) or em_employees (employee_id), and names are read from
 * enr_applicants / em_employees at query time, the same way Officer.php does.
 *
 * Nothing is ever deleted. Organizations, positions, members and assignments
 * change status instead, so history stays intact.
 * All queries use prepared statements.
 */
class Organization
{
    public const TYPES = [
        'Academic',
        'Arts & Culture',
        'Sports',
        'Religious',
        'Civic & Community Service',
        'Special Interest',
        'Other',
    ];

    public function __construct(private PDO $db) {}

    /* ------------------------------------------------------------------
     * SQL fragments shared by the member and officer queries
     * ---------------------------------------------------------------- */

    /** Full name of the person behind alias $a (a members table alias). */
    private function nameSql(string $a): string
    {
        return "CASE WHEN $a.student_number IS NOT NULL
            THEN CONCAT_WS(' ', ap.first_name, ap.surname, ap.suffix)
            ELSE CONCAT_WS(' ', em.first_name, em.last_name, em.suffix) END";
    }

    private function refSql(string $a): string
    {
        return "COALESCE($a.student_number, em.employee_code)";
    }

    /** Joins that resolve a member row (alias m) to a person and a term. */
    private const PERSON_JOINS = "
        LEFT JOIN enr_students st ON st.student_number = m.student_number
        LEFT JOIN enr_applicants ap ON ap.applicant_id = st.applicant_id
        LEFT JOIN em_employees em ON em.employee_id = m.employee_id
        LEFT JOIN ssc_terms t ON t.term_id = m.term_id";

    /* ------------------------------------------------------------------
     * Lookups
     * ---------------------------------------------------------------- */

    public function termExists(int $termId): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM ssc_terms WHERE term_id = :id');
        $st->execute([':id' => $termId]);
        return (bool)$st->fetchColumn();
    }

    /** The active term, or the most recent one if none is marked active. */
    public function currentTermId(): ?int
    {
        $id = $this->db->query(
            "SELECT term_id FROM ssc_terms
             ORDER BY (status = 'active') DESC, start_date DESC, term_id DESC LIMIT 1"
        )->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    public function studentIsActive(string $studentNumber): bool
    {
        $st = $this->db->prepare("SELECT 1 FROM enr_students WHERE student_number = :sn AND status = 'active'");
        $st->execute([':sn' => $studentNumber]);
        return (bool)$st->fetchColumn();
    }

    public function employeeIsActive(int $employeeId): bool
    {
        $st = $this->db->prepare(
            "SELECT 1 FROM em_employees
             WHERE employee_id = :id AND is_archived = 0 AND employment_status = 'Active'"
        );
        $st->execute([':id' => $employeeId]);
        return (bool)$st->fetchColumn();
    }

    /* ------------------------------------------------------------------
     * Organizations
     * ---------------------------------------------------------------- */

    /** $f keys: q, type, status. Counts are for $termId. */
    public function listOrganizations(array $f, int $termId): array
    {
        $where = [];
        $p = [':t1' => $termId, ':t2' => $termId];

        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(o.organization_name LIKE :q1 OR o.organization_code LIKE :q2)';
            $p[':q1'] = $p[':q2'] = '%' . $q . '%';
        }
        if (($f['type'] ?? '') !== '') {
            $where[] = 'o.organization_type = :type';
            $p[':type'] = (string)$f['type'];
        }
        if (in_array($f['status'] ?? '', ['active', 'inactive'], true)) {
            $where[] = 'o.organization_status = :status';
            $p[':status'] = $f['status'];
        }

        $sql = "SELECT o.organization_id, o.organization_code, o.organization_name,
                    o.organization_description, o.organization_type, o.organization_status,
                    o.created_at, o.updated_at,
                    (SELECT COUNT(*) FROM ssc_organization_members m
                      WHERE m.organization_id = o.organization_id
                        AND m.term_id = :t1 AND m.membership_status = 'active') AS member_count,
                    (SELECT COUNT(*) FROM ssc_organization_officers f
                      JOIN ssc_organization_members m2
                        ON m2.member_id = f.member_id AND m2.organization_id = f.organization_id
                      WHERE f.organization_id = o.organization_id
                        AND m2.term_id = :t2 AND f.assignment_status = 'active') AS officer_count,
                    (SELECT COUNT(*) FROM ssc_organization_positions pp
                      WHERE pp.organization_id = o.organization_id
                        AND pp.position_status = 'active') AS position_count
                FROM ssc_organizations o"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY o.organization_status ASC, o.organization_name ASC LIMIT 500';

        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function stats(): array
    {
        $r = $this->db->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(organization_status = 'active'), 0) AS active,
                    COALESCE(SUM(organization_status = 'inactive'), 0) AS inactive
             FROM ssc_organizations"
        )->fetch(PDO::FETCH_ASSOC);
        return ['total' => (int)$r['total'], 'active' => (int)$r['active'], 'inactive' => (int)$r['inactive']];
    }

    public function getOrganization(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT organization_id, organization_code, organization_name, organization_description,
                    organization_type, organization_status, created_by, created_at, updated_at
             FROM ssc_organizations WHERE organization_id = :id'
        );
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Active member and officer counts for one organization in one term. */
    public function counts(int $orgId, int $termId): array
    {
        $st = $this->db->prepare(
            "SELECT
               (SELECT COUNT(*) FROM ssc_organization_members
                 WHERE organization_id = :o1 AND term_id = :t1 AND membership_status = 'active') AS members,
               (SELECT COUNT(*) FROM ssc_organization_officers f
                  JOIN ssc_organization_members m
                    ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                 WHERE f.organization_id = :o2 AND m.term_id = :t2 AND f.assignment_status = 'active') AS officers"
        );
        $st->execute([':o1' => $orgId, ':t1' => $termId, ':o2' => $orgId, ':t2' => $termId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return ['members' => (int)$r['members'], 'officers' => (int)$r['officers']];
    }

    public function codeExists(string $code, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM ssc_organizations WHERE organization_code = :c AND organization_id <> :id'
        );
        $st->execute([':c' => $code, ':id' => $exceptId ?? 0]);
        return (bool)$st->fetchColumn();
    }

    public function nameExists(string $name, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM ssc_organizations WHERE organization_name = :n AND organization_id <> :id'
        );
        $st->execute([':n' => $name, ':id' => $exceptId ?? 0]);
        return (bool)$st->fetchColumn();
    }

    /** $d keys: code, name, description, type, status */
    public function createOrganization(array $d, int $userId): int
    {
        $st = $this->db->prepare(
            'INSERT INTO ssc_organizations
               (organization_code, organization_name, organization_description,
                organization_type, organization_status, created_by)
             VALUES (:code, :name, :descr, :type, :status, :uid)'
        );
        $st->execute([
            ':code' => $d['code'], ':name' => $d['name'], ':descr' => $d['description'],
            ':type' => $d['type'], ':status' => $d['status'], ':uid' => $userId ?: null,
        ]);
        return (int)$this->db->lastInsertId();
    }

    /** Status is changed separately by setOrganizationStatus(). */
    public function updateOrganization(int $id, array $d): void
    {
        $st = $this->db->prepare(
            'UPDATE ssc_organizations
             SET organization_code = :code, organization_name = :name,
                 organization_description = :descr, organization_type = :type
             WHERE organization_id = :id'
        );
        $st->execute([
            ':code' => $d['code'], ':name' => $d['name'], ':descr' => $d['description'],
            ':type' => $d['type'], ':id' => $id,
        ]);
    }

    /**
     * Deactivating only blocks new members and assignments. Existing member and
     * officer rows are left exactly as they are.
     */
    public function setOrganizationStatus(int $id, string $status): void
    {
        $st = $this->db->prepare('UPDATE ssc_organizations SET organization_status = :s WHERE organization_id = :id');
        $st->execute([':s' => $status, ':id' => $id]);
    }

    /* ------------------------------------------------------------------
     * Positions
     * ---------------------------------------------------------------- */

    /** Every position of an organization, with how many seats are filled in $termId. */
    public function listPositions(int $orgId, int $termId): array
    {
        $st = $this->db->prepare(
            "SELECT p.org_position_id, p.organization_id, p.position_name, p.position_description,
                    p.max_holders, p.display_order, p.position_status,
                    (SELECT COUNT(*) FROM ssc_organization_officers f
                       JOIN ssc_organization_members m
                         ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                      WHERE f.org_position_id = p.org_position_id
                        AND f.assignment_status = 'active' AND m.term_id = :t) AS active_holders
             FROM ssc_organization_positions p
             WHERE p.organization_id = :o
             ORDER BY p.position_status ASC, p.display_order ASC, p.position_name ASC"
        );
        $st->execute([':t' => $termId, ':o' => $orgId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getPosition(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT org_position_id, organization_id, position_name, position_description,
                    max_holders, display_order, position_status
             FROM ssc_organization_positions WHERE org_position_id = :id'
        );
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function positionNameExists(int $orgId, string $name, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM ssc_organization_positions
             WHERE organization_id = :o AND position_name = :n AND org_position_id <> :id'
        );
        $st->execute([':o' => $orgId, ':n' => $name, ':id' => $exceptId ?? 0]);
        return (bool)$st->fetchColumn();
    }

    public function nextPositionOrder(int $orgId): int
    {
        $st = $this->db->prepare(
            'SELECT COALESCE(MAX(display_order), 0) + 1 FROM ssc_organization_positions WHERE organization_id = :o'
        );
        $st->execute([':o' => $orgId]);
        return (int)$st->fetchColumn();
    }

    /** Highest number of active holders this position has in any single term. */
    public function maxActiveHolders(int $positionId): int
    {
        $st = $this->db->prepare(
            "SELECT COALESCE(MAX(c), 0) FROM (
                SELECT COUNT(*) AS c
                FROM ssc_organization_officers f
                JOIN ssc_organization_members m
                  ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                WHERE f.org_position_id = :p AND f.assignment_status = 'active'
                GROUP BY m.term_id
             ) x"
        );
        $st->execute([':p' => $positionId]);
        return (int)$st->fetchColumn();
    }

    /** $d keys: name, description, max_holders, display_order */
    public function createPosition(int $orgId, array $d): int
    {
        $st = $this->db->prepare(
            'INSERT INTO ssc_organization_positions
               (organization_id, position_name, position_description, max_holders, display_order)
             VALUES (:o, :name, :descr, :max, :ord)'
        );
        $st->execute([
            ':o' => $orgId, ':name' => $d['name'], ':descr' => $d['description'],
            ':max' => $d['max_holders'], ':ord' => $d['display_order'],
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function updatePosition(int $id, array $d): void
    {
        $st = $this->db->prepare(
            'UPDATE ssc_organization_positions
             SET position_name = :name, position_description = :descr,
                 max_holders = :max, display_order = :ord
             WHERE org_position_id = :id'
        );
        $st->execute([
            ':name' => $d['name'], ':descr' => $d['description'],
            ':max' => $d['max_holders'], ':ord' => $d['display_order'], ':id' => $id,
        ]);
    }

    /** Deactivating blocks new assignments; people already holding it keep it. */
    public function setPositionStatus(int $id, string $status): void
    {
        $st = $this->db->prepare('UPDATE ssc_organization_positions SET position_status = :s WHERE org_position_id = :id');
        $st->execute([':s' => $status, ':id' => $id]);
    }

    /* ------------------------------------------------------------------
     * Members
     * ---------------------------------------------------------------- */

    private function memberSelect(): string
    {
        return "SELECT m.member_id, m.organization_id, m.term_id, m.student_number, m.employee_id,
                    m.membership_status, m.start_date, m.end_date, t.term_name,
                    IF(m.student_number IS NOT NULL, 'student', 'employee') AS person_type,
                    " . $this->nameSql('m') . " AS full_name,
                    " . $this->refSql('m') . " AS person_ref,
                    (SELECT GROUP_CONCAT(p.position_name ORDER BY p.display_order, p.position_name SEPARATOR ', ')
                       FROM ssc_organization_officers f
                       JOIN ssc_organization_positions p ON p.org_position_id = f.org_position_id
                      WHERE f.member_id = m.member_id AND f.assignment_status = 'active') AS positions,
                    EXISTS(SELECT 1 FROM ssc_officers so
                            WHERE so.officer_status = 'active' AND so.term_id = m.term_id
                              AND ((m.student_number IS NOT NULL AND so.student_number = m.student_number)
                                OR (m.employee_id IS NOT NULL AND so.employee_id = m.employee_id))) AS is_ssc_officer
                FROM ssc_organization_members m" . self::PERSON_JOINS;
    }

    private function shapeMember(array $r): array
    {
        $r['is_ssc_officer'] = (bool)$r['is_ssc_officer'];
        return $r;
    }

    /** $termId null = every term. $status '' = any. */
    public function listMembers(int $orgId, ?int $termId, string $status, string $q): array
    {
        $where = ['m.organization_id = :o'];
        $p = [':o' => $orgId];

        if ($termId !== null) {
            $where[] = 'm.term_id = :t';
            $p[':t'] = $termId;
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[] = 'm.membership_status = :s';
            $p[':s'] = $status;
        }
        if ($q !== '') {
            $where[] = '(' . $this->nameSql('m') . ' LIKE :q1 OR ' . $this->refSql('m') . ' LIKE :q2)';
            $p[':q1'] = $p[':q2'] = '%' . $q . '%';
        }

        $st = $this->db->prepare(
            $this->memberSelect() . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY t.start_date DESC, m.term_id DESC, m.membership_status ASC, full_name ASC LIMIT 1000'
        );
        $st->execute($p);
        return array_map([$this, 'shapeMember'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findMember(int $id): ?array
    {
        $st = $this->db->prepare($this->memberSelect() . ' WHERE m.member_id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->shapeMember($r) : null;
    }

    public function memberExists(int $orgId, int $termId, ?string $studentNumber, ?int $employeeId): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM ssc_organization_members
             WHERE organization_id = :o AND term_id = :t
               AND ((:sn1 IS NOT NULL AND student_number = :sn2) OR (:e1 IS NOT NULL AND employee_id = :e2))
             LIMIT 1'
        );
        $st->execute([
            ':o' => $orgId, ':t' => $termId,
            ':sn1' => $studentNumber, ':sn2' => $studentNumber,
            ':e1' => $employeeId, ':e2' => $employeeId,
        ]);
        return (bool)$st->fetchColumn();
    }

    /** $d keys: organization_id, term_id, student_number|null, employee_id|null, start_date */
    public function addMember(array $d, int $userId): int
    {
        $st = $this->db->prepare(
            "INSERT INTO ssc_organization_members
               (organization_id, term_id, student_number, employee_id,
                membership_status, start_date, created_by)
             VALUES (:o, :t, :sn, :e, 'active', :sd, :uid)"
        );
        $st->execute([
            ':o' => $d['organization_id'], ':t' => $d['term_id'],
            ':sn' => $d['student_number'], ':e' => $d['employee_id'],
            ':sd' => $d['start_date'], ':uid' => $userId ?: null,
        ]);
        return (int)$this->db->lastInsertId();
    }

    /** Earliest start date among all of this member's assignments, or null. */
    public function minAssignmentStart(int $memberId): ?string
    {
        $st = $this->db->prepare('SELECT MIN(start_date) FROM ssc_organization_officers WHERE member_id = :m');
        $st->execute([':m' => $memberId]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? null : (string)$v;
    }

    /**
     * $d keys: membership_status, start_date, end_date (null while active).
     * Setting a member inactive ends their active positions in the same transaction.
     */
    public function updateMember(int $id, array $d): void
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'UPDATE ssc_organization_members
                 SET membership_status = :s, start_date = :sd, end_date = :ed
                 WHERE member_id = :id'
            );
            $st->execute([':s' => $d['membership_status'], ':sd' => $d['start_date'], ':ed' => $d['end_date'], ':id' => $id]);

            if ($d['membership_status'] === 'inactive') {
                $end = $this->db->prepare(
                    "UPDATE ssc_organization_officers
                     SET assignment_status = 'ended', end_date = GREATEST(start_date, :ed)
                     WHERE member_id = :id AND assignment_status = 'active'"
                );
                $end->execute([':ed' => $d['end_date'], ':id' => $id]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }
    }

    /**
     * Every membership this person has had in the same organization (all terms),
     * with the positions they held. $memberId is any one of those rows.
     */
    public function memberHistory(int $memberId): array
    {
        $st = $this->db->prepare(
            "SELECT m2.member_id, m2.term_id, t.term_name, m2.membership_status, m2.start_date, m2.end_date
             FROM ssc_organization_members m1
             JOIN ssc_organization_members m2
               ON m2.organization_id = m1.organization_id
              AND ((m1.student_number IS NOT NULL AND m2.student_number = m1.student_number)
                OR (m1.employee_id IS NOT NULL AND m2.employee_id = m1.employee_id))
             JOIN ssc_terms t ON t.term_id = m2.term_id
             WHERE m1.member_id = :id
             ORDER BY t.start_date DESC, m2.member_id DESC"
        );
        $st->execute([':id' => $memberId]);
        $memberships = $st->fetchAll(PDO::FETCH_ASSOC);

        $assignments = [];
        if ($memberships) {
            $ids = array_map(static fn(array $r): int => (int)$r['member_id'], $memberships);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $a = $this->db->prepare(
                "SELECT f.assignment_id, f.member_id, p.position_name, f.assignment_status, f.start_date, f.end_date
                 FROM ssc_organization_officers f
                 JOIN ssc_organization_positions p ON p.org_position_id = f.org_position_id
                 WHERE f.member_id IN ($in)
                 ORDER BY f.start_date DESC, f.assignment_id DESC"
            );
            $a->execute($ids);
            $assignments = $a->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['memberships' => $memberships, 'assignments' => $assignments];
    }

    /**
     * Officer Directory people (active SSC officers of $termId) who are not yet
     * members of this organization for that term. Grouped by person, because one
     * person can hold several SSC positions.
     */
    public function directoryOfficers(int $orgId, int $termId, string $q): array
    {
        $name = $this->nameSql('o');
        $ref = $this->refSql('o');
        $p = [':t' => $termId, ':t2' => $termId, ':org' => $orgId];

        $search = '';
        if ($q !== '') {
            $search = " AND ($name LIKE :q1 OR $ref LIKE :q2)";
            $p[':q1'] = $p[':q2'] = '%' . $q . '%';
        }

        $st = $this->db->prepare(
            "SELECT o.student_number, o.employee_id,
                    IF(o.student_number IS NOT NULL, 'student', 'employee') AS person_type,
                    MAX($name) AS full_name,
                    MAX($ref) AS person_ref,
                    GROUP_CONCAT(DISTINCT sp.position_name ORDER BY sp.position_id SEPARATOR ', ') AS ssc_positions
             FROM ssc_officers o
             LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id
             LEFT JOIN enr_students st ON st.student_number = o.student_number
             LEFT JOIN enr_applicants ap ON ap.applicant_id = st.applicant_id
             LEFT JOIN em_employees em ON em.employee_id = o.employee_id
             WHERE o.officer_status = 'active' AND o.term_id = :t
               AND (o.student_number IS NOT NULL OR o.employee_id IS NOT NULL)
               AND NOT EXISTS (
                   SELECT 1 FROM ssc_organization_members m
                   WHERE m.organization_id = :org AND m.term_id = :t2
                     AND ((o.student_number IS NOT NULL AND m.student_number = o.student_number)
                       OR (o.employee_id IS NOT NULL AND m.employee_id = o.employee_id)))
               $search
             GROUP BY o.student_number, o.employee_id
             ORDER BY full_name ASC LIMIT 20"
        );
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ------------------------------------------------------------------
     * Officers (positions held by members)
     * ---------------------------------------------------------------- */

    private function officerSelect(): string
    {
        return "SELECT f.assignment_id, f.member_id, f.organization_id, f.org_position_id,
                    f.assignment_status, f.start_date, f.end_date,
                    p.position_name, p.display_order, m.term_id, t.term_name,
                    m.student_number, m.employee_id,
                    IF(m.student_number IS NOT NULL, 'student', 'employee') AS person_type,
                    " . $this->nameSql('m') . " AS full_name,
                    " . $this->refSql('m') . " AS person_ref
                FROM ssc_organization_officers f
                JOIN ssc_organization_members m
                  ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                JOIN ssc_organization_positions p ON p.org_position_id = f.org_position_id"
            . self::PERSON_JOINS;
    }

    /** $termId null = every term (the historical view). $status '' = any. */
    public function listOfficers(int $orgId, ?int $termId, string $status): array
    {
        $where = ['f.organization_id = :o'];
        $p = [':o' => $orgId];

        if ($termId !== null) {
            $where[] = 'm.term_id = :t';
            $p[':t'] = $termId;
        }
        if (in_array($status, ['active', 'ended'], true)) {
            $where[] = 'f.assignment_status = :s';
            $p[':s'] = $status;
        }

        $st = $this->db->prepare(
            $this->officerSelect() . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY t.start_date DESC, m.term_id DESC, f.assignment_status ASC,
                p.display_order ASC, full_name ASC LIMIT 1000'
        );
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findAssignment(int $id): ?array
    {
        $st = $this->db->prepare($this->officerSelect() . ' WHERE f.assignment_id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Gives a member a position. Returns the assignment id. */
    public function assign(int $memberId, int $positionId, string $startDate, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $id = $this->doAssign($memberId, $positionId, $startDate, $userId);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }
    }

    /**
     * Moves a member from their current position to another. The old assignment
     * is ended the day before the new one starts; both happen or neither does.
     */
    public function changePosition(int $assignmentId, int $newPositionId, string $startDate, int $userId): int
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'SELECT assignment_id, member_id, org_position_id, assignment_status
                 FROM ssc_organization_officers WHERE assignment_id = :id FOR UPDATE'
            );
            $st->execute([':id' => $assignmentId]);
            $old = $st->fetch(PDO::FETCH_ASSOC);

            if (!$old) {
                throw new OrganizationRuleException('Assignment not found.');
            }
            if ($old['assignment_status'] !== 'active') {
                throw new OrganizationRuleException('Only an active position can be changed.');
            }
            if ((int)$old['org_position_id'] === $newPositionId) {
                throw new OrganizationRuleException('The member already holds that position.');
            }

            $end = $this->db->prepare(
                "UPDATE ssc_organization_officers
                 SET assignment_status = 'ended',
                     end_date = GREATEST(start_date, DATE_SUB(:ns, INTERVAL 1 DAY))
                 WHERE assignment_id = :id"
            );
            $end->execute([':ns' => $startDate, ':id' => $assignmentId]);

            $id = $this->doAssign((int)$old['member_id'], $newPositionId, $startDate, $userId);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }
    }

    public function endAssignment(int $id, string $endDate): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_organization_officers
             SET assignment_status = 'ended', end_date = :ed
             WHERE assignment_id = :id AND assignment_status = 'active'"
        );
        $st->execute([':ed' => $endDate, ':id' => $id]);
    }

    /**
     * The rules for giving someone a position. Must run inside a transaction:
     * the position row is locked so two people cannot take the last seat at once.
     */
    private function doAssign(int $memberId, int $positionId, string $startDate, int $userId): int
    {
        $st = $this->db->prepare(
            'SELECT member_id, organization_id, term_id, membership_status, start_date
             FROM ssc_organization_members WHERE member_id = :id FOR UPDATE'
        );
        $st->execute([':id' => $memberId]);
        $member = $st->fetch(PDO::FETCH_ASSOC);
        if (!$member) {
            throw new OrganizationRuleException('Member not found.');
        }

        $st = $this->db->prepare(
            'SELECT org_position_id, organization_id, max_holders, position_status
             FROM ssc_organization_positions WHERE org_position_id = :id FOR UPDATE'
        );
        $st->execute([':id' => $positionId]);
        $position = $st->fetch(PDO::FETCH_ASSOC);
        if (!$position) {
            throw new OrganizationRuleException('Position not found.');
        }
        if ((int)$position['organization_id'] !== (int)$member['organization_id']) {
            throw new OrganizationRuleException('That position belongs to a different organization.');
        }

        $st = $this->db->prepare('SELECT organization_status FROM ssc_organizations WHERE organization_id = :id');
        $st->execute([':id' => (int)$member['organization_id']]);
        if ($st->fetchColumn() !== 'active') {
            throw new OrganizationRuleException('This organization is inactive, so positions cannot be assigned.');
        }
        if ($member['membership_status'] !== 'active') {
            throw new OrganizationRuleException('Only active members can hold a position.');
        }
        if ($position['position_status'] !== 'active') {
            throw new OrganizationRuleException('This position is inactive.');
        }
        if ($startDate < (string)$member['start_date']) {
            throw new OrganizationRuleException(
                'A position cannot start before the member joined (' . $member['start_date'] . ').'
            );
        }

        // One active position per member.
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_organization_officers
             WHERE member_id = :m AND assignment_status = 'active'"
        );
        $st->execute([':m' => $memberId]);
        if ((int)$st->fetchColumn() > 0) {
            throw new OrganizationRuleException(
                'This member already holds an active position. End it or change their position instead.'
            );
        }

        // Seat limit, counted for the member's term.
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM ssc_organization_officers f
             JOIN ssc_organization_members m
               ON m.member_id = f.member_id AND m.organization_id = f.organization_id
             WHERE f.org_position_id = :p AND f.assignment_status = 'active' AND m.term_id = :t"
        );
        $st->execute([':p' => $positionId, ':t' => (int)$member['term_id']]);
        $holders = (int)$st->fetchColumn();
        $max = (int)$position['max_holders'];
        if ($holders >= $max) {
            throw new OrganizationRuleException(
                $max === 1
                    ? 'This position is already filled for the term.'
                    : "All $max seats for this position are filled for the term."
            );
        }

        // A past assignment of the same position is reopened instead of duplicated.
        $st = $this->db->prepare(
            'SELECT assignment_id FROM ssc_organization_officers
             WHERE member_id = :m AND org_position_id = :p FOR UPDATE'
        );
        $st->execute([':m' => $memberId, ':p' => $positionId]);
        $existing = $st->fetchColumn();

        if ($existing !== false) {
            $up = $this->db->prepare(
                "UPDATE ssc_organization_officers
                 SET assignment_status = 'active', start_date = :sd, end_date = NULL
                 WHERE assignment_id = :id"
            );
            $up->execute([':sd' => $startDate, ':id' => (int)$existing]);
            return (int)$existing;
        }

        $ins = $this->db->prepare(
            "INSERT INTO ssc_organization_officers
               (member_id, organization_id, org_position_id, assignment_status, start_date, created_by)
             VALUES (:m, :o, :p, 'active', :sd, :uid)"
        );
        $ins->execute([
            ':m' => $memberId, ':o' => (int)$member['organization_id'], ':p' => $positionId,
            ':sd' => $startDate, ':uid' => $userId ?: null,
        ]);
        return (int)$this->db->lastInsertId();
    }

    private function rollBackQuietly(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}