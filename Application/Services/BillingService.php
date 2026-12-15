<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\BillMath;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * SRS 5.9 — billing, cash, receipts and debts.
 *
 * THE INVARIANT THIS CLASS EXISTS TO HOLD
 * ---------------------------------------
 * A bill's stored total, paid and balance are never incremented. Every write
 * path ends in {@see BillingRepository::recalculate()}, which recomputes all
 * four columns as a SUM over the live lines and the live payments, in one
 * statement, inside the transaction. 9.4 requires that "every report in 8.2
 * gives totals that match a manual count", and only a sum can keep that
 * promise: an increment that ran twice, or a rollback that left one behind,
 * produces a balance nobody can trace to anything.
 *
 * NOTHING IS EVER EDITED. FR-9.8: "Must not allow editing a paid receipt.
 * Corrections are made by voiding with a reason and issuing a new one." So
 * there is no `updatePayment` and no `editCharge` here, and that absence is
 * the feature.
 */
final readonly class BillingService implements BillingServiceContract
{
    public function __construct(
        private BillingRepository $bills,
        private VisitRepository $visits,
        private SequenceRepository $sequences,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private DocumentBuilder $documents,
        private UnitOfWork $work,
        /**
         * NULLABLE, like {@see AuthService}'s. Billing is on the path of every
         * sale in the hospital and must keep working on a deployment whose
         * approvals tables have not been migrated. Absent, the one operation
         * that needs it refuses — which is the safe direction: no approvals
         * desk means no write-offs, not unapproved ones.
         */
        private ?ApprovalServiceContract $approvals = null,
    ) {
    }

    public function forVisit(HospitalContext $context, string $visitId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $bill = $this->bills->findForVisit($visitId, $context->branchFilterFor('billing'));

        if ($bill === null) {
            // A visit with no charges yet. An empty bill is returned rather
            // than a 404 so the cashier's screen renders the patient and a
            // zero total instead of an error.
            $visit = $this->requireVisit($context, $visitId);

            return [
                'bill'       => null,
                'visit'      => $visit,
                'items'      => [],
                'payments'   => [],
                'byCategory' => [],
            ];
        }

        return $this->assemble($context, $bill);
    }

    public function show(HospitalContext $context, string $billId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        return $this->assemble($context, $this->requireBill($context, $billId));
    }

    public function charge(HospitalContext $context, WriteStamp $stamp, string $visitId, array $lines): string
    {
        if ($lines === []) {
            throw new \DomainException('Nothing to charge.');
        }

        $branch = $context->branchFilterFor('billing');
        $bill   = $this->bills->findForVisit($visitId, $branch);

        if ($bill === null) {
            $bill = ['id' => $this->raiseFor($context, $stamp, $visitId)];
        }

        $billId = (string) $bill['id'];

        if (($bill['status'] ?? 'open') === 'voided') {
            throw new \DomainException('That bill has been voided. Raise a new one before adding charges.');
        }

        foreach ($lines as $line) {
            // Idempotence per source: a double-clicked "order test" charges
            // once. Without it the patient is billed twice for one test, which
            // is a complaint at the counter and a refund with no mechanism to
            // make it.
            if ($line->sourceId !== null && $this->bills->hasChargeFor($billId, $line->sourceId)) {
                continue;
            }

            $this->bills->insertItem($line->toRow($billId), $stamp);
        }

        $this->bills->recalculate($billId);

        return $billId;
    }

    public function withdrawCharge(
        HospitalContext $context,
        WriteStamp $stamp,
        string $visitId,
        string $sourceId,
        string $reason,
    ): int {
        // No assertCan, deliberately — see the contract. The department
        // cancelling its own work has already been through its own gate, and
        // a radiographer who may raise a charge must be able to take it back.
        $branch = $context->branchFilterFor('billing');
        $bill   = $this->bills->findForVisit($visitId, $branch);

        if ($bill === null) {
            // Nothing was ever billed for this visit, so there is nothing to
            // withdraw. Not an error: a department that cancels an order
            // before anything was charged is the ordinary case.
            return 0;
        }

        $billId = (string) $bill['id'];

        if (($bill['status'] ?? 'open') === 'voided') {
            // The whole bill is already gone and every line with it.
            return 0;
        }

        $charged = $this->bills->chargeTotalForSource($billId, $sourceId);

        if ($charged === 0) {
            return 0;
        }

        // ── WOULD THIS LEAVE THE PATIENT OVERPAID? ──────────────────────────
        // Compared against what the bill would come to AFTER the withdrawal,
        // not against the charge alone. A patient who paid a 100,000 deposit
        // against a 150,000 bill may have a 20,000 study withdrawn — the
        // remaining 130,000 still covers what they paid. The same patient may
        // not have 60,000 withdrawn, because 100,000 paid against a 90,000
        // bill is a refund owed, and this schema cannot say so: `recalculate()`
        // clamps the balance to zero and marks it `cleared`, which reads as
        // settled when 10,000 is owed back.
        $paid      = (int) ($bill['paid'] ?? 0);
        $total     = (int) ($bill['total'] ?? 0);
        $remaining = $total - $charged;

        if ($paid > $remaining) {
            // Whole shillings, not minor units: 6.1 and the comment at the top
            // of the money migration — "Every amount is an INTEGER of
            // shillings". Nothing in this codebase divides a stored amount by
            // a hundred, and a message that did would misstate the figure by
            // two orders of magnitude to the one person checking it.
            throw new \DomainException(sprintf(
                'That charge has already been paid for. Withdrawing it would leave %s paid against a '
                . 'bill of %s, which is a refund — void the payment or write the bill off instead, '
                . 'so the money going back out is recorded.',
                number_format($paid),
                number_format($remaining),
            ));
        }

        $withdrawn = $this->bills->voidChargesForSource($billId, $sourceId, $reason, $stamp);

        $this->bills->recalculate($billId);

        return $withdrawn;
    }

    public function pay(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::Create);

        $bill = $this->requireBill($context, $billId);

        if ($bill['status'] === 'voided') {
            throw new \DomainException('That bill has been voided. Nothing can be paid against it.');
        }

        $amount = (int) Input::money($input, 'amount');

        if ($amount < 1) {
            throw Input::refuse('amount', 'Enter an amount above zero.');
        }

        $balance = (int) $bill['balance'];

        if ($balance <= 0) {
            throw new \DomainException('That bill is already settled.');
        }

        if ($amount > $balance) {
            // FR-8.3 computes change from what was TENDERED, not from an
            // over-large payment: recording 50,000 against a 30,000 balance
            // would put 20,000 of phantom revenue in the day's takings and
            // leave the drawer 20,000 short at the count.
            throw Input::refuse('amount', sprintf(
                    'That is more than the %s still owed. Enter what is being paid; the change is worked out from the cash handed over.',
                    Money::of($balance)->format(),
                ));
        }

        $tendered = Input::money($input, 'tendered', required: false) ?? $amount;

        if ($tendered < $amount) {
            throw Input::refuse('tendered', 'The cash handed over is less than the amount being paid.');
        }

        // 3.3: "Sales, receipts, expenditures and debt payments are stamped
        // with user, shift and branch." A payment with no shift cannot appear
        // on any cash reconciliation, so the drawer it went into can never be
        // balanced.
        if ($context->shiftId === null) {
            throw new ServiceException(
                'Open your shift before taking any money. Cash is counted per shift.',
                layer: 'service.hospital.billing',
                code:  409,
            );
        }

        $paymentId = $this->work->write($context, 'Taking a payment', function ($stamp) use ($context, $billId, $amount, $tendered, $input): string {
            // THE BALANCE IS READ AGAIN, INSIDE THE TRANSACTION.
            //
            // The check above ran on a bill read before any lock was held. Two
            // cashiers settling one bill at the same moment both pass it, and
            // the second payment then lands on a bill that is already clear:
            // `recalculate()` clamps the balance at zero, so the bill looks
            // settled while the day's takings carry the extra — the drawer is
            // over at the count with nothing to explain it. 1.2 puts four tills
            // on one LAN, so "at the same moment" is a Tuesday.
            //
            // By here `UnitOfWork` has reserved the revision, which holds this
            // branch's write lock, so this read sees every committed payment
            // and no concurrent writer can slip one in behind it.
            $fresh = $this->bills->find($billId, $context->branchFilterFor('billing'));

            if ($fresh === null || $fresh['status'] === 'voided') {
                throw new \DomainException('That bill has been voided. Nothing can be paid against it.');
            }

            if ((int) $fresh['balance'] < $amount) {
                throw new \DomainException(sprintf(
                    'Another till has just taken a payment on this bill. %s is now owed — take the payment again.',
                    Money::of(max(0, (int) $fresh['balance']))->format(),
                ));
            }

            $id     = Uuid::v4()->value;
            $number = $this->sequences->nextNumber(
                (string) $context->branchId,
                $context->branchCode,
                'receipt',
                $stamp->at,
            );

            $this->bills->insertPayment([
                'id'           => $id,
                'receipt_no'   => $number,
                'bill_id'      => $billId,
                'amount'       => $amount,
                'method'       => 'cash',
                'tendered'     => $tendered,
                'change_given' => $tendered - $amount,
                'shift_id'     => $context->shiftId,
                'received_by'  => $context->userId,
                'paid_at'      => $stamp->at,
                'note'         => Input::optionalString($input, 'note', 255),
            ], $stamp);

            $this->bills->recalculate($billId);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'payment.received',
            'payment', $paymentId, ['bill_id' => $billId, 'amount' => $amount],
            $context->ip, $this->work->stampedNow(),
        );

        return [
            'payment' => $this->bills->findPayment($paymentId, $context->branchFilterFor('billing')),
            'bill'    => $this->requireBill($context, $billId),
            'change'  => $tendered - $amount,
            'receipt' => $this->receipt($context, $paymentId),
        ];
    }

    public function debtors(HospitalContext $context, array $filters): array
    {
        $context->assertCan('debts', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $result = $this->bills->debtors(
            $context->branchFilterFor('debts'),
            $this->work->today(),
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
            'owed'    => array_sum(array_map(static fn(array $b): int => (int) $b['balance'], $result['data'])),
        ];
    }

    public function listBills(HospitalContext $context, array $filters): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $paging = Input::paging($filters);
        $result = $this->bills->search(
            $context->branchFilterFor('billing'),
            [
                'status'       => $filters['status'] ?? '',
                'visit_id'     => $filters['visit_id'] ?? null,
                'patient_id'   => $filters['patient_id'] ?? null,
                'shift_id'     => $filters['shift_id'] ?? null,
                'counter_only' => Input::bool($filters, 'counter_only'),
                'from'         => Input::date($filters, 'from', required: false),
                'to'           => Input::date($filters, 'to', required: false),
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

    public function invoice(HospitalContext $context, string $billId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $assembled = $this->assemble($context, $this->requireBill($context, $billId));
        $settings  = HospitalSettings::load($this->settingsRepository, $context->branchId);

        return $this->documents->invoice($settings, $assembled, $context);
    }

    public function receipt(HospitalContext $context, string $paymentId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $payment = $this->bills->findPayment($paymentId, $context->branchFilterFor('billing'));

        if ($payment === null) {
            throw new ServiceException(
                'That receipt was not found.',
                layer:   'service.hospital.billing',
                context: ['id' => $paymentId],
                code:    404,
            );
        }

        $bill      = $this->requireBill($context, (string) $payment['bill_id']);
        $assembled = $this->assemble($context, $bill);
        $settings  = HospitalSettings::load($this->settingsRepository, $context->branchId);

        // PRN-4: "Reprints are labelled DUPLICATE." The count of prior prints
        // is the decision, so it is read here rather than a flag being kept —
        // a flag would have to be set by whoever printed, and the one thing a
        // thermal printer cannot do is tell us it succeeded.
        $printed = $this->audit->printCount('receipt', $paymentId);

        return $this->documents->receipt($settings, $assembled, $payment, $context, isDuplicate: $printed > 0);
    }

    public function voidBill(HospitalContext $context, string $billId, array $input): void
    {
        $context->assertCan('billing', AccessLevel::All);

        $bill   = $this->requireBill($context, $billId);
        $reason = Input::reason($input);

        if ((int) $bill['paid'] > 0 && !$context->isAdministrative()) {
            // FR-8.5's rule, applied to a bill: voiding something money has
            // already been taken against needs an administrator.
            throw new ServiceException(
                'Money has been paid against this bill. Only an administrator can void it.',
                layer: 'service.hospital.billing',
                code:  403,
            );
        }

        $this->work->write($context, 'Voiding a bill', function ($stamp) use ($billId, $reason): void {
            // The payments go with it. A voided bill whose payments stayed
            // live would keep reporting money in the day's takings for a
            // transaction that no longer exists — and the drawer would be
            // short by exactly that much at the count. The cash itself is
            // handed back at the counter; FR-9.8's reissue is a new bill.
            foreach ($this->bills->paymentsOf($billId) as $payment) {
                $this->bills->voidPayment((string) $payment['id'], $reason, $stamp);
            }

            $this->bills->voidItemsOf($billId, $reason, $stamp);
            $this->bills->voidBill($billId, $reason, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'bill.voided',
            'bill', $billId, ['reason' => $reason, 'total' => $bill['total'], 'paid' => $bill['paid']],
            $context->ip, $this->work->stampedNow(),
        );
    }

    public function writeOff(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::All);

        $bill    = $this->requireBill($context, $billId);
        $balance = (int) $bill['balance'];

        if ($balance <= 0) {
            throw Input::refuse('bill_id', 'There is nothing outstanding on that bill.');
        }

        $reason = Input::reason($input);

        if ($this->approvals === null) {
            throw new ServiceException(
                'Writing a debt off needs an approval, and the approvals desk is not available.',
                layer: 'service.hospital.billing',
                code:  403,
            );
        }

        // FIRST. Consuming throws when nobody approved it, when the approval
        // expired and when it was already spent — the three ways an
        // unauthorised write-off reaches this point.
        $approval = $this->approvals->consume($context, ApprovalAction::WriteOffBill, $billId);

        $this->work->write($context, 'Writing off a debt', function ($stamp) use (
            $context, $billId, $balance, $reason
        ): void {
            // Recorded as a PAYMENT with its own method, exactly as an
            // insurer's share is: the balance clears through the one piece of
            // arithmetic every receipt depends on, and `cashReceived()`
            // filters on `method = 'cash'`, so no drawer is asked to account
            // for money nobody handed over.
            $this->bills->insertPayment([
                'id'           => Uuid::v4()->value,
                'receipt_no'   => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'receipt', $stamp->at,
                ),
                'bill_id'      => $billId,
                'amount'       => $balance,
                'method'       => 'write_off',
                'tendered'     => null,
                'change_given' => null,
                'shift_id'     => null,
                'received_by'  => $context->userId === '' ? null : $context->userId,
                'paid_at'      => $stamp->at,
                'note'         => mb_substr($reason, 0, 255),
            ], $stamp);

            $this->bills->recalculate($billId);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'bill.written_off',
            'bill', $billId,
            [
                'amount'      => $balance,
                'reason'      => $reason,
                // Who ALLOWED it, on the act itself. An audit line that records
                // only who typed it cannot answer the question anybody asks.
                'approval_no' => (string) ($approval['request_no'] ?? ''),
                'approved_by' => (string) ($approval['decided_by_name'] ?? ''),
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return [
            'bill'       => $this->bills->find($billId, $context->branchFilterFor('billing')) ?? [],
            'writtenOff' => $balance,
        ];
    }

    public function gatePass(HospitalContext $context, string $visitId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $branch = $context->branchFilterFor('billing');
        $visit  = $this->visits->findWithPatient($visitId, $branch);

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        return $this->documents->gatePass(
            HospitalSettings::load($this->settingsRepository, $context->branchId),
            $visit,
            $this->bills->findForVisit($visitId, $branch),
            $context->fullName,
            $this->work->stampedNow(),
        );
    }

    public function voidPayment(HospitalContext $context, string $paymentId, array $input): void
    {
        $context->assertCan('billing', AccessLevel::All);

        $payment = $this->bills->findPayment($paymentId, $context->branchFilterFor('billing'));

        if ($payment === null) {
            throw new ServiceException('That payment was not found.', layer: 'service.hospital.billing', code: 404);
        }

        $reason = Input::reason($input);

        if (!$context->isAdministrative()) {
            throw new ServiceException(
                'Only an administrator can void a payment.',
                layer: 'service.hospital.billing',
                code:  403,
            );
        }

        $this->work->write($context, 'Voiding a payment', function ($stamp) use ($paymentId, $payment, $reason): void {
            $this->bills->voidPayment($paymentId, $reason, $stamp);
            // The bill's paid and balance follow from the live payments, so
            // recalculating is all it takes — no figure is adjusted by hand.
            $this->bills->recalculate((string) $payment['bill_id']);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'payment.voided',
            'payment', $paymentId,
            ['reason' => $reason, 'amount' => $payment['amount'], 'receipt_no' => $payment['receipt_no']],
            $context->ip, $this->work->stampedNow(),
        );
    }

    public function closeVisit(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::All);

        $visit = $this->requireVisit($context, $visitId);
        $bill  = $this->bills->findForVisit($visitId, $context->branchFilterFor('billing'));

        $balance = $bill === null ? 0 : (int) $bill['balance'];

        // 4.1 step 8: closed "when everything is paid (OR the balance is moved
        // to debt)". Moving it to debt is a decision somebody makes, so it is
        // said explicitly rather than inferred — closing a visit with money
        // outstanding and no acknowledgement is how a debt stops being chased.
        if ($balance > 0 && !Input::bool($input, 'move_balance_to_debt')) {
            throw new ServiceException(
                sprintf(
                    '%s is still owed. Take the payment, or confirm the balance is being moved to the patient\'s debt.',
                    Money::of($balance)->format(),
                ),
                layer:   'service.hospital.billing',
                context: ['balance' => $balance],
                code:    409,
            );
        }

        $this->work->write($context, 'Closing a visit', function ($stamp) use ($context, $visitId, $visit, $bill): void {
            $this->visits->update($visitId, [
                'status'        => VisitStatus::Closed->value,
                'discharged_at' => $stamp->at,
            ], $stamp);

            $this->visits->logStatus([
                'id'          => Uuid::v4()->value,
                'visit_id'    => $visitId,
                'from_status' => (string) $visit['status'],
                'status'      => VisitStatus::Closed->value,
                'changed_by'  => $context->userId,
                'changed_at'  => $stamp->at,
                'note'        => 'Visit closed',
                'is_manual'   => 0,
            ], $stamp);

            if ($bill !== null) {
                $this->bills->update((string) $bill['id'], ['closed_at' => $stamp->at], $stamp);
            }
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'visit.closed',
            'visit', $visitId, ['balance_to_debt' => $balance],
            $context->ip, $this->work->stampedNow(),
        );

        return [
            'visit' => $this->requireVisit($context, $visitId),
            'bill'  => $bill === null ? null : $this->bills->find((string) $bill['id'], $context->branchFilterFor('billing')),
        ];
    }

    /**
     * Raise the bill for a visit. Called from inside a transaction that already
     * holds a revision.
     */
    private function raiseFor(HospitalContext $context, WriteStamp $stamp, string $visitId): string
    {
        $visit = $this->visits->findWithPatient($visitId, $context->branchFilterFor('billing'));

        if ($visit === null) {
            throw new ServiceException('That visit was not found.', layer: 'service.hospital.billing', code: 404);
        }

        $id = Uuid::v4()->value;

        $this->bills->insert([
            'id'              => $id,
            'bill_no'         => $this->sequences->nextNumber(
                (string) $context->branchId,
                $context->branchCode,
                'bill',
                $stamp->at,
            ),
            'visit_id'        => $visitId,
            'patient_id'      => (string) $visit['patient_id'],
            // Snapshotted for the receipt: a patient whose name is corrected
            // next week must not change what last week's receipt says.
            'patient_name'    => (string) $visit['patient_name'],
            'total'           => 0,
            'paid'            => 0,
            'balance'         => 0,
            'status'          => 'open',
            'is_counter_sale' => 0,
            'shift_id'        => $context->shiftId,
            'closed_at'       => null,
        ], $stamp);

        return $id;
    }

    /**
     * @param  array<string, mixed> $bill
     * @return array{bill: array<string, mixed>, items: list<array<string, mixed>>, payments: list<array<string, mixed>>, byCategory: array<string, int>}
     */
    private function assemble(HospitalContext $context, array $bill): array
    {
        $billId = (string) $bill['id'];

        // A voided bill shows what it WAS for; a live one shows what is
        // actually charged. Reading the cancelled lines back into a live bill
        // would double every total on it.
        $voided   = ($bill['status'] ?? '') === 'voided';
        $items    = $voided ? $this->bills->allItemsOf($billId) : $this->bills->itemsOf($billId);
        $payments = $this->bills->paymentsOf($billId);

        return [
            'bill'     => $bill,
            'visit'    => $bill['visit_id'] === null
                ? null
                : $this->visits->findWithPatient((string) $bill['visit_id'], $context->branchFilterFor('billing')),
            'items'    => $items,
            'payments' => $payments,
            // The same apportionment the daily sales summary uses (8.2), so the
            // cashier's screen and the day's report cannot disagree about which
            // category a part payment landed in.
            'byCategory' => BillMath::splitByCategory($items, BillMath::paid($payments)),
        ];
    }

    /** @return array<string, mixed> */
    private function requireBill(HospitalContext $context, string $billId): array
    {
        $bill = $this->bills->find($billId, $context->branchFilterFor('billing'));

        if ($bill === null) {
            throw new ServiceException(
                'That bill was not found.',
                layer:   'service.hospital.billing',
                context: ['id' => $billId],
                code:    404,
            );
        }

        return $bill;
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $visitId): array
    {
        $visit = $this->visits->findWithPatient($visitId, $context->branchFilterFor('billing'));

        if ($visit === null) {
            throw new ServiceException(
                'That visit was not found.',
                layer:   'service.hospital.billing',
                context: ['id' => $visitId],
                code:    404,
            );
        }

        return $visit;
    }
}
