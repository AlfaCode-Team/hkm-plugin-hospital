<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_diagnoses` — coded diagnoses on a visit.
 *
 * WHERE THE PATIENT COMES FROM
 * ----------------------------
 * Every read takes the patient from the VISIT (`v.patient_id`), not from the
 * `patient_id` column on the diagnosis. The column is written once, from the
 * visit, so that the row is self-describing; but a patient merge repoints
 * visits, and a diagnosis that still named the retired patient would drop out
 * of that patient's history. Reading through the visit keeps the answer right
 * whether or not the merge also repoints this table.
 *
 * THE MORBIDITY READ
 * ------------------
 * {@see morbidity()} is the one aggregate this table answers, and it is a plain
 * GROUP BY over the stored snapshots: it does not join the code book, so a
 * withdrawn or re-titled code counts exactly as it was coded. Ruled-out
 * diagnoses are excluded, because a diagnosis that was considered and rejected
 * is not a case.
 */
final class DiagnosisRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_diagnoses';
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add a diagnosis', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('amend a diagnosis', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function void(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a diagnosis', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a diagnosis', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.*, v.visit_no, v.patient_id AS current_patient_id, p.patient_no, p.full_name AS patient_name'
                . ' FROM hms_diagnoses d'
                . ' INNER JOIN hms_visits v ON v.id = d.visit_id'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE d.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /**
     * Every live diagnosis on one visit, in the order they were coded. The
     * service reads the primary rule from this list inside the transaction.
     *
     * @return list<array<string, mixed>>
     */
    public function forVisit(string $visitId, ?string $branchId): array
    {
        return $this->guard('read a visit\'s diagnoses', function () use ($visitId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            return self::normaliseAll($this->db->query(
                'SELECT d.*, v.visit_no, v.patient_id AS current_patient_id'
                . ' FROM hms_diagnoses d'
                . ' INNER JOIN hms_visits v ON v.id = d.visit_id'
                . ' WHERE d.visit_id = :visit AND ' . $where
                . ' ORDER BY d.created_at ASC, d.rev ASC, d.id ASC',
                $params + ['visit' => $visitId],
            ));
        });
    }

    /**
     * Diagnoses across visits, by the date of the VISIT — the encounter, not
     * the moment somebody typed the code, because that is what a return counts.
     *
     * @param  array{from?: ?string, to?: ?string, code?: ?string, type?: ?string, patient_id?: ?string, certainty?: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list diagnoses', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'd');
            $where .= ' AND v.is_voided = :visit_live';
            $params['visit_live'] = 0;

            if (($filters['from'] ?? null) !== null) {
                $where .= ' AND v.created_at >= :from';
                $params['from'] = $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null) {
                $where .= ' AND v.created_at <= :to';
                $params['to'] = $filters['to'] . ' 23:59:59';
            }

            if (($filters['code'] ?? null) !== null) {
                $where .= ' AND d.icd10_code = :code';
                $params['code'] = (string) $filters['code'];
            }

            if (($filters['type'] ?? null) !== null) {
                $where .= ' AND d.diagnosis_type = :type';
                $params['type'] = (string) $filters['type'];
            }

            if (($filters['certainty'] ?? null) !== null) {
                $where .= ' AND d.certainty = :certainty';
                $params['certainty'] = (string) $filters['certainty'];
            }

            if (($filters['patient_id'] ?? null) !== null) {
                $where .= ' AND v.patient_id = :patient';
                $params['patient'] = (string) $filters['patient_id'];
            }

            $from = ' FROM hms_diagnoses d'
                . ' INNER JOIN hms_visits v ON v.id = d.visit_id'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE ' . $where;

            $total = $this->db->queryOne('SELECT COUNT(*) AS n' . $from, $params);

            $rows = $this->db->query(
                'SELECT d.*, v.visit_no, v.patient_id AS current_patient_id, v.created_at AS visit_date,'
                . ' p.patient_no, p.full_name AS patient_name' . $from
                . ' ORDER BY v.created_at DESC, d.rev DESC, d.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /**
     * Coded diagnoses by code and chapter over a range of visit dates.
     *
     * One row per (chapter, code). Ruled-out diagnoses are left out, and so are
     * diagnoses on a voided visit. `patients` is the number of DISTINCT
     * patients for that code in that range.
     *
     * @return list<array{chapter: string, code: string, title: string, cases: int, patients: int}>
     */
    public function morbidity(?string $branchId, string $from, string $to, ?string $type): array
    {
        return $this->guard('count diagnoses for the morbidity return', function () use ($branchId, $from, $to, $type): array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $where .= ' AND v.is_voided = :visit_live'
                . ' AND v.created_at >= :from AND v.created_at <= :to'
                . ' AND d.certainty <> :ruled_out';

            $params += [
                'visit_live' => 0,
                'from'       => $from . ' 00:00:00',
                'to'         => $to . ' 23:59:59',
                'ruled_out'  => 'ruled_out',
            ];

            if ($type !== null) {
                $where .= ' AND d.diagnosis_type = :type';
                $params['type'] = $type;
            }

            // No ORDER BY: roman numerals do not sort as text, so the service
            // orders chapters itself (see Morbidity::shape()).
            $rows = $this->db->query(
                'SELECT d.icd10_chapter AS chapter, d.icd10_code AS code, MAX(d.icd10_title) AS title,'
                . ' COUNT(*) AS cases, COUNT(DISTINCT v.patient_id) AS patients'
                . ' FROM hms_diagnoses d INNER JOIN hms_visits v ON v.id = d.visit_id'
                . ' WHERE ' . $where
                . ' GROUP BY d.icd10_chapter, d.icd10_code',
                $params,
            );

            return array_map(static fn(array $r): array => [
                'chapter'  => (string) $r['chapter'],
                'code'     => (string) $r['code'],
                'title'    => (string) $r['title'],
                'cases'    => (int) $r['cases'],
                'patients' => (int) $r['patients'],
            ], $rows);
        });
    }
}
