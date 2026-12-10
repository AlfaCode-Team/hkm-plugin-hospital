<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Somebody other than the patient paying: companies, insurers and schemes.
 *
 * FR-9.9 put this out of scope for v1. It is back because in a private
 * hospital most of the money arrives this way, and a system that cannot
 * invoice a company cannot replace the one it is meant to replace.
 *
 * The payer's share is written onto the bill as a PAYMENT, so the balance a
 * cashier collects is the co-pay, with no change to the arithmetic every
 * receipt already depends on. See the migration for why.
 */
interface PayerServiceContract
{
    // ── Payers and schemes ───────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function payers(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createPayer(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updatePayer(HospitalContext $context, string $payerId, array $input): array;

    /** @return array<string, mixed> the payer, its schemes and what it owes */
    public function showPayer(HospitalContext $context, string $payerId): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createScheme(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateScheme(HospitalContext $context, string $schemeId, array $input): array;

    // ── Members ──────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function members(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function registerMember(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateMember(HospitalContext $context, string $memberId, array $input): array;

    /**
     * What cover this patient holds, and whether each card may be used today.
     *
     * The registration desk's question, answered before the visit is opened
     * rather than after the bill is raised.
     *
     * @return list<array<string, mixed>>
     */
    public function coverFor(HospitalContext $context, string $patientId): array;

    // ── Pre-authorisation ────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function preauthorizations(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestPreauth(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  status, approved_amount, reference, notes @return array<string, mixed> */
    public function decidePreauth(HospitalContext $context, string $preauthId, array $input): array;

    // ── Claims ───────────────────────────────────────────────────────────────

    /**
     * What this bill would split to, under this membership — without writing
     * anything. The figure the cashier reads out before the patient agrees.
     *
     * @return array<string, mixed>
     */
    public function quote(HospitalContext $context, string $billId, string $memberId): array;

    /**
     * Put a bill on a payer: write their share as a payment and raise a draft
     * claim. The bill's balance becomes the co-pay.
     *
     * @param  array<string, mixed> $input  member_id, preauth_id
     * @return array<string, mixed>
     */
    public function attachToBill(HospitalContext $context, string $billId, array $input): array;

    /**
     * Take the payer back off a bill: void their payment and the claim. The
     * whole balance returns to the patient.
     *
     * @param array<string, mixed> $input  reason
     */
    public function detachFromBill(HospitalContext $context, string $billId, array $input): array;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, claimed: int, approved: int} */
    public function claims(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showClaim(HospitalContext $context, string $claimId): array;

    /** @param array<string, mixed> $input  reference @return array<string, mixed> */
    public function submitClaim(HospitalContext $context, string $claimId, array $input): array;

    /**
     * Record the payer's answer.
     *
     * A short payment or a rejection RESTATES the payer's payment on the bill,
     * so whatever they will not pay returns to the patient's balance at once
     * rather than being discovered at a reconciliation.
     *
     * @param  array<string, mixed> $input  status, approved_amount, reference, notes
     * @return array<string, mixed>
     */
    public function decideClaim(HospitalContext $context, string $claimId, array $input): array;

    /**
     * The form the patient signs for their insurer.
     *
     * Printed on the spot, because an insurer that receives a claim without a
     * signature returns it — and the patient has gone home by the time
     * anybody notices.
     *
     * @return array<string, mixed> a printable document
     */
    public function claimForm(HospitalContext $context, string $claimId): array;

    // ── Invoicing the payer ──────────────────────────────────────────────────

    /**
     * Gather a period's approved, uninvoiced claims into one invoice.
     *
     * @param  array<string, mixed> $input  payer_id, from, to, due_on
     * @return array<string, mixed>
     */
    public function generateInvoice(HospitalContext $context, array $input): array;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, outstanding: int} */
    public function invoices(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the invoice and the claims on it */
    public function showInvoice(HospitalContext $context, string $invoiceId): array;

    /** @param array<string, mixed> $input  amount, reference, paid_on @return array<string, mixed> */
    public function recordInvoicePayment(HospitalContext $context, string $invoiceId, array $input): array;

    /**
     * What every payer owes — the corporate half of the debtors list.
     *
     * @return list<array<string, mixed>>
     */
    public function balances(HospitalContext $context): array;
}
