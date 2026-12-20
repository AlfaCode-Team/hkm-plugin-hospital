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
use Plugins\Hospital\Domain\Services\ReleaseGate;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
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
         * The clinical orders on a visit, READ ONLY, so that settling a bill
         * can tell the lab and the pharmacy the patient has paid. Billing does
         * not write to them: it asks what is waiting and says so.
         */
        private OrderRepository $orders,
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

            // ── THE CLEARANCE HAND-OFF ───────────────────────────────────────
            //
            // "After payment and cashier clearance, automatically notify the
            // laboratory" — and the same for the pharmacy, which already
            // REFUSES to dispense an unsettled prescription
            // ({@see PharmacyService::dispense()}) but had no way of learning
            // that one had just become dispensable.
            //
            // Inside the transaction, after `recalculate()`, because the
            // balance this reads is the one that decides. Read before it and
            // the bill still shows the balance this payment just cleared;
            // after the commit there is no `WriteStamp` to write with, and a
            // notification without a revision never leaves the branch — the
            // defect {@see AuditTrail} exists to document.
            $this->announceClearance(
                $billId,
                $context->branchFilterFor('billing'),
                $stamp,
                HospitalSettings::load($this->settingsRepository, $context->branchId)->depositReleasePercent(),
            );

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
                // FR-9.1's screen is no use if the bill cannot be found: a
                // cashier has a printed bill or a name, not a uuid.
                'q'            => (string) ($filters['q'] ?? ''),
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

        // PRN-4 applies to an invoice exactly as it does to a receipt, and this
        // did not read the count at all — so a reprinted invoice carried no
        // DUPLICATE and two identical copies of one bill could be handed to a
        // payer with nothing to tell them apart. See `receipt()` for why the
        // COUNT decides rather than a stored flag.
        $printed = $this->audit->printCount('invoice', $billId);

        return $this->documents->invoice($settings, $assembled, $context, isDuplicate: $printed > 0);
    }

    /**
     * Record that a document actually reached a printer.
     *
     * ── A VIEW IS NOT A PRINT, AND THAT IS WHY THIS IS SEPARATE ──────────────
     * `receipt()` and `invoice()` BUILD a document, and they are called to show
     * one on screen as well as to print it — `pay()` returns a receipt with
     * every payment, whether or not the till has paper in it. If building a
     * document logged a print, the first real print would come out stamped
     * DUPLICATE and PRN-4's label would mean nothing.
     *
     * So the client says when it has printed, and this is what it says it to.
     * {@see LabService::release()} does not use this: releasing a result IS the
     * print there, one action, and it logs its own.
     *
     * ── IT DOES NOT CHECK THAT THE DOCUMENT EXISTS ─────────────────────────
     * It checks the CALLER may read that kind of document and that the id is a
     * uuid, and writes the line. A print log is a record of what somebody did,
     * not a second opinion about whether they should have — and a stricter
     * version would have to load a bill to log a bill, which turns "I pressed
     * print" into an operation that can fail for reasons about the bill.
     *
     * @param  array<string, mixed> $input  document, document_id, printer
     * @return array{document: string, documentId: string, isDuplicate: bool}
     */
    public function recordPrint(HospitalContext $context, array $input): array
    {
        $context->assertCan('billing', AccessLevel::View);

        // A CLOSED SET, because `document` is the key the count is grouped by:
        // a typo would start a fresh series silently, and every copy of the
        // misspelled document would print as an original.
        $document = Input::oneOf($input, 'document', ['receipt', 'invoice', 'prescription', 'shift_summary']);
        $id       = Input::uuid($input, 'document_id');
        $before   = $this->audit->printCount($document, $id);

        $this->work->write($context, 'Logging a print', function (WriteStamp $stamp) use ($context, $document, $id, $before, $input): void {
            $this->audit->recordPrint([
                'id'           => Uuid::v4()->value,
                'document'     => $document,
                'document_id'  => $id,
                'printer'      => Input::optionalString($input, 'printer', 120),
                'is_duplicate' => $before > 0 ? 1 : 0,
                'printed_by'   => $context->userId,
                'printed_at'   => $stamp->at,
            ], $stamp);
        });

        // WITHOUT THIS the request falls to `AuditFallback`, which records
        // `hms.print.log.unnamed` with "No service recorded an audit line for
        // this request." Measured in the console: a reprint is exactly the
        // event an audit is asked about later ("who ran off a second receipt"),
        // so it names itself rather than arriving as an unnamed write.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'print.recorded',
            $document, $id, ['duplicate' => $before > 0, 'copy' => $before + 1],
            $context->ip, $this->work->stampedNow(),
        );

        // What the NEXT copy will be, which is what a client needs in order to
        // label it without asking again.
        return ['document' => $document, 'documentId' => $id, 'isDuplicate' => true];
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

    /**
     * Let the work go ahead on a bill that is still owed.
     *
     * ── WHY THIS IS AN `admin` ACT AND NOT A `billing` ONE ──────────────────
     * "The lab, pharmacy or nurse should be released once a set deposit is
     * paid, OR WHEN AN ADMINISTRATOR APPROVES IT."
     *
     * Every other write in this service is gated on `billing`, and a cashier
     * holds `A` there — they take the money, so they must. That is exactly why
     * this one is not: a release the cashier at the window can grant herself is
     * not an administrator approving anything, it is the deposit policy with an
     * opt-out. `admin` is held by the owner and the administrator and by nobody
     * else ({@see PermissionMatrix}), which is what the sentence asks for.
     *
     * ── WHAT IT DOES *NOT* DO ──────────────────────────────────────────────
     * It does not move money. The bill keeps its total, its payments and its
     * balance, and the patient still owes exactly what they owed — "the bill
     * stays open with the balance owing and who owes it". {@see writeOff()} is
     * the other thing, and it is deliberately far harder: it needs the
     * approvals desk, and it records a payment that clears the debt.
     *
     * The reason is required and kept. An administrator saying "treat this
     * patient now" is a decision somebody will be asked about — at a month end,
     * or by the patient's family — and the three columns are the answer.
     *
     * @param  array<string, mixed> $input  reason
     * @return array<string, mixed>
     */
    public function release(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $bill = $this->requireBill($context, $billId);

        if ((string) $bill['status'] === 'voided') {
            throw Input::refuse('bill_id', 'That bill was voided. Raise a new one instead.');
        }

        if ((int) $bill['balance'] <= 0) {
            // Not an error worth a stack trace, but worth refusing: releasing a
            // settled bill records an authorisation for a decision nobody had
            // to take, and it would sit in the audit log looking like one.
            throw Input::refuse('bill_id', 'That bill is settled, so there is nothing to release.');
        }

        if (trim((string) ($bill['released_at'] ?? '')) !== '') {
            throw Input::refuse('bill_id', 'That bill has already been released.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Releasing a bill', function (WriteStamp $stamp) use ($context, $billId, $reason): void {
            $this->bills->update($billId, [
                'released_at'    => $stamp->at,
                'released_by'    => $context->userId === '' ? null : $context->userId,
                'release_reason' => mb_substr($reason, 0, 255),
            ], $stamp);

            // The departments that were waiting on the money, told by the one
            // method that knows which of them have work still waiting and how
            // to say why. Inside the transaction and after the update, for the
            // reason the payment hand-off is: a notification written without a
            // revision never leaves the branch.
            $this->announceClearance(
                $billId,
                $context->branchFilterFor('billing'),
                $stamp,
                HospitalSettings::load($this->settingsRepository, $context->branchId)->depositReleasePercent(),
            );
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'bill.released',
            'bill', $billId,
            [
                'balance' => (int) $bill['balance'],
                'reason'  => $reason,
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $billId);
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
    /**
     * Tell the departments waiting on money that the money has arrived.
     *
     * ── IT FIRES ONLY WHEN THE BILL IS ACTUALLY CLEAR ───────────────────────
     * A part payment is not a clearance. The pharmacy's own gate is
     * `balance > 0` — one rule, not two — so announcing a hand-off at 20,000
     * of a 30,000 bill would send an attendant to a prescription that is still
     * refused, which teaches the attendant to ignore the notification.
     *
     * ── AND ONLY FOR WORK STILL WAITING ─────────────────────────────────────
     * A visit whose tests were all reported and whose prescription was
     * dispensed is a patient settling a debt afterwards, not a hand-off. The
     * statuses are what separate the two:
     *
     *      lab orders        `ordered`   sample not taken yet
     *      procedures        `ordered`   not performed yet
     *      prescriptions     `pending`   not dispensed yet
     *
     * ── NEVER THROWS, AND NEVER UN-TAKES A PAYMENT ──────────────────────────
     * It runs inside the payment's transaction, so an exception here WOULD roll
     * the payment back — a cashier whose drawer has the cash and whose system
     * has no record of it. Every read is wrapped: a courtesy must not be able
     * to lose money. `AuditTrail::tell()` already swallows its own writes; this
     * guards the three reads in front of them.
     */
    private function announceClearance(
        string $billId,
        ?string $branchId,
        WriteStamp $stamp,
        int $percent = ReleaseGate::DEFAULT_PERCENT,
    ): void {
        try {
            $bill = $this->bills->find($billId, $branchId);

            // A counter sale has no visit, so there is nothing to hand off: the
            // customer walked away with the medicine at the till.
            if ($bill === null || ($bill['visit_id'] ?? null) === null) {
                return;
            }

            // ── THE SAME RULE THE GATES USE, NOT A SECOND COPY OF IT ───────
            // This asked `balance > 0`, which was right while that was also
            // what the pharmacy asked. Now that a deposit releases the work,
            // a payment that CROSSES the deposit would have released the lab
            // and the pharmacy and told neither — a hand-off nobody hears is
            // the thing this method exists to prevent.
            $decision = ReleaseGate::decide($bill, $percent);

            if (!$decision->allowed) {
                return;
            }

            // What the notification says about the money, in one sentence, so
            // an attendant knows whether a balance is still expected at the
            // window. The three grounds are `ReleaseDecision`'s own words.
            $money = match ($decision->because) {
                'paid'     => 'The bill is settled.',
                'approved' => sprintf(
                    'Released by an administrator with %s still owing.',
                    Money::of((int) $bill['balance'])->format(),
                ),
                default    => sprintf(
                    'The deposit is paid; %s still owing.',
                    Money::of((int) $bill['balance'])->format(),
                ),
            };

            $visitId = (string) $bill['visit_id'];
            $patient = (string) ($bill['patient_name'] ?? '');
            $visit   = $this->visits->find($visitId, $branchId);
            $visitNo = (string) ($visit['visit_no'] ?? '');

            $waiting = static fn(array $rows, string $status): int => \count(
                array_filter($rows, static fn(array $r): bool => (string) ($r['status'] ?? '') === $status),
            );

            $tests = $waiting($this->orders->labOrdersFor($visitId), 'ordered');

            if ($tests > 0) {
                $this->audit->tell(
                    $stamp,
                    role:     Role::Lab->value,
                    kind:     'lab.cleared_for_collection',
                    title:    sprintf('Ready for the lab: %s', $patient),
                    body:     sprintf(
                        '%d test%s on visit %s. %s',
                        $tests,
                        $tests === 1 ? '' : 's',
                        $visitNo,
                        $money,
                    ),
                    entity:   'visit',
                    entityId: $visitId,
                );
            }

            $scripts = $waiting($this->orders->prescriptionsFor($visitId), 'pending');

            if ($scripts > 0) {
                $this->audit->tell(
                    $stamp,
                    role:     Role::Pharmacy->value,
                    kind:     'prescription.cleared_for_dispensing',
                    title:    sprintf('Ready to dispense: %s', $patient),
                    body:     sprintf('Visit %s. %s', $visitNo, $money),
                    entity:   'visit',
                    entityId: $visitId,
                );
            }

            $procedures = $waiting($this->orders->procedureOrdersFor($visitId), 'ordered');

            if ($procedures > 0) {
                // The NURSE, not a "procedures" role — there is none. The
                // matrix gives `nurse` full access to `procedures` and the
                // doctor only `create`, so the person who carries a dressing
                // out is a nurse.
                $this->audit->tell(
                    $stamp,
                    role:     Role::Nurse->value,
                    kind:     'procedure.cleared_to_perform',
                    title:    sprintf('Procedure can go ahead: %s', $patient),
                    body:     sprintf(
                        '%d procedure%s on visit %s. %s',
                        $procedures,
                        $procedures === 1 ? '' : 's',
                        $visitNo,
                        $money,
                    ),
                    entity:   'visit',
                    entityId: $visitId,
                );
            }
        } catch (\Throwable) {
            // See the note above. A hand-off never costs a payment.
        }
    }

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
