<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

/**
 * Every aggregate behind SRS 8.2's reports and 8.3's dashboards.
 *
 * READ ONLY. Nothing in this class writes, and that is worth stating: a report
 * that quietly fixed up a figure it thought was wrong would make 9.4's "every
 * report in 8.2 gives totals that match a manual count" unfalsifiable.
 *
 * TWO CONVENTIONS RUN THROUGH ALL OF IT
 * -------------------------------------
 * 1. Revenue is summed from PAYMENTS, not from bills. 8.2's daily summary says
 *    "Cash received by category" — what came through the door, not what was
 *    invoiced. A bill raised today and paid next month belongs to next month's
 *    takings and to today's debtors list, and those are different reports.
 *
 * 2. Date windows are half-open [from, to) on datetimes, and inclusive on DATE
 *    columns. Mixing the two is how a report silently loses the last day: a
 *    `created_at <= '2026-11-18'` matches nothing after midnight.
 */
final class ReportRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_payments';
    }

    /**
     * 8.2, daily and shift sales summary: "Cash received by category:
     * consultation, lab, procedures, medicine."
     *
     * Apportioned, not attributed: a part payment against a bill carrying both
     * a consultation and medicine is split between them in proportion to what
     * each was charged. Attributing the whole payment to the first line would
     * make the medicine column wrong by exactly the consultation fee, every
     * time somebody paid half.
     *
     * The split is done per bill in PHP because the proportion needs the bill's
     * own total, and doing it in SQL would be a correlated sub-select per line
     * on every driver.
     *
     * @param  array<string, mixed> $filters  shift_id, user_id
     * @return array{total: int, byCategory: array<string, int>, payments: int}
     */
    public function cashByCategory(?string $branchId, string $from, string $to, array $filters = []): array
    {
        return $this->guard('summarise cash taken', function () use ($branchId, $from, $to, $filters): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $where         .= ' AND p.paid_at >= :from AND p.paid_at < :to';
            $params['from'] = $from;
            $params['to']   = $to;

            foreach (['shift_id' => 'p.shift_id', 'user_id' => 'p.received_by'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where       .= ' AND ' . $column . ' = :' . $key;
                    $params[$key] = $filters[$key];
                }
            }

            // Cash taken, per bill.
            $paid = $this->db->query(
                'SELECT p.bill_id, COUNT(*) AS payments, COALESCE(SUM(p.amount), 0) AS amount'
                . ' FROM hms_payments p WHERE ' . $where . ' GROUP BY p.bill_id',
                $params,
            );

            if ($paid === []) {
                return [
                    'total'      => 0,
                    'payments'   => 0,
                    'byCategory' => ['service' => 0, 'lab_test' => 0, 'procedure' => 0, 'medicine' => 0],
                ];
            }

            $billIds            = array_map(static fn(array $r): string => (string) $r['bill_id'], $paid);
            [$names, $idParams] = self::inClause('b', $billIds);

            // What each of those bills charged, by category.
            $charged = $this->db->query(
                'SELECT bill_id, item_type, COALESCE(SUM(line_total), 0) AS charged FROM hms_bill_items'
                . ' WHERE is_voided = :live AND bill_id IN (' . $names . ') GROUP BY bill_id, item_type',
                $idParams + ['live' => 0],
            );

            // Collected into a FIXED category order, not the order the GROUP
            // BY happened to return. The rounding remainder below is given to
            // the last category with a charge on it, so if that "last" were
            // whatever the driver felt like, the same day's data would split
            // one shilling differently on MySQL and on PostgreSQL — and 9.4's
            // manual count would match on one deployment and not the other.
            $order  = ['service' => 0, 'lab_test' => 0, 'procedure' => 0, 'medicine' => 0];
            $byBill = [];

            foreach ($charged as $row) {
                $billId = (string) $row['bill_id'];
                $type   = (string) $row['item_type'];

                $byBill[$billId] ??= $order;

                if (\array_key_exists($type, $byBill[$billId])) {
                    $byBill[$billId][$type] = (int) $row['charged'];
                }
            }

            $totals   = $order;
            $total    = 0;
            $payments = 0;

            foreach ($paid as $row) {
                $billId   = (string) $row['bill_id'];
                $cash     = (int) $row['amount'];
                $total   += $cash;
                $payments += (int) $row['payments'];

                $lines       = $byBill[$billId] ?? $order;
                $billCharged = array_sum($lines);

                if ($billCharged <= 0) {
                    // Paid against a bill with no live lines — every line was
                    // voided after payment. Counted in the total (the money is
                    // real and in the drawer) and left uncategorised, rather
                    // than dropped, which would make the four columns fail to
                    // add up to the day's cash.
                    continue;
                }

                $allocated = 0;
                $last      = null;

                foreach ($lines as $type => $amount) {
                    if (!isset($totals[$type]) || $amount <= 0) {
                        continue;
                    }

                    $share         = intdiv($amount * min($cash, $billCharged), $billCharged);
                    $totals[$type] += $share;
                    $allocated     += $share;
                    $last           = $type;
                }

                // The remainder goes to the last category, so the four parts
                // always add back to the cash taken. Three columns a shilling
                // out is invisible; the total being out fails the 9.4 count.
                if ($last !== null) {
                    $totals[$last] += min($cash, $billCharged) - $allocated;
                }
            }

            return ['total' => $total, 'payments' => $payments, 'byCategory' => $totals];
        });
    }

    /** Cash taken on one shift, which the reconciliation compares against the count. */
    public function cashTakenOnShift(string $shiftId): int
    {
        return $this->guard('sum a shift\'s cash', function () use ($shiftId): int {
            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(amount), 0) AS total FROM hms_payments'
                . ' WHERE shift_id = :shift AND is_voided = :live',
                ['shift' => $shiftId, 'live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** 8.2, patient statistics: visits by type and visits per doctor. */
    public function patientStatistics(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read patient statistics', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId);
            $window           = ' AND created_at >= :from AND created_at < :to';
            $windowParams     = ['from' => $from, 'to' => $to];

            $byType = $this->db->query(
                'SELECT type, COUNT(*) AS total FROM hms_visits WHERE ' . $where . $window . ' GROUP BY type',
                $params + $windowParams,
            );

            [$aliased, $aliasParams] = $this->liveIn($branchId, 'v');

            $byDoctor = $this->db->query(
                'SELECT v.doctor_id, u.full_name, COUNT(*) AS total FROM hms_visits v'
                . ' LEFT JOIN hms_users u ON u.id = v.doctor_id'
                . ' WHERE ' . $aliased . ' AND v.doctor_id IS NOT NULL'
                . ' AND v.created_at >= :from AND v.created_at < :to'
                . ' GROUP BY v.doctor_id, u.full_name ORDER BY total DESC',
                $aliasParams + $windowParams,
            );

            $newPatients = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_patients WHERE ' . $where . $window,
                $params + $windowParams,
            );

            return [
                'newPatients' => (int) ($newPatients['total'] ?? 0),
                'byType'      => array_map(static fn(array $r): array => [
                    'type'  => (string) $r['type'],
                    'total' => (int) $r['total'],
                ], $byType),
                'byDoctor'    => array_map(static fn(array $r): array => [
                    'doctorId' => (string) $r['doctor_id'],
                    'name'     => (string) ($r['full_name'] ?? 'Unknown'),
                    'total'    => (int) $r['total'],
                ], $byDoctor),
            ];
        });
    }

    /** 8.2, user activity: records and cash per user over a window. */
    public function userActivity(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read user activity', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $rows = $this->db->query(
                'SELECT p.received_by, u.full_name, p.shift_id, COUNT(*) AS payments,'
                . ' COALESCE(SUM(p.amount), 0) AS cash'
                . ' FROM hms_payments p'
                . ' LEFT JOIN hms_users u ON u.id = p.received_by'
                . ' WHERE ' . $where . ' AND p.paid_at >= :from AND p.paid_at < :to'
                . ' GROUP BY p.received_by, u.full_name, p.shift_id ORDER BY cash DESC',
                $params + ['from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'userId'   => $r['received_by'] === null ? null : (string) $r['received_by'],
                'name'     => (string) ($r['full_name'] ?? 'Unknown'),
                'shiftId'  => $r['shift_id'] === null ? null : (string) $r['shift_id'],
                'payments' => (int) $r['payments'],
                'cash'     => (int) $r['cash'],
            ], $rows);
        });
    }

    /**
     * 8.2, profit summary: "Revenue minus expenses, plus medicine margin (sell
     * minus buy price)."
     *
     * The medicine margin is a SEPARATE figure, not a second revenue line. It
     * is already inside the revenue; showing it beside the total tells the
     * owner how much of the day's takings the pharmacy actually earned rather
     * than merely handled.
     */
    public function profitSummary(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read the profit summary', function () use ($branchId, $from, $to): array {
            $cash = $this->cashByCategory($branchId, $from, $to);

            [$expWhere, $expParams] = $this->liveIn($branchId);

            $expenses = $this->db->queryOne(
                'SELECT COALESCE(SUM(amount), 0) AS total FROM hms_expenses WHERE ' . $expWhere
                . ' AND spent_on >= :from AND spent_on <= :to',
                $expParams + ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            );

            [$itemWhere, $itemParams] = $this->liveIn($branchId, 'bi');

            $margin = $this->db->queryOne(
                'SELECT COALESCE(SUM(bi.line_total), 0) AS revenue,'
                . ' COALESCE(SUM(bi.unit_cost * bi.quantity), 0) AS cost'
                . ' FROM hms_bill_items bi'
                . ' INNER JOIN hms_bills b ON b.id = bi.bill_id'
                . ' WHERE ' . $itemWhere . ' AND bi.item_type = :medicine AND b.is_voided = :blive'
                . ' AND b.created_at >= :from AND b.created_at < :to',
                $itemParams + ['medicine' => 'medicine', 'blive' => 0, 'from' => $from, 'to' => $to],
            );

            $revenue        = $cash['total'];
            $expenseTotal   = (int) ($expenses['total'] ?? 0);
            $medicineSales  = (int) ($margin['revenue'] ?? 0);
            $medicineCost   = (int) ($margin['cost'] ?? 0);

            return [
                'revenue'        => $revenue,
                'expenses'       => $expenseTotal,
                'profit'         => $revenue - $expenseTotal,
                'byCategory'     => $cash['byCategory'],
                'medicineSales'  => $medicineSales,
                'medicineCost'   => $medicineCost,
                'medicineMargin' => $medicineSales - $medicineCost,
            ];
        });
    }

    /** 8.3, owner and admin dashboards: outstanding debt across the branch. */
    public function outstandingDebt(?string $branchId): array
    {
        return $this->guard('sum outstanding debt', function () use ($branchId): array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS bills, COALESCE(SUM(balance), 0) AS total FROM hms_bills'
                . " WHERE " . $where . " AND status IN ('open', 'partial') AND balance > :zero",
                $params + ['zero' => 0],
            );

            return ['bills' => (int) ($row['bills'] ?? 0), 'total' => (int) ($row['total'] ?? 0)];
        });
    }

    /** 8.3, owner dashboard: "top medicines sold". */
    public function topMedicines(?string $branchId, string $from, string $to, int $limit = 10): array
    {
        return $this->guard('read the top medicines', function () use ($branchId, $from, $to, $limit): array {
            [$where, $params] = $this->liveIn($branchId, 'bi');

            $rows = $this->db->query(
                'SELECT bi.description, SUM(bi.quantity) AS quantity, SUM(bi.line_total) AS revenue'
                . ' FROM hms_bill_items bi'
                . ' INNER JOIN hms_bills b ON b.id = bi.bill_id'
                . ' WHERE ' . $where . ' AND bi.item_type = :medicine AND b.is_voided = :blive'
                . ' AND b.created_at >= :from AND b.created_at < :to'
                . ' GROUP BY bi.description ORDER BY quantity DESC'
                . $this->dialect()->page($limit),
                $params + ['medicine' => 'medicine', 'blive' => 0, 'from' => $from, 'to' => $to],
            );

            return array_map(static fn(array $r): array => [
                'name'     => (string) $r['description'],
                'quantity' => (int) $r['quantity'],
                'revenue'  => (int) $r['revenue'],
            ], $rows);
        });
    }

    /** 8.3, doctor and lab dashboards: how many visits were seen in a window. */
    public function visitsSeen(?string $branchId, string $from, string $to): int
    {
        return $this->guard('count visits', function () use ($branchId, $from, $to): int {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_visits WHERE ' . $where
                . ' AND created_at >= :from AND created_at < :to',
                $params + ['from' => $from, 'to' => $to],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** 8.2, cash reconciliation: expected vs counted per shift, with the difference. */
    public function reconciliations(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read cash reconciliations', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 's');

            $rows = $this->db->query(
                'SELECT s.*, u.full_name AS user_name FROM hms_shifts s'
                . ' INNER JOIN hms_users u ON u.id = s.user_id'
                . ' WHERE ' . $where . ' AND s.business_date >= :from AND s.business_date <= :to'
                . ' ORDER BY s.business_date DESC, s.opened_at DESC, s.rev DESC, s.id DESC',
                $params + ['from' => $from, 'to' => $to],
            );

            return self::normaliseAll(
                $rows,
                [],
                ['opening_float', 'counted_cash', 'expected_cash', 'difference'],
            );
        });
    }
}
