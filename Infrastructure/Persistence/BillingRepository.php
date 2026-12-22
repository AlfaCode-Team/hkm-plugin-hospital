<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;

/**
 * `hms_bills`, `hms_bill_items` and `hms_payments` — SRS 5.9.
 *
 * ONE BILL PER VISIT (FR-9.1), raised the moment the first charge appears and
 * added to as the patient moves through the building. For an inpatient it stays
 * open until discharge (4.3).
 *
 * THE STORED TOTALS ARE A CACHE OF A SUM, NEVER AN INCREMENT.
 * {@see recalculate()} is the only writer of `total`, `paid`, `balance` and
 * `status`, and it computes all four from the live lines and the live payments
 * in one statement. An increment that ran twice, or a rollback that left one
 * behind, would produce a balance nobody could trace to anything — and 9.4
 * demands that "every report in 8.2 gives totals that match a manual count".
 */
final class BillingRepository extends HospitalRepository
{
    private const array MONEY = ['total', 'paid', 'balance'];

    protected function table(): string
    {
        return 'hms_bills';
    }

    /**
     * One bill by id — INCLUDING a voided one.
     *
     * 6.1 says records are voided and not deleted, and a void that made the
     * bill unreadable would defeat the point of keeping it: the cashier who
     * cancelled a sale, the administrator reviewing why, and the reprint of
     * the original receipt all need to see it. Its `status` already says
     * `voided`, which is the honest way to say so.
     *
     * Every LISTING still excludes them — see search() and debtors() — because
     * a cancelled bill is not an outstanding one.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a bill', function () use ($id, $branchId): ?array {
            [$types, $typeParams] = self::inClause('pif', BillItemType::paidInFullValues());

            $sql    = 'SELECT b.*, ' . self::payInFullSelect($types) . ' FROM hms_bills b WHERE b.id = :id';
            $params = $typeParams + ['id' => $id];

            if ($branchId !== null) {
                $sql             .= ' AND b.branch_id = :branch';
                $params['branch'] = $branchId;
            }

            $row = $this->db->queryOne($sql, $params);

            return $row === null
                ? null
                : self::normalise($row, ['is_counter_sale'], [...self::MONEY, 'pay_first']);
        });
    }

    /**
     * The visit's bill, if it has one.
     *
     * A visit has at most one live bill; a voided one does not count, so a
     * cancelled bill can be replaced by a fresh one on the same visit — which
     * is exactly what FR-9.8 prescribes as the way to correct a mistake.
     *
     * @return array<string, mixed>|null
     */
    public function findForVisit(string $visitId, ?string $branchId): ?array
    {
        return $this->guard('read a visit\'s bill', function () use ($visitId, $branchId): ?array {
            [$where, $params]       = $this->liveIn($branchId, 'b');
            [$types, $typeParams]   = self::inClause('pif', BillItemType::paidInFullValues());

            $row = $this->db->queryOne(
                'SELECT b.*, ' . self::payInFullSelect($types) . ' FROM hms_bills b'
                . ' WHERE b.visit_id = :visit AND ' . $where
                . ' ORDER BY b.created_at DESC, b.rev DESC, b.id DESC' . $this->dialect()->page(1),
                $params + $typeParams + ['visit' => $visitId],
            );

            return $row === null
                ? null
                : self::normalise($row, ['is_counter_sale'], [...self::MONEY, 'pay_first']);
        });
    }

    /**
     * The `pay_first` column every bill read carries: what must be settled IN
     * FULL before the laboratory and the pharmacy will work.
     *
     * ── WHY IT RIDES ON THE BILL ROW AND NOT A PARAMETER ───────────────────
     * {@see ReleaseGate::decide()} is asked in six places across three
     * services. Passing this in would mean six call sites to change and six
     * chances for the next one to forget — and a gate that forgets this reads
     * as a hospital releasing lab work nobody paid for. On the row, the rule
     * travels with the thing it is about, and a caller that builds a bill array
     * WITHOUT the column (a test fixture, a sync payload) simply gets the
     * behaviour that predates this: no pay-in-full requirement at all.
     *
     * A correlated subquery rather than a join because a bill has exactly one
     * row here and a join would need a GROUP BY on every column of
     * `hms_bills` — which is portable only by accident. `COALESCE` because a
     * bill with no items at all returns NULL, not 0, on every driver.
     *
     * Voided items are excluded for the reason the class note gives: voiding
     * unwinds the charge, so a voided lab line is not money anybody owes.
     */
    private static function payInFullSelect(string $boundTypes): string
    {
        return 'COALESCE(('
            . 'SELECT SUM(i.line_total) FROM hms_bill_items i'
            . ' WHERE i.bill_id = b.id AND i.is_voided = 0'
            . ' AND i.item_type IN (' . $boundTypes . ')'
            . '), 0) AS pay_first';
    }

