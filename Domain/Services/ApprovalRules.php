<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Role;

/**
 * Who may approve what, and whether an approval is still good.
 *
 * Pure: the roles, the request row and the instant are passed in.
 */
final class ApprovalRules
{
    /**
     * Why these roles may not decide this request, or null if they may.
     *
     * @param list<Role> $roles
     */
    public static function refuseDecision(
        ApprovalAction $action,
        array $roles,
        string $requestedBy,
        string $deciderId,
    ): ?string {
        $needed = $action->minimumApprover();
        $held   = false;

        foreach ($roles as $role) {
            // The owner outranks everything. An admin satisfies a requirement
            // for an admin, and nothing else does.
            if ($role === Role::Owner || $role === $needed) {
                $held = true;
                break;
            }
        }

        if (!$held) {
            return sprintf('Only %s can approve this.', $needed === Role::Owner ? 'the owner' : 'an administrator');
        }

        // THE SECOND PAIR OF EYES. Checked after seniority, so the message a
        // senior person gets is the useful one rather than "you are not
        // senior enough", which they would read as a bug.
        if (!$action->selfApprovable() && $requestedBy !== '' && $requestedBy === $deciderId) {
            return 'Somebody else has to approve this one.';
        }

        return null;
    }

    /**
     * Why this approval cannot be used, or null if it can.
     *
     * @param array<string, mixed> $request
     */
    public static function refuseUse(array $request, string $now): ?string
    {
        $status = strtolower(trim((string) ($request['status'] ?? '')));

        if ($status === 'pending') {
            return 'That request has not been approved yet.';
        }

        if ($status === 'declined') {
            return 'That request was declined.';
        }

        if ($status === 'consumed' || ($request['consumed_at'] ?? null) !== null) {
            // ONE-TIME. An approval reused is an approval for something the
            // approver never saw.
            return 'That approval has already been used.';
        }

        if ($status !== 'approved') {
            return 'That approval is no longer usable.';
        }

        $expires = trim((string) ($request['expires_at'] ?? ''));

        if ($expires !== '' && $now > $expires) {
            return 'That approval has expired. Ask again.';
        }

        return null;
    }

    public static function hasExpired(mixed $expiresAt, string $now): bool
    {
        $expires = trim((string) ($expiresAt ?? ''));

        return $expires !== '' && $now > $expires;
    }

    /**
     * Widen a level by a temporary grant.
     *
     * A grant NEVER narrows. Somebody standing in for a cashier gains the
     * till; they do not lose their own ward. Taking access away is a change
     * of role, which is permanent and visible.
     */
    public static function widen(AccessLevel $held, AccessLevel $granted): AccessLevel
    {
        return $held->permits($granted) ? $held : $granted;
    }

    /**
     * The grants that are live right now.
     *
     * @param  list<array<string, mixed>> $grants
     * @return array<string, AccessLevel>  module => the widest level granted
     */
    public static function liveGrants(array $grants, string $now): array
    {
        $live = [];

        foreach ($grants as $grant) {
            if (($grant['revoked_at'] ?? null) !== null) {
                continue;
            }

            if (self::hasExpired($grant['expires_at'] ?? null, $now)) {
                continue;
            }

            $module = strtolower(trim((string) ($grant['module'] ?? '')));

            if ($module === '') {
                continue;
            }

            try {
                $level = AccessLevel::parse((string) ($grant['level'] ?? ''));
            } catch (\DomainException) {
                continue;
            }

            if ($level === AccessLevel::None) {
                continue;
            }

            $live[$module] = isset($live[$module])
                ? self::widen($live[$module], $level)
                : $level;
        }

        return $live;
    }
}
