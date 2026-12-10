<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Allergies, national screenings and referrals.
 *
 * {@see allergyWarningsFor()} is the one other services call. It is a READ:
 * it warns and never refuses, for the reason {@see \Plugins\Hospital\Domain\Services\AllergyCheck}
 * gives — a doctor who knows the patient tolerated a test dose must be able to
 * prescribe anyway, and a system that made that impossible would be worked
 * around by turning the allergy off.
 */
interface ClinicalServiceContract
{
    // ── Allergies ────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function allergiesOf(HospitalContext $context, string $patientId): array;

    /**
     * @param  array<string, mixed> $input  allergy_type, medicine_id, substance, reaction, severity
     * @return array<string, mixed>
     */
    public function recordAllergy(HospitalContext $context, string $patientId, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function removeAllergy(HospitalContext $context, string $allergyId, array $input): void;

    /**
     * What this patient's allergies say about these medicines.
     *
     * @param  list<string> $medicineIds
     * @return array<string, array{warning: string, critical: bool, hits: list<array<string, mixed>>}>
     *         keyed by medicine id; medicines with nothing to say are absent
     */
    public function allergyWarningsFor(HospitalContext $context, string $patientId, array $medicineIds): array;

    // ── Screenings ───────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function screeningsFor(HospitalContext $context, string $visitId): array;

    /**
     * @param  array<string, mixed> $input  screening_type, answers, outcome, notes
     * @return array<string, mixed>
     */
    public function recordScreening(HospitalContext $context, string $visitId, array $input): array;

    /** @return array<string, mixed> the statutory count, by outcome */
    public function screeningSummary(HospitalContext $context, array $filters): array;

    // ── Referrals ────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function referrals(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showReferral(HospitalContext $context, string $referralId): array;

    /**
     * @param  array<string, mixed> $input  direction, patient_id, facility_name, reason, urgency
     * @return array<string, mixed>
     */
    public function refer(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  status, outcome @return array<string, mixed> */
    public function closeReferral(HospitalContext $context, string $referralId, array $input): array;

    /** @return list<array<string, mixed>> who the hospital exchanges patients with */
    public function referralPartners(HospitalContext $context, array $filters): array;
}