    /**
     * How much has been taken on each of these visits' bills.
     *
     * ONE QUERY FOR A WHOLE QUEUE. The doctor's queue shows which visits are
     * still waiting on the cashier, and the obvious way to get that — asking
     * {@see findForVisit()} per row — is thirty queries on a screen that
     * refreshes on a timer on four machines all day.
     *
     * Keyed by VISIT id, not bill id, because that is what the caller holds.
     * Visits with no bill are absent rather than zero: "no bill at all" and
     * "a bill with nothing paid on it" are the same answer to the only question
     * being asked here, and the caller reads a missing key as nothing paid.
     *
     * A voided bill does not count, exactly as in {@see findForVisit()} —
     * voiding unwinds the charge, so there is no settled fee behind it. Summed
     * rather than taken from one row, so the edge case that `findForVisit()`
     * resolves with `ORDER BY … LIMIT 1` cannot silently drop money here.
     *
     * @param  list<string> $visitIds
     * @return array<string, int>  visit id => amount paid, in minor units
     */
    public function paidForVisits(array $visitIds, ?string $branchId): array
    {
        if ($visitIds === []) {
            return [];
        }

        return $this->guard('read what visits have paid', function () use ($visitIds, $branchId): array {
            [$where, $params]   = $this->liveIn($branchId);
            [$names, $idParams] = self::inClause('visit', array_values(array_unique($visitIds)));

            $rows = $this->db->query(
                'SELECT visit_id, SUM(paid) AS paid FROM hms_bills'
                . ' WHERE ' . $where . ' AND visit_id IN (' . $names . ')'
                . ' GROUP BY visit_id',
                $params + $idParams,
            );

            $paid = [];

            foreach ($rows as $row) {
                $paid[(string) $row['visit_id']] = (int) $row['paid'];
            }

            return $paid;
        });
    }

