<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.11 — users, roles, settings, branches and the audit log. */
interface AdminServiceContract
{
    /** @return list<array<string, mixed>> */
    public function users(HospitalContext $context): array;

    /**
     * FR-11.1: create a user with their roles.
     *
     * @param  array<string, mixed> $input  username, full_name, password, roles[], branch_id
     * @return array<string, mixed>
     */
    public function createUser(HospitalContext $context, array $input): array;

    /**
     * @param  array<string, mixed> $changes  full_name, phone, is_active, roles[]
     * @return array<string, mixed>
     */
    public function updateUser(HospitalContext $context, string $id, array $changes): array;

    /** FR-11.1: "passwords reset". Ends every session that user holds. */
    public function resetPassword(HospitalContext $context, string $id, array $input): array;

    /** 3.4: "(admin can unlock)". */
    public function unlockUser(HospitalContext $context, string $id): array;

    /** @return array<string, mixed> FR-11.2's hospital settings, resolved */
    public function settings(HospitalContext $context): array;

    /**
     * @param  array<string, mixed> $input  key => value pairs
     * @return array<string, mixed>
     */
    public function saveSettings(HospitalContext $context, array $input): array;

    /** @return list<array<string, mixed>> */
    public function branches(HospitalContext $context): array;

    /**
     * FR-11.3: "Manage branches (Owner only)."
     *
     * Create a branch. OWNER ONLY, and no longer reachable over HTTP.
     *
     * `POST /api/hms/admin/branches` and the console form behind it were
     * removed: creating a branch is the control plane's act now, done by a
     * platform administrator through
     * {@see \Plugins\HospitalPlatform\API\Contracts\HospitalBranchesContract::add()}
     * and recorded in `platform_audit`. A branch is a second till, a machine
     * somebody has to install and support, and a unit this product bills for,
     * so an Owner adding one was an Owner deciding what the cloud must carry.
     *
     * The method stays because it is still the hospital's own definition of
     * what a branch row is, and the test suite builds second branches with it.
     * It keeps the `Scope::Global` check: if it is ever put back on a route,
     * it must not come back weaker than it went away.
     */
    public function createBranch(HospitalContext $context, array $input): array;

    public function updateBranch(HospitalContext $context, string $id, array $changes): array;

    /**
     * Mint a new synchronisation key for one branch — SYNC-10.
     *
     * Owner only, and the key is returned ONCE: only its digest is stored.
     * Issuing a second key replaces the first, which is how a leaked one is
     * revoked.
     *
     * @return array{branch: array<string, mixed>, key: string, notice: string}
     */
    public function issueBranchSyncKey(HospitalContext $context, string $id): array;

    /**
     * 3.4's audit log.
     *
     * @param  array<string, mixed> $filters  from, to, user_id, action, entity, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function auditLog(HospitalContext $context, array $filters): array;

    /** 5.12: the in-app notices waiting for this person. */
    public function notifications(HospitalContext $context): array;

    /** How many are unread, for the chip beside the Alerts row. */
    public function unreadNotificationCount(HospitalContext $context): int;

    public function markNotificationRead(HospitalContext $context, string $id): void;
}
