<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The asset register.
 *
 * Not stock. Stock is consumed and counted; an asset is owned, serviced, and
 * eventually breaks on a Friday night. The useful question is "what is due",
 * which is a date on a row.
 */
interface AssetServiceContract
{
    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, value: int} */
    public function assets(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the asset and its service history */
    public function show(HospitalContext $context, string $assetId): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function register(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function update(HospitalContext $context, string $assetId, array $input): array;

    /**
     * Record a service, and work out when the next one falls due.
     *
     * @param  array<string, mixed> $input  service_type, performed_on, cost, notes
     * @return array<string, mixed>
     */
    public function recordService(HospitalContext $context, string $assetId, array $input): array;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, value: int} */
    public function dueForService(HospitalContext $context, array $filters): array;
}
