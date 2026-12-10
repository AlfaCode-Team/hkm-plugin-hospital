<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Paying up front for a course of care.
 *
 * The money arrives on day one and the care is consumed over months, so the
 * thing that has to be right is the BALANCE — and it is counted from the usage
 * rows, never from a column somebody decrements.
 */
interface PackageServiceContract
{
    /** @return list<array<string, mixed>> */
    public function packages(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the package and what it contains */
    public function showPackage(HospitalContext $context, string $packageId): array;

    /** @param array<string, mixed> $input  code, name, price, validity_days, items[] @return array<string, mixed> */
    public function createPackage(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updatePackage(HospitalContext $context, string $packageId, array $input): array;

    // ── What a patient holds ─────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function patientPackages(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the package, its balance, and its usage */
    public function showPatientPackage(HospitalContext $context, string $patientPackageId): array;

    /**
     * Sell one. The price goes on the visit's bill if a visit is given, so it
     * is collected at the till like anything else.
     *
     * @param  array<string, mixed> $input  patient_id, package_id, visit_id
     * @return array<string, mixed>
     */
    public function sell(HospitalContext $context, array $input): array;

    /**
     * What this patient's packages will cover, with balances.
     *
     * The question a desk asks before charging: is any of this already paid
     * for?
     *
     * @return list<array<string, mixed>>
     */
    public function coverFor(HospitalContext $context, string $patientId): array;

    /**
     * Draw one item off a package.
     *
     * @param  array<string, mixed> $input  item_type, item_id, quantity, visit_id
     * @return array<string, mixed>
     */
    public function consume(HospitalContext $context, string $patientPackageId, array $input): array;

    /**
     * Close a package mid-course and work out what is owed back.
     *
     * Pro rata on the VALUE of what is left, not on the number of unused
     * lines — a package of one expensive scan and four cheap visits is not
     * 80% unused because four of its five lines are.
     *
     * @param  array<string, mixed> $input  reason, refund
     * @return array<string, mixed>
     */
    public function exit(HospitalContext $context, string $patientPackageId, array $input): array;
}
