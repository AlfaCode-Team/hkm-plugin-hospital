<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_shifts`, `hms_expenses` and `hms_pos_carts` — SRS 3.3, 5.10 and FR-8.4.
 *
 * The cash session is the unit everything financial is stamped with: "Sales,
 * receipts, expenditures and debt payments are stamped with user, shift and
 * branch" (3.3). The three tables live together because the shift close reads
 * all of them at once, and holding them apart would mean the reconciliation
 * had to be assembled by a service from three sources that could each move
 * underneath it.
 */
final class ShiftRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_shifts';
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a shift', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_shifts WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['opening_float', 'counted_cash', 'expected_cash', 'difference']);
        });
    }

    /**
     * The shift this user currently has open, if any.
     *
     * One open shift per user, not per till: 3.3 ties cash handling to the
     * cashier, and a second open shift would mean two expected-cash figures
     * for one drawer with no way to say which the count belongs to.
     *
     * @return array<string, mixed>|null
     */
    public function openFor(string $userId, ?string $branchId): ?array
    {
        return $this->guard('read the open shift', function () use ($userId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_shifts WHERE user_id = :user AND closed_at IS NULL AND ' . $where
                . ' ORDER BY opened_at DESC, rev DESC, id DESC' . $this->dialect()->page(1),
                $params + ['user' => $userId],
            );

            return $row === null ? null : self::normalise($row, [], ['opening_float', 'counted_cash', 'expected_cash', 'difference']);
        });
    }

    /**
     * @param  array<string, mixed> $filters  business_date, from, to, user_id, shift_type, open_only
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list shifts', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 's');

            foreach (['user_id' => 's.user_id', 'shift_type' => 's.shift_type'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where       .= ' AND ' . $column . ' = :' . $key;
                    $params[$key] = $filters[$key];
                }
            }

            if (($filters['from'] ?? null) !== null) {
                $where         .= ' AND s.business_date >= :from';
                $params['from'] = $filters['from'];
            }

            if (($filters['to'] ?? null) !== null) {
                $where       .= ' AND s.business_date <= :to';
                $params['to'] = $filters['to'];
            }

            if (($filters['open_only'] ?? false) === true) {
                $where .= ' AND s.closed_at IS NULL';
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_shifts s WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT s.*, u.full_name AS user_name, u.username FROM hms_shifts s'
                . ' INNER JOIN hms_users u ON u.id = s.user_id'
                . ' WHERE ' . $where . ' ORDER BY s.opened_at DESC, s.rev DESC, s.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['opening_float', 'counted_cash', 'expected_cash', 'difference']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * Every till still open on this branch, oldest first.
     *
     * The sweep that closes overdue shifts reads this, and the count it returns
     * is the number of COUNTERS in a hospital — four, on 1.2's LAN — not a table
     * scan. `closed_at IS NULL` over `idx_hms_shift_user` answers it.
     *
     * NOT filtered by business date or type. A till left open on Friday is
     * exactly the row the sweep exists to find on Monday, and a filter on
     * "today" would hide the only case that matters.
     *
     * @return list<array<string, mixed>>
     */
    public function stillOpen(?string $branchId, int $limit = 200): array
    {
        return $this->guard('read the open tills', function () use ($branchId, $limit): array {
            [$where, $params] = $this->liveIn($branchId, 's');

            // The holder's NAME comes along, as it does on `search()`: both the
            // sweep's report and the picker that extends a till identify a
            // drawer by whose it is, and a uuid identifies it to nobody.
            return self::normaliseAll(
                $this->db->query(
                    'SELECT s.*, u.full_name AS user_name, u.username FROM hms_shifts s'
                    . ' INNER JOIN hms_users u ON u.id = s.user_id'
                    . ' WHERE ' . $where . ' AND s.closed_at IS NULL'
                    . ' ORDER BY s.opened_at ASC, s.rev ASC, s.id ASC' . $this->dialect()->page($limit),
                    $params,
                ),
                [],
                ['opening_float'],
            );
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('open a shift', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a shift', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /**
     * Cash RECEIVED on a shift: every live payment stamped with it.
     *
     * Payments, not bills. A debt cleared three weeks after the visit is money
     * arriving in TODAY'S drawer (6.2: "Includes later debt payments"), and a
     * bill raised today but unpaid is not cash at all. Summing bills would get
     * both backwards.
     */
    public function cashReceived(string $shiftId): int
    {
        return $this->guard('sum a shift\'s takings', function () use ($shiftId): int {
            $row = $this->db->queryOne(
                "SELECT COALESCE(SUM(amount), 0) AS total FROM hms_payments"
                . ' WHERE shift_id = :shift AND is_voided = :live AND method = :cash',
                ['shift' => $shiftId, 'live' => 0, 'cash' => 'cash'],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** FR-10.2: expenses paid FROM this shift's cash, which reduce expected cash. */
    public function cashPaidOut(string $shiftId): int
    {
        return $this->guard('sum a shift\'s payouts', function () use ($shiftId): int {
            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(amount), 0) AS total FROM hms_expenses'
                . ' WHERE paid_from_shift_id = :shift AND is_voided = :live',
                ['shift' => $shiftId, 'live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** FR-8.6: "per shift and per day: number of sales, items sold, and total cash". */
    public function salesSummary(string $shiftId): array
    {
        return $this->guard('summarise a shift\'s sales', function () use ($shiftId): array {
            // `cash` MEANS CASH. This used to sum every method into that
            // column, which was correct while v1 took nothing but cash
            // (FR-9.9) and became wrong the moment an insurer's share was
            // credited to a bill: the shift would have reported money as
            // takings that never reached the drawer. `nonCash` is reported
            // beside it so the figure is not merely hidden.
            $payments = $this->db->queryOne(
                'SELECT COUNT(*) AS sales,'
                . ' COALESCE(SUM(CASE WHEN method = :cash THEN amount ELSE 0 END), 0) AS cash,'
                . ' COALESCE(SUM(CASE WHEN method <> :cash2 THEN amount ELSE 0 END), 0) AS non_cash'
                . ' FROM hms_payments WHERE shift_id = :shift AND is_voided = :live',
                ['shift' => $shiftId, 'live' => 0, 'cash' => 'cash', 'cash2' => 'cash'],
            );

            $items = $this->db->queryOne(
                'SELECT COALESCE(SUM(bi.quantity), 0) AS items FROM hms_bill_items bi'
                . ' INNER JOIN hms_bills b ON b.id = bi.bill_id'
                . ' WHERE b.shift_id = :shift AND bi.is_voided = :live AND b.is_voided = :blive',
                ['shift' => $shiftId, 'live' => 0, 'blive' => 0],
            );

            return [
                'sales'   => (int) ($payments['sales'] ?? 0),
                'cash'    => (int) ($payments['cash'] ?? 0),
                'nonCash' => (int) ($payments['non_cash'] ?? 0),
                'items'   => (int) ($items['items'] ?? 0),
            ];
        });
    }

    // ── Expenses (5.10) ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertExpense(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record an expense', fn() => $this->insertRow($columns, $stamp, 'hms_expenses'));
    }

    public function voidExpense(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void an expense', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_expenses'));
    }

    /**
     * @param  array<string, mixed> $filters  from, to, category, recorded_by
     * @return array{data: list<array<string, mixed>>, total: int, sum: int}
     */
    public function searchExpenses(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list expenses', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'e');

            foreach (['category' => 'e.category', 'recorded_by' => 'e.recorded_by'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where       .= ' AND ' . $column . ' = :' . $key;
                    $params[$key] = $filters[$key];
                }
            }

            if (($filters['from'] ?? null) !== null) {
                $where         .= ' AND e.spent_on >= :from';
                $params['from'] = $filters['from'];
            }

            if (($filters['to'] ?? null) !== null) {
                $where       .= ' AND e.spent_on <= :to';
                $params['to'] = $filters['to'];
            }

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS total, COALESCE(SUM(e.amount), 0) AS sum_amount FROM hms_expenses e WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT e.*, u.full_name AS recorded_by_name FROM hms_expenses e'
                . ' LEFT JOIN hms_users u ON u.id = e.recorded_by'
                . ' WHERE ' . $where . ' ORDER BY e.spent_on DESC, e.created_at DESC, e.rev DESC, e.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['amount']),
                'total' => (int) ($totals['total'] ?? 0),
                'sum'   => (int) ($totals['sum_amount'] ?? 0),
            ];
        });
    }

    /** 8.2, expenditure report: by category over a window. */
    public function expensesByCategory(?string $branchId, string $from, string $to): array
    {
        return $this->guard('summarise expenses', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId);

            $rows = $this->db->query(
                'SELECT category, COUNT(*) AS entries, COALESCE(SUM(amount), 0) AS total FROM hms_expenses'
                . ' WHERE ' . $where . ' AND spent_on >= :from AND spent_on <= :to'
                . ' GROUP BY category ORDER BY total DESC',
                $params + ['from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'category' => (string) $r['category'],
                'entries'  => (int) $r['entries'],
                'total'    => (int) $r['total'],
            ], $rows);
        });
    }

    // ── Held POS carts (FR-8.4) ──────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function holdCart(array $columns, WriteStamp $stamp): void
    {
        $this->guard('hold a cart', fn() => $this->insertRow($columns, $stamp, 'hms_pos_carts'));
    }

    /** @return list<array<string, mixed>> */
    public function heldCarts(?string $branchId, string $userId): array
    {
        return $this->guard('list held carts', function () use ($branchId, $userId): array {
            [$where, $params] = $this->liveIn($branchId);

            $rows = $this->db->query(
                'SELECT * FROM hms_pos_carts WHERE ' . $where . ' AND held_by = :user AND resumed_at IS NULL'
                . ' ORDER BY held_at ASC, rev ASC, id ASC',
                $params + ['user' => $userId],
            );

            return array_map(static function (array $row): array {
                $row          = self::normalise($row, [], ['total']);
                $row['lines'] = json_decode((string) ($row['lines'] ?? '[]'), true) ?: [];

                return $row;
            }, $rows);
        });
    }

    /** @return array<string, mixed>|null */
    public function findCart(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a held cart', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_pos_carts WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            if ($row === null) {
                return null;
            }

            $row          = self::normalise($row, [], ['total']);
            $row['lines'] = json_decode((string) ($row['lines'] ?? '[]'), true) ?: [];

            return $row;
        });
    }

    public function markCartResumed(string $id, WriteStamp $stamp): void
    {
        $this->guard('resume a cart', fn() => $this->updateRow($id, ['resumed_at' => $stamp->at], $stamp, 'hms_pos_carts'));
    }

    public function discardCart(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('discard a cart', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_pos_carts'));
    }
}