    /** @return array<string, mixed>|null */
    public function findByNumber(string $billNo, ?string $branchId): ?array
    {
        return $this->guard('read a bill by number', function () use ($billNo, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_bills WHERE bill_no = :no AND ' . $where,
                $params + ['no' => $billNo],
            );

            return $row === null ? null : self::normalise($row, ['is_counter_sale'], self::MONEY);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise a bill', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a bill', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function insertItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_bill_items', 'bill_id');

        $this->guard('add a charge', fn() => $this->insertRow($columns, $stamp, 'hms_bill_items'));
    }

    /**
     * A bill's live charges.
     *
     * Voided lines are excluded, because every figure derived from this — the
     * total, the category split, the profit report — must count only what is
     * actually charged. {@see allItemsOf()} is for the one caller that needs
     * to see what was cancelled.
     *
     * @return list<array<string, mixed>>
     */
    public function itemsOf(string $billId): array
    {
        return $this->guard('read a bill\'s charges', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_bill_items WHERE bill_id = :bill AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['bill' => $billId, 'live' => 0],
            ),
            [],
            ['quantity', 'unit_price', 'line_total', 'unit_cost'],
        ));
    }

    /**
     * Every charge a bill ever carried, voided ones included — so a VOIDED
     * bill still shows what it was for, and a reprint of the original receipt
     * is not a blank page.
     *
     * @return list<array<string, mixed>>
     */
    public function allItemsOf(string $billId): array
    {
        return $this->guard('read a bill\'s full history', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_bill_items WHERE bill_id = :bill ORDER BY line_no ASC, created_at ASC, id ASC',
                ['bill' => $billId],
            ),
            [],
            ['quantity', 'unit_price', 'line_total', 'unit_cost'],
        ));
    }

    /**
     * Is this order already on the bill?
     *
     * Every charge carries the id of what caused it (`source_id` — the lab
     * order, the procedure order, the prescription item), so ordering the same
     * test twice by a double-click charges once. A patient billed twice for one
     * test is a complaint at the counter and a refund with no mechanism to
     * make it.
     */
    public function hasChargeFor(string $billId, string $sourceId): bool
    {
        return $this->guard('check a charge', function () use ($billId, $sourceId): bool {
            $row = $this->db->queryOne(
                'SELECT id FROM hms_bill_items WHERE bill_id = :bill AND source_id = :source AND is_voided = :live'
                . $this->dialect()->page(1),
                ['bill' => $billId, 'source' => $sourceId, 'live' => 0],
            );

            return $row !== null;
        });
    }

    public function voidItem(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('remove a charge', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_bill_items'));
    }

    /**
     * Withdraw the charge(s) one THING caused — the lab order that was
     * cancelled, the imaging study never performed, the theatre case taken
     * off the list.
     *
     * Keyed on `source_id` rather than on the bill item's own id because the
     * caller is the department cancelling its own work and knows what it
     * cancelled; it does not know, and should not have to look up, which bill
     * line that became. {@see hasChargeFor()} is the same key read the other
     * way round, and the pair is what makes "charge once, withdraw once"
     * expressible at all.
     *
     * Returns the number of lines withdrawn, which is 0 when the charge was
     * never raised — not an error. A department that cancels an order it
     * never charged for is the ordinary case, not a fault.
     */
    public function voidChargesForSource(string $billId, string $sourceId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('withdraw a charge', fn(): int => $this->voidWhere(
            'bill_id = :bill AND source_id = :source',
            ['bill' => $billId, 'source' => $sourceId],
            $reason,
            $stamp,
            'hms_bill_items',
        ));
    }

    /**
     * What one source's live charges come to, in minor units.
     *
     * Read before withdrawing, so the service can refuse to withdraw a charge
     * the patient has already paid — see
     * {@see \Plugins\Hospital\Application\Services\BillingService::withdrawCharge()}.
     */
    public function chargeTotalForSource(string $billId, string $sourceId): int
    {
        return $this->guard('total a source\'s charges', function () use ($billId, $sourceId): int {
            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(line_total), 0) AS total FROM hms_bill_items'
                . ' WHERE bill_id = :bill AND source_id = :source AND is_voided = :live',
                ['bill' => $billId, 'source' => $sourceId, 'live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    public function voidItemsOf(string $billId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a bill\'s charges', fn(): int => $this->voidWhere(
            'bill_id = :bill',
            ['bill' => $billId],
            $reason,
            $stamp,
            'hms_bill_items',
        ));
    }

    // ── Payments (FR-9.2, FR-9.3, FR-9.6) ────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPayment(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a payment', fn() => $this->insertRow($columns, $stamp, 'hms_payments'));
    }

    /** @return list<array<string, mixed>> */
    public function paymentsOf(string $billId): array
    {
        return $this->guard('read a bill\'s payments', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_payments WHERE bill_id = :bill AND is_voided = :live ORDER BY paid_at ASC, rev ASC, id ASC',
                ['bill' => $billId, 'live' => 0],
            ),
            [],
            ['amount', 'tendered', 'change_given'],
        ));
    }

    /** @return array<string, mixed>|null */
    public function findPayment(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a payment', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT p.*, b.bill_no, b.patient_name, b.visit_id FROM hms_payments p'
                . ' INNER JOIN hms_bills b ON b.id = p.bill_id'
                . ' WHERE p.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['amount', 'tendered', 'change_given']);
        });
    }

    public function voidPayment(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a payment', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_payments'));
    }

    /**
     * Recompute and store a bill's four derived columns from its live rows.
     *
     * One UPDATE with two scalar sub-selects, so the bill cannot be read
     * between the sum and the write. Done in PHP it would be three round trips
     * with a window in the middle, and under four cashiers that window is where
     * a balance goes wrong.
     *
     * `status` is derived in SQL by the same rule as
     * {@see \Plugins\Hospital\Domain\Services\BillMath::statusOf()}: cleared
     * when nothing is owed (including a zero-total bill), open when nothing has
     * been paid, partial in between. A voided bill is left alone — its status
     * is already `voided` and must stay so.
     */
    public function recalculate(string $billId): void
    {
        $this->guard('recalculate a bill', function () use ($billId): void {
            $this->db->execute(
                'UPDATE hms_bills SET'
                . ' total = (SELECT COALESCE(SUM(line_total), 0) FROM hms_bill_items'
                . '          WHERE bill_id = :b1 AND is_voided = :l1),'
                . ' paid = (SELECT COALESCE(SUM(amount), 0) FROM hms_payments'
                . '         WHERE bill_id = :b2 AND is_voided = :l2),'
                . ' balance = CASE WHEN'
                . '     (SELECT COALESCE(SUM(line_total), 0) FROM hms_bill_items WHERE bill_id = :b3 AND is_voided = :l3)'
                . '   > (SELECT COALESCE(SUM(amount), 0) FROM hms_payments WHERE bill_id = :b4 AND is_voided = :l4)'
                . '   THEN (SELECT COALESCE(SUM(line_total), 0) FROM hms_bill_items WHERE bill_id = :b5 AND is_voided = :l5)'
                . '      - (SELECT COALESCE(SUM(amount), 0) FROM hms_payments WHERE bill_id = :b6 AND is_voided = :l6)'
                . '   ELSE 0 END,'
                . ' status = CASE'
                . '   WHEN (SELECT COALESCE(SUM(line_total), 0) FROM hms_bill_items WHERE bill_id = :b7 AND is_voided = :l7)'
                . '      <= (SELECT COALESCE(SUM(amount), 0) FROM hms_payments WHERE bill_id = :b8 AND is_voided = :l8)'
                . "     THEN 'cleared'"
                . '   WHEN (SELECT COALESCE(SUM(amount), 0) FROM hms_payments WHERE bill_id = :b9 AND is_voided = :l9) = 0'
                . "     THEN 'open'"
                . "   ELSE 'partial' END"
                . ' WHERE id = :bill AND is_voided = :notvoided',
                [
                    // SQLite rewrites a repeated named placeholder; the other
                    // three drivers do not. Numbered distinctly so the same SQL
                    // binds identically on all four.
                    'b1' => $billId, 'b2' => $billId, 'b3' => $billId, 'b4' => $billId, 'b5' => $billId,
                    'b6' => $billId, 'b7' => $billId, 'b8' => $billId, 'b9' => $billId, 'bill' => $billId,
                    'l1' => 0, 'l2' => 0, 'l3' => 0, 'l4' => 0, 'l5' => 0,
                    'l6' => 0, 'l7' => 0, 'l8' => 0, 'l9' => 0, 'notvoided' => 0,
                ],
            );
        });
    }

    /**
     * FR-9.5: the debtors list — "patient, visit, original bill, paid so far,
     * balance, and date", with the ageing 8.2 asks for.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function debtors(?string $branchId, string $asOf, int $limit, int $offset): array
    {
        return $this->guard('read the debtors list', function () use ($branchId, $asOf, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $where .= " AND b.status IN ('open', 'partial') AND b.balance > :zero";
            $params['zero'] = 0;

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_bills b WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT b.*, p.patient_no, p.phone, v.visit_no FROM hms_bills b'
                . ' LEFT JOIN hms_patients p ON p.id = b.patient_id'
                . ' LEFT JOIN hms_visits v ON v.id = b.visit_id'
                . ' WHERE ' . $where . ' ORDER BY b.created_at ASC, b.rev ASC, b.id ASC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            $today = new \DateTimeImmutable($asOf);

            return [
                'data' => array_map(static function (array $row) use ($today): array {
                    $row = self::normalise($row, ['is_counter_sale'], self::MONEY);
                    // Ageing computed in PHP, not SQL: DATEDIFF, julianday and
                    // DATEDIFF(day, …) are three different functions on the four
                    // drivers, and none of them is portable.
                    $raised = new \DateTimeImmutable(substr((string) $row['created_at'], 0, 10));
                    $row['age_days'] = max(0, (int) $today->diff($raised)->days);

                    return $row;
                }, $rows),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * @param  array<string, mixed> $filters  q, status, visit_id, patient_id, from, to, counter_only
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list bills', function () use ($branchId, $filters, $limit, $offset): array {
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId, 'b');

            // ── FREE TEXT: the bill number, the patient, or the visit ──────
            //
            // A cashier is handed a printed bill, or a name, and neither was
            // searchable: this endpoint took a patient_id and a visit_id, both
            // uuids, so the only way to find a bill was to already know its
            // record's id. `patient_name` is a SNAPSHOT column on the bill, so
            // this needs no join — and it is the right column besides, since a
            // bill should be findable under the name it was raised in even
            // after the patient record is corrected.
            //
            // ONE PLACEHOLDER PER COLUMN. SQLite accepts a name reused three
            // times; MySQL and PostgreSQL, prepared NATIVELY, throw
            // `SQLSTATE[HY093]: Invalid parameter number`, and native prepares
            // are the default. `PatientRepository::search()` documents the
            // same trap in full — it shipped broken on MySQL for exactly this.
            $term = trim((string) ($filters['q'] ?? ''));

            if ($term !== '') {
                $value   = $dialect->likeValue($term);
                $clauses = [];

                foreach (['b.bill_no', 'b.patient_name', 'v.visit_no'] as $i => $column) {
                    $placeholder          = 'term' . $i;
                    $params[$placeholder] = $value;
                    $clauses[]            = $dialect->like($column, ':' . $placeholder);
                }

                $where .= ' AND (' . implode(' OR ', $clauses) . ')';
            }

            if (($filters['status'] ?? '') !== '') {
                $where           .= ' AND b.status = :status';
                $params['status'] = $filters['status'];
            }

            foreach (['visit_id' => 'b.visit_id', 'patient_id' => 'b.patient_id', 'shift_id' => 'b.shift_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where       .= ' AND ' . $column . ' = :' . $key;
                    $params[$key] = $filters[$key];
                }
            }

            if (($filters['counter_only'] ?? false) === true) {
                $where .= ' AND b.is_counter_sale = :counter';
                $params['counter'] = 1;
            }

            if (($filters['from'] ?? null) !== null) {
                $where         .= ' AND b.created_at >= :from';
                $params['from'] = $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null) {
                $where       .= ' AND b.created_at <= :to';
                $params['to'] = $filters['to'] . ' 23:59:59';
            }

            // The COUNT joins the visits table too. It did not need to before,
            // and it does now: `q` can match `v.visit_no`, and a count whose
            // FROM is narrower than the page's would report a total the rows
            // disagree with — the pager would then offer a page that is empty.
            $from = 'FROM hms_bills b LEFT JOIN hms_visits v ON v.id = b.visit_id';

            $total = $this->db->queryOne('SELECT COUNT(*) AS total ' . $from . ' WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT b.*, v.visit_no ' . $from
                . ' WHERE ' . $where . ' ORDER BY b.created_at DESC, b.rev DESC, b.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_counter_sale'], self::MONEY),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * Void a bill. Its lines and payments must already have been voided.
     *
     * The order matters. `recalculate()` runs FIRST, while the bill is still
     * live, so the cached total, paid and balance come down to what is left
     * standing — which, after the caller has voided the lines and payments, is
     * nothing. Running it after would do nothing at all: recalculate()
     * deliberately skips voided bills, and the figures would stay frozen at
     * what the bill said before it was cancelled. A cancelled sale still
     * reporting 6,000 taken is a day's cash that does not reconcile.
     *
     * The status is then written LAST, so a reader never sees a bill marked
     * voided whose figures have not yet caught up.
     */
    public function voidBill(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a bill', function () use ($id, $reason, $stamp): int {
            $this->recalculate($id);

            $voided = $this->voidRow($id, $reason, $stamp);

            if ($voided > 0) {
                $this->updateRow($id, ['status' => 'voided'], $stamp);
            }

            return $voided;
        });
    }
}
