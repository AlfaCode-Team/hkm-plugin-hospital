<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\PharmacyServiceContract;
use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\MedicineLabel;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\ReleaseGate;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * SRS 5.8 — the pharmacy counter.
 *
 * A COUNTER SALE IS ONE TRANSACTION, AND THAT IS THE WHOLE DESIGN.
 *
 * Bill, line items, payment, receipt number and five stock movements all land
 * together or none of them do. 7.3 is explicit: "Power cut mid-transaction →
 * Database transactions are atomic. A half-saved sale must never exist." A
 * power cut in a Ugandan hospital is not a thought experiment, and the half it
 * would otherwise leave behind — cash taken with no stock reduced, or stock
 * reduced with no cash recorded — is invisible until a count.
 *
 * DISPENSING IS PER ITEM. FR-8.1 does not say so and a pharmacy does: being out
 * of one of four medicines must not stop the patient receiving the other three.
 */
final readonly class PharmacyService implements PharmacyServiceContract
{
    public function __construct(
        private BillingRepository $bills,
        private CatalogRepository $catalog,
        private StockRepository $stock,
        private StockServiceContract $stockService,
        private OrderRepository $orders,
        private ShiftRepository $shifts,
        private SequenceRepository $sequences,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private DocumentBuilder $documents,
        private UnitOfWork $work,
    ) {
    }

    public function sell(HospitalContext $context, array $input): array
    {
        $context->assertCan('pos', AccessLevel::Create);

        if ($context->branchId === null) {
            throw new ServiceException(
                'This account is not attached to a branch, so a sale cannot be recorded.',
                layer: 'service.hospital.pharmacy',
            );
        }

        // 3.3: cash is handled per shift. A sale with no shift cannot appear on
        // any reconciliation, so the drawer it went into can never be balanced.
        if ($context->shiftId === null) {
            throw new ServiceException(
                'Open your shift before selling. Cash is counted per shift.',
                layer: 'service.hospital.pharmacy',
                code:  409,
            );
        }

        $lines     = $this->priceLines($context, Input::rows($input, 'lines', min: 1, max: 100));
        $total     = array_sum(array_map(static fn(array $l): int => $l['line_total'], $lines));
        $tendered  = Input::money($input, 'tendered', required: false) ?? $total;

        if ($tendered < $total) {
            throw Input::refuse('tendered', sprintf(
                    'The cash handed over (%s) is less than the total (%s).',
                    Money::of($tendered)->format(),
                    Money::of($total)->format(),
                ));
        }

        $customer = Input::optionalString($input, 'customer_name', 200);
        $cartId   = Input::optionalUuid($input, 'cart_id');

        $sale = $this->work->write($context, 'Recording a sale', function (WriteStamp $stamp) use ($context, $lines, $total, $tendered, $customer, $cartId): array {
            $billId = Uuid::v4()->value;

            $this->bills->insert([
                'id'              => $billId,
                'bill_no'         => $this->sequences->nextNumber((string) $context->branchId, $context->branchCode, 'sale', $stamp->at),
                // NULL, and that nullability IS FR-8.1: the customer is not a
                // patient and has no visit.
                'visit_id'        => null,
                'patient_id'      => null,
                'patient_name'    => $customer,
                'total'           => 0,
                'paid'            => 0,
                'balance'         => 0,
                'status'          => 'open',
                'is_counter_sale' => 1,
                'shift_id'        => $context->shiftId,
                'closed_at'       => $stamp->at,
            ], $stamp);

            foreach ($lines as $line) {
                $this->bills->insertItem([
                    'id'          => Uuid::v4()->value,
                    'bill_id'     => $billId,
                    'item_type'   => BillItemType::Medicine->value,
                    'item_id'     => $line['medicine_id'],
                    'source_id'   => null,
                    'description' => $line['description'],
                    'quantity'    => $line['quantity'],
                    'unit_price'  => $line['unit_price'],
                    'line_total'  => $line['line_total'],
                    'unit_cost'   => $line['unit_cost'],
                ], $stamp);
            }

            // FR-7.6's block runs here and throws if the shelf cannot cover
            // the cart — BEFORE any money is recorded, and inside the same
            // transaction, so a refusal leaves nothing behind.
            $this->stockService->take($context, $stamp, $lines, $billId, 'bill');

            $paymentId = Uuid::v4()->value;

            $this->bills->insertPayment([
                'id'           => $paymentId,
                'receipt_no'   => $this->sequences->nextNumber((string) $context->branchId, $context->branchCode, 'receipt', $stamp->at),
                'bill_id'      => $billId,
                'amount'       => $total,
                'method'       => 'cash',
                'tendered'     => $tendered,
                'change_given' => $tendered - $total,
                'shift_id'     => $context->shiftId,
                'received_by'  => $context->userId,
                'paid_at'      => $stamp->at,
                'note'         => null,
            ], $stamp);

            $this->bills->recalculate($billId);

            if ($cartId !== null) {
                $this->shifts->markCartResumed($cartId, $stamp);
            }

            return ['billId' => $billId, 'paymentId' => $paymentId];
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'pos.sale',
            'bill', $sale['billId'], ['total' => $total, 'lines' => \count($lines)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->receiptFor($context, $sale['billId'], $sale['paymentId'], $tendered - $total);
    }

    public function dispense(HospitalContext $context, string $prescriptionId, array $input): array
    {
        $context->assertCan('pos', AccessLevel::All);

        $branch       = $context->branchFilterFor('pos');
        $prescription = $this->orders->findPrescription($prescriptionId, $branch);

        if ($prescription === null) {
            throw new ServiceException('That prescription was not found.', layer: 'service.hospital.pharmacy', code: 404);
        }

        // 4.1 step 7: "After payment the pharmacy attendant sees the paid
        // prescription and dispenses."
        //
        // ── NOT "PAID", RELEASED ──────────────────────────────────────────
        // This was `balance > 0` and nothing else, so a patient who paid
        // 30,000 of a 50,000 bill had paid for nothing: the medicines stayed
        // behind the counter until the last shilling arrived. "The lab,
        // pharmacy or nurse should be released once a set deposit is paid, or
        // when an administrator approves it."
        //
        // {@see ReleaseGate} is the one place that decides, for the same
        // question asked at the laboratory and on both queues. At the default
        // of 100 per cent it refuses exactly what this line refused.
        $bill = $this->bills->findForVisit((string) $prescription['visit_id'], $branch);

        $decision = ReleaseGate::decide(
            $bill,
            HospitalSettings::load($this->settingsRepository, $context->branchId)->depositReleasePercent(),
        );

        if (!$decision->allowed) {
            throw new ServiceException(
                match ($decision->because) {
                    'no_bill' => 'This prescription has not been billed yet. Send the patient to the cashier first.',
                    'voided'  => 'That bill was voided. Raise a new one before dispensing.',
                    // The SHORTFALL, not the balance: what must be paid to get
                    // the medicines out, which on a deposit policy is less than
                    // what the patient will still owe. Telling somebody who may
                    // leave owing 40,000 to pay 40,000 is the mistake this
                    // sentence is written to avoid.
                    // The consultation and the lab tests, which are paid in
                    // full before anything else — named, because "still to pay"
                    // on a part-payable bill reads as the whole balance and
                    // sends the patient away for money they do not owe yet.
                    'pay_first' => sprintf(
                        'The consultation and laboratory charges on this bill have to be paid in '
                        . 'full first — %s still to pay. The medicines go out on a part payment '
                        . 'once they are cleared.',
                        Money::of($decision->shortfall)->format(),
                    ),
                    default   => sprintf(
                        'This prescription is not released yet — %s still to pay. Send the patient to the cashier first.',
                        Money::of($decision->shortfall)->format(),
                    ),
                },
                layer: 'service.hospital.pharmacy',
                code:  402,
            );
        }

        $items   = $this->orders->prescriptionItems($prescriptionId);
        $byId    = [];

        foreach ($items as $item) {
            $byId[(string) $item['id']] = $item;
        }

        // An empty `items` means "all of it" — the common case at the counter,
        // and one less thing for the attendant to tick.
        $requested = \is_array($input['items'] ?? null) && $input['items'] !== []
            ? Input::rows($input, 'items', min: 1, max: 100)
            : array_map(static fn(array $i): array => [
                'item_id'  => (string) $i['id'],
                'quantity' => (int) $i['quantity'] - (int) $i['dispensed_quantity'],
            ], array_filter($items, static fn(array $i): bool => $i['dispensed'] !== true));

        $toDispense = [];

        foreach ($requested as $row) {
            $itemId = Input::uuid($row, 'item_id');

            if (!isset($byId[$itemId])) {
                throw Input::refuse('items', 'One of the lines is not part of this prescription.');
            }

            $item      = $byId[$itemId];
            $remaining = (int) $item['quantity'] - (int) $item['dispensed_quantity'];
            $quantity  = (int) Input::int($row, 'quantity', min: 1, max: max(1, $remaining));

            if ($remaining <= 0) {
                continue;
            }

            $toDispense[] = [
                'item_id'     => $itemId,
                'medicine_id' => (string) $item['medicine_id'],
                'quantity'    => min($quantity, $remaining),
                'unit_cost'   => 0,
                'description' => (string) $item['medicine_name'],
                'already'     => (int) $item['dispensed_quantity'],
                'ordered'     => (int) $item['quantity'],
            ];
        }

        if ($toDispense === []) {
            throw new \DomainException('Everything on this prescription has already been dispensed.');
        }

        $this->work->write($context, 'Dispensing', function (WriteStamp $stamp) use ($context, $prescriptionId, $toDispense, $items): void {
            // FR-7.2: "Must reduce stock automatically on every sale or
            // dispensing." The medicine was already CHARGED at prescribing
            // (4.1 step 6) — this is the shelf, not the till.
            $this->stockService->take($context, $stamp, $toDispense, $prescriptionId, 'prescription');

            foreach ($toDispense as $line) {
                $total = $line['already'] + $line['quantity'];

                $this->orders->updatePrescriptionItem((string) $line['item_id'], [
                    'dispensed_quantity' => $total,
                    'dispensed'          => $total >= $line['ordered'] ? 1 : 0,
                ], $stamp);
            }

            // The prescription is only closed when every line is complete.
            // Part-dispensed, it stays in the pharmacy queue so the patient can
            // come back for the rest.
            $dispensedIds = array_column($toDispense, 'item_id');
            $complete     = true;

            foreach ($items as $item) {
                $id    = (string) $item['id'];
                $index = array_search($id, $dispensedIds, true);

                $given = $index === false
                    ? (int) $item['dispensed_quantity']
                    : $toDispense[$index]['already'] + $toDispense[$index]['quantity'];

                if ($given < (int) $item['quantity']) {
                    $complete = false;
                    break;
                }
            }

            if ($complete) {
                $this->orders->updatePrescription($prescriptionId, [
                    'status'        => 'dispensed',
                    'dispensed_at'  => $stamp->at,
                    'dispensed_by'  => $context->userId,
                ], $stamp);
            }
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'pharmacy.dispensed',
            'prescription', $prescriptionId, ['lines' => \count($toDispense)],
            $context->ip, $this->work->stampedNow(),
        );

        return [
            'prescription' => $this->orders->findPrescription($prescriptionId, $branch),
            'items'        => $this->orders->prescriptionItems($prescriptionId),
        ];
    }

    /**
     * One prescription and its lines.
     *
     * VIEW, not All: this is reading, and the attendant who may see the
     * pharmacy queue may see what is on the prescriptions in it. Dispensing
     * still needs All, and still re-checks the bill — nothing here is a
     * permission to hand medicine over.
     *
     * Branch-filtered the same way the queue is, so a prescription raised at
     * another branch is "not found" rather than a row from somewhere else.
     *
     * The `balance` is sent so a screen can say WHY it may not dispense
     * without asking the biller a second question. It is not a refusal: this
     * endpoint answers for an unpaid prescription too, because seeing that it
     * is unpaid is the point.
     */
    public function showPrescription(HospitalContext $context, string $prescriptionId): array
    {
        $context->assertCan('pos', AccessLevel::View);

        $branch       = $context->branchFilterFor('pos');
        $prescription = $this->orders->findPrescription($prescriptionId, $branch);

        if ($prescription === null) {
            throw new ServiceException('That prescription was not found.', layer: 'service.hospital.pharmacy', code: 404);
        }

        $bill    = $this->bills->findForVisit((string) $prescription['visit_id'], $branch);
        $balance = $bill === null ? null : (int) $bill['balance'];

        $decision = ReleaseGate::decide(
            $bill,
            HospitalSettings::load($this->settingsRepository, $context->branchId)->depositReleasePercent(),
        );

        return [
            'prescription' => $prescription,
            'items'        => $this->orders->prescriptionItems($prescriptionId),
            // `paid` is kept to the letter: the bill is SETTLED. It is not the
            // same question as "may this be dispensed" any more, and a field
            // that quietly changed meaning would be worse than a new one.
            'paid'         => $balance !== null && $balance <= 0,
            'balance'      => $balance,
            // Whether `dispense()` will accept, and what would make it accept.
            // Sent so the screen can say so BEFORE somebody counts out tablets
            // and then meets a 402.
            'released'     => $decision->allowed,
            'releasedBy'   => $decision->because,
            'shortfall'    => $decision->shortfall,
        ];
    }

    public function queue(HospitalContext $context): array
    {
        $context->assertCan('pos', AccessLevel::View);

        $percent = HospitalSettings::load($this->settingsRepository, $context->branchId)
            ->depositReleasePercent();

        // The same one word the lab queue carries, for the same reason: the
        // clearance notification is a moment and a queue is a screen. See
        // `LabService::queue()`.
        return array_map(static function (array $row) use ($percent): array {
            $bill = $row['bill_id'] === null ? null : [
                'status'      => $row['bill_status'] ?? '',
                'total'       => $row['bill_total'] ?? 0,
                'paid'        => $row['bill_paid'] ?? 0,
                'balance'     => $row['balance'] ?? 0,
                'released_at' => $row['bill_released_at'] ?? null,
                // The gated charges. Omitting it does not fail loudly —
                // the gate reads an absent key as "nothing must be paid
                // in full" and releases on any payment at all.
                'pay_first'   => $row['bill_pay_first'] ?? 0,
            ];

            $decision = ReleaseGate::decide($bill, $percent);

            $row['feeState'] = match (true) {
                $bill === null                => 'unknown',
                $decision->because === 'paid' => 'paid',
                $decision->allowed            => $decision->because,
                default                       => 'unpaid',
            };

            $row['feeShortfall'] = $decision->shortfall;

            unset($row['bill_total'], $row['bill_paid'], $row['bill_released_at']);

            return $row;
        }, $this->orders->pharmacyQueue($context->branchFilterFor('pos')));
    }

    public function searchMedicines(HospitalContext $context, array $filters): array
    {
        $context->assertCan('pos', AccessLevel::View);

        $branch = $context->branchFilterFor('stock');

        $result = $this->catalog->search(
            CatalogKind::Medicine,
            $branch,
            ['q' => (string) ($filters['q'] ?? ''), 'active_only' => true],
            // Bounded: FR-8.2 runs this on every keystroke, and UI-4 gives the
            // screen two seconds on a dual-core PC.
            25,
            0,
        );

        $ids    = array_map(static fn(array $m): string => (string) $m['id'], $result['data']);
        $onHand = $this->stock->onHandFor($ids, $branch);

        return array_map(static function (array $medicine) use ($onHand): array {
            $medicine['onHand'] = $onHand[(string) $medicine['id']] ?? 0;
            $medicine['isLow']  = (int) $medicine['reorder_level'] > 0
                && $medicine['onHand'] <= (int) $medicine['reorder_level'];

            return $medicine;
        }, $result['data']);
    }

    public function voidSale(HospitalContext $context, string $billId, array $input): void
    {
        $context->assertCan('pos', AccessLevel::All);

        $bill = $this->bills->find($billId, $context->branchFilterFor('pos'));

        if ($bill === null) {
            throw new ServiceException('That sale was not found.', layer: 'service.hospital.pharmacy', code: 404);
        }

        if ($bill['status'] === 'voided') {
            throw new \DomainException('That sale is already voided.');
        }

        $reason   = Input::reason($input);
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        // FR-8.5: "only with a reason and an admin approval".
        if ($settings->requireAdminForVoid() && !$context->isAdministrative()) {
            throw new ServiceException(
                'Voiding a sale needs an administrator.',
                layer: 'service.hospital.pharmacy',
                code:  403,
            );
        }

        $items = $this->bills->itemsOf($billId);

        $this->work->write($context, 'Voiding a sale', function (WriteStamp $stamp) use ($context, $billId, $items, $reason): void {
            $restore = [];

            foreach ($items as $item) {
                if ((string) $item['item_type'] !== BillItemType::Medicine->value || $item['item_id'] === null) {
                    continue;
                }

                $restore[] = [
                    'medicine_id' => (string) $item['item_id'],
                    'quantity'    => (int) $item['quantity'],
                    'unit_cost'   => (int) $item['unit_cost'],
                ];
            }

            // FR-8.5: "stock is restored on void." As a movement of its own,
            // never by deleting the sale's movement — the log is what the
            // branch syncs (SYNC-8) and what an auditor reads.
            $this->stockService->restore($context, $stamp, $restore, $billId, 'bill', $reason);

            foreach ($this->bills->paymentsOf($billId) as $payment) {
                $this->bills->voidPayment((string) $payment['id'], $reason, $stamp);
            }

            $this->bills->voidItemsOf($billId, $reason, $stamp);
            $this->bills->voidBill($billId, $reason, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'pos.sale_voided',
            'bill', $billId, ['reason' => $reason, 'total' => $bill['total']],
            $context->ip, $this->work->stampedNow(),
        );
    }

    public function holdCart(HospitalContext $context, array $input): array
    {
        $context->assertCan('pos', AccessLevel::Create);

        $lines = $this->priceLines($context, Input::rows($input, 'lines', min: 1, max: 100));
        $total = array_sum(array_map(static fn(array $l): int => $l['line_total'], $lines));

        $cartId = $this->work->write($context, 'Holding a cart', function (WriteStamp $stamp) use ($context, $lines, $total, $input): string {
            $id = Uuid::v4()->value;

            $this->shifts->holdCart([
                'id'          => $id,
                'label'       => Input::optionalString($input, 'label', 120),
                'held_by'     => $context->userId,
                'shift_id'    => $context->shiftId,
                'lines'       => json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'total'       => $total,
                'held_at'     => $stamp->at,
                'resumed_at'  => null,
            ], $stamp);

            return $id;
        });

        // Nothing is sold and no stock has moved. A held cart is a note to
        // self, which is why the lines are a JSON document rather than rows.
        return $this->shifts->findCart($cartId, $context->branchFilterFor('pos')) ?? [];
    }

    public function heldCarts(HospitalContext $context): array
    {
        $context->assertCan('pos', AccessLevel::View);

        return $this->shifts->heldCarts($context->branchFilterFor('pos'), $context->userId);
    }

    public function resumeCart(HospitalContext $context, string $cartId): array
    {
        $context->assertCan('pos', AccessLevel::Create);

        $cart = $this->shifts->findCart($cartId, $context->branchFilterFor('pos'));

        if ($cart === null || $cart['resumed_at'] !== null) {
            throw new ServiceException(
                'That held cart is no longer available.',
                layer: 'service.hospital.pharmacy',
                code:  404,
            );
        }

        // Re-priced on resume, not replayed at the price it was held at: a cart
        // held before an afternoon price change must charge the afternoon's
        // price, and the attendant sees the new total before taking the money.
        $lines = $this->priceLines($context, array_map(static fn(array $l): array => [
            'medicine_id' => $l['medicine_id'],
            'quantity'    => $l['quantity'],
        ], $cart['lines']));

        return [
            'cart'  => $cart,
            'lines' => $lines,
            'total' => array_sum(array_map(static fn(array $l): int => $l['line_total'], $lines)),
        ];
    }

    public function discardCart(HospitalContext $context, string $cartId, array $input): void
    {
        $context->assertCan('pos', AccessLevel::Create);

        $reason = Input::optionalString($input, 'reason', 255) ?? 'Customer did not return';

        $this->work->write($context, 'Discarding a cart', function (WriteStamp $stamp) use ($cartId, $reason): void {
            $this->shifts->discardCart($cartId, $reason, $stamp);
        });
    }

    public function salesSummary(HospitalContext $context, array $filters): array
    {
        $context->assertCan('pos', AccessLevel::View);

        $shiftId = Input::optionalUuid($filters, 'shift_id') ?? $context->shiftId;

        if ($shiftId === null) {
            throw Input::refuse('shift_id', 'Open a shift, or name one to summarise.');
        }

        return $this->shifts->salesSummary($shiftId) + ['shiftId' => $shiftId];
    }

    /**
     * Price a set of cart lines from the catalogue.
     *
     * The price is read HERE and snapshotted onto the bill line (6.2), so the
     * total the attendant sees, the total the customer pays and the total on
     * the receipt are one number read once.
     *
     * @param  list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function priceLines(HospitalContext $context, array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $ids[] = Input::uuid($row, 'medicine_id');
        }

        $medicines = $this->catalog->findMany(CatalogKind::Medicine, $ids, $context->branchFilterFor('stock'));

        if (array_diff($ids, array_keys($medicines)) !== []) {
            throw Input::refuse('lines', 'One or more medicines are not in the catalogue.');
        }

        $lines = [];

        foreach ($rows as $i => $row) {
            $medicineId = Input::uuid($row, 'medicine_id');
            $medicine   = $medicines[$medicineId];
            $quantity   = (int) Input::int($row, 'quantity', min: 1, max: 100000);

            if ($medicine['is_active'] !== true) {
                throw Input::refuse('lines', sprintf('"%s" is no longer sold here.', (string) $medicine['name']));
            }

            $unitPrice = (int) $medicine['sell_price'];

            if ($unitPrice <= 0) {
                // A zero price would take the sale through the till for
                // nothing, and nobody would notice until the day's takings were
                // short by exactly that medicine.
                throw Input::refuse('lines', sprintf('"%s" has no selling price set.', (string) $medicine['name']));
            }

            $lines[] = [
                'medicine_id' => $medicineId,
                'description' => MedicineLabel::of($medicine),
                'quantity'    => $quantity,
                'unit_price'  => $unitPrice,
                'line_total'  => $unitPrice * $quantity,
                'unit_cost'   => (int) ($medicine['buy_price'] ?? 0),
                'line'        => $i + 1,
            ];
        }

        return $lines;
    }

    /** @return array{bill: array<string, mixed>, payment: array<string, mixed>, change: int, receipt: array<string, mixed>} */
    private function receiptFor(HospitalContext $context, string $billId, string $paymentId, int $change): array
    {
        $branch   = $context->branchFilterFor('pos');
        $bill     = $this->bills->find($billId, $branch);
        $payment  = $this->bills->findPayment($paymentId, $branch);
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        $assembled = [
            'bill'     => $bill,
            'visit'    => null,
            'items'    => $this->bills->itemsOf($billId),
            'payments' => $this->bills->paymentsOf($billId),
        ];

        return [
            'bill'    => $bill,
            'payment' => $payment,
            'change'  => $change,
            'receipt' => $this->documents->receipt($settings, $assembled, (array) $payment, $context),
        ];
    }
}
