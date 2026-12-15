<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Vendors, stores, purchase orders, batches, transfers and stock takes.
 *
 * `batchesOf()` IS THE ONE TO READ CAREFULLY. It returns each batch's quantity
 * ON HAND, and that figure is a SUM over `hms_stock_movements` — not a column.
 * 6.2's rule still holds exactly as it did before batches existed: there is one
 * ledger, and everything else is an aggregate of it. A `quantity` column on the
 * batch would be a second number for the same stock, and the first time the two
 * disagreed nobody could say which was right.
 */
final class ProcurementRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_purchase_orders';
    }

    // ── Vendors ──────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function vendors(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the vendors', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);

            if (($filters['active_only'] ?? false) === true) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['q'] ?? null) !== null && trim((string) $filters['q']) !== '') {
                $dialect = $this->dialect();
                $where  .= ' AND (' . $dialect->like('name', ':q') . ' OR ' . $dialect->like('code', ':q2') . ')';
                $params['q']  = $dialect->likeValue((string) $filters['q']);
                $params['q2'] = $dialect->likeValue((string) $filters['q']);
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_vendors WHERE ' . $where, $params);

            return [
                'data' => self::normaliseAll(
                    $this->db->query(
                        'SELECT * FROM hms_vendors WHERE ' . $where . ' ORDER BY name ASC'
                        . $this->dialect()->page($limit, $offset),
                        $params,
                    ),
                    ['is_active'],
                    ['payment_terms_days'],
                ),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function vendor(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a vendor', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_vendors WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_active'], ['payment_terms_days']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertVendor(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a vendor', fn() => $this->insertRow($columns, $stamp, 'hms_vendors'));
    }

    /** @param array<string, mixed> $columns */
    public function updateVendor(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a vendor', fn() => $this->updateRow($id, $columns, $stamp, 'hms_vendors'));
    }

    // ── Locations ────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function locations(?string $branchId, bool $activeOnly = false): array
    {
        return $this->guard('read the stores', function () use ($branchId, $activeOnly): array {
            [$where, $params] = $this->liveIn($branchId);

            if ($activeOnly) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            return self::normaliseAll(
                $this->db->query('SELECT * FROM hms_stock_locations WHERE ' . $where . ' ORDER BY name ASC', $params),
                ['is_default', 'is_active'],
            );
        });
    }

    /** @return array<string, mixed>|null */
    public function location(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a store', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_stock_locations WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_default', 'is_active']);
        });
    }

    /** @return array<string, mixed>|null the branch's default store */
    public function defaultLocation(?string $branchId): ?array
    {
        return $this->guard('read the default store', function () use ($branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_stock_locations WHERE ' . $where . ' AND is_default = :yes',
                $params + ['yes' => 1],
            );

            return $row === null ? null : self::normalise($row, ['is_default', 'is_active']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertLocation(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a store', fn() => $this->insertRow($columns, $stamp, 'hms_stock_locations'));
    }

    /** @param array<string, mixed> $columns */
    public function updateLocation(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a store', fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_locations'));
    }

    /**
     * Clear the default flag everywhere else.
     *
     * Run inside the same transaction that sets the new one, so the branch
     * never has two defaults — which would mean the pharmacy sold from
     * whichever store the query happened to return first.
     */
    public function clearDefaultLocations(?string $branchId, string $exceptId, WriteStamp $stamp): void
    {
        $this->guard('clear the default store', function () use ($branchId, $exceptId, $stamp): void {
            [$where, $params] = $this->liveIn($branchId);

            $this->db->execute(
                'UPDATE hms_stock_locations SET is_default = :no, rev = :rev, device_id = :device_id,'
                . ' updated_at = :updated_at, updated_by = :updated_by'
                . ' WHERE ' . $where . ' AND id <> :except',
                $params + [
                    'no' => 0, 'rev' => $stamp->rev, 'device_id' => $stamp->deviceId,
                    'updated_at' => $stamp->at, 'updated_by' => $stamp->userId, 'except' => $exceptId,
                ],
            );
        });
    }

    // ── Purchase orders ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPurchaseOrder(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise a purchase order', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updatePurchaseOrder(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a purchase order', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function insertPurchaseOrderItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_purchase_order_items', 'purchase_order_id');

        $this->guard('add a line to a purchase order',
            fn() => $this->insertRow($columns, $stamp, 'hms_purchase_order_items'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePurchaseOrderItem(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a purchase order line',
            fn() => $this->updateRow($id, $columns, $stamp, 'hms_purchase_order_items'));
    }

    /** @return array<string, mixed>|null */
    public function purchaseOrder(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a purchase order', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'o');

            $row = $this->db->queryOne(
                'SELECT o.*, v.name AS vendor_name, v.code AS vendor_code, l.name AS location_name'
                . ' FROM hms_purchase_orders o'
                . ' INNER JOIN hms_vendors v ON v.id = o.vendor_id'
                . ' LEFT JOIN hms_stock_locations l ON l.id = o.location_id'
                . ' WHERE ' . $where . ' AND o.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['total_amount']);
        });
    }

    /** @return list<array<string, mixed>> */
    public function purchaseOrderItems(string $purchaseOrderId): array
    {
        return $this->guard('read a purchase order\'s lines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_purchase_order_items WHERE purchase_order_id = :po AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['po' => $purchaseOrderId, 'live' => 0],
            ),
            [],
            ['quantity', 'received_quantity', 'unit_cost'],
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function purchaseOrders(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the purchase orders', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'o');

            foreach (['status' => 'status', 'vendor_id' => 'vendor_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND o.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['outstanding'] ?? false) === true) {
                $where .= " AND o.status IN ('approved', 'part_received')";
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_purchase_orders o WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT o.*, v.name AS vendor_name, v.code AS vendor_code'
                . ' FROM hms_purchase_orders o INNER JOIN hms_vendors v ON v.id = o.vendor_id'
                . ' WHERE ' . $where . ' ORDER BY o.ordered_on DESC, o.po_no DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['total_amount']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    // ── Batches ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertBatch(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a batch', fn() => $this->insertRow($columns, $stamp, 'hms_stock_batches'));
    }

    /** @param array<string, mixed> $columns */
    public function updateBatch(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a batch', fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_batches'));
    }

    /** @return array<string, mixed>|null */
    public function batch(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a batch', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_stock_batches WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_quarantined'],
                ['received_quantity', 'unit_cost']);
        });
    }

    /**
     * Every batch of one medicine, with what is LEFT of each.
     *
     * The quantity is a SUM over the movements carrying that batch id — see
     * the class note. One query, grouped, so picking from batches is not one
     * aggregate per batch while a pharmacist is at the counter.
     *
     * @return list<array<string, mixed>>
     */
    public function batchesOf(string $medicineId, ?string $branchId, ?string $locationId = null): array
    {
        return $this->guard('read the batches', function () use ($medicineId, $branchId, $locationId): array {
            [$where, $params] = $this->liveIn($branchId, 'b');
            $params['medicine'] = $medicineId;
            $where .= ' AND b.medicine_id = :medicine';

            if ($locationId !== null) {
                $where .= ' AND b.location_id = :location';
                $params['location'] = $locationId;
            }

            $rows = $this->db->query(
                'SELECT b.*, l.name AS location_name,'
                . ' COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'   THEN -1 * ABS(sm.quantity)"
                . "     WHEN sm.movement_type = 'adjust' THEN sm.quantity"
                . '     WHEN sm.movement_type IS NULL    THEN 0'
                . '     ELSE ABS(sm.quantity) END), 0) AS on_hand'
                . ' FROM hms_stock_batches b'
                . ' LEFT JOIN hms_stock_locations l ON l.id = b.location_id'
                . ' LEFT JOIN hms_stock_movements sm ON sm.batch_id = b.id AND sm.is_voided = :movelive'
                . ' WHERE ' . $where
                . ' GROUP BY b.id, b.medicine_id, b.batch_no, b.expires_on, b.location_id,'
                . ' b.purchase_order_id, b.vendor_id, b.received_quantity, b.unit_cost, b.received_at,'
                . ' b.received_by, b.is_quarantined, b.quarantine_reason, b.branch_id, b.rev, b.device_id,'
                . ' b.is_voided, b.void_reason, b.voided_by, b.voided_at, b.created_at, b.created_by,'
                . ' b.updated_at, b.updated_by, l.name'
                . ' ORDER BY b.expires_on ASC, b.rev ASC, b.id ASC',
                $params + ['movelive' => 0],
            );

            return self::normaliseAll($rows, ['is_quarantined'],
                ['received_quantity', 'unit_cost', 'on_hand']);
        });
    }

    /**
     * Batches expiring within a window, across the whole store.
     *
     * @return list<array<string, mixed>>
     */
    public function expiringBatches(?string $branchId, string $before, int $limit, int $offset): array
    {
        return $this->guard('read the expiry report', function () use ($branchId, $before, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $rows = $this->db->query(
                'SELECT b.*, m.name AS medicine_name, m.unit, l.name AS location_name,'
                . ' COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'   THEN -1 * ABS(sm.quantity)"
                . "     WHEN sm.movement_type = 'adjust' THEN sm.quantity"
                . '     WHEN sm.movement_type IS NULL    THEN 0'
                . '     ELSE ABS(sm.quantity) END), 0) AS on_hand'
                . ' FROM hms_stock_batches b'
                . ' INNER JOIN hms_medicines m ON m.id = b.medicine_id'
                . ' LEFT JOIN hms_stock_locations l ON l.id = b.location_id'
                . ' LEFT JOIN hms_stock_movements sm ON sm.batch_id = b.id AND sm.is_voided = :movelive'
                . ' WHERE ' . $where . ' AND b.expires_on IS NOT NULL AND b.expires_on <= :before'
                . ' GROUP BY b.id, b.medicine_id, b.batch_no, b.expires_on, b.location_id,'
                . ' b.purchase_order_id, b.vendor_id, b.received_quantity, b.unit_cost, b.received_at,'
                . ' b.received_by, b.is_quarantined, b.quarantine_reason, b.branch_id, b.rev, b.device_id,'
                . ' b.is_voided, b.void_reason, b.voided_by, b.voided_at, b.created_at, b.created_by,'
                . ' b.updated_at, b.updated_by, m.name, m.unit, l.name'
                // Only what is actually still on the shelf. A batch sold out
                // before it dated is not a problem anybody needs to see.
                . ' HAVING COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'   THEN -1 * ABS(sm.quantity)"
                . "     WHEN sm.movement_type = 'adjust' THEN sm.quantity"
                . '     WHEN sm.movement_type IS NULL    THEN 0'
                . '     ELSE ABS(sm.quantity) END), 0) > 0'
                . ' ORDER BY b.expires_on ASC, b.rev ASC, b.id ASC' . $this->dialect()->page($limit, $offset),
                $params + ['movelive' => 0, 'before' => $before],
            );

            return self::normaliseAll($rows, ['is_quarantined'],
                ['received_quantity', 'unit_cost', 'on_hand']);
        });
    }

    /** Stock on hand in ONE store, for one medicine. */
    public function onHandAt(string $medicineId, string $locationId, ?string $branchId): int
    {
        return $this->guard('read a store\'s stock', function () use ($medicineId, $locationId, $branchId): int {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(CASE'
                . "   WHEN movement_type = 'sale'   THEN -1 * ABS(quantity)"
                . "   WHEN movement_type = 'adjust' THEN quantity"
                . '   ELSE ABS(quantity) END), 0) AS on_hand'
                . ' FROM hms_stock_movements WHERE ' . $where
                . ' AND medicine_id = :medicine AND location_id = :location',
                $params + ['medicine' => $medicineId, 'location' => $locationId],
            );

            return (int) ($row['on_hand'] ?? 0);
        });
    }

    // ── Transfers ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertTransfer(array $columns, WriteStamp $stamp): void
    {
        $this->guard('request a transfer', fn() => $this->insertRow($columns, $stamp, 'hms_stock_transfers'));
    }

    /** @param array<string, mixed> $columns */
    public function updateTransfer(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a transfer', fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_transfers'));
    }

    /** @param array<string, mixed> $columns */
    public function insertTransferItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_stock_transfer_items', 'stock_transfer_id');

        $this->guard('add a line to a transfer',
            fn() => $this->insertRow($columns, $stamp, 'hms_stock_transfer_items'));
    }

    /** @param array<string, mixed> $columns */
    public function updateTransferItem(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a transfer line',
            fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_transfer_items'));
    }

    /** @return array<string, mixed>|null */
    public function transfer(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a transfer', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 't');

            $row = $this->db->queryOne(
                'SELECT t.*, f.name AS from_location_name, o.name AS to_location_name'
                . ' FROM hms_stock_transfers t'
                . ' INNER JOIN hms_stock_locations f ON f.id = t.from_location_id'
                . ' INNER JOIN hms_stock_locations o ON o.id = t.to_location_id'
                . ' WHERE ' . $where . ' AND t.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['has_discrepancy']);
        });
    }

    /** @return list<array<string, mixed>> */
    public function transferItems(string $transferId): array
    {
        return $this->guard('read a transfer\'s lines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_stock_transfer_items WHERE stock_transfer_id = :t AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['t' => $transferId, 'live' => 0],
            ),
            [],
            ['requested_quantity', 'issued_quantity', 'received_quantity'],
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function transfers(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the transfers', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            foreach ([
                'status'           => 'status',
                'from_location_id' => 'from_location_id',
                'to_location_id'   => 'to_location_id',
            ] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND t.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['discrepancies_only'] ?? false) === true) {
                $where .= ' AND t.has_discrepancy = :disc';
                $params['disc'] = 1;
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_stock_transfers t WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT t.*, f.name AS from_location_name, o.name AS to_location_name'
                . ' FROM hms_stock_transfers t'
                . ' INNER JOIN hms_stock_locations f ON f.id = t.from_location_id'
                . ' INNER JOIN hms_stock_locations o ON o.id = t.to_location_id'
                . ' WHERE ' . $where . ' ORDER BY t.requested_at DESC, t.rev DESC, t.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, ['has_discrepancy']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    // ── Stock takes ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertCount(array $columns, WriteStamp $stamp): void
    {
        $this->guard('start a stock take', fn() => $this->insertRow($columns, $stamp, 'hms_stock_counts'));
    }

    /** @param array<string, mixed> $columns */
    public function updateCount(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a stock take', fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_counts'));
    }

    /** @param array<string, mixed> $columns */
    public function insertCountItem(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a counted line', fn() => $this->insertRow($columns, $stamp, 'hms_stock_count_items'));
    }

    /** @param array<string, mixed> $columns */
    public function updateCountItem(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a counted line',
            fn() => $this->updateRow($id, $columns, $stamp, 'hms_stock_count_items'));
    }

    /** @return array<string, mixed>|null */
    public function count(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a stock take', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                'SELECT c.*, l.name AS location_name FROM hms_stock_counts c'
                . ' LEFT JOIN hms_stock_locations l ON l.id = c.location_id'
                . ' WHERE ' . $where . ' AND c.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [],
                ['line_count', 'variance_quantity', 'variance_value']);
        });
    }

    /** @return list<array<string, mixed>> */
    public function countItems(string $countId): array
    {
        return $this->guard('read the counted lines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_stock_count_items WHERE stock_count_id = :c AND is_voided = :live'
                . ' ORDER BY medicine_name ASC',
                ['c' => $countId, 'live' => 0],
            ),
            [],
            ['system_quantity', 'counted_quantity', 'variance', 'unit_cost'],
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function counts(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the stock takes', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            foreach (['status' => 'status', 'location_id' => 'location_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND c.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_stock_counts c WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT c.*, l.name AS location_name FROM hms_stock_counts c'
                . ' LEFT JOIN hms_stock_locations l ON l.id = c.location_id'
                . ' WHERE ' . $where . ' ORDER BY c.started_at DESC, c.rev DESC, c.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['line_count', 'variance_quantity', 'variance_value']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /**
     * Every medicine with what the system believes it holds — the worksheet a
     * stock take starts from.
     *
     * @return list<array<string, mixed>>
     */
    public function countSheet(?string $branchId, ?string $locationId): array
    {
        return $this->guard('build a count sheet', function () use ($branchId, $locationId): array {
            [$medWhere, $params] = $this->liveIn($branchId, 'm');

            $moveOn = 'sm.medicine_id = m.id AND sm.is_voided = :movelive';
            $params['movelive'] = 0;

            if ($branchId !== null) {
                $moveOn .= ' AND sm.branch_id = :movebranch';
                $params['movebranch'] = $branchId;
            }

            if ($locationId !== null) {
                $moveOn .= ' AND sm.location_id = :movelocation';
                $params['movelocation'] = $locationId;
            }

            $rows = $this->db->query(
                'SELECT m.id, m.name, m.unit, m.buy_price,'
                . ' COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'   THEN -1 * ABS(sm.quantity)"
                . "     WHEN sm.movement_type = 'adjust' THEN sm.quantity"
                . '     WHEN sm.movement_type IS NULL    THEN 0'
                . '     ELSE ABS(sm.quantity) END), 0) AS system_quantity'
                . ' FROM hms_medicines m'
                . ' LEFT JOIN hms_stock_movements sm ON ' . $moveOn
                . ' WHERE ' . $medWhere . ' AND m.is_active = :active'
                . ' GROUP BY m.id, m.name, m.unit, m.buy_price ORDER BY m.name ASC',
                $params + ['active' => 1],
            );

            return array_map(static fn(array $r): array => [
                'medicine_id'      => (string) $r['id'],
                'medicine_name'    => (string) $r['name'],
                'unit'             => (string) $r['unit'],
                'system_quantity'  => (int) $r['system_quantity'],
                'unit_cost'        => (int) $r['buy_price'],
            ], $rows);
        });
    }
}
