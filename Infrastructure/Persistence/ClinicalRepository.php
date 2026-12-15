<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Allergies, screenings and referrals.
 *
 * `allergiesOf()` runs before every prescription in the hospital. It is one
 * indexed read of one patient's rows — no joins — because a doctor types a
 * medicine name and expects the warning before they have finished the word.
 */
final class ClinicalRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_patient_allergies';
    }

    // ── Allergies ────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function allergiesOf(string $patientId): array
    {
        return $this->guard('read a patient\'s allergies', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_patient_allergies WHERE patient_id = :p AND is_voided = :live'
                . ' ORDER BY noted_at DESC, rev DESC, id DESC',
                ['p' => $patientId, 'live' => 0],
            ),
        ));
    }

    /** @param array<string, mixed> $columns */
    public function insertAllergy(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record an allergy', fn() => $this->insertRow($columns, $stamp));
    }

    public function voidAllergy(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('remove an allergy', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function allergy(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an allergy', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_patient_allergies WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row);
        });
    }

    // ── Screenings ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertScreening(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a screening', fn() => $this->insertRow($columns, $stamp, 'hms_screenings'));
    }

    /** @return list<array<string, mixed>> */
    public function screeningsFor(string $visitId): array
    {
        return $this->guard('read a visit\'s screenings', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_screenings WHERE visit_id = :v AND is_voided = :live ORDER BY screened_at DESC, rev DESC, id DESC',
                ['v' => $visitId, 'live' => 0],
            ),
        ));
    }

    /**
     * The statutory count: screenings of one kind over a period, by outcome.
     *
     * @return list<array<string, mixed>>
     */
    public function screeningSummary(?string $branchId, string $type, string $from, string $to): array
    {
        return $this->guard('summarise the screenings', function () use ($branchId, $type, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId);

            $rows = $this->db->query(
                'SELECT outcome, COUNT(*) AS n FROM hms_screenings WHERE ' . $where
                . ' AND screening_type = :stype AND screened_at >= :from AND screened_at < :to'
                . ' GROUP BY outcome ORDER BY n DESC',
                $params + ['stype' => $type, 'from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'outcome' => (string) $r['outcome'],
                'count'   => (int) $r['n'],
            ], $rows);
        });
    }

    // ── Referrals ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertReferral(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a referral', fn() => $this->insertRow($columns, $stamp, 'hms_referrals'));
    }

    /** @param array<string, mixed> $columns */
    public function updateReferral(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a referral', fn() => $this->updateRow($id, $columns, $stamp, 'hms_referrals'));
    }

    /** @return array<string, mixed>|null */
    public function referral(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a referral', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            $row = $this->db->queryOne(
                'SELECT r.*, p.full_name AS patient_name, p.patient_no'
                . ' FROM hms_referrals r INNER JOIN hms_patients p ON p.id = r.patient_id'
                . ' WHERE ' . $where . ' AND r.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function referrals(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the referrals', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            foreach (['direction' => 'direction', 'status' => 'status',
                      'patient_id' => 'patient_id', 'visit_id' => 'visit_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND r.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND r.referred_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND r.referred_at < :to';
                $params['to'] = (string) $filters['to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_referrals r WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT r.*, p.full_name AS patient_name, p.patient_no'
                . ' FROM hms_referrals r INNER JOIN hms_patients p ON p.id = r.patient_id'
                . ' WHERE ' . $where . ' ORDER BY r.referred_at DESC, r.rev DESC, r.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /**
     * Who the hospital exchanges patients with — both directions in one list.
     *
     * @return list<array<string, mixed>>
     */
    public function referralPartners(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read the referral partners', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId);

            $rows = $this->db->query(
                'SELECT facility_name,'
                . " SUM(CASE WHEN direction = 'out' THEN 1 ELSE 0 END) AS sent,"
                . " SUM(CASE WHEN direction = 'in'  THEN 1 ELSE 0 END) AS received,"
                . ' COUNT(*) AS total'
                . ' FROM hms_referrals WHERE ' . $where
                . ' AND referred_at >= :from AND referred_at < :to'
                . ' GROUP BY facility_name ORDER BY total DESC',
                $params + ['from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'facility' => (string) $r['facility_name'],
                'sent'     => (int) $r['sent'],
                'received' => (int) $r['received'],
                'total'    => (int) $r['total'],
            ], $rows);
        });
    }
}
