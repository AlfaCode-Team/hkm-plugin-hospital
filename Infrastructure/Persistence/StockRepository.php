<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_stock_movements` — SRS 5.7, and the only record of stock that exists.
 *
 * 6.2: "Stock on hand for a medicine is calculated from stock_movement. Do not
 * store a separately editable quantity."
 *
 * So every read here is a SUM, and that is a deliberate trade. A cached
 * quantity would be one indexed lookup instead of an aggregate — and it would
 * have to be kept in step by four client PCs, offline, across a sync, with no
 * way to tell which number was right the first time it slipped. SYNC-8 settles
 * it from the other side: movements cross as events, so two branches' days ADD
 * rather than overwrite.
 *
 * The aggregate is bounded by `idx_hms_stock_medicine` and by the fact that a
 * branch pharmacy writes a few hundred movements a day, not millions.
 */
final class StockRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_stock_movements';
    }

    /**
     * Stock on hand for one medicine.
     *
     * The sign lives in SQL rather than in PHP so the whole thing is one row
     * back from the database: an `adjust` carries its own sign and is added as
     * it stands, a `sale` subtracts, everything else adds. {@see
     * \Plugins\Hospital\Domain\Services\StockLedger} holds the same rule for
     * callers that already have the movements in hand.
     */
    public function onHand(string $medicineId, ?string $branchId): int
    {
        return $this->guard('read stock on hand', function () use ($medicineId, $branchId): int {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(CASE'
                . "   WHEN movement_type = 'sale'   THEN -1 * ABS(quantity)"
                . "   WHEN movement_type = 'adjust' THEN quantity"
                . '   ELSE ABS(quantity) END), 0) AS on_hand'
                . ' FROM hms_stock_movements WHERE ' . $where . ' AND medicine_id = :medicine',
                $params + ['medicine' => $medicineId],
            );

            return (int) ($row['on_hand'] ?? 0);
        });
    }

    /**
     * Stock on hand for several medicines at once, keyed by medicine id.
     *
     * One query for a whole prescription or a whole POS cart. Without it,
     * FR-3.6 ("show current stock status while prescribing") would be one
     * aggregate per line while the doctor types.
     *
     * @param  list<string> $medicineIds
     * @return array<string, int>
     */
    public function onHandFor(array $medicineIds, ?string $branchId): array
    {
        if ($medicineIds === []) {
            return [];
        }

        return $this->guard('read stock on hand', function () use ($medicineIds, $branchId): array {
            [$where, $params]   = $this->liveIn($branchId);
            [$names, $idParams] = self::inClause('med', array_values(array_unique($medicineIds)));

            $rows = $this->db->query(
                'SELECT medicine_id, COALESCE(SUM(CASE'
                . "   WHEN movement_type = 'sale'   THEN -1 * ABS(quantity)"
                . "   WHEN movement_type = 'adjust' THEN quantity"
                . '   ELSE ABS(quantity) END), 0) AS on_hand'
                . ' FROM hms_stock_movements WHERE ' . $where . ' AND medicine_id IN (' . $names . ')'
                . ' GROUP BY medicine_id',
                $params + $idParams,
            );

            $onHand = array_fill_keys($medicineIds, 0);

            foreach ($rows as $row) {
                $onHand[(string) $row['medicine_id']] = (int) $row['on_hand'];
            }

            return $onHand;
        });
    }

    /**
     * FR-7.3: "quantity in stock, quantity sold in a period, and stock value",
     * per medicine — the stock status report of 8.2.
     *
     * One query over a LEFT JOIN rather than the catalogue plus an aggregate
     * per row: a four-hundred-medicine catalogue would otherwise be four
     * hundred round trips, which is how a report screen takes a minute.
     *
     * @return list<array<string, mixed>>
     */
    public function stockReport(?string $branchId, ?string $soldFrom, ?string $soldTo, bool $lowOnly = false): array
    {
        return $this->guard('read the stock report', function () use ($branchId, $soldFrom, $soldTo, $lowOnly): array {
            [$medWhere, $params] = $this->liveIn($branchId, 'm');

            $moveOn = 'sm.medicine_id = m.id AND sm.is_voided = :movelive';
            $params['movelive'] = 0;

            if ($branchId !== null) {
                $moveOn .= ' AND sm.branch_id = :movebranch';
                $params['movebranch'] = $branchId;
            }

            // The "sold in a period" column is a second conditional sum over the
            // same join, so the window narrows only that column and not the
            // stock on hand — which is always as of now, whatever period the
            // report covers.
            $soldWindow = '';

            if ($soldFrom !== null && $soldTo !== null) {
                $soldWindow = ' AND sm.moved_at >= :soldfrom AND sm.moved_at < :soldto';
                $params['soldfrom'] = $soldFrom;
                $params['soldto']   = $soldTo;
            }

            $rows = $this->db->query(
                'SELECT m.id, m.name, m.form, m.strength, m.unit, m.category, m.buy_price, m.sell_price,'
                . ' m.reorder_level, m.is_active,'
                . ' COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'   THEN -1 * ABS(sm.quantity)"
                . "     WHEN sm.movement_type = 'adjust' THEN sm.quantity"
                . '     WHEN sm.movement_type IS NULL    THEN 0'
                . '     ELSE ABS(sm.quantity) END), 0) AS on_hand,'
                . ' COALESCE(SUM(CASE'
                . "     WHEN sm.movement_type = 'sale'" . $soldWindow . ' THEN ABS(sm.quantity)'
                . '     ELSE 0 END), 0) AS sold'
                . ' FROM hms_medicines m'
                . ' LEFT JOIN hms_stock_movements sm ON ' . $moveOn
                . ' WHERE ' . $medWhere
                . ' GROUP BY m.id, m.name, m.form, m.strength, m.unit, m.category, m.buy_price,'
                . ' m.sell_price, m.reorder_level, m.is_active'
                . ' ORDER BY m.name ASC',
                $params,
            );

            $report = [];

            foreach ($rows as $row) {
                $onHand       = (int) $row['on_hand'];
                $reorderLevel = (int) $row['reorder_level'];
                $low          = $reorderLevel > 0 && $onHand <= $reorderLevel;

                if ($lowOnly && !$low) {
                    continue;
                }

                $report[] = [
                    'id'           => (string) $row['id'],
                    'name'         => (string) $row['name'],
                    'form'         => $row['form'],
                    'strength'     => $row['strength'],
                    'unit'         => (string) $row['unit'],
                    'category'     => $row['category'],
                    'buyPrice'     => (int) $row['buy_price'],
                    'sellPrice'    => (int) $row['sell_price'],
                    'reorderLevel' => $reorderLevel,
                    'isActive'     => SqlDialect::bool($row['is_active']),
                    'onHand'       => $onHand,
                    'sold'         => (int) $row['sold'],
                    // Valued at COST, not retail: stock is not revenue until it
                    // is sold, and valuing it at the selling price inflates the
                    // hospital's assets by its entire margin.
                    'stockValue'   => max(0, $onHand) * (int) $row['buy_price'],
                    'isLow'        => $low,
                ];
            }

            return $report;
        });
    }

    /** FR-7.4 / 5.12: how many medicines are at or below their reorder level. */
    public function lowStockCount(?string $branchId): int
    {
        return \count($this->stockReport($branchId, null, null, lowOnly: true));
    }

    /** @return list<array<string, mixed>> */
    public function movementsFor(string $medicineId, ?string $branchId, int $limit, int $offset): array
    {
        return $this->guard('read stock movements', function () use ($medicineId, $branchId, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_stock_movements WHERE ' . $where . ' AND medicine_id = :medicine'
                    . ' ORDER BY moved_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit, $offset),
                    $params + ['medicine' => $medicineId],
                ),
                [],
                ['quantity', 'unit_cost'],
            );
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a stock movement', fn() => $this->insertRow($columns, $stamp));
    }

    /**
     * 8.2, medicine sales: items sold, quantities and revenue per medicine.
     *
     * Revenue comes from the BILL LINES, not from the movements: a movement
     * knows a quantity and a cost, and what the patient actually paid is on the
     * bill. Reading revenue off the movement's unit_cost would report the
     * hospital's cost price as its income.
     *
     * @return list<array<string, mixed>>
     */
    public function medicineSales(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read medicine sales', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'bi');

            $rows = $this->db->query(
                'SELECT bi.item_id, bi.description, SUM(bi.quantity) AS quantity,'
                . ' SUM(bi.line_total) AS revenue, SUM(bi.unit_cost * bi.quantity) AS cost'
                . ' FROM hms_bill_items bi'
                . ' INNER JOIN hms_bills b ON b.id = bi.bill_id'
                . ' WHERE ' . $where . ' AND bi.item_type = :medicine AND b.is_voided = :billlive'
                . ' AND b.created_at >= :from AND b.created_at < :to'
                . ' GROUP BY bi.item_id, bi.description ORDER BY revenue DESC',
                $params + ['medicine' => 'medicine', 'billlive' => 0, 'from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'medicineId' => $r['item_id'] === null ? null : (string) $r['item_id'],
                'name'       => (string) $r['description'],
                'quantity'   => (int) $r['quantity'],
                'revenue'    => (int) $r['revenue'],
                'cost'       => (int) $r['cost'],
                'margin'     => (int) $r['revenue'] - (int) $r['cost'],
            ], $rows);
        });
    }
}
