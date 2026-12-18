<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Printing;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Domain\Services\CashReconciliation;
use Plugins\Hospital\Domain\Services\ReferenceRange;
use Plugins\Hospital\Domain\ValueObjects\Money;

/**
 * The five printable documents of PRN-3: receipt, invoice, lab result sheet,
 * prescription slip and the shift closing summary.
 *
 * Each is returned in THREE forms at once:
 *
 *   `lines`  the structured content, for a client that wants to lay it out
 *            itself or render it to PDF (PRN-5's fallback);
 *   `text`   the same thing as plain 48-column text, for a screen preview;
 *   `escpos` base64 ESC/POS bytes the till pushes straight at the printer
 *            with no print dialog (PRN-1).
 *
 * All three are produced from one pass, so a reprint can never differ from
 * what first came out of the printer.
 *
 * THE SERVER RENDERS, THE CLIENT PRINTS. The printer is attached to the
 * cashier's PC (PRN-6) and the branch server may be in another room; building
 * the bytes here means the layout is one thing to get right rather than one per
 * till, and a receipt reprinted in March looks exactly like the one issued in
 * January.
 */
final readonly class DocumentBuilder
{
    /**
     * PRN-2's receipt: "hospital name and logo, address and phone, receipt
     * number, date and time, patient name and number (if any), item lines with
     * quantity and amount, total, amount paid, balance, cashier name, and a
     * footer message."
     *
     * @param  array{bill: array<string, mixed>, items: list<array<string, mixed>>, payments: list<array<string, mixed>>, visit?: ?array<string, mixed>} $assembled
     * @param  array<string, mixed> $payment
     * @return array<string, mixed>
     */
    public function receipt(
        HospitalSettings $settings,
        array $assembled,
        array $payment,
        HospitalContext $context,
        bool $isDuplicate = false,
    ): array {
        $bill  = $assembled['bill'];
        $items = $assembled['items'];

        $printer = EscPos::begin();

        $this->header($printer, $settings);

        if ($isDuplicate) {
            // FR-9.7: "Must reprint any receipt, marked 'DUPLICATE'." Big and
            // at the top, because the whole purpose is that nobody mistakes it
            // for a second payment.
            $printer->align('center')->big(true)->line('DUPLICATE')->big(false)->align('left')->feed();
        }

        $printer->pair('Receipt', (string) $payment['receipt_no']);
        $printer->pair('Date', $this->readable((string) $payment['paid_at']));

        if (($bill['patient_name'] ?? null) !== null) {
            $printer->pair('Patient', (string) $bill['patient_name']);
        }

        if (($assembled['visit']['patient_no'] ?? null) !== null) {
            $printer->pair('Patient no.', (string) $assembled['visit']['patient_no']);
        }

        $printer->pair('Bill', (string) $bill['bill_no']);
        $printer->rule();

        foreach ($items as $item) {
            $printer->item(
                (string) $item['description'],
                (int) $item['quantity'],
                Money::of((int) $item['line_total'])->format(),
            );
        }

        $printer->rule();
        $printer->bold(true)->pair('TOTAL', Money::of((int) $bill['total'])->format())->bold(false);
        $printer->pair('Paid now', Money::of((int) $payment['amount'])->format());

        if (($payment['tendered'] ?? null) !== null) {
            $printer->pair('Cash', Money::of((int) $payment['tendered'])->format());
            $printer->pair('Change', Money::of((int) ($payment['change_given'] ?? 0))->format());
        }

        $printer->pair('Paid to date', Money::of((int) $bill['paid'])->format());

        // The balance is printed whether or not there is one. A receipt that
        // simply omits it when zero makes a patient wonder; a receipt that says
        // "Balance UGX 0" ends the conversation.
        $printer->bold(true)->pair('BALANCE', Money::of((int) $bill['balance'])->format())->bold(false);

        $printer->rule();
        $printer->pair('Served by', $context->fullName);
        $printer->feed();
        $printer->align('center')->line($settings->receiptFooter())->align('left');
        $printer->cut();

        return $this->render('receipt', (string) $payment['id'], $printer, $isDuplicate, [
            'receiptNo' => (string) $payment['receipt_no'],
            'billNo'    => (string) $bill['bill_no'],
            'paidAt'    => (string) $payment['paid_at'],
            'amount'    => (int) $payment['amount'],
            'total'     => (int) $bill['total'],
            'balance'   => (int) $bill['balance'],
            'cashier'   => $context->fullName,
        ]);
    }

    /**
     * FR-9.4: "Must print an invoice (A4 or thermal) of the bill before payment
     * when requested."
     *
     * The difference from a receipt is not cosmetic: an invoice says what is
     * OWED and carries no receipt number, because nothing has been paid. A
     * document that looked like a receipt but recorded no payment would be a
     * patient holding proof of a payment they never made.
     *
     * @param  array{bill: array<string, mixed>, items: list<array<string, mixed>>, payments: list<array<string, mixed>>, visit?: ?array<string, mixed>} $assembled
     * @return array<string, mixed>
     */
    public function invoice(
        HospitalSettings $settings,
        array $assembled,
        HospitalContext $context,
        bool $isDuplicate = false,
    ): array {
        $bill  = $assembled['bill'];
        $items = $assembled['items'];

        $printer = EscPos::begin();
        $this->header($printer, $settings);

        if ($isDuplicate) {
            // PRN-4 applies here too, and for a sharper reason than on a
            // receipt: two copies of one invoice in a payer's hands is two
            // claims unless one of them says it is a copy.
            $printer->align('center')->big(true)->line('DUPLICATE')->big(false)->align('left')->feed();
        }

        $printer->align('center')->bold(true)->line('INVOICE')->bold(false)->align('left')->feed();
        $printer->pair('Bill', (string) $bill['bill_no']);
        $printer->pair('Date', $this->readable((string) $bill['created_at']));

        if (($bill['patient_name'] ?? null) !== null) {
            $printer->pair('Patient', (string) $bill['patient_name']);
        }

        $printer->rule();

        foreach ($items as $item) {
            $printer->item(
                (string) $item['description'],
                (int) $item['quantity'],
                Money::of((int) $item['line_total'])->format(),
            );
        }

        $printer->rule();
        $printer->bold(true)->pair('TOTAL', Money::of((int) $bill['total'])->format())->bold(false);
        $printer->pair('Already paid', Money::of((int) $bill['paid'])->format());
        $printer->bold(true)->pair('DUE', Money::of((int) $bill['balance'])->format())->bold(false);
        $printer->feed();
        $printer->align('center')->line('This is not a receipt.')->align('left');
        $printer->cut();

        return $this->render('invoice', (string) $bill['id'], $printer, $isDuplicate, [
            'billNo'  => (string) $bill['bill_no'],
            'total'   => (int) $bill['total'],
            'paid'    => (int) $bill['paid'],
            'balance' => (int) $bill['balance'],
            'issuedBy' => $context->fullName,
        ]);
    }

    /**
     * FR-4.5: "a lab result sheet (A4 or thermal) with hospital name, patient,
     * test, result, range, date and technician."
     *
     * Every field on that list appears, and the abnormal ones are marked. A
     * result sheet with no range beside the value is a number the patient
     * cannot read and the next clinician has to look up.
     *
     * @param  array<string, mixed>        $order
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    public function labResults(HospitalSettings $settings, array $order, array $results, string $technician): array
    {
        $printer = EscPos::begin();
        $this->header($printer, $settings);

        $printer->align('center')->bold(true)->line('LABORATORY RESULT')->bold(false)->align('left')->feed();
        $printer->pair('Patient', (string) ($order['patient_name'] ?? ''));
        $printer->pair('Patient no.', (string) ($order['patient_no'] ?? ''));
        $printer->pair('Test', (string) $order['test_name']);
        $printer->pair('Ordered', $this->readable((string) $order['ordered_at']));
        $printer->pair('Completed', $this->readable((string) ($order['completed_at'] ?? '')));
        $printer->rule();

        foreach ($results as $result) {
            $value = trim((string) ($result['value'] ?? ''));
            $unit  = trim((string) ($result['unit'] ?? ''));
            $range = ReferenceRange::describe($result);

            $printer->pair(
                (string) $result['field_name'],
                trim($value . ' ' . $unit) . (($result['is_abnormal'] ?? false) ? ' *' : ''),
            );

            if ($range !== null) {
                $printer->line('    normal: ' . $range . ($unit === '' ? '' : ' ' . $unit));
            }
        }

        $printer->rule();

        if ($this->anyAbnormal($results)) {
            $printer->line('* outside the normal range');
        }

        $printer->pair('Technician', $technician);
        $printer->feed();
        $printer->align('center')->line($settings->receiptFooter())->align('left');
        $printer->cut();

        return $this->render('lab_result', (string) $order['id'], $printer, false, [
            'test'       => (string) $order['test_name'],
            'patient'    => (string) ($order['patient_name'] ?? ''),
            'technician' => $technician,
            'abnormal'   => $this->anyAbnormal($results),
        ]);
    }

    /**
     * PRN-3's prescription slip — what the patient carries to the pharmacy.
     *
     * @param  array<string, mixed>       $prescription
     * @param  list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public function prescription(HospitalSettings $settings, array $prescription, array $items, string $doctor): array
    {
        $printer = EscPos::begin();
        $this->header($printer, $settings);

        $printer->align('center')->bold(true)->line('PRESCRIPTION')->bold(false)->align('left')->feed();
        $printer->pair('Patient', (string) ($prescription['patient_name'] ?? ''));
        $printer->pair('Date', $this->readable((string) $prescription['prescribed_at']));
        $printer->pair('Doctor', $doctor);
        $printer->rule();

        foreach ($items as $item) {
            $printer->bold(true)->line((string) $item['medicine_name'])->bold(false);
            $printer->line(sprintf(
                '    %s  %s  for %s   (qty %d)',
                (string) ($item['dose'] ?? '-'),
                (string) ($item['frequency'] ?? '-'),
                (string) ($item['duration'] ?? '-'),
                (int) $item['quantity'],
            ));
        }

        $printer->rule();
        $printer->feed();
        $printer->cut();

        return $this->render('prescription', (string) $prescription['id'], $printer, false, [
            'doctor' => $doctor,
            'items'  => \count($items),
        ]);
    }

    /**
     * The gate pass: what a patient hands the guard on the way out.
     *
     * A ticket, not a receipt. It carries the ONE fact the person at the door
     * needs — whether anything is still owed — and deliberately carries no
     * clinical detail at all, because it is read by somebody with no business
     * knowing why the patient came.
     *
     * @param  array<string, mixed> $visit
     * @param  array<string, mixed>|null $bill
     * @return array<string, mixed>
     */
    public function gatePass(
        HospitalSettings $settings,
        array $visit,
        ?array $bill,
        string $issuedBy,
        string $issuedAt,
    ): array {
        $printer = EscPos::begin();
        $this->header($printer, $settings);

        $printer->align('center')->bold(true)->line('GATE PASS')->bold(false)->align('left')->feed();

        $printer->pair('Patient', (string) ($visit['patient_name'] ?? ''));
        $printer->pair('Patient no', (string) ($visit['patient_no'] ?? ''));
        $printer->pair('Visit', (string) ($visit['visit_no'] ?? ''));
        $printer->pair('Issued', $this->readable($issuedAt));
        $printer->pair('By', $issuedBy);
        $printer->rule();

        $balance = $bill === null ? 0 : (int) ($bill['balance'] ?? 0);

        // The whole reason the slip exists, printed large enough to be read
        // at a gate in the dark.
        $printer->align('center')->bold(true);
        $printer->line($balance <= 0 ? 'CLEARED — MAY LEAVE' : 'BALANCE OUTSTANDING');
        $printer->bold(false);

        if ($balance > 0) {
            $printer->line(Money::of($balance)->format() . ' still to pay');
        }

        $printer->align('left')->feed();
        $printer->cut();

        return $this->render('gate_pass', (string) ($visit['id'] ?? ''), $printer, false, [
            'balance' => $balance,
            'cleared' => $balance <= 0,
        ]);
    }

    /**
     * The claim form a patient signs for their insurer.
     *
     * Printed on the spot because an insurer that receives a claim without a
     * signature returns it, and the patient has gone home by the time anybody
     * notices.
     *
     * @param  array<string, mixed> $claim
     * @param  list<array<string, mixed>> $items  the bill's lines
     * @return array<string, mixed>
     */
    public function claimForm(
        HospitalSettings $settings,
        array $claim,
        array $items,
        string $preparedBy,
    ): array {
        $printer = EscPos::begin();
        $this->header($printer, $settings);

        $printer->align('center')->bold(true)->line('INSURANCE CLAIM')->bold(false)->align('left')->feed();

        $printer->pair('Claim no', (string) ($claim['claim_no'] ?? ''));
        $printer->pair('Payer', (string) ($claim['payer_name'] ?? ''));
        $printer->pair('Member no', (string) ($claim['member_no'] ?? '-'));
        $printer->pair('Patient', (string) ($claim['patient_name'] ?? ''));
        $printer->pair('Patient no', (string) ($claim['patient_no'] ?? ''));
        $printer->pair('Bill', (string) ($claim['bill_no'] ?? ''));
        $printer->rule();

        foreach ($items as $item) {
            $printer->item(
                (string) ($item['description'] ?? ''),
                (int) ($item['quantity'] ?? 1),
                Money::of((int) ($item['line_total'] ?? 0))->format(),
            );
        }

        $printer->rule();
        $printer->pair('Total', Money::of(
            (int) ($claim['claimed_amount'] ?? 0) + (int) ($claim['copay_amount'] ?? 0),
        )->format());
        $printer->pair('Patient pays', Money::of((int) ($claim['copay_amount'] ?? 0))->format());
        $printer->bold(true)
            ->pair('Claimed', Money::of((int) ($claim['claimed_amount'] ?? 0))->format())
            ->bold(false);
        $printer->feed();

        $printer->pair('Prepared by', $preparedBy);
        $printer->feed();

        // The signature block. A claim returned for want of one is a claim
        // paid two months late, or not at all.
        $printer->line('Patient signature: ............................');
        $printer->feed();
        $printer->line('Date: ............................');
        $printer->feed();
        $printer->cut();

        return $this->render('claim_form', (string) ($claim['id'] ?? ''), $printer, false, [
            'claim_no' => (string) ($claim['claim_no'] ?? ''),
            'claimed'  => (int) ($claim['claimed_amount'] ?? 0),
        ]);
    }

    /**
     * PRN-3's shift closing summary — 3.3's "expected cash against counted cash
     * and the difference".
     *
     * @param  array<string, mixed> $shift
     * @param  array{sales: int, cash: int, items: int} $sales
     * @return array<string, mixed>
     */
    public function shiftSummary(
        HospitalSettings $settings,
        array $shift,
        CashReconciliation $cash,
        array $sales,
        string $cashier,
    ): array {
        $printer = EscPos::begin();
        $this->header($printer, $settings);

        $printer->align('center')->bold(true)->line('SHIFT SUMMARY')->bold(false)->align('left')->feed();
        $printer->pair('Cashier', $cashier);
        $printer->pair('Shift', ucfirst((string) $shift['shift_type']));
        $printer->pair('Business date', (string) $shift['business_date']);
        $printer->pair('Opened', $this->readable((string) $shift['opened_at']));
        $printer->pair('Closed', $this->readable((string) ($shift['closed_at'] ?? '')));
        $printer->rule();
        $printer->pair('Payments taken', (string) $sales['sales']);
        $printer->pair('Items sold', (string) $sales['items']);
        $printer->rule();
        $printer->pair('Opening float', Money::of($cash->openingFloat->amount)->format());
        $printer->pair('Cash received', Money::of($cash->received->amount)->format());
        $printer->pair('Paid out', '-' . Money::of($cash->paidOut->amount)->format());
        $printer->bold(true)->pair('EXPECTED', Money::of($cash->expected->amount)->format())->bold(false);

        if ($cash->counted !== null) {
            $printer->pair('Counted', Money::of($cash->counted->amount)->format());

            // Signed, and never rounded away. A surplus is as much a
            // discrepancy as a shortfall, and a float that is quietly wrong
            // every day stays quietly wrong until somebody prints this.
            $difference = (int) $cash->difference;
            $printer->bold(true)->pair(
                $difference === 0 ? 'BALANCED' : ($difference > 0 ? 'OVER BY' : 'SHORT BY'),
                Money::of(abs($difference))->format(),
            )->bold(false);
        }

        $printer->rule();
        $printer->feed(2);
        $printer->line('Cashier signature: ..............................');
        $printer->feed();
        $printer->line('Checked by: .....................................');
        $printer->cut();

        return $this->render('shift_summary', (string) $shift['id'], $printer, false, $cash->toArray() + [
            'cashier' => $cashier,
            'sales'   => $sales,
        ]);
    }

    private function header(EscPos $printer, HospitalSettings $settings): void
    {
        $printer->align('center')->big(true)->bold(true);
        $printer->line($settings->hospitalName());
        $printer->big(false)->bold(false);

        if ($settings->hospitalAddress() !== '') {
            $printer->line($settings->hospitalAddress());
        }

        if ($settings->hospitalPhone() !== '') {
            $printer->line($settings->hospitalPhone());
        }

        $printer->align('left')->rule('=');
    }

    /**
     * @param  array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function render(string $document, string $documentId, EscPos $printer, bool $isDuplicate, array $meta): array
    {
        $text = $printer->text();

        return [
            'document'   => $document,
            'documentId' => $documentId,
            'isDuplicate' => $isDuplicate,
            'width'      => EscPos::WIDTH,
            'meta'       => $meta,
            'text'       => $text,
            'lines'      => explode("\n", $text),
            // base64, because the stream is binary control codes and JSON has
            // no way to carry a 0x1B byte intact.
            'escpos'     => base64_encode($printer->bytes()),
        ];
    }

    /** @param list<array<string, mixed>> $results */
    private function anyAbnormal(array $results): bool
    {
        foreach ($results as $result) {
            if (($result['is_abnormal'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /** UI-6: "Dates shown as DD/MM/YYYY". */
    private function readable(string $timestamp): string
    {
        if (trim($timestamp) === '') {
            return '-';
        }

        try {
            return (new \DateTimeImmutable($timestamp))->format('d/m/Y H:i');
        } catch (\Throwable) {
            return $timestamp;
        }
    }
}
