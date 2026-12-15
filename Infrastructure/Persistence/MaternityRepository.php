<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The five maternity tables, behind one repository.
 *
 * They are one repository for the reason the ward's six are one: a delivery
 * closes a pregnancy, writes the mother's fee and opens the newborns' patient
 * records, and a half-written birth leaves a baby with no delivery to hang from
 * — a state nothing on the ward board or the register would ever flag.
 *
 * READS ARE BRANCH-SCOPED IN SQL, through {@see liveIn()}, like every other
 * repository here. The DHIS2 counts below are the same rule applied to
 * aggregates: a branch that forgets its filter reports zero, not another
 * branch's births.
 *
 * NULLABLE BOOLEANS ARE NOT NORMALISED BY THE BASE CLASS. Its boolean rule turns
 * null into false, which is right for a flag and wrong for "placenta complete",
 * where null means "not recorded". {@see tidy()} keeps the states apart.
 */
final class MaternityRepository extends HospitalRepository
{
    /** Every integer column this repository reads, so a driver's string is an int. */
    private const array INTEGERS = [
        'rev', 'gravida', 'para', 'contact_no', 'gestation_weeks', 'fundal_height_cm',
        'fetal_heart_rate', 'iptp_dose', 'tt_dose', 'first_stage_minutes', 'second_stage_minutes',
        'third_stage_minutes', 'blood_loss_ml', 'charged_amount', 'birth_order', 'birth_weight_g',
        'apgar_1', 'apgar_5', 'day_since_delivery', 'maternal_pulse', 'newborn_weight_g', 'count',
    ];

    /** The flags that are never null. */
    private const array FLAGS = [
        'is_voided', 'high_risk', 'iron_folate_given', 'itn_given', 'hiv_test_done', 'hiv_result_known',
        'syphilis_test_done', 'resuscitation_required', 'bcg_given', 'polio0_given', 'jaundice',
        'counselling_given',
    ];

    protected function table(): string
    {
        return 'hms_pregnancies';
    }

