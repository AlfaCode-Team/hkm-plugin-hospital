<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Imaging: the modality list, the request, the performance and the report.
 *
 * There is no PACS behind this. A study is requested, performed and reported
 * here, and billed as a service line of the visit's bill, the same way a lab
 * test is.
 */
interface RadiologyServiceContract
{
    /**
     * @param  array<string, mixed> $filters  q, modality_type, state (active|inactive|all), page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function listModalities(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showModality(HospitalContext $context, string $id): array;

    /**
     * Adds a modality AND its catalogue row, so the study has a price and is
     * billable from the moment it exists.
     *
     * @param  array<string, mixed> $input  name, code, modality_type, body_region, preparation, price
     * @return array<string, mixed>
     */
    public function createModality(HospitalContext $context, array $input): array;

    /**
     * @param  array<string, mixed> $input  any of the create fields
     * @return array<string, mixed>
     */
    public function updateModality(HospitalContext $context, string $id, array $input): array;

    /**
     * Switch a modality off (or back on). Deactivating also deactivates its
     * catalogue row, so the study disappears from every price list, not only
     * from this one.
     *
     * @param  array<string, mixed> $input  reason (required to deactivate)
     * @return array<string, mixed>
     */
    public function setModalityActive(HospitalContext $context, string $id, bool $active, array $input): array;

    /**
     * @param  array<string, mixed> $filters  status, urgency, modality_id, patient_id, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function listOrders(HospitalContext $context, array $filters): array;

    /**
     * One request, with its current report and every report version.
     *
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function showOrder(HospitalContext $context, string $id): array;

    /**
     * The radiographer's screen: everything pending at this branch that is due
     * today or earlier, urgent first.
     *
     * @return list<array<string, mixed>>
     */
    public function worklist(HospitalContext $context): array;

    /**
     * Request a study against a visit and charge it to the visit's bill.
     *
     * The charge lands in the same transaction and under the same revision as
     * the request, through {@see BillingServiceContract::charge()}.
     *
     * @param  array<string, mixed> $input  modality_id, clinical_indication, urgency
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function raise(HospitalContext $context, string $visitId, array $input): array;

    /**
     * @param  array<string, mixed> $input  scheduled_date (Y-m-d)
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function reschedule(HospitalContext $context, string $id, array $input): array;

    /**
     * @param  array<string, mixed> $input  reason
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function cancel(HospitalContext $context, string $id, array $input): array;

    /**
     * Void a request entered in error. Voided, never deleted (6.1).
     *
     * @param  array<string, mixed> $input  reason
     */
    public function voidOrder(HospitalContext $context, string $id, array $input): void;

    /**
     * The scan was done. The request leaves the worklist and can now be reported.
     *
     * @param  array<string, mixed> $input  notes (optional)
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function perform(HospitalContext $context, string $id, array $input): array;

    /**
     * The first report on a performed study.
     *
     * @param  array<string, mixed> $input  findings, impression, recommendation (optional)
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function report(HospitalContext $context, string $id, array $input): array;

    /**
     * A correction to a reported study. The previous report is voided and kept;
     * the new one carries the reason.
     *
     * @param  array<string, mixed> $input  findings, impression, recommendation (optional), reason
     * @return array{order: array<string, mixed>, report: ?array<string, mixed>, reports: list<array<string, mixed>>}
     */
    public function amendReport(HospitalContext $context, string $id, array $input): array;
}
