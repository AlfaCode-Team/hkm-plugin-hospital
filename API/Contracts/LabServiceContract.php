<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.4 — the laboratory queue, sample collection, results and release. */
interface LabServiceContract
{
    /**
     * FR-4.1: "a queue of ordered tests with patient, test, requesting doctor
     * and time."
     *
     * @param  array<string, mixed> $filters  status (ordered|collected|done)
     * @return list<array<string, mixed>>
     */
    public function queue(HospitalContext $context, array $filters = []): array;

    /**
     * One order with its result fields and whatever has been entered.
     *
     * @return array<string, mixed>
     */
    public function show(HospitalContext $context, string $orderId): array;

    /** FR-4.2: "mark a sample collected". */
    public function collect(HospitalContext $context, string $orderId): array;

    /**
     * FR-4.2 and FR-4.4: enter results and flag what is outside the normal
     * range. Marks the test done, and moves the visit on when every test it
     * was waiting for is finished (4.1 step 5).
     *
     * @param  array<string, mixed> $input  results[]{field_id, value}
     * @return array<string, mixed>
     */
    public function enterResults(HospitalContext $context, string $orderId, array $input): array;

    /**
     * FR-4.5: the printable result sheet.
     *
     * Refused while FR-4.6's setting is on and the test has not been paid for.
     *
     * @return array<string, mixed>
     */
    public function resultSheet(HospitalContext $context, string $orderId): array;
}
