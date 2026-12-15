<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Mobile money: the provider configuration, the collections taken through it,
 * and the reconciliation an accountant works from.
 *
 * A collection is a request for money from a phone. It becomes a PAYMENT — an
 * ordinary `hms_payments` row against the bill — only when the provider confirms
 * it, and never before. Until then it is a row in `hms_momo_transactions` and is
 * not money.
 *
 * PROVIDER CONFIGURATION IS THE SENSITIVE HALF. Every method that touches a
 * provider's credentials is administrator-only at the route, and no method on
 * this contract returns a secret.
 */
interface MobileMoneyServiceContract
{
    // ── Providers ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $filters  provider, state, page, per_page */
    public function providers(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the provider, with its secret masked to a hint */
    public function showProvider(HospitalContext $context, string $providerId): array;

    /**
     * Register an account. The callback URL is returned ONCE, in the result under
     * `callback_url`, because only its digest is kept. Lose it and the token is
     * rotated, which invalidates the old URL.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createProvider(HospitalContext $context, array $input): array;

    /**
     * Change a provider. Changing the secret, the environment or the address
     * clears its last-verified time, because the check no longer describes it.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateProvider(HospitalContext $context, string $providerId, array $input): array;

    /**
     * Issue a new callback token. The previous URL stops working immediately.
     *
     * @return array<string, mixed> the provider, with the NEW callback_url, once
     */
    public function rotateCallbackToken(HospitalContext $context, string $providerId): array;

    /**
     * Ask the provider whether these credentials are accepted, and record the time
     * when it says yes.
     *
     * @return array<string, mixed>
     */
    public function verifyProvider(HospitalContext $context, string $providerId): array;

    // ── Collections ──────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  provider, status, from, to, payer_phone, amount, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function collections(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showCollection(HospitalContext $context, string $collectionId): array;

    /**
     * Ask a phone for money against a bill.
     *
     * Refused, not repeated, when the same `client_key` was already used (the
     * earlier collection is returned with `duplicate: true` and nothing is dialled),
     * and refused when a request for the same bill is still waiting on the provider.
     *
     * @param  array<string, mixed> $input  client_key, bill_id, network (mtn|airtel) or provider_id, payer_phone, amount
     * @return array{transaction: array<string, mixed>, duplicate: bool}
     */
    public function initiate(HospitalContext $context, array $input): array;

    /** Ask the provider what it knows, and apply the answer. */
    public function checkStatus(HospitalContext $context, string $collectionId): array;

    /**
     * Withdraw a request before the provider has confirmed it.
     *
     * Refused when the provider confirms the money on being asked. A request
     * cancelled and then paid anyway is still credited if the bill still owes it,
     * and listed as unmatched otherwise — the money is never lost from view.
     *
     * @param array<string, mixed> $input  reason
     */
    public function cancel(HospitalContext $context, string $collectionId, array $input): array;

    /** An accountant marks a credited collection as matched to the provider's statement. */
    public function reconcile(HospitalContext $context, string $collectionId): array;

    /**
     * Void a request that never reached a confirmation. A credited collection is not
     * voided here: void the PAYMENT on the bill, and the collection then shows as unmatched.
     *
     * @param array<string, mixed> $input  reason
     */
    public function voidCollection(HospitalContext $context, string $collectionId, array $input): array;

    /**
     * Totals by provider and status for a date range, and the list of collections
     * the provider confirmed that no live bill payment matches.
     *
     * @param  array<string, mixed> $filters  from, to (required), provider, page, per_page
     * @return array{totals: list<array<string, mixed>>, unmatched: array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, amount: int}}
     */
    public function reconciliation(HospitalContext $context, array $filters): array;

    // ── Inbound, from the provider ───────────────────────────────────────────

    /**
     * The provider whose callback token this is, or null. Used by the callback's
     * route filter, which has no session: a null answer must refuse the request,
     * and the refusal must not say which check failed.
     */
    public function providerIdForCallbackToken(string $token): ?string;

    /**
     * A provider's callback. Authenticated by the route filter before this runs.
     *
     * It records the body and starts a status check. It credits NOTHING on the
     * body's word: the provider's own status answer is what confirms a payment.
     */
    public function acceptCallback(string $providerId, string $rawBody): void;
}
