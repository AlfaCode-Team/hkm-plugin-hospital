<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * SRS 7 — the branch server and the cloud.
 *
 * The SAME code runs on both sides. A branch pushes its transactional data up
 * and pulls shared setup data down; the cloud receives and serves. Which role a
 * deployment plays is one environment variable (`HMS_SYNC_ROLE`), not a
 * different build — one implementation of SYNC-5's idempotence rather than two
 * that have to agree.
 */
interface SyncServiceContract
{
    /**
     * The machine identity a peer presenting a valid branch key acts as
     * (SYNC-10), or null when no branch is registered under that code.
     *
     * Published rather than leaving the route filter to read `hms_branches`
     * itself: a repository is INTERNAL to this module, and a stage resolving
     * one would be reaching across a scope boundary the container exists to
     * enforce. The question "which branch is this key acting for?" belongs to
     * the sync domain, so the sync domain answers it.
     */
    public function machineContextFor(string $branchCode): ?HospitalContext;

    /**
     * The branch a presented sync key belongs to — SYNC-10. The branch is
     * derived from the key, so a key cannot be used to act for another branch.
     */
    public function machineContextForKey(string $presentedKey): ?HospitalContext;

    /**
     * Whether the deployment-wide `HMS_SYNC_KEY` is still an acceptable
     * credential: true only while no branch holds its own key and there is one
     * branch.
     */
    public function sharedKeyIsAcceptable(): bool;

    /**
     * SYNC-9: "last successful sync, number of records waiting, last error",
     * in plain words for the Admin screen.
     *
     * @return array<string, mixed>
     */
    public function status(HospitalContext $context): array;

    /**
     * SERVE a pull: the changes a peer has not seen yet.
     *
     * @param  array<string, mixed> $input  since (revision), limit
     * @return array{rows: array<string, list<array<string, mixed>>>, through: int, count: int, hasMore: bool}
     */
    public function changesSince(HospitalContext $context, array $input): array;

    /**
     * RECEIVE a push: apply a batch of rows sent by a peer.
     *
     * Idempotent (SYNC-5) and reports exactly what it did, so a caller that
     * lost its connection mid-batch can simply send the same batch again.
     *
     * @param  array<string, mixed> $input  rows{table: [row, …]}, from_cloud
     * @return array{applied: int, inserted: int, updated: int, ignored: int, rejected: list<array<string, mixed>>}
     */
    public function receive(HospitalContext $context, array $input): array;

    /**
     * DRIVE one exchange with the configured peer — SYNC-2's timer, and the
     * Admin's "Sync now" button.
     *
     * Never throws on a transport failure: the error is RECORDED (SYNC-9) and
     * reported, because the timer has nobody on the stack to catch it.
     *
     * @return array<string, mixed>
     */
    public function syncNow(HospitalContext $context): array;
}
