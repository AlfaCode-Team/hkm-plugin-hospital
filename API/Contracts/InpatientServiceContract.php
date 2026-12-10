<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The ward.
 *
 * SRS 4.3 left admission dates on the visit against the day a ward module
 * arrived. This is it: beds, admissions, the nursing handover and the
 * medication record.
 *
 * The stay is CHARGED ONTO THE VISIT'S BILL, through
 * {@see BillingServiceContract}, and never onto a bill of its own. A patient
 * admitted through casualty has one visit, one bill and one balance to settle,
 * and a second bill for the bed would be a second debt nobody reconciles.
 */
interface InpatientServiceContract
{
    // ── Setting the ward up ──────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function wards(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createWard(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateWard(HospitalContext $context, string $wardId, array $input): array;

    /** @return list<array<string, mixed>> */
    public function beds(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createBed(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateBed(HospitalContext $context, string $bedId, array $input): array;

    /**
     * The ward board: occupancy, and every live admission with what its stay
     * has cost so far.
     *
     * @return array{occupancy: array<string, mixed>, wards: list<array<string, mixed>>, beds: list<array<string, mixed>>}
     */
    public function board(HospitalContext $context, array $filters): array;

    // ── The stay ─────────────────────────────────────────────────────────────

    /**
     * Admit a patient to a bed.
     *
     * @param  array<string, mixed> $input  visit_id, bed_id, expected_days, reason
     * @return array<string, mixed>
     */
    public function admit(HospitalContext $context, array $input): array;

    /** @return array<string, mixed> the admission, its bed history, and the stay priced to now */
    public function show(HospitalContext $context, string $admissionId): array;

    /**
     * @param  array<string, mixed> $filters  status, ward_id, patient_id, overstay_only, from, to
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function admissions(HospitalContext $context, array $filters): array;

    /**
     * Move a patient to another bed. Closes the current assignment and opens a
     * new one, which is what keeps the stay priced correctly across the move.
     *
     * @param  array<string, mixed> $input  bed_id, reason
     * @return array<string, mixed>
     */
    public function transferBed(HospitalContext $context, string $admissionId, array $input): array;

    /**
     * End the stay, free the bed and put the nights on the visit's bill.
     *
     * @param  array<string, mixed> $input  discharge_type, notes
     * @return array<string, mixed>
     */
    public function discharge(HospitalContext $context, string $admissionId, array $input): array;

    // ── Nursing ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function recordRound(HospitalContext $context, string $admissionId, array $input): array;

    /** @return list<array<string, mixed>> */
    public function rounds(HospitalContext $context, string $admissionId, array $filters): array;

    /**
     * The handover report: everybody on the ward, with the latest note about
     * each — including the patients nobody has written a note about.
     *
     * @return list<array<string, mixed>>
     */
    public function handover(HospitalContext $context, array $filters): array;

    // ── The medication record ────────────────────────────────────────────────

    /**
     * Put doses on the chart, from a prescription or typed in directly.
     *
     * @param  array<string, mixed> $input  prescription_id, or medicine_id + times
     * @return list<array<string, mixed>>
     */
    public function scheduleDoses(HospitalContext $context, string $admissionId, array $input): array;

    /** @return list<array<string, mixed>> what is due, over a window */
    public function doses(HospitalContext $context, array $filters): array;

    /**
     * Sign for a dose. Only `given` moves stock.
     *
     * @param  array<string, mixed> $input  status, quantity, notes, route
     * @return array<string, mixed>
     */
    public function recordDose(HospitalContext $context, string $doseId, array $input): array;

    /** @return list<array<string, mixed>> per medicine: scheduled, given, outstanding */
    public function doseBalances(HospitalContext $context, string $admissionId): array;
}
