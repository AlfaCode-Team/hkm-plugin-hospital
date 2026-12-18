<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;

/**
 * `hms_visits` and the three tables that hang directly off a visit:
 * `hms_visit_status_log`, `hms_vitals`, `hms_consultations`.
 *
 * THE QUEUE QUERY IS THIS CLASS'S REASON TO EXIST. Every department's screen
 * (FR-2.1, FR-3.1, FR-4.1) is {@see queue()}: this branch's live visits in one
 * status, oldest first. It runs on a timer on four PCs all day, so it has an
 * index of its own (`idx_hms_visit_queue`) and selects named columns rather
 * than everything.
 */
final class VisitRepository extends HospitalRepository
{
    /**
     * The visit columns that are not strings.
     *
     * `fee_required` is a SQL boolean, which arrives as the string 'f' from
     * PostgreSQL and as 0/1 from the other three — see {@see SqlDialect::bool()}
     * for why `(bool) 'f'` being true is not a theoretical problem. Reading it
     * raw would gate every visit on a PostgreSQL deployment, including the ones
     * opened for a free consultation.
     *
     * @var list<string>
     */
    private const array BOOLEANS = ['fee_required'];

    /** @var list<string> */
    private const array INTEGERS = ['consultation_fee'];

    protected function table(): string
    {
        return 'hms_visits';
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a visit', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_visits WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, self::BOOLEANS, self::INTEGERS);
        });
    }

    /**
     * A visit with the patient's details attached — what every department
     * screen shows at the top (FR-3.1: "patient name, age, visit type").
     *
     * @return array<string, mixed>|null
     */
    public function findWithPatient(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a visit', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'v');

            $row = $this->db->queryOne(
                'SELECT v.*, p.patient_no, p.full_name AS patient_name, p.sex, p.dob, p.age_years, p.phone'
                . ' FROM hms_visits v'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE v.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, self::BOOLEANS, [...self::INTEGERS, 'age_years']);
        });
    }

    /**
     * One department's queue — FR-2.1: "a live queue of visits waiting for
     * triage, oldest first".
     *
     * Oldest first is not cosmetic: it is the only ordering that makes the
     * waiting-time column (FR-3.1) mean anything, and the only one that is fair
     * to the person who arrived at seven.
     *
     * @return list<array<string, mixed>>
     */
    public function queue(
        ?string $branchId,
        VisitStatus $status,
        int $limit = 100,
        /**
         * Narrow the queue to ONE doctor's patients, plus the unassigned.
         *
         * Null means the whole branch's queue, which is what reception, triage,
         * the cashier and an administrator all read. A doctor id is passed only
         * when the hospital has asked for it — see
         * {@see HospitalSettings::doctorScopedQueue()} for the rule and its two
         * exemptions, and {@see VisitService::queue()} for who it applies to.
         *
         * `doctor_id IS NULL OR doctor_id = :doc` and not an equality: a visit
         * reception did not assign belongs to whoever is free, and a query that
         * hid it would mean an unassigned patient appears on no queue at all.
         */
        ?string $doctorId = null,
    ): array {
        return $this->guard('read a queue', function () use ($branchId, $status, $limit, $doctorId): array {
            [$where, $params] = $this->liveIn($branchId, 'v');

            if ($doctorId !== null) {
                $where          .= ' AND (v.doctor_id IS NULL OR v.doctor_id = :doc)';
                $params['doc']   = $doctorId;
            }

            $rows = $this->db->query(
                // The fee columns ride along on rows this index already found:
                // a doctor reading a queue of thirty needs to see which of them
                // are waiting on the cashier BEFORE opening one, and the
                // alternative was thirty refusals. What is still OWED is worked
                // out in the service, which reads the payments for the whole
                // page in one go — see `VisitService::queue()`.
                'SELECT v.id, v.visit_no, v.type, v.status, v.doctor_id, v.complaint, v.created_at,'
                . ' v.consultation_service_id, v.consultation_fee, v.fee_required,'
                . ' p.id AS patient_id, p.patient_no, p.full_name AS patient_name, p.sex, p.dob, p.age_years'
                . ' FROM hms_visits v'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE ' . $where . ' AND v.status = :status'
                . ' ORDER BY v.created_at ASC, v.rev ASC, v.id ASC' . $this->dialect()->page($limit),
                $params + ['status' => $status->value],
            );

            return self::normaliseAll($rows, self::BOOLEANS, [...self::INTEGERS, 'age_years']);
        });
    }

    /**
     * @param  array<string, mixed> $filters  patient_id, status, type, doctor_id, from, to, q
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list visits', function () use ($branchId, $filters, $limit, $offset): array {
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId, 'v');

            foreach (['patient_id' => 'v.patient_id', 'type' => 'v.type', 'doctor_id' => 'v.doctor_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where       .= ' AND ' . $column . ' = :' . $key;
                    $params[$key] = $filters[$key];
                }
            }

            $statuses = $filters['statuses'] ?? [];

            if (\is_array($statuses) && $statuses !== []) {
                [$names, $statusParams] = self::inClause('status', array_values($statuses));
                $where                 .= ' AND v.status IN (' . $names . ')';
                $params                += $statusParams;
            }

            if (($filters['from'] ?? null) !== null) {
                $where         .= ' AND v.created_at >= :from';
                $params['from'] = $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null) {
                $where       .= ' AND v.created_at <= :to';
                $params['to'] = $filters['to'] . ' 23:59:59';
            }

            if (($filters['q'] ?? '') !== '') {
                // One placeholder per column — see the long note in
                // `PatientRepository::search()`. A single `:q` named three
                // times is accepted by SQLite and refused by a NATIVE prepare
                // on MySQL or PostgreSQL with "Invalid parameter number", so
                // this search answered 500 on every MySQL deployment.
                $value   = $dialect->likeValue((string) $filters['q']);
                $clauses = [];

                foreach (['p.full_name', 'p.patient_no', 'v.visit_no'] as $i => $column) {
                    $placeholder          = 'q' . $i;
                    $params[$placeholder] = $value;
                    $clauses[]            = $dialect->like($column, ':' . $placeholder);
                }

                $where .= ' AND (' . implode(' OR ', $clauses) . ')';
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_visits v'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT v.*, p.patient_no, p.full_name AS patient_name, p.sex, p.age_years'
                . ' FROM hms_visits v'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE ' . $where . ' ORDER BY v.created_at DESC, v.rev DESC, v.id DESC'
                . $dialect->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, self::BOOLEANS, [...self::INTEGERS, 'age_years']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** How many live visits sit in each status — the queue badges on every screen. */
    public function queueCounts(?string $branchId, ?string $doctorId = null): array
    {
        return $this->guard('count the queues', function () use ($branchId, $doctorId): array {
            [$where, $params] = $this->liveIn($branchId);

            // NARROWED THE SAME WAY `queue()` IS, or the badge lies.
            //
            // These counts are the numbers on the menu beside each queue. A
            // doctor whose queue shows two patients and whose badge says
            // nineteen will go looking for seventeen patients who are not
            // hers — so the two have to answer the same question, and the
            // condition is written once in each place against the same rule.
            if ($doctorId !== null) {
                $where        .= ' AND (doctor_id IS NULL OR doctor_id = :doc)';
                $params['doc'] = $doctorId;
            }

            $rows = $this->db->query(
                'SELECT status, COUNT(*) AS total FROM hms_visits WHERE ' . $where . ' GROUP BY status',
                $params,
            );

            $counts = [];

            foreach (VisitStatus::cases() as $case) {
                $counts[$case->value] = 0;
            }

            foreach ($rows as $row) {
                $counts[(string) $row['status']] = (int) $row['total'];
            }

            return $counts;
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a visit', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a visit', fn() => $this->updateRow($id, $columns, $stamp));
    }

    // ── Status log (4.2: "Each status change is logged with user and time") ──

    /** @param array<string, mixed> $columns */
    public function logStatus(array $columns, WriteStamp $stamp): void
    {
        $this->guard('log a status change', fn() => $this->insertRow($columns, $stamp, 'hms_visit_status_log'));
    }

    /** @return list<array<string, mixed>> */
    public function statusHistory(string $visitId): array
    {
        return $this->guard('read a visit\'s history', function () use ($visitId): array {
            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_visit_status_log WHERE visit_id = :visit AND is_voided = :live'
                    . ' ORDER BY changed_at ASC, rev ASC, id ASC',
                    ['visit' => $visitId, 'live' => 0],
                ),
                ['is_manual'],
            );
        });
    }

    // ── Vitals (FR-2.2) ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertVitals(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record vitals', fn() => $this->insertRow($columns, $stamp, 'hms_vitals'));
    }

    /**
     * Every set of vitals for a visit, newest first.
     *
     * A list rather than one row: an inpatient's observations are taken
     * repeatedly, and 4.3 says IPD charges accumulate over a stay. A single
     * row per visit would have made the second reading overwrite the first.
     *
     * @return list<array<string, mixed>>
     */
    public function vitalsFor(string $visitId): array
    {
        return $this->guard('read vitals', function () use ($visitId): array {
            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_vitals WHERE visit_id = :visit AND is_voided = :live'
                    . ' ORDER BY recorded_at DESC, rev DESC, id DESC',
                    ['visit' => $visitId, 'live' => 0],
                ),
                [],
                ['bp_systolic', 'bp_diastolic', 'pulse', 'resp_rate'],
            );
        });
    }

    // ── Consultation (FR-3.3) ────────────────────────────────────────────────

    /** @return array<string, mixed>|null the open consultation for a visit, if any */
    public function openConsultation(string $visitId): ?array
    {
        return $this->guard('read the consultation', function () use ($visitId): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_consultations WHERE visit_id = :visit AND is_voided = :live'
                . ' ORDER BY started_at DESC, rev DESC, id DESC' . $this->dialect()->page(1),
                ['visit' => $visitId, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function consultationsFor(string $visitId): array
    {
        return $this->guard('read consultations', function () use ($visitId): array {
            return self::normaliseAll($this->db->query(
                'SELECT * FROM hms_consultations WHERE visit_id = :visit AND is_voided = :live'
                . ' ORDER BY started_at ASC, rev ASC, id ASC',
                ['visit' => $visitId, 'live' => 0],
            ));
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertConsultation(array $columns, WriteStamp $stamp): void
    {
        $this->guard('open a consultation', fn() => $this->insertRow($columns, $stamp, 'hms_consultations'));
    }

    /** @param array<string, mixed> $columns */
    public function updateConsultation(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a consultation', fn() => $this->updateRow($id, $columns, $stamp, 'hms_consultations'));
    }

    /**
     * FR-1.4: a patient's full history — every visit they have ever had.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * This patient's recent visits that CARRIED a consultation fee.
     *
     * The candidate set for the grace window (FR-6.6): a patient who paid for a
     * consultation may be seen again free for the next fortnight. Whether a
     * candidate actually COUNTS depends on whether its fee was settled, and
     * that is a sum over `hms_bills` — so it is answered in the service with
     * `BillingRepository::paidForVisits()` rather than joined here.
     *
     * TWO QUERIES AND NOT ONE, DELIBERATELY. A single query would need either a
     * correlated subquery over the bills or a GROUP BY with a HAVING on a SUM,
     * and the `feeOutstanding` rule — `feeRequired` AND the snapshotted fee
     * MINUS what the bill took — already lives on {@see Visit}. Expressing it a
     * second time in SQL is how the gate and the badge come to disagree, which
     * is the exact failure the entity method was written to prevent.
     *
     * `$since` is a DATETIME STRING, formatted by the caller from the clock the
     * rest of the write uses. Date arithmetic is not done here: the four
     * supported drivers each spell it differently and none of them portably.
     *
     * @return list<array<string, mixed>>  newest first
     */
    public function feeBearingVisitsSince(
        string $patientId,
        ?string $branchId,
        string $since,
        int $limit = 20,
    ): array {
        return $this->guard('read a patient\'s recent consultations', function () use ($patientId, $branchId, $since, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll($this->db->query(
                'SELECT * FROM hms_visits WHERE ' . $where . ' AND patient_id = :patient'
                . ' AND consultation_service_id IS NOT NULL AND consultation_fee > 0'
                . ' AND created_at >= :since'
                . ' ORDER BY created_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                $params + ['patient' => $patientId, 'since' => $since],
            ));
        });
    }

    public function historyFor(string $patientId, ?string $branchId, int $limit = 50): array
    {
        return $this->guard('read a patient\'s visits', function () use ($patientId, $branchId, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll($this->db->query(
                'SELECT * FROM hms_visits WHERE ' . $where . ' AND patient_id = :patient'
                . ' ORDER BY created_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                $params + ['patient' => $patientId],
            ));
        });
    }
}
