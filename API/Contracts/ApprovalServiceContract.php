<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;

/**
 * Asking somebody else first, and lending somebody your till for an hour.
 *
 * The matrix (3.2) answers "may this person do it". This answers the other
 * question a hospital asks all day: "may this person do it ON THEIR OWN?"
 *
 * An operation that needs a second signature calls {@see consume()} as its
 * first act. There is no other way in: an approval is a one-time token, and
 * consuming it is what makes it one-time.
 */
interface ApprovalServiceContract
{
    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function requests(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function show(HospitalContext $context, string $requestId): array;

    /**
     * Ask. The reason is mandatory — it is what the approver reads.
     *
     * @param  array<string, mixed> $input  action, entity, entity_id, summary, reason, details
     * @return array<string, mixed>
     */
    public function request(HospitalContext $context, array $input): array;

    /**
     * Say yes or no.
     *
     * @param  array<string, mixed> $input  status, notes
     * @return array<string, mixed>
     */
    public function decide(HospitalContext $context, string $requestId, array $input): array;

    /**
     * Spend an approval this person already holds for this exact thing.
     *
     * Returns the request it used, so the operation can record WHICH approval
     * authorised it. Throws when there is none, when it has expired, and when
     * it has already been used — the three ways an unauthorised act reaches
     * this point.
     *
     * @return array<string, mixed>
     */
    public function consume(HospitalContext $context, ApprovalAction $action, ?string $entityId): array;

    /**
     * Does this person hold a usable approval right now?
     *
     * For a screen deciding whether to show a button. Never a substitute for
     * {@see consume()}, which is what actually spends it.
     */
    public function holds(HospitalContext $context, ApprovalAction $action, ?string $entityId): bool;

    // ── Temporary access ─────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function grants(HospitalContext $context, array $filters): array;

    /**
     * Lend somebody a module for a few hours.
     *
     * @param  array<string, mixed> $input  user_id, module, level, hours, reason
     * @return array<string, mixed>
     */
    public function grantAccess(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function revokeAccess(HospitalContext $context, string $grantId, array $input): array;
}
