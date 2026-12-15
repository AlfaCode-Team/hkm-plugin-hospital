<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Imaging: the modality list, the requests, and their reports.
 *
 * Three tables, one repository, the same reason {@see OrderRepository} holds
 * the lab, procedures and prescriptions together: they are read as one
 * picture (a request with its patient, its visit and its report), and splitting
 * them would mean three joins written three ways.
 *
 * The modality's price lives on `hms_services` and is read through the join
 * below. It is never copied onto the modality.
 */
final class RadiologyRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_imaging_orders';
    }

    // ── Modalities ───────────────────────────────────────────────────────────

    /**
     * @param  array{q: string, modality_type: ?string, state: string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listModalities(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list the imaging modalities', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->modalityWhere($branchId, $filters);

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_imaging_modalities m'
                . ' INNER JOIN hms_services s ON s.id = m.service_id WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                $this->modalitySelect() . ' WHERE ' . $where . ' ORDER BY s.name ASC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_active'], ['price']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findModality(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an imaging modality', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            $row = $this->db->queryOne(
                $this->modalitySelect() . ' WHERE m.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active'], ['price']);
        });
    }

    /**
     * The live modality on this branch already using a code, if any. Codes are
     * how a radiographer reads a request off a sheet, so two must not share one.
     *
     * @return array<string, mixed>|null
     */
    public function findModalityByCode(string $code, ?string $branchId): ?array
    {
        return $this->guard('check a modality code', function () use ($code, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_imaging_modalities WHERE code = :code AND ' . $where,
                $params + ['code' => $code],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertModality(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add an imaging modality', fn() => $this->insertRow($columns, $stamp, 'hms_imaging_modalities'));
    }

    /** @param array<string, mixed> $columns */
    public function updateModality(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an imaging modality', fn() => $this->updateRow($id, $columns, $stamp, 'hms_imaging_modalities'));
    }

    private function modalitySelect(): string
    {
        return 'SELECT m.*, s.name, s.price, s.service_type FROM hms_imaging_modalities m'
            . ' INNER JOIN hms_services s ON s.id = m.service_id';
    }

    /**
     * @param  array{q: string, modality_type: ?string, state: string} $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function modalityWhere(?string $branchId, array $filters): array
    {
        [$where, $params] = $this->liveIn($branchId, 'm');

        $where .= ' AND s.is_voided = :svc_live';
        $params['svc_live'] = 0;

        if ($filters['state'] === 'active') {
            $where .= ' AND m.is_active = :active';
            $params['active'] = 1;
        } elseif ($filters['state'] === 'inactive') {
            $where .= ' AND m.is_active = :active';
            $params['active'] = 0;
        }

        if ($filters['modality_type'] !== null) {
            $where .= ' AND m.modality_type = :mtype';
            $params['mtype'] = $filters['modality_type'];
        }

        if ($filters['q'] !== '') {
            $where .= ' AND ' . $this->dialect()->like('s.name', ':q');
            $params['q'] = $this->dialect()->likeValue($filters['q']);
        }

        return [$where, $params];
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    /**
     * @param  array{status: ?string, urgency: ?string, modality_id: ?string, patient_id: ?string, from: ?string, until: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listOrders(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list imaging requests', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->orderWhere($branchId, $filters);

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_imaging_orders o WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                $this->orderSelect() . ' WHERE ' . $where
                . ' ORDER BY o.requested_at DESC, o.rev DESC, o.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * The radiographer's worklist. Pending work that is due today or earlier:
     * an unscheduled request, or a scheduled one whose day has arrived or
     * passed. A study booked for next week is not on today's screen.
     *
     * Urgency first, then the earlier of its scheduled and requested times.
     *
     * @return list<array<string, mixed>>
     */
    public function worklistFor(?string $branchId, string $before, int $limit = 200): array
    {
        return $this->guard('read the imaging worklist', function () use ($branchId, $before, $limit): array {
            [$where, $params]       = $this->liveIn($branchId, 'o');
            [$names, $statusParams] = self::inClause('st', ['requested', 'scheduled']);

            $rows = $this->db->query(
                $this->orderSelect() . ' WHERE ' . $where . ' AND o.status IN (' . $names . ')'
                . ' AND (o.scheduled_at IS NULL OR o.scheduled_at < :before)'
                // Mirrors ImagingUrgency::rank(): stat 0, urgent 1, routine 2.
                . ' ORDER BY CASE o.urgency WHEN \'stat\' THEN 0 WHEN \'urgent\' THEN 1 ELSE 2 END ASC,'
                . ' COALESCE(o.scheduled_at, o.requested_at) ASC, o.id ASC'
                . $this->dialect()->page($limit),
                $params + $statusParams + ['before' => $before],
            );

            return self::normaliseAll($rows);
        });
    }

    /** @return array<string, mixed>|null */
    public function findOrder(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an imaging request', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'o');

            $row = $this->db->queryOne(
                $this->orderSelect() . ' WHERE o.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertOrder(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise an imaging request', fn() => $this->insertRow($columns, $stamp, 'hms_imaging_orders'));
    }

    /** @param array<string, mixed> $columns */
    public function updateOrder(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an imaging request', fn() => $this->updateRow($id, $columns, $stamp, 'hms_imaging_orders'));
    }

    /** Void a request entered in error (6.1). Returns 0 when it was already void. */
    public function voidOrder(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void an imaging request', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_imaging_orders'));
    }

    private function orderSelect(): string
    {
        return 'SELECT o.*, p.patient_no, p.full_name AS patient_name, v.visit_no'
            . ' FROM hms_imaging_orders o'
            . ' INNER JOIN hms_patients p ON p.id = o.patient_id'
            . ' INNER JOIN hms_visits v ON v.id = o.visit_id';
    }

    /**
     * @param  array{status: ?string, urgency: ?string, modality_id: ?string, patient_id: ?string, from: ?string, until: ?string} $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function orderWhere(?string $branchId, array $filters): array
    {
        [$where, $params] = $this->liveIn($branchId, 'o');

        foreach (['status' => 'status', 'urgency' => 'urgency', 'modality_id' => 'modality_id', 'patient_id' => 'patient_id'] as $column => $param) {
            if (($filters[$column] ?? null) !== null) {
                $where .= ' AND o.' . $column . ' = :f_' . $param;
                $params['f_' . $param] = $filters[$column];
            }
        }

        if (($filters['from'] ?? null) !== null) {
            $where .= ' AND o.requested_at >= :f_from';
            $params['f_from'] = $filters['from'];
        }

        // Exclusive upper bound: the day after `to`, at midnight. Comparing
        // against 23:59:59 would drop a request made in the last second.
        if (($filters['until'] ?? null) !== null) {
            $where .= ' AND o.requested_at < :f_until';
            $params['f_until'] = $filters['until'];
        }

        return [$where, $params];
    }

    // ── Reports ──────────────────────────────────────────────────────────────

    /** The live report of a request — the one that is read, printed and counted. @return array<string, mixed>|null */
    public function currentReportFor(string $orderId): ?array
    {
        return $this->guard('read an imaging report', function () use ($orderId): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_imaging_reports WHERE order_id = :order AND is_voided = :live'
                . ' ORDER BY version DESC' . $this->dialect()->page(1),
                ['order' => $orderId, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, [], ['version']);
        });
    }

    /**
     * Every version of a report, voided ones included, oldest first. This is the
     * amendment trail: what was first written, and what replaced it, and why.
     *
     * @return list<array<string, mixed>>
     */
    public function reportHistory(string $orderId): array
    {
        return $this->guard('read report history', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_imaging_reports WHERE order_id = :order ORDER BY version ASC',
                ['order' => $orderId],
            ),
            [],
            ['version'],
        ));
    }

    /** @param array<string, mixed> $columns */
    public function insertReport(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record an imaging report', fn() => $this->insertRow($columns, $stamp, 'hms_imaging_reports'));
    }

    /** Supersede the live report before an amendment is written beside it. */
    public function voidReportsOf(string $orderId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('supersede an imaging report', fn(): int => $this->voidWhere(
            'order_id = :order',
            ['order' => $orderId],
            $reason,
            $stamp,
            'hms_imaging_reports',
        ));
    }
}
