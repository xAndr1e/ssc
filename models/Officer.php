<?php
declare(strict_types=1);

/**
 * Officer model: ssc_officers joined to the student or employee record.
 * Names come from enr_applicants (students) or em_employees (employees).
 * All queries use prepared statements.
 */
class Officer
{
    private const NAME_SQL = "CASE WHEN o.student_number IS NOT NULL
        THEN CONCAT_WS(' ', a.first_name, a.surname, a.suffix)
        ELSE CONCAT_WS(' ', e.first_name, e.last_name, e.suffix) END";

    private const ID_SQL = "COALESCE(o.student_number, e.employee_code)";

    private const FROM_SQL = "
        FROM ssc_officers o
        LEFT JOIN ssc_positions p ON p.position_id = o.position_id
        LEFT JOIN ssc_terms t     ON t.term_id = o.term_id
        LEFT JOIN enr_students s  ON s.student_number = o.student_number
        LEFT JOIN enr_applicants a ON a.applicant_id = s.applicant_id
        LEFT JOIN em_employees e  ON e.employee_id = o.employee_id";

    public function __construct(private PDO $db) {}

    private function select(): string
    {
        return "SELECT o.officer_id, o.employee_id, o.student_number, o.position_id, o.term_id,
                    o.officer_status, o.photo_path, o.contact_email, o.contact_number, o.public_bio,
                    o.publish_status, o.published_at, o.created_by, o.created_at, o.update_at,
                    p.position_name, t.term_name,
                    IF(o.student_number IS NOT NULL, 'student', 'employee') AS person_type,
                    " . self::NAME_SQL . " AS full_name,
                    " . self::ID_SQL . " AS person_ref"
            . self::FROM_SQL;
    }

