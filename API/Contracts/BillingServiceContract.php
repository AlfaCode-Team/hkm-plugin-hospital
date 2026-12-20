<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Services\ChargeLine;

/**
 * SRS 5.9 — the bill, the cash, the receipt and the debt.
 *
 * ONE BILL PER VISIT (FR-9.1), raised on the first charge and added to as the
 * patient moves through the building. For an inpatient it stays open until
 * discharge (4.3).
 */
interface BillingServiceContract
{
    /**
     * The visit's bill with its lines and payments — the cashier's one screen
     * (FR-9.1).
     *
     * @return array{bill: array<string, mixed>, items: list<array<string, mixed>>, payments: list<array<string, mixed>>, byCategory: array<string, int>}
     */
    public function forVisit(HospitalContext $context, string $visitId): array;

    /** @return array{bill: array<string, mixed>, items: list<array<string, mixed>>, payments: list<array<string, mixed>>, byCategory: array<string, int>} */
    public function show(HospitalContext $context, string $billId): array;

    /**
     * Put charges on a visit's bill, raising the bill if it has none yet.
     *
     * Called by the lab, procedure and prescribing paths rather than by a
     * screen, which is why it takes a stamp: the charge must land inside the
     * SAME transaction and under the SAME revision as the order that caused it.
     * A test ordered without its charge, or charged without its order, is a
     * discrepancy nothing would ever detect.
     *
     * Idempotent per `ChargeLine::$sourceId`: a line whose source is already on
     * the bill is skipped.
     *
     * @param  list<ChargeLine> $lines
     * @return string the bill id
     */
    public function charge(HospitalContext $context, WriteStamp $stamp, string $visitId, array $lines): string;

    /**
     * Take back the charge(s) one thing caused, because the thing is not
     * happening — an imaging study cancelled, a theatre case taken off the
     * list, a test the laboratory could not run.
     *
     * THE COUNTERPART TO {@see charge()}, AND IT WAS MISSING. Every ordering
     * department charges at the moment the order is raised, which is correct:
     * the charge and the order must land in one transaction or they can
     * disagree. But a charge raised at order time and never withdrawable means
     * a cancelled order leaves the patient billed for work nobody did, so a
     * department either refuses to let anybody cancel — which is what the
     * imaging module had to do before this existed — or it cancels and leaves
     * a wrong bill. Both are worse than this method.
     *
     * Keyed on the SAME `sourceId` that `charge()` is idempotent on, so a
     * department withdraws what it raised without knowing anything about bills.
     *
     * TAKES A STAMP, AND ASSERTS NOTHING, exactly as `charge()` does: it is
     * called from inside another service's transaction, and that service has
     * already put the caller through its own `hms.can` gate. Checking `billing`
     * here as well would mean a radiographer could raise a charge and then not
     * take it back.
     *
     * REFUSES ONCE THE MONEY HAS ARRIVED. Withdrawing a line the patient has
     * already paid for would leave the bill paid beyond its total, which this
     * schema records as `cleared` with the overpayment invisible — a refund
     * owed and nothing saying so. That case is a refund, and a refund is
     * {@see voidPayment()} or {@see writeOff()}, both of which are an
     * administrator's with a reason recorded. See the implementation for how
     * "already paid" is decided.
     *
     * @return int how many lines were withdrawn; 0 when nothing was charged,
     *             which is the ordinary case and not a fault
     */
    public function withdrawCharge(
        HospitalContext $context,
        WriteStamp $stamp,
        string $visitId,
        string $sourceId,
        string $reason,
    ): int;

    /**
     * FR-9.2 and FR-9.3: take cash and print a receipt. Also FR-9.6's "clear a
     * bill" — a later payment against a debt is this same call.
     *
     * @param  array<string, mixed> $input  amount, tendered, note
     * @return array{payment: array<string, mixed>, bill: array<string, mixed>, change: int, receipt: array<string, mixed>}
     */
    public function pay(HospitalContext $context, string $billId, array $input): array;

    /**
     * FR-9.5: the debtors list, with the ageing 8.2 asks for.
     *
     * @param  array<string, mixed> $filters  page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, owed: int}
     */
    public function debtors(HospitalContext $context, array $filters): array;

