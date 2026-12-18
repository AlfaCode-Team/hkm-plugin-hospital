<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\ShiftServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\CashReconciliation;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ExpenseCategory;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\ShiftType;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * SRS 3.3 — the cash session — and 5.10, the money paid out of it.
 *
 * THE SHIFT TYPE AND DATE ARE NOT THE USER'S TO CHOOSE.
 *
 * 3.3: "At login the user's shift is set from the clock. A night shift that
 * crosses midnight is one shift with one date: the date it started." Letting a
 * cashier pick would put a sale rung up at 02:00 on the wrong day, and the
 * money would be all there while the count refused to balance for a reason
 * nobody could find. {@see \Plugins\Hospital\Domain\Services\ShiftWindow} is
 * where the decision lives; this service only obeys it.
 *
 * THE DIFFERENCE AT CLOSE IS FROZEN. Recomputing it later would move a
 * historical figure every time a voided payment changed the sums behind it,
 * and a reconciliation that changes after the drawer was counted is not a
 * reconciliation.
 */
final readonly class ShiftService implements ShiftServiceContract
{
    public function __construct(
        private ShiftRepository $shifts,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private DocumentBuilder $documents,
        private UnitOfWork $work,
    ) {
    }

    public function open(HospitalContext $context, array $input): array
    {
        // A cashier opens their own till. The matrix has no row for it, because
        // 3.3 ties cash handling to whoever takes the money — every role that
        // can receive cash must be able to open a drawer for it.
        if (!$context->can('billing', AccessLevel::Create) && !$context->can('pos', AccessLevel::Create)) {
            $context->assertCan('billing', AccessLevel::Create);
        }

        if ($this->shifts->openFor($context->userId, $context->branchId) !== null) {
            throw new \DomainException('You already have a shift open. Close it before opening another.');
        }

        $float    = (int) Input::money($input, 'opening_float', required: false) ?? 0;
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $window   = $settings->shiftWindow();
        $now      = $this->work->now();

        $shiftId = $this->work->write($context, 'Opening a shift', function (WriteStamp $stamp) use ($context, $float, $window, $now): string {
            $id = Uuid::v4()->value;

            $this->shifts->insert([
                'id'            => $id,
                'user_id'       => $context->userId,
                // From the clock, not from the request — see the class note.
                'shift_type'    => $window->typeAt($now)->value,
                'business_date' => $window->businessDate($now),
                'opened_at'     => $stamp->at,
                'closed_at'     => null,
                'opening_float' => $float,
                'counted_cash'  => null,
                'expected_cash' => null,
                'difference'    => null,
                'close_note'    => null,
            ], $stamp);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'shift.opened',
            'shift', $shiftId, ['opening_float' => $float],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->shifts->find($shiftId, $context->branchId) ?? [];
    }

    public function close(HospitalContext $context, array $input): array
    {
        $shift = $this->shifts->openFor($context->userId, $context->branchId);

        if ($shift === null) {
            throw new \DomainException('You have no shift open.');
        }

        $shiftId  = (string) $shift['id'];
        $counted  = (int) Input::money($input, 'counted_cash');
        $received = $this->shifts->cashReceived($shiftId);
        $paidOut  = $this->shifts->cashPaidOut($shiftId);

        $reconciliation = CashReconciliation::of(
            openingFloat: Money::of((int) $shift['opening_float']),
            received:     Money::of($received),
            paidOut:      Money::of($paidOut),
            counted:      Money::of($counted),
        );

        $summary = $this->shifts->salesSummary($shiftId);

        $this->work->write($context, 'Closing a shift', function (WriteStamp $stamp) use ($context, $shiftId, $counted, $reconciliation, $input): void {
            $this->shifts->update($shiftId, [
                'closed_at'     => $stamp->at,
                'counted_cash'  => $counted,
                // Frozen — see the class note.
                'expected_cash' => $reconciliation->expected->amount,
                'difference'    => $reconciliation->difference,
                'close_note'    => Input::optionalString($input, 'note', 500),
            ], $stamp);

            // 5.12: "Admin and Owner: … shift closed with a cash difference."
            // Raised only when there IS one; a notification on every close
            // would train everybody to ignore the bell.
            if ($reconciliation->needsAttention()) {
                $this->audit->notify([
                    'id'               => Uuid::v4()->value,
                    'audience_role'    => Role::Admin->value,
                    'audience_user_id' => null,
                    'kind'             => 'shift.cash_difference',
                    'title'            => sprintf(
                        'Shift closed %s by %s',
                        ((int) $reconciliation->difference) > 0 ? 'over' : 'short',
                        Money::of(abs((int) $reconciliation->difference))->format(),
                    ),
                    'body'             => sprintf('%s closed their shift.', $context->fullName),
                    'entity'           => 'shift',
                    'entity_id'        => $shiftId,
                    'read_at'          => null,
                    'read_by'          => null,
                ], $stamp);
            }
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'shift.closed',
            'shift', $shiftId, $reconciliation->toArray(),
            $context->ip, $this->work->stampedNow(),
        );

        $closed   = $this->shifts->find($shiftId, $context->branchId) ?? [];
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        return [
            'shift'          => $closed,
            'reconciliation' => $reconciliation->toArray(),
            'summary'        => $summary,
            // PRN-3: the shift closing summary is one of the printable
            // documents, and it is the one the cashier signs.
            'document'       => $this->documents->shiftSummary($settings, $closed, $reconciliation, $summary, $context->fullName),
        ];
    }

    public function current(HospitalContext $context): ?array
    {
        $shift = $this->shifts->openFor($context->userId, $context->branchId);

        if ($shift === null) {
            return null;
        }

        $shiftId  = (string) $shift['id'];
        $received = $this->shifts->cashReceived($shiftId);
        $paidOut  = $this->shifts->cashPaidOut($shiftId);

        // Counted is null while the shift is open: the drawer has not been
        // counted yet, and showing a difference of zero would read as "it
        // balances" when nothing has been checked.
        $reconciliation = CashReconciliation::of(
            openingFloat: Money::of((int) $shift['opening_float']),
            received:     Money::of($received),
            paidOut:      Money::of($paidOut),
        );

        $window   = HospitalSettings::load($this->settingsRepository, $context->branchId)->shiftWindow();
        $deadline = $window->mustCloseBy(
            (string) $shift['business_date'],
            ShiftType::from((string) $shift['shift_type']),
            $this->work->zone(),
            isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
        );
        $now = $this->work->now();

        return [
            'shift'          => $shift,
            'reconciliation' => $reconciliation->toArray(),
            'summary'        => $this->shifts->salesSummary($shiftId),
            // WHEN THIS TILL HAS TO BE COUNTED, on the screen the cashier
            // already has open. The sweep will close it either way; a drawer
            // closed by the sweep is closed UNCOUNTED, which is a difference
            // nobody can explain afterwards. The warning is the whole point.
            'mustCloseBy'    => $deadline->format('Y-m-d H:i:s'),
            'isOverdue'      => $now >= $deadline,
            // Negative once it is late, and deliberately: a client that shows
            // "closes in -40 minutes" is saying something true, where one
            // clamped at zero says the deadline is still ahead.
            'minutesLeft'    => (int) floor(($deadline->getTimestamp() - $now->getTimestamp()) / 60),
            'extendedUntil'  => isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
        ];
    }

    /**
     * Let a till stay open past the end of its shift.
     *
     * "Allow authorized staff to extend the shift." AUTHORIZED, so it is not
     * the cashier's own call: `admin`/all, which the matrix gives the owner and
     * the branch administrator. A cashier who could extend their own shift
     * could keep a drawer open indefinitely, and the whole point of the
     * boundary is that somebody counts the money at it.
     *
     * The extension is granted on a NAMED shift and not on "the current one",
     * because the person granting it is not the person holding it. An
     * administrator at the office extends the till at counter three.
     *
     * ── IT MOVES A DEADLINE; IT DOES NOT REOPEN ANYTHING ────────────────────
     * A closed shift is refused. Its cash has been counted, its expected figure
     * frozen and its summary possibly printed and signed — "extending" that is
     * not a longer shift, it is an edit to a reconciliation, which 9.8 does
     * with a void and a reason.
     *
     * @param  array<string, mixed> $input  shift_id, minutes (or until), note
     * @return array<string, mixed>
     */
    public function extend(HospitalContext $context, array $input): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $shiftId = Input::uuid($input, 'shift_id');
        $shift   = $this->shifts->find($shiftId, $context->branchFilterFor('admin'));

        if ($shift === null) {
            throw Input::refuse('shift_id', 'That shift was not found.');
        }

        if (($shift['closed_at'] ?? null) !== null) {
            throw new \DomainException(
                'That shift is already closed. Its cash has been counted, so there is nothing to extend.',
            );
        }

        // Bounded at twelve hours. An extension is "the queue is still here at
        // six", not a second shift — and an unbounded box is how a till ends up
        // extended to next March by a mistyped number.
        $minutes = (int) Input::int($input, 'minutes', min: 1, max: 720);

        $window   = HospitalSettings::load($this->settingsRepository, $context->branchId)->shiftWindow();
        $deadline = $window->mustCloseBy(
            (string) $shift['business_date'],
            ShiftType::from((string) $shift['shift_type']),
            $this->work->zone(),
            isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
        );

        // FROM THE DEADLINE, NOT FROM NOW. "Give them another hour" granted at
        // 17:50 means until 19:00, not 18:50 — and granted at 18:30, when the
        // till is already half an hour late, it still means 19:00. Measuring
        // from the clock would make the same decision mean different things
        // depending on when the supervisor got to the screen, and would let
        // repeated small extensions walk the deadline forward all night.
        $until = $deadline->modify(sprintf('+%d minutes', $minutes));

        $this->work->write($context, 'Extending a shift', function (WriteStamp $stamp) use ($context, $shiftId, $until): void {
            $this->shifts->update($shiftId, [
                'extended_until' => $until->format('Y-m-d H:i:s'),
                'extended_by'    => $context->userId,
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'shift.extended',
            'shift', $shiftId,
            ['minutes' => $minutes, 'until' => $until->format('Y-m-d H:i:s'),
             'note' => Input::optionalString($input, 'note', 255)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->shifts->find($shiftId, $context->branchFilterFor('admin')) ?? [];
    }

    /**
     * Close every till that is past its deadline.
     *
     * "Automatically close the day shift at 6:00 PM. Start the night shift at
     * 6:00 PM. Start the morning shift at 8:00 AM."
     *
     * ── WHY THIS IS A SWEEP AND NOT A TIMER ─────────────────────────────────
     * Nothing in this module runs at six o'clock. There is no scheduler in a
     * PHP-FPM hospital and the one case that matters most — everybody went home
     * without closing the drawer — is precisely the case where no request will
     * arrive to trigger a lazy check. So it is a command, run from cron, and it
     * is idempotent: a till already closed is not in `stillOpen()`.
     *
     * ── AN AUTO-CLOSED SHIFT IS NOT A COUNTED SHIFT ─────────────────────────
     * `close()` demands `counted_cash` because a cashier is standing at the
     * drawer. The sweep has no drawer and no cashier, so it writes what is
     * TRUE: the expected figure, computed from the shift's own takings, and
     * `counted_cash` left NULL. A zero there would assert that the drawer was
     * counted and found empty, which is a reconciliation the hospital would
     * then have to explain.
     *
     * `difference` stays NULL for the same reason — there is nothing to
     * difference against. `CashReconciliation::needsAttention()` is therefore
     * never consulted here; the administrator is told unconditionally, because
     * an uncounted drawer always needs attention.
     *
     * ── IT RUNS AS THE MACHINE, AND MUST NOT THROW ──────────────────────────
     * One bad row must not stop the other three tills closing, so each shift is
     * guarded individually and the failures are counted and returned rather
     * than raised.
     *
     * @return array{closed: int, skipped: int, failed: int, shifts: list<string>}
     */
    public function closeOverdue(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $window = HospitalSettings::load($this->settingsRepository, $context->branchId)->shiftWindow();
        $zone   = $this->work->zone();
        $now    = $this->work->now();

        $closed  = [];
        $skipped = 0;
        $failed  = 0;

        foreach ($this->shifts->stillOpen($context->branchFilterFor('admin')) as $shift) {
            $shiftId = (string) $shift['id'];

            try {
                $deadline = $window->mustCloseBy(
                    (string) $shift['business_date'],
                    ShiftType::from((string) $shift['shift_type']),
                    $zone,
                    isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
                );

                if ($now < $deadline) {
                    ++$skipped;

                    continue;
                }

                $this->closeUncounted($context, $shift, $deadline);
                $closed[] = $shiftId;
            } catch (\Throwable) {
                // See the note above: one till does not take the others down.
                ++$failed;
            }
        }

        return ['closed' => \count($closed), 'skipped' => $skipped, 'failed' => $failed, 'shifts' => $closed];
    }

    /**
     * The open tills, for the person deciding which one to extend.
     *
     * Gated on `admin`/view and not `reports`: this exists for
     * {@see extend()}, which is `admin`, and a list of other people's drawers
     * is not something a cashier needs.
     *
     * ── WHY THIS IS AN ENDPOINT AND NOT THE SHIFT HISTORY SCREEN ────────────
     * The console's picker for `shift_id` has to offer tills that can actually
     * be extended, and `extend()` refuses a closed one. The Shift history
     * screen lists every shift ever closed — a picker over it would be mostly
     * wrong answers, and `fixed` cannot narrow it: the console fills PATH
     * placeholders with `fixed`, never query parameters, so `?open_only=1` is
     * not expressible there. Same reasoning and same shape as
     * `VisitService::doctors()`.
     *
     * Each row carries the deadline it is counting down to, because that is the
     * number the supervisor is deciding about.
     *
     * @return list<array<string, mixed>>
     */
    public function openTills(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::View);

        $window = HospitalSettings::load($this->settingsRepository, $context->branchId)->shiftWindow();
        $zone   = $this->work->zone();
        $now    = $this->work->now();

        return array_map(function (array $shift) use ($window, $zone, $now): array {
            try {
                $deadline = $window->mustCloseBy(
                    (string) $shift['business_date'],
                    ShiftType::from((string) $shift['shift_type']),
                    $zone,
                    isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
                );
                $by      = $deadline->format('Y-m-d H:i');
                $overdue = $now >= $deadline;
            } catch (\Throwable) {
                // A row with an unreadable type or date. Listed rather than
                // hidden — it is a real open till and somebody has to deal with
                // it — but with nothing asserted about its deadline.
                $by      = null;
                $overdue = false;
            }

            return [
                'id'          => (string) $shift['id'],
                'user_name'   => (string) ($shift['user_name'] ?? ''),
                'shift_type'  => (string) $shift['shift_type'],
                'opened_at'   => (string) $shift['opened_at'],
                'mustCloseBy' => $by,
                'isOverdue'   => $overdue,
            ];
        }, $this->shifts->stillOpen($context->branchFilterFor('admin')));
    }

    /**
     * The ids of every till that is already past its deadline.
     *
     * What {@see closeOverdue()} would close, asked without writing — so a
     * `--dry-run` reports the real verdict rather than a second opinion. The
     * deadline is computed by the same `mustCloseBy()` call, deliberately: a
     * preview that derived "overdue" its own way would be a different rule, and
     * the only thing worth previewing is what the sweep will actually do.
     *
     * @return list<string>
     */
    public function overdue(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $window = HospitalSettings::load($this->settingsRepository, $context->branchId)->shiftWindow();
        $zone   = $this->work->zone();
        $now    = $this->work->now();
        $late   = [];

        foreach ($this->shifts->stillOpen($context->branchFilterFor('admin')) as $shift) {
            try {
                $deadline = $window->mustCloseBy(
                    (string) $shift['business_date'],
                    ShiftType::from((string) $shift['shift_type']),
                    $zone,
                    isset($shift['extended_until']) ? (string) $shift['extended_until'] : null,
                );
            } catch (\Throwable) {
                // A row the sweep itself would count as failed. Left out of the
                // preview rather than reported as closeable — see `closeOverdue()`.
                continue;
            }

            if ($now >= $deadline) {
                $late[] = (string) $shift['id'];
            }
        }

        return $late;
    }

    /**
     * One shift, closed without a count. See {@see closeOverdue()}.
     *
     * @param array<string, mixed> $shift
     */
    private function closeUncounted(HospitalContext $context, array $shift, \DateTimeImmutable $deadline): void
    {
        $shiftId = (string) $shift['id'];

        $reconciliation = CashReconciliation::of(
            openingFloat: Money::of((int) $shift['opening_float']),
            received:     Money::of($this->shifts->cashReceived($shiftId)),
            paidOut:      Money::of($this->shifts->cashPaidOut($shiftId)),
        );

        $this->work->write($context, 'Closing an overdue shift', function (WriteStamp $stamp) use (
            $shiftId, $shift, $reconciliation, $deadline
        ): void {
            $this->shifts->update($shiftId, [
                // STAMPED AT THE DEADLINE, not at the moment the sweep ran. A
                // till that should have closed at 18:00 and was swept at 06:10
                // did not take money for twelve hours, and dating the close to
                // 06:10 would put the whole night inside the day shift's span —
                // every report that sums `spanOf()` would then double-count it.
                'closed_at'     => $deadline->format('Y-m-d H:i:s'),
                'counted_cash'  => null,
                'expected_cash' => $reconciliation->expected->amount,
                'difference'    => null,
                'close_note'    => 'Closed automatically at the end of the shift. The drawer was not counted.',
            ], $stamp);

            $this->audit->tell(
                $stamp,
                role:     Role::Admin->value,
                kind:     'shift.auto_closed',
                title:    'A till was closed without being counted',
                body:     sprintf(
                    'The %s shift of %s was still open past %s. %s was expected in the drawer.',
                    (string) $shift['shift_type'],
                    (string) $shift['business_date'],
                    $deadline->format('H:i'),
                    Money::of($reconciliation->expected->amount)->format(),
                ),
                entity:   'shift',
                entityId: $shiftId,
            );
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'shift.auto_closed',
            'shift', $shiftId,
            ['expected_cash' => $reconciliation->expected->amount, 'deadline' => $deadline->format('Y-m-d H:i:s')],
            $context->ip, $this->work->stampedNow(),
        );
    }

    public function history(HospitalContext $context, array $filters): array
    {
        $context->assertCan('reports', AccessLevel::View);

        $paging = Input::paging($filters);

        // 3.2's "own shift" cell: a cashier or pharmacy attendant sees their
        // own sessions and nobody else's. An admin or the owner sees them all.
        $userId = $context->scopeFor('reports')->reaches(\Plugins\Hospital\Domain\ValueObjects\Scope::Branch)
            ? ($filters['user_id'] ?? null)
            : $context->userId;

        $result = $this->shifts->search(
            $context->branchFilterFor('reports'),
            [
                'user_id'    => $userId,
                'shift_type' => $filters['shift_type'] ?? null,
                'from'       => Input::date($filters, 'from', required: false),
                'to'         => Input::date($filters, 'to', required: false),
                'open_only'  => Input::bool($filters, 'open_only'),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function recordExpense(HospitalContext $context, array $input): array
    {
        $context->assertCan('expenses', AccessLevel::Create);

        $amount      = (int) Input::money($input, 'amount');
        $category    = ExpenseCategory::parse(Input::string($input, 'category', 24));
        $description = Input::string($input, 'description', 255);
        $spentOn     = Input::date($input, 'spent_on', required: false) ?? $this->work->today();

        if ($amount < 1) {
            throw Input::refuse('amount', 'Enter an amount above zero.');
        }

        // FR-10.2: only an expense paid FROM THE DRAWER reduces expected cash.
        // One paid by bank transfer still belongs in the profit report and must
        // NOT be subtracted from the till, so this is an explicit choice and
        // not "the current shift" by default.
        $fromShift = Input::bool($input, 'paid_from_shift');

        if ($fromShift && $context->shiftId === null) {
            throw Input::refuse('paid_from_shift', 'You have no shift open, so this cannot be paid from the drawer.');
        }

        $expenseId = $this->work->write($context, 'Recording an expense', function (WriteStamp $stamp) use ($context, $amount, $category, $description, $spentOn, $fromShift): string {
            $id = Uuid::v4()->value;

            $this->shifts->insertExpense([
                'id'                 => $id,
                'spent_on'           => $spentOn,
                'category'           => $category->value,
                'description'        => $description,
                'amount'             => $amount,
                'paid_from_shift_id' => $fromShift ? $context->shiftId : null,
                'recorded_by'        => $context->userId,
                'recorded_at'        => $stamp->at,
            ], $stamp);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'expense.recorded',
            'expense', $expenseId,
            ['amount' => $amount, 'category' => $category->value, 'from_drawer' => $fromShift],
            $context->ip, $this->work->stampedNow(),
        );

        return ['id' => $expenseId, 'amount' => $amount, 'category' => $category->value, 'spentOn' => $spentOn];
    }

    public function expenses(HospitalContext $context, array $filters): array
    {
        $context->assertCan('expenses', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);

        $result = $this->shifts->searchExpenses(
            $context->branchFilterFor('expenses'),
            [
                'category'    => $filters['category'] ?? null,
                'recorded_by' => $filters['recorded_by'] ?? null,
                'from'        => Input::date($filters, 'from', required: false),
                'to'          => Input::date($filters, 'to', required: false),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
            'sum'     => $result['sum'],
        ];
    }

    public function voidExpense(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('expenses', AccessLevel::All);

        $reason = Input::reason($input);

        $voided = $this->work->write($context, 'Voiding an expense', function (WriteStamp $stamp) use ($id, $reason): int {
            return $this->shifts->voidExpense($id, $reason, $stamp);
        });

        if ($voided === 0) {
            throw new ServiceException(
                'That expense was not found, or is already voided.',
                layer: 'service.hospital.shifts',
                code:  404,
            );
        }

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'expense.voided',
            'expense', $id, ['reason' => $reason],
            $context->ip, $this->work->stampedNow(),
        );
    }
}