    // ── Pregnancies ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPregnancy(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a pregnancy', fn() => $this->insertRow($columns, $stamp, 'hms_pregnancies'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePregnancy(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a pregnancy', fn() => $this->updateRow($id, $columns, $stamp, 'hms_pregnancies'));
    }

    public function voidPregnancy(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a pregnancy', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_pregnancies'));
    }

    /** @return array<string, mixed>|null */
    public function pregnancy(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a pregnancy', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT p.*, pt.full_name AS patient_name, pt.patient_no, pt.dob AS patient_dob'
                . ' FROM hms_pregnancies p'
                . ' INNER JOIN hms_patients pt ON pt.id = p.patient_id'
                . ' WHERE ' . $where . ' AND p.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * The one open episode a patient may have. Two open pregnancies for one
     * woman is a register that double-counts her contacts.
     *
     * @return array<string, mixed>|null
     */
    public function activePregnancyFor(string $patientId, ?string $branchId): ?array
    {
        return $this->guard('read a patient\'s open pregnancy', function () use ($patientId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT p.* FROM hms_pregnancies p WHERE ' . $where
                . ' AND p.patient_id = :patient AND p.status = :status',
                $params + ['patient' => $patientId, 'status' => 'active'],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * @param  array<string, mixed> $filters  status, high_risk, patient_id, edd_from, edd_to
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function pregnancies(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the ANC register', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            if (($filters['status'] ?? '') !== '') {
                $where .= ' AND p.status = :status';
                $params['status'] = (string) $filters['status'];
            }

            if (($filters['high_risk'] ?? '') !== '') {
                $where .= ' AND p.high_risk = :high_risk';
                $params['high_risk'] = (int) $filters['high_risk'];
            }

            if (($filters['patient_id'] ?? '') !== '') {
                $where .= ' AND p.patient_id = :patient';
                $params['patient'] = (string) $filters['patient_id'];
            }

            if (($filters['edd_from'] ?? '') !== '') {
                $where .= ' AND p.edd >= :edd_from';
                $params['edd_from'] = (string) $filters['edd_from'];
            }

            if (($filters['edd_to'] ?? '') !== '') {
                $where .= ' AND p.edd <= :edd_to';
                $params['edd_to'] = (string) $filters['edd_to'];
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_pregnancies p WHERE ' . $where,
                $params,
            );

            // Earliest due date first: the register is read as "who is due next".
            $rows = $this->db->query(
                'SELECT p.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_pregnancies p'
                . ' INNER JOIN hms_patients pt ON pt.id = p.patient_id'
                . ' WHERE ' . $where
                . ' ORDER BY p.edd ASC, p.rev ASC, p.id ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(fn(array $r): array => $this->tidy($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @return list<array<string, mixed>> */
    public function liveDeliveriesOfPregnancy(string $pregnancyId): array
    {
        return $this->guard('read a pregnancy\'s deliveries', fn(): array => $this->db->query(
            'SELECT id FROM hms_deliveries WHERE pregnancy_id = :p AND is_voided = :live',
            ['p' => $pregnancyId, 'live' => 0],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function liveAncFor(string $pregnancyId): array
    {
        return $this->guard('read a pregnancy\'s contacts', fn(): array => $this->db->query(
            'SELECT id, contact_no FROM hms_anc_visits WHERE pregnancy_id = :p AND is_voided = :live',
            ['p' => $pregnancyId, 'live' => 0],
        ));
    }

    // ── Antenatal contacts ───────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertAnc(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record an antenatal contact', fn() => $this->insertRow($columns, $stamp, 'hms_anc_visits'));
    }

    /** @param array<string, mixed> $columns */
    public function updateAnc(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an antenatal contact', fn() => $this->updateRow($id, $columns, $stamp, 'hms_anc_visits'));
    }

    public function voidAnc(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void an antenatal contact', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_anc_visits'));
    }

    /** @return array<string, mixed>|null */
    public function anc(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an antenatal contact', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                'SELECT a.*, pt.full_name AS patient_name, pt.patient_no, v.visit_no'
                . ' FROM hms_anc_visits a'
                . ' INNER JOIN hms_patients pt ON pt.id = a.patient_id'
                . ' LEFT JOIN hms_visits v ON v.id = a.visit_id'
                . ' WHERE ' . $where . ' AND a.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * The live contact already hanging off this visit, if there is one. A visit
     * is one contact: a second would count the same consultation twice.
     *
     * @return array<string, mixed>|null
     */
    public function ancForVisit(string $visitId, ?string $branchId): ?array
    {
        return $this->guard('read a visit\'s antenatal contact', function () use ($visitId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                'SELECT a.id, a.pregnancy_id FROM hms_anc_visits a WHERE ' . $where . ' AND a.visit_id = :visit',
                $params + ['visit' => $visitId],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /** Is this contact number already taken by a live contact other than $exceptId? */
    public function ancNumberTaken(string $pregnancyId, int $contactNo, ?string $exceptId, ?string $branchId): bool
    {
        return $this->guard('check a contact number', function () use ($pregnancyId, $contactNo, $exceptId, $branchId): bool {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $sql = 'SELECT COUNT(*) AS n FROM hms_anc_visits a WHERE ' . $where
                . ' AND a.pregnancy_id = :pregnancy AND a.contact_no = :n';

            $params += ['pregnancy' => $pregnancyId, 'n' => $contactNo];

            if ($exceptId !== null) {
                $sql .= ' AND a.id <> :except';
                $params['except'] = $exceptId;
            }

            $row = $this->db->queryOne($sql, $params);

            return (int) ($row['n'] ?? 0) > 0;
        });
    }

    /** @return list<array<string, mixed>> */
    public function ancByPregnancy(string $pregnancyId, ?string $branchId): array
    {
        return $this->guard('read a pregnancy\'s contacts', function () use ($pregnancyId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $rows = $this->db->query(
                'SELECT a.* FROM hms_anc_visits a WHERE ' . $where
                . ' AND a.pregnancy_id = :pregnancy ORDER BY a.contact_no ASC',
                $params + ['pregnancy' => $pregnancyId],
            );

            return array_map(fn(array $r): array => $this->tidy($r), $rows);
        });
    }

    /**
     * @param  array<string, mixed> $filters  pregnancy_id, patient_id, contact_no, from, to
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function ancs(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the antenatal contacts', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            if (($filters['pregnancy_id'] ?? '') !== '') {
                $where .= ' AND a.pregnancy_id = :pregnancy';
                $params['pregnancy'] = (string) $filters['pregnancy_id'];
            }

            if (($filters['patient_id'] ?? '') !== '') {
                $where .= ' AND a.patient_id = :patient';
                $params['patient'] = (string) $filters['patient_id'];
            }

            if (($filters['contact_no'] ?? '') !== '') {
                $where .= ' AND a.contact_no = :n';
                $params['n'] = (int) $filters['contact_no'];
            }

            if (($filters['from'] ?? '') !== '') {
                $where .= ' AND a.contact_date >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? '') !== '') {
                $where .= ' AND a.contact_date <= :to';
                $params['to'] = (string) $filters['to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_anc_visits a WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT a.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_anc_visits a'
                . ' INNER JOIN hms_patients pt ON pt.id = a.patient_id'
                . ' WHERE ' . $where
                . ' ORDER BY a.contact_date DESC, a.rev DESC, a.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(fn(array $r): array => $this->tidy($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    // ── Deliveries ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertDelivery(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a delivery', fn() => $this->insertRow($columns, $stamp, 'hms_deliveries'));
    }

    /** @param array<string, mixed> $columns */
    public function updateDelivery(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a delivery', fn() => $this->updateRow($id, $columns, $stamp, 'hms_deliveries'));
    }

    public function voidDelivery(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a delivery', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_deliveries'));
    }

    /** @return array<string, mixed>|null */
    public function delivery(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a delivery', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.*, pt.full_name AS patient_name, pt.patient_no, w.name AS ward_name, b.bed_no'
                . ' FROM hms_deliveries d'
                . ' INNER JOIN hms_patients pt ON pt.id = d.patient_id'
                . ' LEFT JOIN hms_admissions ad ON ad.id = d.admission_id'
                . ' LEFT JOIN hms_wards w ON w.id = ad.ward_id'
                . ' LEFT JOIN hms_beds b ON b.id = ad.bed_id'
                . ' WHERE ' . $where . ' AND d.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * The live delivery already recorded against this admission. A stay has one
     * delivery; a second would bill the labour fee twice.
     *
     * @return array<string, mixed>|null
     */
    public function liveDeliveryForAdmission(string $admissionId, ?string $branchId): ?array
    {
        return $this->guard('read an admission\'s delivery', function () use ($admissionId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.id FROM hms_deliveries d WHERE ' . $where . ' AND d.admission_id = :admission',
                $params + ['admission' => $admissionId],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * @param  array<string, mixed> $filters  pregnancy_id, patient_id, mode, maternal_outcome, from, to
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function deliveries(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the deliveries', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            foreach ([
                'pregnancy_id'     => 'd.pregnancy_id',
                'patient_id'       => 'd.patient_id',
                'mode'             => 'd.mode',
                'maternal_outcome' => 'd.maternal_outcome',
            ] as $key => $column) {
                if (($filters[$key] ?? '') !== '') {
                    $param = 'f_' . $key;
                    $where .= ' AND ' . $column . ' = :' . $param;
                    $params[$param] = (string) $filters[$key];
                }
            }

            if (($filters['from'] ?? '') !== '') {
                $where .= ' AND d.delivered_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? '') !== '') {
                $where .= ' AND d.delivered_at < :to';
                $params['to'] = $this->exclusiveEnd((string) $filters['to']);
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_deliveries d WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT d.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_deliveries d'
                . ' INNER JOIN hms_patients pt ON pt.id = d.patient_id'
                . ' WHERE ' . $where
                . ' ORDER BY d.delivered_at DESC, d.rev DESC, d.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(fn(array $r): array => $this->tidy($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    // ── Births ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertBirth(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a birth', fn() => $this->insertRow($columns, $stamp, 'hms_births'));
    }

    /** @param array<string, mixed> $columns */
    public function updateBirth(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a birth', fn() => $this->updateRow($id, $columns, $stamp, 'hms_births'));
    }

    public function voidBirth(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a birth', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_births'));
    }

    /** @return array<string, mixed>|null */
    public function birth(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a birth', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $row = $this->db->queryOne(
                'SELECT b.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_births b INNER JOIN hms_patients pt ON pt.id = b.patient_id'
                . ' WHERE ' . $where . ' AND b.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function birthsOf(string $deliveryId, ?string $branchId): array
    {
        return $this->guard('read a delivery\'s births', function () use ($deliveryId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $rows = $this->db->query(
                'SELECT b.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_births b INNER JOIN hms_patients pt ON pt.id = b.patient_id'
                . ' WHERE ' . $where . ' AND b.delivery_id = :delivery ORDER BY b.birth_order ASC',
                $params + ['delivery' => $deliveryId],
            );

            return array_map(fn(array $r): array => $this->tidy($r), $rows);
        });
    }

    /**
     * The next order for a delivery's baby. Counts VOIDED births too: an order
     * is never reused, so a voided first-born does not let a second baby take
     * the number 1 and collide on the unique index.
     */
    public function nextBirthOrder(string $deliveryId): int
    {
        return $this->guard('number a birth', function () use ($deliveryId): int {
            $row = $this->db->queryOne(
                'SELECT MAX(birth_order) AS top FROM hms_births WHERE delivery_id = :delivery',
                ['delivery' => $deliveryId],
            );

            return ((int) ($row['top'] ?? 0)) + 1;
        });
    }

    // ── Postnatal ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPostnatal(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a postnatal visit', fn() => $this->insertRow($columns, $stamp, 'hms_postnatal_visits'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePostnatal(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a postnatal visit', fn() => $this->updateRow($id, $columns, $stamp, 'hms_postnatal_visits'));
    }

    public function voidPostnatal(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a postnatal visit', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_postnatal_visits'));
    }

    /** @return array<string, mixed>|null */
    public function postnatal(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a postnatal visit', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            $row = $this->db->queryOne(
                'SELECT n.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_postnatal_visits n INNER JOIN hms_patients pt ON pt.id = n.patient_id'
                . ' WHERE ' . $where . ' AND n.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function postnatalOf(string $deliveryId, ?string $branchId): array
    {
        return $this->guard('read a delivery\'s postnatal visits', function () use ($deliveryId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            $rows = $this->db->query(
                'SELECT n.* FROM hms_postnatal_visits n WHERE ' . $where
                . ' AND n.delivery_id = :delivery ORDER BY n.contact_date ASC, n.rev ASC, n.id ASC',
                $params + ['delivery' => $deliveryId],
            );

            return array_map(fn(array $r): array => $this->tidy($r), $rows);
        });
    }

    /** @return array<string, mixed>|null */
    public function postnatalForVisit(string $visitId, ?string $branchId): ?array
    {
        return $this->guard('read a visit\'s postnatal visit', function () use ($visitId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            $row = $this->db->queryOne(
                'SELECT n.id FROM hms_postnatal_visits n WHERE ' . $where . ' AND n.visit_id = :visit',
                $params + ['visit' => $visitId],
            );

            return $row === null ? null : $this->tidy($row);
        });
    }

    /**
     * @param  array<string, mixed> $filters  delivery_id, patient_id, from, to
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function postnatals(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the postnatal visits', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            if (($filters['delivery_id'] ?? '') !== '') {
                $where .= ' AND n.delivery_id = :delivery';
                $params['delivery'] = (string) $filters['delivery_id'];
            }

            if (($filters['patient_id'] ?? '') !== '') {
                $where .= ' AND n.patient_id = :patient';
                $params['patient'] = (string) $filters['patient_id'];
            }

            if (($filters['from'] ?? '') !== '') {
                $where .= ' AND n.contact_date >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? '') !== '') {
                $where .= ' AND n.contact_date <= :to';
                $params['to'] = (string) $filters['to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_postnatal_visits n WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT n.*, pt.full_name AS patient_name, pt.patient_no'
                . ' FROM hms_postnatal_visits n INNER JOIN hms_patients pt ON pt.id = n.patient_id'
                . ' WHERE ' . $where
                . ' ORDER BY n.contact_date DESC, n.rev DESC, n.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(fn(array $r): array => $this->tidy($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    // ── The DHIS2 counts ─────────────────────────────────────────────────────
    //
    // Each takes a closed interval of days, as Y-m-d, and counts LIVE rows of
    // THIS branch. The DHIS2 department reads these; it does not re-derive them.

    /** @return list<array{contact_no: int, count: int}> */
    /**
     * The EXCLUSIVE upper bound for a day range over a DATETIME column.
     *
     * ── THE BUG THIS EXISTS TO CLOSE ────────────────────────────────────────
     *
     * Every window here is half-open, `>= :from AND < :to`, which is the rule
     * {@see ReportRepository} states: "Date windows are half-open [from, to) on
     * datetimes, and inclusive on DATE columns. Mixing the two is how a report
     * silently loses the last day."
     *
     * This file mixed them. It bound `:to` as the raw end DATE — either
     * `'2026-12-31'` or `'2026-12-31 00:00:00'` — against `delivered_at`, which
     * is a datetime. A delivery at eight in the morning on the 31st is not less
     * than midnight on the 31st, so every delivery, birth, low-birth-weight
     * baby and maternal death on the LAST DAY of the period was dropped: from
     * the midwife's own list, and from the DHIS2 return compiled off the same
     * queries. A month's figures were wrong by one day's work, consistently,
     * in the direction of under-reporting — and a maternal death is exactly the
     * number nobody may under-report.
     *
     * Advancing the bound rather than switching to `<= '23:59:59'` keeps the
     * half-open form the rest of the codebase documents, and does not depend on
     * the column having no fractional seconds.
     *
     * A value that already carries a time is passed through untouched: it is
     * then an explicit instant the caller chose, not a date standing for a day.
     */
    private function exclusiveEnd(string $to): string
    {
        $to = trim($to);

        if ($to === '' || str_contains($to, ' ') || str_contains($to, 'T')) {
            return $to;
        }

        return (new \DateTimeImmutable($to . ' 00:00:00'))
            ->modify('+1 day')
            ->format('Y-m-d 00:00:00');
    }

    public function ancByContactNumber(?string $branchId, string $from, string $to): array
    {
        return $this->guard('count antenatal contacts', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $rows = $this->db->query(
                'SELECT a.contact_no, COUNT(*) AS n FROM hms_anc_visits a WHERE ' . $where
                . ' AND a.contact_date >= :from AND a.contact_date <= :to'
                . ' GROUP BY a.contact_no ORDER BY a.contact_no ASC',
                $params + ['from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'contact_no' => (int) $r['contact_no'],
                'count'      => (int) $r['n'],
            ], $rows);
        });
    }

    /** @return list<array{mode: string, count: int}> */
    public function deliveriesByMode(?string $branchId, string $from, string $to): array
    {
        return $this->guard('count deliveries', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $rows = $this->db->query(
                'SELECT d.mode, COUNT(*) AS n FROM hms_deliveries d WHERE ' . $where
                . ' AND d.delivered_at >= :from AND d.delivered_at < :to GROUP BY d.mode ORDER BY d.mode ASC',
                $params + ['from' => $from . ' 00:00:00', 'to' => $this->exclusiveEnd($to)],
            );

            return array_map(static fn(array $r): array => ['mode' => (string) $r['mode'], 'count' => (int) $r['n']], $rows);
        });
    }

    /** @return list<array{outcome: string, count: int}> */
    public function birthsByOutcome(?string $branchId, string $from, string $to): array
    {
        return $this->guard('count births', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $rows = $this->db->query(
                'SELECT b.outcome, COUNT(*) AS n FROM hms_births b WHERE ' . $where
                . ' AND b.birth_at >= :from AND b.birth_at < :to GROUP BY b.outcome ORDER BY b.outcome ASC',
                $params + ['from' => $from . ' 00:00:00', 'to' => $this->exclusiveEnd($to)],
            );

            return array_map(static fn(array $r): array => ['outcome' => (string) $r['outcome'], 'count' => (int) $r['n']], $rows);
        });
    }

    /**
     * Babies born alive under 2,500 g: the low-birth-weight indicator. A baby who
     * was born alive and died within the day still counts, because the weight was taken.
     */
    public function lowBirthWeightLive(?string $branchId, string $from, string $to): int
    {
        return $this->guard('count low birth weight', function () use ($branchId, $from, $to): int {
            [$where, $params] = $this->liveIn($branchId, 'b');
            [$names, $alive] = self::inClause('alive', ['live_birth', 'neonatal_death']);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_births b WHERE ' . $where
                . ' AND b.outcome IN (' . $names . ') AND b.birth_weight_g IS NOT NULL AND b.birth_weight_g < :grams'
                . ' AND b.birth_at >= :from AND b.birth_at < :to',
                $params + $alive + ['grams' => 2500, 'from' => $from . ' 00:00:00', 'to' => $this->exclusiveEnd($to)],
            );

            return (int) ($row['n'] ?? 0);
        });
    }

    public function maternalDeaths(?string $branchId, string $from, string $to): int
    {
        return $this->guard('count maternal deaths', function () use ($branchId, $from, $to): int {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_deliveries d WHERE ' . $where
                . ' AND d.maternal_outcome = :died AND d.delivered_at >= :from AND d.delivered_at < :to',
                $params + ['died' => 'died', 'from' => $from . ' 00:00:00', 'to' => $this->exclusiveEnd($to)],
            );

            return (int) ($row['n'] ?? 0);
        });
    }

    // ── Normalisation ────────────────────────────────────────────────────────

    /**
     * The base normalisation, extended with the nullable booleans put back as
     * they were: null stays null (not recorded), and a value is a real bool.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function tidy(array $row): array
    {
        $row = self::normalise($row, self::FLAGS, self::INTEGERS);

        foreach (['placenta_complete', 'breastfed_within_1h'] as $nullable) {
            if (\array_key_exists($nullable, $row) && $row[$nullable] !== null) {
                $row[$nullable] = SqlDialect::bool($row[$nullable]);
            }
        }

        return $row;
    }
}