    /**
     * FR-9.4: the invoice, before payment.
     *
     * @return array<string, mixed> a printable document
     */
    public function invoice(HospitalContext $context, string $billId): array;

    /**
     * Record that a document actually reached a printer (PRN-4).
     *
     * SEPARATE from {@see invoice()} and {@see receipt()}, which merely BUILD a
     * document and are called to show one on screen too — `pay()` returns a
     * receipt with every payment. Logging a print when a document is built
     * would stamp the first real copy DUPLICATE and make the label meaningless.
     *
     * `document` is a closed set: receipt, invoice, prescription,
     * shift_summary. A lab result logs its own on release.
     *
     * @param  array<string, mixed> $input  document, document_id, printer
     * @return array{document: string, documentId: string, isDuplicate: bool}
     */
    public function recordPrint(HospitalContext $context, array $input): array;

    /**
     * FR-9.3 and FR-9.7: a receipt, and a reprint marked DUPLICATE.
     *
     * @return array<string, mixed> a printable document
     */
    public function receipt(HospitalContext $context, string $paymentId): array;

    /**
     * FR-9.8: "Must not allow editing a paid receipt. Corrections are made by
     * voiding with a reason and issuing a new one."
     *
     * @param array<string, mixed> $input  reason
     */
    public function voidBill(HospitalContext $context, string $billId, array $input): void;

    /** Void one payment — a miskeyed amount, before the patient has left. */
    public function voidPayment(HospitalContext $context, string $paymentId, array $input): void;

    /**
     * Write a debt off.
     *
     * NOT the same as voiding the bill. A void says the charge never should
     * have existed; a write-off says it was right and will not be collected.
     * The first erases the revenue, the second records a loss — and a hospital
     * that cannot tell them apart cannot say how much it is giving away.
     *
     * Requires a CONSUMED approval ({@see ApprovalServiceContract}). Only the
     * owner may approve one, and never their own.
     *
     * @param  array<string, mixed> $input  reason
     * @return array{bill: array<string, mixed>, writtenOff: int}
     */
    public function writeOff(HospitalContext $context, string $billId, array $input): array;

    /**
     * Let the lab, the pharmacy and the ward work on a bill that is still owed.
     *
     * NOT a write-off and not a payment: the total, the payments and the
     * balance are untouched, and the patient still owes what they owed. What
     * changes is whether the WORK may go ahead — see
     * {@see \Plugins\Hospital\Domain\Services\ReleaseGate}, which is the one
     * rule the pharmacy, the laboratory and both queues ask.
     *
     * Gated on `admin`, not on `billing`: a cashier holds `A` on billing, and a
     * release the person at the window can grant herself is not an
     * administrator approving anything.
     *
     * The reason is required and kept beside the name and the instant, because
     * this is the kind of decision somebody is asked about afterwards.
     *
     * Refuses a settled bill, a voided one, and one already released.
     *
     * @param  array<string, mixed> $input  reason
     * @return array<string, mixed> the bill, as {@see show()} returns it
     */
    public function release(HospitalContext $context, string $billId, array $input): array;

    /**
     * The slip a patient hands the guard on the way out.
     *
     * Carries ONE fact — whether anything is still owed — and deliberately no
     * clinical detail, because it is read by somebody with no business
     * knowing why the patient came.
     *
     * @return array<string, mixed> a printable document
     */
    public function gatePass(HospitalContext $context, string $visitId): array;

    /**
     * 4.1 step 8: "The visit is closed when everything is paid (or the balance
     * is moved to debt) and the patient is discharged."
     *
     * @return array{visit: array<string, mixed>, bill: ?array<string, mixed>}
     */
    public function closeVisit(HospitalContext $context, string $visitId, array $input): array;

    /**
     * `q` matches the bill number, the patient's name as the bill snapshotted
     * it, or the visit number — what a cashier has in hand. The two id
     * filters want uuids and are for a screen that already holds one.
     *
     * @param  array<string, mixed> $filters  q, status, from, to, visit_id, patient_id, counter_only
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function listBills(HospitalContext $context, array $filters): array;
}
