<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Maternity: the antenatal register, the antenatal contacts, the delivery, the
 * newborns and the postnatal follow-up.
 *
 * The department sits ON the existing records. An antenatal contact is a visit,
 * a delivery is made during an admission, and a newborn is a patient. Every
 * write here that touches a bill goes through {@see BillingServiceContract} and
 * every write that creates a patient goes through {@see PatientServiceContract}.
 *
 * Nothing in this contract hard-deletes. Voids take a reason, and a maternal
 * death or a stillbirth is an outcome that stays on the record.
 */
interface MaternityServiceContract
{
    // ── The ANC register ─────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  status, high_risk, patient_id, edd_from, edd_to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function pregnancies(HospitalContext $context, array $filters): array;

    /**
     * Open an episode. The due date is worked out from the LMP and stored; with
     * no LMP it is entered, and a scan may revise it later.
     *
     * @param  array<string, mixed> $input  patient_id, gravida, para, lmp, edd, high_risk, risk_factors, blood_group, notes
     * @return array<string, mixed>
     */
    public function openPregnancy(HospitalContext $context, array $input): array;

    /**
     * The episode, its gestation today (read from the stored due date), its
     * antenatal contacts and its deliveries with their births.
     *
     * @return array<string, mixed>
     */
    public function pregnancy(HospitalContext $context, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updatePregnancy(HospitalContext $context, string $id, array $input): array;

    /**
     * A dating scan revises the due date. The previous date is kept on the row.
     *
     * @param  array<string, mixed> $input  edd, scan_date, reason
     * @return array<string, mixed>
     */
    public function reviseDueDate(HospitalContext $context, string $id, array $input): array;

    /**
     * Close an episode that ended without a birth: terminated, or lost to follow-up.
     *
     * @param  array<string, mixed> $input  outcome, outcome_note
     * @return array<string, mixed>
     */
    public function closePregnancy(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidPregnancy(HospitalContext $context, string $id, array $input): array;

    // ── Antenatal contacts ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  pregnancy_id, patient_id, contact_no, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function ancContacts(HospitalContext $context, array $filters): array;

    /**
     * Record a contact against a visit. The HIV result is not stored here: if
     * the contact says the result is known, the screening must already exist.
     *
     * @param  array<string, mixed> $input  visit_id, contact_no, contact_date, fundal_height_cm, presentation, ...
     * @return array<string, mixed>
     */
    public function recordAncContact(HospitalContext $context, string $pregnancyId, array $input): array;

    /** @return array<string, mixed> */
    public function ancContact(HospitalContext $context, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateAncContact(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidAncContact(HospitalContext $context, string $id, array $input): array;

    // ── Deliveries ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  pregnancy_id, patient_id, mode, maternal_outcome, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function deliveries(HospitalContext $context, array $filters): array;

    /**
     * @param  array<string, mixed> $input  admission_id, delivered_at, mode, place, ...
     * @return array<string, mixed>
     */
    public function recordDelivery(HospitalContext $context, string $pregnancyId, array $input): array;

    /** @return array<string, mixed> the delivery, its births and its postnatal visits */
    public function delivery(HospitalContext $context, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateDelivery(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidDelivery(HospitalContext $context, string $id, array $input): array;

    // ── Newborns ─────────────────────────────────────────────────────────────

    /**
     * Register one baby. Creates the baby as a patient in the same transaction.
     * Twins are two calls, each with the next birth order.
     *
     * @param  array<string, mixed> $input  sex, outcome, birth_weight_g, apgar_1, apgar_5, ...
     * @return array<string, mixed>
     */
    public function registerBirth(HospitalContext $context, string $deliveryId, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateBirth(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidBirth(HospitalContext $context, string $id, array $input): array;

    // ── Postnatal ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  delivery_id, patient_id, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function postnatalVisits(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function postnatalVisit(HospitalContext $context, string $id): array;

    /**
     * @param  array<string, mixed> $input  visit_id, contact_date, maternal and newborn observations, ...
     * @return array<string, mixed>
     */
    public function recordPostnatal(HospitalContext $context, string $deliveryId, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updatePostnatal(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidPostnatal(HospitalContext $context, string $id, array $input): array;

    // ── The counts the DHIS2 return reads ────────────────────────────────────

    /**
     * ANC contacts by contact number, deliveries by mode, births by outcome,
     * low-birth-weight live births and maternal deaths, over a date range.
     *
     * @param  array<string, mixed> $filters  from, to (Y-m-d; default: this month to today)
     * @return array<string, mixed>
     */
    public function indicators(HospitalContext $context, array $filters): array;
}
