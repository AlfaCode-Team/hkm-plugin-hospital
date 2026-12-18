<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 3.3 and 5.10 — the cash session, and the money paid out of it. */
interface ShiftServiceContract
{
    /**
     * Open a shift with its float. The TYPE and the business date come from
     * the clock (3.3), not from the user: a cashier arriving at 20:05 is on
     * the night shift whatever they select.
     *
     * @param  array<string, mixed> $input  opening_float
     * @return array<string, mixed>
     */
    public function open(HospitalContext $context, array $input): array;

    /**
     * Close it with a count, and show expected against counted and the
     * difference (3.3).
     *
     * @param  array<string, mixed> $input  counted_cash, note
     * @return array{shift: array<string, mixed>, reconciliation: array<string, mixed>, summary: array<string, mixed>}
     */
    public function close(HospitalContext $context, array $input): array;

    /**
     * The shift this user has open, with its running totals — the cashier's
     * dashboard (8.3).
     *
     * @return array<string, mixed>|null
     */
    public function current(HospitalContext $context): ?array;

    /**
     * Let a named till stay open past the end of its shift.
     *
     * `admin`/all — "authorized staff", which is not the cashier holding the
     * drawer. Measured from the shift's existing deadline, not from now, so the
     * same decision means the same thing whenever the supervisor reaches the
     * screen. A closed shift is refused.
     *
     * @param  array<string, mixed> $input  shift_id, minutes (1-720), note
     * @return array<string, mixed>
     */
    public function extend(HospitalContext $context, array $input): array;

    /**
     * The tills currently open, each with the deadline it is counting down to.
     *
     * `admin`/view. Exists for the `shift_id` picker on {@see extend()}, which
     * must offer only shifts that can be extended — the Shift history screen is
     * mostly closed ones. See the implementation for why `fixed` cannot narrow
     * that screen instead.
     *
     * @return list<array<string, mixed>>
     */
    public function openTills(HospitalContext $context): array;

    /**
     * Close every till past its deadline, without a count.
     *
     * The automation behind "automatically close the day shift at 6:00 PM".
     * Idempotent, so it is safe on a short cron interval. `counted_cash` and
     * `difference` are left NULL because nobody counted the drawer, and the
     * administrator is notified for every one.
     *
     * @return array{closed: int, skipped: int, failed: int, shifts: list<string>}
     */
    public function closeOverdue(HospitalContext $context): array;

    /**
     * The ids of the tills {@see closeOverdue()} would close, without writing.
     *
     * @return list<string>
     */
    public function overdue(HospitalContext $context): array;

    /**
     * @param  array<string, mixed> $filters  from, to, user_id, shift_type, open_only, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function history(HospitalContext $context, array $filters): array;

    /** FR-10.1: record an expense. */
    public function recordExpense(HospitalContext $context, array $input): array;

    /**
     * @param  array<string, mixed> $filters  from, to, category, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, sum: int}
     */
    public function expenses(HospitalContext $context, array $filters): array;

    /** An expense recorded in error. Voided with a reason (6.1), never deleted. */
    public function voidExpense(HospitalContext $context, string $id, array $input): void;
}