    /** Directory list for the portal. $f keys: q, position_id, term_id, officer_status, publish_status */
    public function list(array $f): array
    {
        $where = [];
        $p = [];

        if (($f['q'] ?? '') !== '') {
            $like = '%' . $f['q'] . '%';
            $where[] = '(' . self::NAME_SQL . ' LIKE :q1 OR ' . self::ID_SQL . ' LIKE :q2 OR p.position_name LIKE :q3)';
            $p[':q1'] = $p[':q2'] = $p[':q3'] = $like;
        }
        foreach (['position_id', 'term_id'] as $k) {
            if (!empty($f[$k])) {
                $where[] = "o.$k = :$k";
                $p[":$k"] = (int)$f[$k];
            }
        }
        if (in_array($f['officer_status'] ?? '', ['active', 'inactive'], true)) {
            $where[] = 'o.officer_status = :os';
            $p[':os'] = $f['officer_status'];
        }
        if (in_array($f['publish_status'] ?? '', ['draft', 'pending', 'published', 'unpublished'], true)) {
            $where[] = 'o.publish_status = :ps';
            $p[':ps'] = $f['publish_status'];
        }

        $sql = $this->select() . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY t.start_date DESC, t.term_id DESC, p.position_id ASC, full_name ASC LIMIT 500';
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id): ?array
    {
        $st = $this->db->prepare($this->select() . ' WHERE o.officer_id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Public directory: published profiles only, no contact details. */
    public function published(?int $termId = null): array
    {
        $sql = "SELECT o.officer_id, o.photo_path, o.public_bio, p.position_name, t.term_name,
                    " . self::NAME_SQL . " AS full_name"
            . self::FROM_SQL . " WHERE o.publish_status = 'published' AND o.officer_status = 'active'";
        $p = [];
        if ($termId) {
            $sql .= ' AND o.term_id = :t';
            $p[':t'] = $termId;
        }
        $sql .= ' ORDER BY t.start_date DESC, t.term_id DESC, p.position_id ASC, full_name ASC';
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function duplicateExists(?string $studentNumber, ?int $employeeId, int $positionId, int $termId): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM ssc_officers
             WHERE position_id = :pos AND term_id = :term
               AND ((:sn IS NOT NULL AND student_number = :sn2) OR (:eid IS NOT NULL AND employee_id = :eid2))
             LIMIT 1'
        );
        $st->execute([
            ':pos' => $positionId, ':term' => $termId,
            ':sn' => $studentNumber, ':sn2' => $studentNumber,
            ':eid' => $employeeId, ':eid2' => $employeeId,
        ]);
        return (bool)$st->fetchColumn();
    }

    public function create(array $d, int $userId): int
    {
        $st = $this->db->prepare(
            "INSERT INTO ssc_officers
               (employee_id, student_number, position_id, term_id, officer_status,
                photo_path, contact_email, contact_number, public_bio, publish_status, created_by)
             VALUES (:eid, :sn, :pos, :term, 'active', :photo, :email, :phone, :bio, 'draft', :uid)"
        );
        $st->execute([
            ':eid' => $d['employee_id'], ':sn' => $d['student_number'],
            ':pos' => $d['position_id'], ':term' => $d['term_id'],
            ':photo' => $d['photo_path'], ':email' => $d['contact_email'],
            ':phone' => $d['contact_number'], ':bio' => $d['public_bio'],
            ':uid' => $userId,
        ]);
        return (int)$this->db->lastInsertId();
    }

    /** $resetPublished: a staff edit to a published profile sends it back for approval. */
    public function update(int $id, array $d, bool $resetPublished): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_officers SET
                position_id = :pos, term_id = :term,
                photo_path = COALESCE(:photo, photo_path),
                contact_email = :email, contact_number = :phone, public_bio = :bio,
                officer_status = COALESCE(:os, officer_status),
                publish_status = CASE WHEN :reset = 1 AND publish_status = 'published'
                                      THEN 'pending' ELSE publish_status END
             WHERE officer_id = :id"
        );
        $st->execute([
            ':pos' => $d['position_id'], ':term' => $d['term_id'],
            ':photo' => $d['photo_path'], ':email' => $d['contact_email'],
            ':phone' => $d['contact_number'], ':bio' => $d['public_bio'],
            ':os' => $d['officer_status'], ':reset' => $resetPublished ? 1 : 0,
            ':id' => $id,
        ]);
    }

    public function setPublishStatus(int $id, string $status, int $userId): void
    {
        $st = $this->db->prepare(
            "UPDATE ssc_officers SET publish_status = :s,
                published_by = IF(:s2 = 'published', :uid, published_by),
                published_at = IF(:s3 = 'published', NOW(), published_at)
             WHERE officer_id = :id"
        );
        $st->execute([':s' => $status, ':s2' => $status, ':s3' => $status, ':uid' => $userId, ':id' => $id]);
    }

    /** Officers are never deleted so past terms stay on record; they are set inactive. */
    public function setOfficerStatus(int $id, string $status): void
    {
        $st = $this->db->prepare('UPDATE ssc_officers SET officer_status = :s WHERE officer_id = :id');
        $st->execute([':s' => $status, ':id' => $id]);
    }

    public function positions(): array
    {
        return $this->db->query('SELECT position_id, position_name FROM ssc_positions ORDER BY position_name')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function terms(): array
    {
        return $this->db->query('SELECT term_id, term_name FROM ssc_terms ORDER BY start_date DESC, term_id DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Person picker: active students and active employees matching the query. */
    public function searchPeople(string $type, string $q): array
    {
        $like = '%' . $q . '%';
        if ($type === 'student') {
            $st = $this->db->prepare(
                "SELECT s.student_number AS ref, CONCAT_WS(' ', a.first_name, a.surname, a.suffix) AS name
                 FROM enr_students s JOIN enr_applicants a ON a.applicant_id = s.applicant_id
                 WHERE s.status = 'active'
                   AND (s.student_number LIKE :q1 OR CONCAT_WS(' ', a.first_name, a.surname) LIKE :q2)
                 ORDER BY a.surname LIMIT 8"
            );
        } else {
            $st = $this->db->prepare(
                "SELECT e.employee_id AS ref, CONCAT_WS(' ', e.first_name, e.last_name, e.suffix) AS name
                 FROM em_employees e
                 WHERE e.is_archived = 0 AND e.employment_status = 'Active'
                   AND (e.employee_code LIKE :q1 OR CONCAT_WS(' ', e.first_name, e.last_name) LIKE :q2)
                 ORDER BY e.last_name LIMIT 8"
            );
        }
        $st->execute([':q1' => $like, ':q2' => $like]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}