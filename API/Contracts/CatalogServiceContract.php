<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;

/**
 * SRS 5.6 — the four catalogs the hospital fills in before go-live.
 *
 * "The system ships empty. The Branch Admin enters all catalogs through simple
 * screens, with CSV import for large lists."
 */
interface CatalogServiceContract
{
    /**
     * @param  array<string, mixed> $filters  q, category, active_only, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function list(HospitalContext $context, CatalogKind $kind, array $filters): array;

    /** @return array<string, mixed> */
    public function show(HospitalContext $context, CatalogKind $kind, string $id): array;

    /**
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(HospitalContext $context, CatalogKind $kind, array $input): array;

    /**
     * Edit an entry. A price change is recorded in the price history (FR-6.5)
     * and in the audit log (3.4).
     *
     * @param  array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(HospitalContext $context, CatalogKind $kind, string $id, array $changes): array;

    /** FR-6.5: "deactivated (not deleted)". */
    public function setActive(HospitalContext $context, CatalogKind $kind, string $id, bool $active): array;

    /**
     * CSV import for large lists (5.6).
     *
     * Reports every rejected row with its line number and reason, and imports
     * the rest. A four-hundred-row file with one bad line still imports 399 —
     * refusing the lot would mean such a file can never be imported at all.
     *
     * @param  array<string, mixed> $input  csv (the file contents)
     * @return array{imported: int, skipped: int, errors: list<array{line: int, message: string}>}
     */
    public function import(HospitalContext $context, CatalogKind $kind, array $input): array;

    /** @return list<array<string, mixed>> FR-6.5's price history */
    public function priceHistory(HospitalContext $context, CatalogKind $kind, string $id): array;

    /**
     * Lab tests that cannot have a result entered, and whether the
     * definitions are still on disk to put back. READ ONLY.
     *
     * A test gets into this state only by being edited with an empty
     * replacement set, which {@see update()} now refuses. The report
     * therefore finds damage done BEFORE that guard, and is safe to run
     * against a hospital that is serving patients.
     *
     * @return list<array{
     *     id: string, name: string, isActive: bool, branchId: ?string,
     *     recoverable: bool, fields: list<array<string, mixed>>,
     *     voidedAt: ?string, waiting: int
     * }>
     *     `waiting` is open orders already placed against it — the
     *     difference between a configuration job and a laboratory holding
     *     samples it cannot report on.
     */
    public function fieldLoss(HospitalContext $context): array;

    /**
     * Put back the result fields one test lost, exactly as they were.
     *
     * Re-inserted through the ordinary edit path, so the repair carries a
     * real revision and the branch nodes pull it. The old voided rows stay
     * voided: results already reported point at them.
     *
     * @return array<string, mixed> the test, as {@see show()} returns it
     *
     * @throws \DomainException the test already has fields, or has no
     *                          voided ones to restore
     */
    public function restoreFields(HospitalContext $context, string $id): array;
}
