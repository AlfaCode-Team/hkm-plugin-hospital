<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * HMIS reporting to DHIS2: the data sets a facility reports on, how each
 * data element is counted, the returns generated for a period, and sending them.
 *
 * Every figure a return carries is computed THROUGH the owning department's
 * published contract, so an indicator is defined once. A department that is
 * not installed does not fail a return: its figures are reported as not
 * available, by name, and the return can still be downloaded.
 *
 * Access is one module, `dhis2`, held by the records officer and the
 * administrator. Sending a return to the Ministry and recording its answer are
 * administrative acts (`all`); compiling and amending it are the records
 * officer's (`create`); reading it is `view`.
 */
interface Dhis2ServiceContract
{
    /**
     * The closed set of figures a data element may be counted from.
     *
     * @return list<array{key: string, label: string, filters: array<string, array<string, string>>}>
     */
    public function sources(HospitalContext $context): array;

    /** @param array<string, mixed> $filters  q, active_only, period_type, page, per_page */
    public function datasets(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the data set and its data elements */
    public function showDataset(HospitalContext $context, string $datasetId): array;

    /** @param array<string, mixed> $input  code, name, period_type, dhis2_dataset_uid, org_unit_uid */
    public function createDataset(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateDataset(HospitalContext $context, string $datasetId, array $input): array;

    /** @return array<string, mixed> */
    public function setDatasetActive(HospitalContext $context, string $datasetId, bool $active): array;

    /**
     * @param  array<string, mixed> $input  dhis2_element_uid, category_option_combo_uid, label, source_key, source_filters
     * @return array<string, mixed>
     */
    public function addElement(HospitalContext $context, string $datasetId, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateElement(HospitalContext $context, string $elementId, array $input): array;

    /** @return array<string, mixed> */
    public function setElementActive(HospitalContext $context, string $elementId, bool $active): array;

    /** @return array<string, mixed> the connection, with its credential NEVER included */
    public function connection(HospitalContext $context): array;

    /** @param array<string, mixed> $input  base_url, auth_mode, username, secret, is_active */
    public function saveConnection(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $filters  dataset_id, period, status, page, per_page */
    public function returns(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the return, its figures, its gaps and what may be done next */
    public function showReturn(HospitalContext $context, string $returnId): array;

    /**
     * Generate a return for one period. Refused when a live return already
     * exists for that data set and period.
     *
     * @param  array<string, mixed> $input  dataset_id, period
     * @return array<string, mixed>
     */
    public function generate(HospitalContext $context, array $input): array;

    /** Recount a draft. Overrides are kept; each changed count is audited. */
    public function refresh(HospitalContext $context, string $returnId): array;

    /**
     * Set or clear a human's figure on a return. The computed count is kept.
     *
     * @param  array<string, mixed> $input  override_value (blank clears), reason
     * @return array<string, mixed>
     */
    public function amendValue(HospitalContext $context, string $returnId, string $valueId, array $input): array;

    /** Draft to ready. Refused while any figure has no value at all. */
    public function markReady(HospitalContext $context, string $returnId): array;

    /** A rejected return back to draft, so it can be corrected and sent again. */
    public function reopen(HospitalContext $context, string $returnId, array $input): array;

    /** Send a ready return to DHIS2 and record its answer. */
    public function submit(HospitalContext $context, string $returnId): array;

    /**
     * Record what DHIS2 answered, for a return that was sent. Used when the
     * answer did not come back, or when the return was sent by other means.
     *
     * @param  array<string, mixed> $input  status (accepted|rejected), response, reason
     * @return array<string, mixed>
     */
    public function recordResponse(HospitalContext $context, string $returnId, array $input): array;

    /**
     * Void a return that was never sent. A sent return cannot be voided.
     *
     * @param  array<string, mixed> $input  reason
     * @return array{voided: string}
     */
    public function voidReturn(HospitalContext $context, string $returnId, array $input): array;

    /**
     * The return as a CSV file, for a records officer to carry to a district office.
     *
     * @return array{filename: string, body: string}
     */
    public function csv(HospitalContext $context, string $returnId): array;

    /**
     * The return as a DHIS2 `dataValueSets` body.
     *
     * @return array<string, mixed>
     */
    public function payload(HospitalContext $context, string $returnId): array;
}
