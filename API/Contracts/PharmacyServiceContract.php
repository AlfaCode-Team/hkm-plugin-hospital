<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.8 — the pharmacy counter: over-the-counter sales and dispensing. */
interface PharmacyServiceContract
{
    /**
     * FR-8.1, over-the-counter half: "sell over the counter to a walk-in
     * customer with no patient record."
     *
     * Raises a counter bill, takes the cash, reduces stock and returns the
     * receipt — one transaction, because a sale whose stock movement failed is
     * a shelf the system believes is fuller than it is.
     *
     * @param  array<string, mixed> $input  lines[]{medicine_id, quantity}, tendered, customer_name
     * @return array{bill: array<string, mixed>, payment: array<string, mixed>, change: int, receipt: array<string, mixed>}
     */
    public function sell(HospitalContext $context, array $input): array;

    /**
     * FR-8.1, prescription half: "dispense a doctor's prescription for a
     * visit."
     *
     * Refused while the visit's bill is unsettled — 4.1 step 7 dispenses AFTER
     * payment. Per item, so a pharmacy out of one of four medicines still hands
     * over the other three.
     *
     * @param  array<string, mixed> $input  items[]{item_id, quantity}
     * @return array<string, mixed>
     */
    public function dispense(HospitalContext $context, string $prescriptionId, array $input): array;

    /**
     * One prescription and its lines, read-only.
     *
     * The same shape {@see dispense()} returns, which is deliberate: a screen
     * that renders the outcome of a dispensing can render the prescription it
     * is about to dispense without learning a second shape.
     *
     * It exists because the lines are the only way to name one. Dispensing
     * takes `items[]{item_id}`, and an item_id is a row id on a table the
     * pharmacy never sees — so without this the attendant is asked to type an
     * id nobody can know. The console's line picker reads this endpoint.
     *
     * `balance` is the visit bill's outstanding amount, in cents, and the
     * reason a prescription can be looked at but not dispensed; null when the
     * visit has no bill at all.
     *
     * @return array{prescription: array<string, mixed>, items: list<array<string, mixed>>, paid: bool, balance: int|null}
     */
    public function showPrescription(HospitalContext $context, string $prescriptionId): array;

    /** 4.1 step 7: the prescriptions waiting, with whether each has been paid. */
    public function queue(HospitalContext $context): array;

    /**
     * FR-8.2: "fast search by medicine name", with the stock on hand beside
     * each. The POS runs this on every keystroke.
     *
     * @param  array<string, mixed> $filters  q
     * @return list<array<string, mixed>>
     */
    public function searchMedicines(HospitalContext $context, array $filters): array;

    /**
     * FR-8.5: "Must void a sale only with a reason and an admin approval; stock
     * is restored on void."
     *
     * @param array<string, mixed> $input  reason
     */
    public function voidSale(HospitalContext $context, string $billId, array $input): void;

    /** FR-8.4: hold a cart. */
    public function holdCart(HospitalContext $context, array $input): array;

    /** @return list<array<string, mixed>> */
    public function heldCarts(HospitalContext $context): array;

    /** FR-8.4: resume a held cart. */
    public function resumeCart(HospitalContext $context, string $cartId): array;

    /** Discard a held cart the customer never came back for. */
    public function discardCart(HospitalContext $context, string $cartId, array $input): void;

    /**
     * FR-8.6: "per shift and per day: number of sales, items sold, and total
     * cash."
     *
     * @return array<string, mixed>
     */
    public function salesSummary(HospitalContext $context, array $filters): array;
}
