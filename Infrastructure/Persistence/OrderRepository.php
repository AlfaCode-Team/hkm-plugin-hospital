<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Domain\ValueObjects\BillItemType;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Everything a doctor ORDERS and somebody else then DOES: lab orders and their
 * results (5.4), procedure orders (5.5), prescriptions and their items (FR-3.6,
 * FR-8.1).
 *
 * The three share one shape — ordered here, performed there, charged on the
 * visit's bill — and one invariant that is easy to get wrong separately in
 * three places: the ORDER is what is billed, and it is billed WHEN IT IS
 * ORDERED (4.1 step 4: "Lab tests are billed when ordered"), not when it is
 * done. A patient who pays and leaves before the sample is taken has still been
 * charged, which is what the hospital intends.
 */
final class OrderRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_lab_orders';
    }

    /**
     * `bill_pay_first` — the charges on the joined bill that must be settled in
     * FULL before the work is handed over. See
     * {@see \Plugins\Hospital\Domain\ValueObjects\BillItemType::mustBePaidInFull()}.
     *
     * A correlated subquery rather than another LEFT JOIN: joining
     * `hms_bill_items` would multiply the queue's rows by the bill's lines and
     * then need a GROUP BY over every selected column, which is portable only by
     * accident. The types are inlined rather than bound because they are enum
     * cases — this method is the only caller and PHP, not a request, supplies
     * them — and because both queues already bind a dozen names and a thirteenth
     * that has to be threaded through two different parameter arrays is a
     * `HY093` waiting to happen.
     */
    private static function payInFullSelect(): string
    {
        $types = implode(', ', array_map(
            static fn (string $value): string => "'" . $value . "'",
            BillItemType::paidInFullValues(),
        ));

        return 'COALESCE(('
            . 'SELECT SUM(i.line_total) FROM hms_bill_items i'
            . ' WHERE i.bill_id = b.id AND i.is_voided = 0'
            . ' AND i.item_type IN (' . $types . ')'
            . '), 0) AS bill_pay_first';
    }
    // ── Laboratory (FR-4.1 … FR-4.6) ─────────────────────────────────────────

    /**
     * A lab order still to be worked on — the default of {@see labQueue()}.
     *
     * Declared ONCE, here, because two places need the same answer and they
     * used to disagree. `LabService::queue()` lists these two statuses when no
     * filter is chosen, and the Lab orders badge counts them; a badge that
     * answers a different question from the screen it sits on sends an
     * attendant looking for work that is not there. `done` is deliberately
     * absent: a reported test is finished, and a badge is a to-do list.
     *
     * @var list<string>
     */
    public const array LAB_OPEN_STATUSES = ['ordered', 'collected'];

    /**
     * How many lab orders are open, for the badge beside the Lab orders screen.
     *
     * COUNTED, not `count(labQueue(...))`: that method caps at 100 rows and
     * joins the patient, the visit and the bill to build each one, so counting
     * through it would both cost four joins a page load and silently stop
     * counting at 100 — a hospital with 140 samples waiting would show a badge
     * of 100 and nobody would know which was true.
     *
     * Narrowed exactly as `labQueue()` is: same `liveIn()`, same statuses.
     *
     * @param list<string> $statuses
     */
    public function labOpenCount(?string $branchId, array $statuses = self::LAB_OPEN_STATUSES): int
    {
        if ($statuses === []) {
            return 0;
        }

        return $this->guard('count the lab queue', function () use ($branchId, $statuses): int {
            [$where, $params]       = $this->liveIn($branchId, 'o');
            [$names, $statusParams] = self::inClause('st', $statuses);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_lab_orders o'
                . ' WHERE ' . $where . ' AND o.status IN (' . $names . ')',
                $params + $statusParams,
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /**
     * How many open orders are waiting on ONE lab test, across every branch.
     *
     * For {@see \Plugins\Hospital\Application\Services\CatalogService::fieldLoss()},
     * which reports tests that cannot have a result entered. The count is what
     * turns that report from a tidy-up list into a priority: a test with no
     * result fields and nothing ordered is a configuration job, and the same
     * test with four samples already collected is a laboratory that has taken
     * specimens it cannot report on.
     *
     * NOT branch-scoped, deliberately — unlike {@see labOpenCount()}, which
     * feeds one user's badge. This answers a question about the catalogue,
     * which is the hospital's and not a branch's, and it is asked by a sweep
     * running as the machine with no branch of its own.
     */
    public function labOpenCountForTest(string $labTestId, array $statuses = self::LAB_OPEN_STATUSES): int
    {
        if ($statuses === []) {
            return 0;
        }

        return $this->guard('count a test\'s open orders', function () use ($labTestId, $statuses): int {
            [$names, $statusParams] = self::inClause('st', $statuses);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_lab_orders o'
                . ' WHERE o.lab_test_id = :test AND o.is_voided = :live'
                . '   AND o.status IN (' . $names . ')',
                ['test' => $labTestId, 'live' => 0] + $statusParams,
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /**
     * FR-4.1: "a queue of ordered tests with patient, test, requesting doctor
     * and time".
     *
     * @param  list<string> $statuses
     * @return list<array<string, mixed>>
     */
    public function labQueue(?string $branchId, array $statuses, int $limit = 100): array
    {
        return $this->guard('read the lab queue', function () use ($branchId, $statuses, $limit): array {
            [$where, $params]      = $this->liveIn($branchId, 'o');
            [$names, $statusParams] = self::inClause('st', $statuses);

            // THE BILL RIDES ALONG, as it does on `pharmacyQueue()` below.
            //
            // "After payment and cashier clearance, automatically notify the
            // laboratory. Display the requested tests to laboratory staff for
            // processing." The notification is sent when the bill clears
            // ({@see BillingService::announceClearance()}), but a notification
            // is a moment and a queue is a screen — an attendant who was not
            // looking at six o'clock needs the queue itself to say which of
            // these may be collected.
            //
            // A LEFT join and not an inner one: a lab order on a visit whose
            // bill has been voided must still appear. It is a test somebody
            // ordered, and hiding it would lose the sample rather than the
            // charge. `balance` is then null, which the service reads as
            // unknown and not as settled.
            $rows = $this->db->query(
                'SELECT o.*, p.patient_no, p.full_name AS patient_name, p.sex, p.age_years, v.visit_no,'
                // `total`, `paid` and `released_at` ride along with the balance
                // because the balance alone can no longer answer the question —
                // see `ReleaseGate`, which reads a deposit as a fraction of the
                // total and an approval as an instant. The service strips the
                // three again once it has the verdict, so the row a screen sees
                // gains one word rather than three columns of arithmetic.
                . ' b.id AS bill_id, b.status AS bill_status, b.balance,'
                . ' b.total AS bill_total, b.paid AS bill_paid, b.released_at AS bill_released_at,'
                // WHAT MUST BE PAID IN FULL before this work is
                // released, summed from the bill's own lines. Without
                // it `ReleaseGate` reads zero and releases a lab test
                // on a token payment, which is the opposite of the
                // rule — and it reads zero SILENTLY, because an absent
                // key is how a fixture says "no gated charges".
                . ' ' . self::payInFullSelect()
                . ' FROM hms_lab_orders o'
                . ' INNER JOIN hms_patients p ON p.id = o.patient_id'
                . ' INNER JOIN hms_visits v ON v.id = o.visit_id'
                . ' LEFT JOIN hms_bills b ON b.visit_id = o.visit_id AND b.is_voided = :billlive'
                . ' WHERE ' . $where . ' AND o.status IN (' . $names . ')'
                . ' ORDER BY o.ordered_at ASC, o.rev ASC, o.id ASC' . $this->dialect()->page($limit),
                $params + $statusParams + ['billlive' => 0],
            );

            return self::normaliseAll($rows, [], ['age_years', 'balance', 'bill_pay_first']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findLabOrder(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a lab order', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'o');

            $row = $this->db->queryOne(
                'SELECT o.*, p.patient_no, p.full_name AS patient_name, v.visit_no'
                . ' FROM hms_lab_orders o'
                . ' INNER JOIN hms_patients p ON p.id = o.patient_id'
                . ' INNER JOIN hms_visits v ON v.id = o.visit_id'
                . ' WHERE o.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function labOrdersFor(string $visitId): array
    {
        return $this->guard('read a visit\'s lab orders', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_lab_orders WHERE visit_id = :visit AND is_voided = :live'
                . ' ORDER BY ordered_at ASC, rev ASC, id ASC',
                ['visit' => $visitId, 'live' => 0],
            ),
        ));
    }

    /** @param array<string, mixed> $columns */
    public function insertLabOrder(array $columns, WriteStamp $stamp): void
    {
        $this->guard('order a lab test', fn() => $this->insertRow($columns, $stamp, 'hms_lab_orders'));
    }

    /** @param array<string, mixed> $columns */
    public function updateLabOrder(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a lab order', fn() => $this->updateRow($id, $columns, $stamp, 'hms_lab_orders'));
    }

    /** @return list<array<string, mixed>> */
    public function resultsFor(string $labOrderId): array
    {
        return $this->guard('read lab results', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_lab_results WHERE lab_order_id = :order AND is_voided = :live'
                . ' ORDER BY entered_at ASC, rev ASC, id ASC',
                ['order' => $labOrderId, 'live' => 0],
            ),
            ['is_abnormal'],
        ));
    }

    /** @param array<string, mixed> $columns */
    public function insertResult(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a lab result', fn() => $this->insertRow($columns, $stamp, 'hms_lab_results'));
    }

    /**
     * Supersede the results of an order before writing new ones.
     *
     * FR-9.8's principle applied to clinical data: a corrected result does not
     * overwrite the first one, it voids it and appends. The old value stays
     * readable, with who entered it and when — which is the only way to answer
     * "what did the doctor see when they prescribed this?"
     */
    public function voidResultsOf(string $labOrderId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('supersede lab results', fn(): int => $this->voidWhere(
            'lab_order_id = :order',
            ['order' => $labOrderId],
            $reason,
            $stamp,
            'hms_lab_results',
        ));
    }

    /** 8.2, lab statistics: tests done per test and per technician. */
    public function labStatistics(?string $branchId, string $from, string $to): array
    {
        return $this->guard('read lab statistics', function () use ($branchId, $from, $to): array {
            [$where, $params]       = $this->liveIn($branchId);
            [$aliased, $aliasParams] = $this->liveIn($branchId, 'o');

            $byTest = $this->db->query(
                'SELECT test_name, COUNT(*) AS total FROM hms_lab_orders WHERE ' . $where
                . ' AND status = :done AND completed_at >= :from AND completed_at < :to'
                . ' GROUP BY test_name ORDER BY total DESC',
                $params + ['done' => 'done', 'from' => $from, 'to' => $to],
            );

            // Aliased separately rather than rewriting the clause above with
            // str_replace: patching SQL with a string search is how a column
            // called `branch_id_old` silently becomes `o.branch_id_old`.
            $byTechnician = $this->db->query(
                'SELECT o.completed_by, u.full_name, COUNT(*) AS total FROM hms_lab_orders o'
                . ' LEFT JOIN hms_users u ON u.id = o.completed_by'
                . ' WHERE ' . $aliased
                . ' AND o.status = :done AND o.completed_at >= :from AND o.completed_at < :to'
                . ' GROUP BY o.completed_by, u.full_name ORDER BY total DESC',
                $aliasParams + ['done' => 'done', 'from' => $from, 'to' => $to],
            );

            return [
                'byTest'       => array_map(static fn(array $r): array => [
                    'test'  => (string) $r['test_name'],
                    'total' => (int) $r['total'],
                ], $byTest),
                'byTechnician' => array_map(static fn(array $r): array => [
                    'userId' => $r['completed_by'] === null ? null : (string) $r['completed_by'],
                    'name'   => (string) ($r['full_name'] ?? 'Unknown'),
                    'total'  => (int) $r['total'],
                ], $byTechnician),
            ];
        });
    }

    // ── Procedures (5.5) ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function procedureQueue(?string $branchId, array $statuses, int $limit = 100): array
    {
        return $this->guard('read the procedures queue', function () use ($branchId, $statuses, $limit): array {
            [$where, $params]       = $this->liveIn($branchId, 'o');
            [$names, $statusParams] = self::inClause('st', $statuses);

            $rows = $this->db->query(
                'SELECT o.*, p.patient_no, p.full_name AS patient_name, v.visit_no'
                . ' FROM hms_procedure_orders o'
                . ' INNER JOIN hms_patients p ON p.id = o.patient_id'
                . ' INNER JOIN hms_visits v ON v.id = o.visit_id'
                . ' WHERE ' . $where . ' AND o.status IN (' . $names . ')'
                . ' ORDER BY o.ordered_at ASC, o.rev ASC, o.id ASC' . $this->dialect()->page($limit),
                $params + $statusParams,
            );

            return self::normaliseAll($rows);
        });
    }

    /** @return array<string, mixed>|null */
    public function findProcedureOrder(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a procedure order', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_procedure_orders WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function procedureOrdersFor(string $visitId): array
    {
        return $this->guard('read a visit\'s procedures', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_procedure_orders WHERE visit_id = :visit AND is_voided = :live'
                . ' ORDER BY ordered_at ASC, rev ASC, id ASC',
                ['visit' => $visitId, 'live' => 0],
            ),
        ));
    }

    /** @param array<string, mixed> $columns */
    public function insertProcedureOrder(array $columns, WriteStamp $stamp): void
    {
        $this->guard('order a procedure', fn() => $this->insertRow($columns, $stamp, 'hms_procedure_orders'));
    }

    /** @param array<string, mixed> $columns */
    public function updateProcedureOrder(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a procedure order', fn() => $this->updateRow($id, $columns, $stamp, 'hms_procedure_orders'));
    }

    // ── Prescriptions (FR-3.6, FR-8.1) ───────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPrescription(array $columns, WriteStamp $stamp): void
    {
        $this->guard('write a prescription', fn() => $this->insertRow($columns, $stamp, 'hms_prescriptions'));
    }

    /** @param array<string, mixed> $columns */
    public function insertPrescriptionItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_prescription_items', 'prescription_id');

        $this->guard('add a prescribed medicine', fn() => $this->insertRow($columns, $stamp, 'hms_prescription_items'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePrescription(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a prescription', fn() => $this->updateRow($id, $columns, $stamp, 'hms_prescriptions'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePrescriptionItem(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a prescribed medicine', fn() => $this->updateRow($id, $columns, $stamp, 'hms_prescription_items'));
    }

    /** @return array<string, mixed>|null */
    public function findPrescription(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a prescription', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_prescriptions WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function prescriptionItems(string $prescriptionId): array
    {
        return $this->guard('read prescribed medicines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_prescription_items WHERE prescription_id = :presc AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['presc' => $prescriptionId, 'live' => 0],
            ),
            ['dispensed'],
            ['quantity', 'dispensed_quantity', 'unit_price'],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function prescriptionsFor(string $visitId): array
    {
        return $this->guard('read a visit\'s prescriptions', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_prescriptions WHERE visit_id = :visit AND is_voided = :live'
                . ' ORDER BY prescribed_at ASC, rev ASC, id ASC',
                ['visit' => $visitId, 'live' => 0],
            ),
        ));
    }

    /**
     * The pharmacy's queue (4.1 step 7): prescriptions still to dispense, with
     * whether the visit's bill has been settled.
     *
     * The bill status rides along rather than being a second query per row,
     * because the screen's whole job is to show the attendant which ones they
     * may hand over.
     *
     * @return list<array<string, mixed>>
     */
    public function pharmacyQueue(?string $branchId, int $limit = 100): array
    {
        return $this->guard('read the pharmacy queue', function () use ($branchId, $limit): array {
            [$where, $params] = $this->liveIn($branchId, 'pr');

            $rows = $this->db->query(
                'SELECT pr.*, p.patient_no, p.full_name AS patient_name, v.visit_no, v.status AS visit_status,'
                // See `labQueue()` above: the deposit rule needs the total and
                // what has been paid, not just what is left.
                . ' b.id AS bill_id, b.status AS bill_status, b.balance,'
                . ' b.total AS bill_total, b.paid AS bill_paid, b.released_at AS bill_released_at,'
                // WHAT MUST BE PAID IN FULL before this work is
                // released, summed from the bill's own lines. Without
                // it `ReleaseGate` reads zero and releases a lab test
                // on a token payment, which is the opposite of the
                // rule — and it reads zero SILENTLY, because an absent
                // key is how a fixture says "no gated charges".
                . ' ' . self::payInFullSelect()
                . ' FROM hms_prescriptions pr'
                . ' INNER JOIN hms_patients p ON p.id = pr.patient_id'
                . ' INNER JOIN hms_visits v ON v.id = pr.visit_id'
                . ' LEFT JOIN hms_bills b ON b.visit_id = pr.visit_id AND b.is_voided = :billlive'
                . ' WHERE ' . $where . ' AND pr.status = :pending'
                . ' ORDER BY pr.prescribed_at ASC, pr.rev ASC, pr.id ASC' . $this->dialect()->page($limit),
                $params + ['pending' => 'pending', 'billlive' => 0],
            );

            return self::normaliseAll($rows, [], ['balance', 'bill_pay_first']);
        });
    }
}
