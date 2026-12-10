<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * SRS 4 and 5.2–5.5 — the visit: its queue, its vitals, its consultation, and
 * everything the doctor orders from it.
 *
 * One contract rather than four, because they share one transactional subject.
 * Ordering a lab test moves the visit AND writes the order AND puts the charge
 * on the bill, in one go (4.1 step 4: "Lab tests are billed when ordered"), and
 * splitting that across contracts would make the three writes three
 * transactions that can each half-succeed.
 */
interface VisitServiceContract
{
    /**
     * A department's live queue, oldest first (FR-2.1, FR-3.1, FR-4.1).
     *
     * @param  string $queue  triage | doctor | lab | payment | pharmacy
     * @return list<array<string, mixed>>  each with `waitingMinutes`
     */
    public function queue(HospitalContext $context, string $queue): array;

    /** How many live visits sit in each status — the badges on every screen. */
    public function queueCounts(HospitalContext $context): array;

    /**
     * @param  array<string, mixed> $filters  q, statuses, type, doctor_id, patient_id, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function search(HospitalContext $context, array $filters): array;

    /**
     * Everything about one visit on one screen (FR-3.2: "vitals and previous
     * visit history on one screen").
     *
     * @return array<string, mixed>
     */
    public function show(HospitalContext $context, string $id): array;

    /**
     * FR-1.5: open a visit of type walk_in, opd or ipd.
     *
     * Charges the registration or consultation fee when one is named (4.1 step
     * 1: "Charge the registration or consultation fee if applicable").
     *
     * @param  array<string, mixed> $input  patient_id, type, complaint, service_ids[], skip_triage
     * @return array<string, mixed>
     */
    public function open(HospitalContext $context, array $input): array;

    /**
     * Move a visit to another queue (4.2).
     *
     * @param  array<string, mixed> $input  status, note
     * @return array<string, mixed>
     */
    public function moveTo(HospitalContext $context, string $id, array $input): array;

    /**
     * FR-2.2 … FR-2.5: record triage vitals, derive the BMI, flag what is
     * abnormal, and send the visit on to the doctor.
     *
     * @param  array<string, mixed> $input
     * @return array{vitals: array<string, mixed>, abnormal: array<string, mixed>, visit: array<string, mixed>}
     */
    public function recordVitals(HospitalContext $context, string $visitId, array $input): array;

    /**
     * FR-3.3: open or update the consultation — complaints, examination,
     * diagnosis, notes. Records which doctor attended (FR-3.8).
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveConsultation(HospitalContext $context, string $visitId, array $input): array;

    /**
     * FR-3.4: order lab tests. Bills them as they are ordered and sends the
     * visit to the lab queue.
     *
     * @param  array<string, mixed> $input  lab_test_ids[]
     * @return array<string, mixed>
     */
    public function orderLabTests(HospitalContext $context, string $visitId, array $input): array;

    /**
     * FR-3.5 and FR-5.3: order procedures, or let a nurse add one directly.
     *
     * @param  array<string, mixed> $input  procedure_ids[], notes
     * @return array<string, mixed>
     */
    public function orderProcedures(HospitalContext $context, string $visitId, array $input): array;

    /**
     * FR-5.2: a nurse marks a procedure done, with notes and who did it.
     *
     * @param array<string, mixed> $input  notes
     * @return array<string, mixed>
     */
    public function performProcedure(HospitalContext $context, string $orderId, array $input): array;

    /** @return list<array<string, mixed>> the procedures waiting to be done */
    public function procedureQueue(HospitalContext $context): array;

    /**
     * FR-3.6: prescribe, with quantity, dose, frequency and duration, and the
     * current stock shown while prescribing.
     *
     * @param  array<string, mixed> $input  items[]{medicine_id, quantity, dose, frequency, duration}
     * @return array<string, mixed>
     */
    public function prescribe(HospitalContext $context, string $visitId, array $input): array;

    /**
     * Add an ad-hoc service charge to a visit — a consultation fee the desk
     * forgot, an admission fee (FR-6.4).
     *
     * @param  array<string, mixed> $input  service_ids[]
     * @return array<string, mixed>
     */
    public function chargeServices(HospitalContext $context, string $visitId, array $input): array;
}
