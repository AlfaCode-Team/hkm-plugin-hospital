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

        return [
            'shift'          => $shift,
            'reconciliation' => $reconciliation->toArray(),
            'summary'        => $this->shifts->salesSummary($shiftId),
        ];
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
