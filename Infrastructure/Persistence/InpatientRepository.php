<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The ward's six tables, behind one repository.
 *
 * They are one repository because they are one transaction: admitting a
 * patient writes the admission AND opens the bed assignment, and discharging
 * writes the discharge AND closes it. Split across two repositories, each
 * would be correct on its own and the pair would leave a discharged patient
 * holding a bed — the state the board cannot recover from, because nothing
 * looks wrong on either row.
 *
 * `occupantOf()` IS THE LOCK. It is called inside the admitting transaction
 * and nowhere else, because the question "is this bed free" is only ever
 * worth asking at the instant the answer is acted on.
 */
final class InpatientRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_admissions';
    }

    // ── Wards ────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function wards(?string $branchId, bool $activeOnly = false): array
    {
        return $this->guard('read the wards', function () use ($branchId, $activeOnly): array {
            [$where, $params] = $this->liveIn($branchId);

            if ($activeOnly) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_wards WHERE ' . $where . ' ORDER BY name ASC',
                    $params,
                ),
                ['is_active'],
                ['daily_rate'],
            );
        });
    }

    /** @return array<string, mixed>|null */
    public function ward(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a ward', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_wards WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active'], ['daily_rate']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertWard(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a ward', fn() => $this->insertRow($columns, $stamp, 'hms_wards'));
    }

    /** @param array<string, mixed> $columns */
    public function updateWard(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a ward', fn() => $this->updateRow($id, $columns, $stamp, 'hms_wards'));
    }

    // ── Beds ─────────────────────────────────────────────────────────────────

    /**
     * Every bed with its ward, and whether somebody is in it.
     *
     * One query, not a bed list plus an occupancy lookup per row: a hundred-bed
     * hospital opening the ward board would otherwise be a hundred round trips,
     * and the board is the screen a nurse refreshes most.
     *
     * @return list<array<string, mixed>>
     */
    public function beds(?string $branchId, ?string $wardId = null, bool $freeOnly = false): array
    {
        return $this->guard('read the beds', function () use ($branchId, $wardId, $freeOnly): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            if ($wardId !== null) {
                $where .= ' AND b.ward_id = :ward';
                $params['ward'] = $wardId;
            }

            $params['assignlive'] = 0;
            $params['admitlive']  = 0;

            $rows = $this->db->query(
                'SELECT b.*, w.name AS ward_name, w.code AS ward_code, w.ward_type,'
                . ' w.sex_policy, w.is_active AS ward_active, w.daily_rate AS ward_daily_rate,'
                . ' a.id AS admission_id, a.admission_no, a.patient_id, a.admitted_at,'
                . ' p.full_name AS patient_name, p.patient_no, p.sex AS patient_sex'
                . ' FROM hms_beds b'
                . ' INNER JOIN hms_wards w ON w.id = b.ward_id'
                // The occupant: an assignment with no end, joined to its
                // admission. LEFT, so an empty bed is still a row.
                . ' LEFT JOIN hms_bed_assignments ba ON ba.bed_id = b.id'
                . '   AND ba.to_at IS NULL AND ba.is_voided = :assignlive'
                . ' LEFT JOIN hms_admissions a ON a.id = ba.admission_id AND a.is_voided = :admitlive'
                . ' LEFT JOIN hms_patients p ON p.id = a.patient_id'
                . ' WHERE ' . $where
                . ' ORDER BY w.name ASC, b.bed_no ASC',
                $params,
            );

            $beds = self::normaliseAll($rows, ['is_active', 'ward_active'], ['daily_rate', 'ward_daily_rate']);

            if (!$freeOnly) {
                return $beds;
            }

            return array_values(array_filter(
                $beds,
                static fn(array $bed): bool => $bed['admission_id'] === null,
            ));
        });
    }

    /** @return array<string, mixed>|null the bed joined to its ward */
    public function bed(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a bed', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $row = $this->db->queryOne(
                'SELECT b.*, w.name AS ward_name, w.code AS ward_code, w.sex_policy,'
                . ' w.is_active AS ward_active, w.daily_rate AS ward_daily_rate'
                . ' FROM hms_beds b INNER JOIN hms_wards w ON w.id = b.ward_id'
                . ' WHERE ' . $where . ' AND b.id = :id',
                $params + ['id' => $id],
            );

            return $row === null
                ? null
                : self::normalise($row, ['is_active', 'ward_active'], ['daily_rate', 'ward_daily_rate']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertBed(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a bed', fn() => $this->insertRow($columns, $stamp, 'hms_beds'));
    }

    /** @param array<string, mixed> $columns */
    public function updateBed(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a bed', fn() => $this->updateRow($id, $columns, $stamp, 'hms_beds'));
    }

    /**
     * Who is in this bed right now — the id of the live admission, or null.
     *
     * Read INSIDE the admitting transaction. Two clerks admitting two patients
     * to one bed in the same second is not hypothetical on a four-PC LAN at
     * handover time; it is the ordinary race, and this read under the
     * transaction's lock is what settles it.
     */
    public function occupantOf(string $bedId): ?string
    {
        return $this->guard('check whether a bed is free', function () use ($bedId): ?string {
            $row = $this->db->queryOne(
                'SELECT ba.admission_id FROM hms_bed_assignments ba'
                . ' INNER JOIN hms_admissions a ON a.id = ba.admission_id'
                . ' WHERE ba.bed_id = :bed AND ba.to_at IS NULL'
                . ' AND ba.is_voided = :assignlive AND a.is_voided = :admitlive'
                . ' AND a.status = :admitted',
                ['bed' => $bedId, 'assignlive' => 0, 'admitlive' => 0, 'admitted' => 'admitted'],
            );

            return $row === null ? null : (string) $row['admission_id'];
        });
    }

    /** @return array{total: int, occupied: int} */
    public function bedCounts(?string $branchId, ?string $wardId = null): array
    {
        return $this->guard('count the beds', function () use ($branchId, $wardId): array {
            [$where, $params] = $this->liveIn($branchId, 'b');
            $params['active'] = 1;
            $where .= ' AND b.is_active = :active';

            if ($wardId !== null) {
                $where .= ' AND b.ward_id = :ward';
                $params['ward'] = $wardId;
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_beds b WHERE ' . $where,
                $params,
            );

            $occupied = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_beds b'
                . ' INNER JOIN hms_bed_assignments ba ON ba.bed_id = b.id'
                . '   AND ba.to_at IS NULL AND ba.is_voided = :assignlive'
                . ' INNER JOIN hms_admissions a ON a.id = ba.admission_id'
                . '   AND a.is_voided = :admitlive AND a.status = :admitted'
                . ' WHERE ' . $where,
                $params + ['assignlive' => 0, 'admitlive' => 0, 'admitted' => 'admitted'],
            );

            return [
                'total'    => (int) ($total['n'] ?? 0),
                'occupied' => (int) ($occupied['n'] ?? 0),
            ];
        });
    }

    // ── Admissions ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertAdmission(array $columns, WriteStamp $stamp): void
    {
        $this->guard('admit a patient', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateAdmission(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an admission', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function admission(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an admission', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                'SELECT a.*, p.full_name AS patient_name, p.patient_no, p.sex AS patient_sex,'
                . ' p.phone AS patient_phone, v.visit_no, w.name AS ward_name, b.bed_no'
                . ' FROM hms_admissions a'
                . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
                . ' LEFT JOIN hms_visits v ON v.id = a.visit_id'
                . ' LEFT JOIN hms_wards w ON w.id = a.ward_id'
                . ' LEFT JOIN hms_beds b ON b.id = a.bed_id'
                . ' WHERE ' . $where . ' AND a.id = :id',
                $params + ['id' => $id],
            );

            return $row === null
                ? null
                : self::normalise($row, [], ['charged_amount', 'charged_days', 'expected_days']);
        });
    }

    /** The live admission on a visit, if the visit has one. @return array<string, mixed>|null */
    public function liveAdmissionForVisit(string $visitId, ?string $branchId): ?array
    {
        return $this->guard('read a visit admission', function () use ($visitId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                'SELECT a.* FROM hms_admissions a WHERE ' . $where
                . ' AND a.visit_id = :visit AND a.status = :admitted',
                $params + ['visit' => $visitId, 'admitted' => 'admitted'],
            );

            return $row === null ? null : self::normalise($row, [], ['charged_amount', 'charged_days']);
        });
    }

    /**
     * The ward board, or the discharge register, depending on the filter.
     *
     * @param  array<string, mixed> $filters  status, ward_id, patient_id, overstay_only, from, to
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function admissions(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the admissions', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
                $where .= ' AND a.status = :status';
                $params['status'] = (string) $filters['status'];
            }

            if (($filters['ward_id'] ?? null) !== null && $filters['ward_id'] !== '') {
                $where .= ' AND a.ward_id = :ward';
                $params['ward'] = (string) $filters['ward_id'];
            }

            if (($filters['patient_id'] ?? null) !== null && $filters['patient_id'] !== '') {
                $where .= ' AND a.patient_id = :patient';
                $params['patient'] = (string) $filters['patient_id'];
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND a.admitted_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND a.admitted_at < :to';
                $params['to'] = (string) $filters['to'];
            }

            // Over-stay is "still here, and the expected day has passed".
            // Compared in SQL against a bound date rather than filtered in PHP,
            // so the page count is right — a PHP filter would paginate the
            // unfiltered set and hand back short pages.
            if (($filters['overstay_before'] ?? null) !== null && $filters['overstay_before'] !== '') {
                $where .= ' AND a.status = :overstay_admitted'
                    . ' AND a.expected_discharge_on IS NOT NULL'
                    . ' AND a.expected_discharge_on < :overstay_before';
                $params['overstay_admitted'] = 'admitted';
                $params['overstay_before']   = (string) $filters['overstay_before'];
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_admissions a WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT a.*, p.full_name AS patient_name, p.patient_no, p.sex AS patient_sex,'
                . ' p.phone AS patient_phone, v.visit_no,'
                . ' w.name AS ward_name, b.bed_no'
                . ' FROM hms_admissions a'
                . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
                . ' LEFT JOIN hms_visits v ON v.id = a.visit_id'
                . ' LEFT JOIN hms_wards w ON w.id = a.ward_id'
                . ' LEFT JOIN hms_beds b ON b.id = a.bed_id'
                . ' WHERE ' . $where
                . ' ORDER BY a.admitted_at DESC, a.rev DESC, a.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['charged_amount', 'charged_days', 'expected_days']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    // ── Bed assignments ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertAssignment(array $columns, WriteStamp $stamp): void
    {
        $this->guard('assign a bed', fn() => $this->insertRow($columns, $stamp, 'hms_bed_assignments'));
    }

    /**
     * Close whatever bed this admission is in, as of $at.
     *
     * Returns how many it closed — zero is normal for an admission that never
     * had a bed, and the caller treats it as such rather than as an error.
     */
    public function closeOpenAssignment(string $admissionId, string $at, WriteStamp $stamp): int
    {
        return $this->guard('release a bed', fn(): int => $this->db->execute(
            'UPDATE hms_bed_assignments SET to_at = :to_at, rev = :rev, device_id = :device_id,'
            . ' updated_at = :updated_at, updated_by = :updated_by'
            . ' WHERE admission_id = :admission AND to_at IS NULL AND is_voided = :live',
            [
                'to_at'      => $at,
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'admission'  => $admissionId,
                'live'       => 0,
            ],
        ));
    }

    /**
     * Every bed this admission has occupied, oldest first — the bed history,
     * and the input {@see \Plugins\Hospital\Domain\Services\StayCalculator}
     * prices.
     *
     * @return list<array<string, mixed>>
     */
    public function assignmentsFor(string $admissionId): array
    {
        return $this->guard('read the bed history', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_bed_assignments WHERE admission_id = :admission'
                . ' AND is_voided = :live ORDER BY from_at ASC, rev ASC, id ASC',
                ['admission' => $admissionId, 'live' => 0],
            ),
            [],
            ['daily_rate'],
        ));
    }

    /**
     * Every bed a set of admissions has occupied, keyed by admission.
     *
     * One query for a whole ward board, so showing the running balance beside
     * each patient is not one query per bed.
     *
     * @param  list<string> $admissionIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function assignmentsForMany(array $admissionIds): array
    {
        if ($admissionIds === []) {
            return [];
        }

        return $this->guard('read the bed histories', function () use ($admissionIds): array {
            [$names, $params] = self::inClause('adm', array_values(array_unique($admissionIds)));

            $rows = $this->db->query(
                'SELECT * FROM hms_bed_assignments WHERE admission_id IN (' . $names . ')'
                . ' AND is_voided = :live ORDER BY from_at ASC, rev ASC, id ASC',
                $params + ['live' => 0],
            );

            $byAdmission = array_fill_keys($admissionIds, []);

            foreach (self::normaliseAll($rows, [], ['daily_rate']) as $row) {
                $byAdmission[(string) $row['admission_id']][] = $row;
            }

            return $byAdmission;
        });
    }

    // ── Nursing rounds ───────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertRound(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a nursing round', fn() => $this->insertRow($columns, $stamp, 'hms_nursing_rounds'));
    }

    /** @return list<array<string, mixed>> */
    public function roundsFor(string $admissionId, int $limit, int $offset): array
    {
        return $this->guard('read the nursing rounds', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_nursing_rounds WHERE admission_id = :admission AND is_voided = :live'
                . ' ORDER BY rounded_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit, $offset),
                ['admission' => $admissionId, 'live' => 0],
            ),
            ['is_handover'],
        ));
    }

    /**
     * The handover report: every admission on the ward with its latest note.
     *
     * @return list<array<string, mixed>>
     */
    public function handover(?string $branchId, string $since): array
    {
        return $this->guard('read the handover report', function () use ($branchId, $since): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $rows = $this->db->query(
                'SELECT a.id AS admission_id, a.admission_no, a.admitted_at, a.expected_discharge_on,'
                . ' p.full_name AS patient_name, p.patient_no, p.sex AS patient_sex,'
                . ' w.name AS ward_name, b.bed_no,'
                . ' r.rounded_at, r.observations, r.care_given, r.handover_notes, r.shift'
                . ' FROM hms_admissions a'
                . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
                . ' LEFT JOIN hms_wards w ON w.id = a.ward_id'
                . ' LEFT JOIN hms_beds b ON b.id = a.bed_id'
                // The latest round since the cutoff, if there is one. A patient
                // with no note is still on the list — they are the ones the
                // incoming shift most needs to be told about.
                . ' LEFT JOIN hms_nursing_rounds r ON r.id = ('
                . '   SELECT r2.id FROM hms_nursing_rounds r2'
                . '   WHERE r2.admission_id = a.id AND r2.is_voided = :roundlive'
                . '     AND r2.rounded_at >= :since'
                . '   ORDER BY r2.rounded_at DESC, r2.rev DESC, r2.id DESC' . $this->dialect()->page(1)
                . ' )'
                . ' WHERE ' . $where . ' AND a.status = :admitted'
                . ' ORDER BY w.name ASC, b.bed_no ASC',
                $params + ['admitted' => 'admitted', 'roundlive' => 0, 'since' => $since],
            );

            return self::normaliseAll($rows);
        });
    }

    // ── Medication administration ────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertDose(array $columns, WriteStamp $stamp): void
    {
        $this->guard('schedule a dose', fn() => $this->insertRow($columns, $stamp, 'hms_medication_administrations'));
    }

    /** @param array<string, mixed> $columns */
    public function updateDose(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a dose', fn() => $this->updateRow($id, $columns, $stamp, 'hms_medication_administrations'));
    }

    /** @return array<string, mixed>|null */
    public function dose(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a dose', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_medication_administrations WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['quantity']);
        });
    }

    /**
     * The drug round: what is due, over a window.
     *
     * @param  array<string, mixed> $filters  admission_id, status, from, to
     * @return list<array<string, mixed>>
     */
    public function doses(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the drug round', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            if (($filters['admission_id'] ?? null) !== null && $filters['admission_id'] !== '') {
                $where .= ' AND m.admission_id = :admission';
                $params['admission'] = (string) $filters['admission_id'];
            }

            if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
                $where .= ' AND m.status = :status';
                $params['status'] = (string) $filters['status'];
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND m.due_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND m.due_at < :to';
                $params['to'] = (string) $filters['to'];
            }

            $rows = $this->db->query(
                'SELECT m.*, a.admission_no, p.full_name AS patient_name, p.patient_no,'
                . ' w.name AS ward_name, b.bed_no'
                . ' FROM hms_medication_administrations m'
                . ' INNER JOIN hms_admissions a ON a.id = m.admission_id'
                . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
                . ' LEFT JOIN hms_wards w ON w.id = a.ward_id'
                . ' LEFT JOIN hms_beds b ON b.id = a.bed_id'
                . ' WHERE ' . $where
                . ' ORDER BY m.due_at ASC, m.rev ASC, m.id ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return self::normaliseAll($rows, [], ['quantity']);
        });
    }

    /**
     * "Drug Administration Balances": per medicine on this admission, how many
     * doses were prescribed, given and are still outstanding.
     *
     * @return list<array<string, mixed>>
     */
    public function doseBalances(string $admissionId): array
    {
        return $this->guard('read the drug balances', function () use ($admissionId): array {
            $rows = $this->db->query(
                'SELECT medicine_id, medicine_name,'
                . ' COUNT(*) AS scheduled,'
                . " SUM(CASE WHEN status = 'given'   THEN 1 ELSE 0 END) AS given,"
                . " SUM(CASE WHEN status = 'due'     THEN 1 ELSE 0 END) AS due,"
                . " SUM(CASE WHEN status = 'missed'  THEN 1 ELSE 0 END) AS missed,"
                . " SUM(CASE WHEN status = 'refused' THEN 1 ELSE 0 END) AS refused,"
                . " SUM(CASE WHEN status = 'given'   THEN quantity ELSE 0 END) AS quantity_given"
                . ' FROM hms_medication_administrations'
                . ' WHERE admission_id = :admission AND is_voided = :live'
                . ' GROUP BY medicine_id, medicine_name ORDER BY medicine_name ASC',
                ['admission' => $admissionId, 'live' => 0],
            );

            return array_map(static fn(array $r): array => [
                'medicineId'    => $r['medicine_id'] === null ? null : (string) $r['medicine_id'],
                'name'          => (string) $r['medicine_name'],
                'scheduled'     => (int) $r['scheduled'],
                'given'         => (int) $r['given'],
                'due'           => (int) $r['due'],
                'missed'        => (int) $r['missed'],
                'refused'       => (int) $r['refused'],
                'quantityGiven' => (int) $r['quantity_given'],
            ], $rows);
        });
    }

    public function voidDose(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard(
            'cancel a dose',
            fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_medication_administrations'),
        );
    }
}
