<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The blood bank: donors, donations, units, the requests that want them, the
 * bench crossmatch, and the transfusion at the bedside.
 *
 * Who may do what is in the route filters and in the service, which asserts
 * the same level before anything is written. The technician owns the fridge
 * (A); a doctor, nurse, midwife, lab or theatre member requests and records (C).
 */
interface BloodBankServiceContract
{
    // ── Donors ───────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  q, blood_group, donor_type, eligibility (eligible|ineligible|all), state (active|inactive|all), page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function donors(HospitalContext $context, array $filters): array;

    /**
     * One donor, with the eligibility answer and the donation history.
     *
     * @return array{donor: array<string, mixed>, eligibility: array<string, mixed>, donations: list<array<string, mixed>>}
     */
    public function showDonor(HospitalContext $context, string $id): array;

    /**
     * @param  array<string, mixed> $input  full_name, date_of_birth, sex, donor_type, blood_group?, rhesus?, phone?, address?
     * @return array<string, mixed>
     */
    public function registerDonor(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  any of the register fields */
    public function updateDonor(HospitalContext $context, string $id, array $input): array;

    /**
     * Defer a donor until a date. A reactive screen defers its donor
     * indefinitely on its own; this is for every other reason.
     *
     * @param array<string, mixed> $input  until (date), reason
     */
    public function deferDonor(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function reinstateDonor(HospitalContext $context, string $id, array $input): array;

    /** Stop a donor record being used. Never a delete. @param array<string, mixed> $input  reason */
    public function deactivateDonor(HospitalContext $context, string $id, array $input): array;

    // ── Donations ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  donor_id, from, to, release_decision, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function donations(HospitalContext $context, array $filters): array;

    /** @return array{donation: array<string, mixed>, units: list<array<string, mixed>>} */
    public function showDonation(HospitalContext $context, string $id): array;

    /**
     * Record a collection. Refused if the donor is not eligible today.
     *
     * @param  array<string, mixed> $input  donor_id, volume_ml, blood_group, rhesus, notes?
     * @return array<string, mixed>
     */
    public function collect(HospitalContext $context, array $input): array;

    /**
     * Correct a collection's volume or notes. Refused once it has been screened.
     *
     * @param array<string, mixed> $input  volume_ml?, notes?
     */
    public function updateDonation(HospitalContext $context, string $id, array $input): array;

    /**
     * Record the four screens and decide the donation. A complete non-reactive
     * screen releases its quarantined units; a reactive one discards them all
     * with the reason recorded, and defers the donor indefinitely.
     *
     * @param  array<string, mixed> $input  hiv, hepatitis_b, hepatitis_c, syphilis (not_tested|non_reactive|reactive)
     * @return array{donation: array<string, mixed>, units: list<array<string, mixed>>}
     */
    public function screen(HospitalContext $context, string $id, array $input): array;

    /** Void a collection entered in error. Refused once a unit has left the fridge. @param array<string, mixed> $input  reason */
    public function voidDonation(HospitalContext $context, string $id, array $input): void;

    // ── Units ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  blood_group, component, status, expiring_by (date), q, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function units(HospitalContext $context, array $filters): array;

    /**
     * One unit, with its donation, its crossmatches and its transfusions.
     *
     * @return array{unit: array<string, mixed>, donation: ?array<string, mixed>, crossmatches: list<array<string, mixed>>, transfusions: list<array<string, mixed>>}
     */
    public function showUnit(HospitalContext $context, string $id): array;

    /**
     * Book units into the fridge from a donation. Every unit enters QUARANTINE.
     *
     * @param  array<string, mixed> $input  units: list of {unit_no, component, volume_ml, storage_location?}
     * @return list<array<string, mixed>>
     */
    public function receiveUnits(HospitalContext $context, string $donationId, array $input): array;

    /** @param array<string, mixed> $input  storage_location */
    public function moveUnit(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function quarantineUnit(HospitalContext $context, string $id, array $input): array;

    /** Leave quarantine. Refused unless the donation's screen is complete and non-reactive. */
    public function releaseUnit(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason, required */
    public function discardUnit(HospitalContext $context, string $id, array $input): array;

    /** Void a unit entered in error. Refused once it has been crossmatched or issued. @param array<string, mixed> $input  reason */
    public function voidUnit(HospitalContext $context, string $id, array $input): void;

    /**
     * Mark every shelf unit whose date has passed as expired. Returns how many.
     *
     * @return array{expired: int}
     */
    public function sweepExpired(HospitalContext $context): array;

    /**
     * The fridge board: what is available, by group and component, and how
     * much of it expires within seven days.
     *
     * @return array{asOf: string, groups: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function fridge(HospitalContext $context): array;

    // ── Requests ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  status, urgency, patient_id, from, to, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function requests(HospitalContext $context, array $filters): array;

    /** @return array{request: array<string, mixed>, crossmatches: list<array<string, mixed>>, transfusions: list<array<string, mixed>>} */
    public function showRequest(HospitalContext $context, string $id): array;

    /**
     * Raise a request for blood against an open visit. No charge is made here;
     * the charge is made when a unit actually leaves the fridge.
     *
     * @param  array<string, mixed> $input  component, units_requested, indication, urgency?, required_by?
     * @return array{request: array<string, mixed>, crossmatches: list<array<string, mixed>>, transfusions: list<array<string, mixed>>}
     */
    public function raise(HospitalContext $context, string $visitId, array $input): array;

    /** Cancel a request that has issued nothing. Releases any units it reserved. @param array<string, mixed> $input  reason */
    public function cancelRequest(HospitalContext $context, string $id, array $input): array;

    // ── Crossmatch ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  request_id, unit_id, result, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function crossmatches(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showCrossmatch(HospitalContext $context, string $id): array;

    /**
     * Record a bench crossmatch of one unit against one request. A compatible
     * result reserves the unit for that request. An ABO or Rh result the rules
     * forbid is refused, whatever the bench says.
     *
     * @param  array<string, mixed> $input  unit_id, patient_blood_group, patient_rhesus, method, result, notes?
     * @return array<string, mixed>
     */
    public function recordCrossmatch(HospitalContext $context, string $requestId, array $input): array;

    /** Only the notes may change. A result is corrected by voiding it and recording another. @param array<string, mixed> $input  notes */
    public function updateCrossmatch(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function voidCrossmatch(HospitalContext $context, string $id, array $input): void;

    // ── Issue and transfusion ────────────────────────────────────────────────

    /**
     * Issue a crossmatched unit to the patient: the unit leaves the fridge, a
     * transfusion is opened, and the unit's charge (if the hospital charges
     * for this component) is raised on the visit's bill in the same write.
     *
     * Refused without a live compatible crossmatch, when any crossmatch for this
     * unit and this patient is incompatible, when the unit has expired, and
     * when the visit is closed.
     *
     * @param  array<string, mixed> $input  unit_id
     * @return array{request: array<string, mixed>, transfusion: array<string, mixed>}
     */
    public function issue(HospitalContext $context, string $requestId, array $input): array;

    /**
     * @param  array<string, mixed> $filters  status, patient_id, request_id, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function transfusions(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showTransfusion(HospitalContext $context, string $id): array;

    /** Observations, while the transfusion is open. @param array<string, mixed> $input  observations */
    public function updateTransfusion(HospitalContext $context, string $id, array $input): array;

    /**
     * Bedside: the unit is being hung. The second checker is recorded and must
     * be someone other than the person recording it.
     *
     * @param array<string, mixed> $input  checked_by (uuid of the second checker)
     */
    public function startTransfusion(HospitalContext $context, string $id, array $input): array;

    /** Bedside: the unit is finished. @param array<string, mixed> $input  volume_transfused_ml, observations? */
    public function completeTransfusion(HospitalContext $context, string $id, array $input): array;

    /**
     * Return an issued unit that was never started. The unit goes back on the
     * shelf and the charge for it is withdrawn, which is refused if it has been paid.
     *
     * @param array<string, mixed> $input  reason
     */
    public function voidTransfusion(HospitalContext $context, string $id, array $input): void;

    // ── Reactions ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $filters  transfusion_id, severity, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function reactions(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showReaction(HospitalContext $context, string $id): array;

    /**
     * Record a reaction. Severe and haemolytic or anaphylactic reactions notify
     * the blood bank at once.
     *
     * @param  array<string, mixed> $input  reaction_type, severity, action_taken
     * @return array<string, mixed>
     */
    public function recordReaction(HospitalContext $context, string $transfusionId, array $input): array;

    /** @param array<string, mixed> $input  severity?, action_taken? */
    public function updateReaction(HospitalContext $context, string $id, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function voidReaction(HospitalContext $context, string $id, array $input): void;

    // ── Prices and setup ─────────────────────────────────────────────────────

    /**
     * Each component and what the hospital charges for it. A component with no
     * price is not charged.
     *
     * @return list<array<string, mixed>>
     */
    public function prices(HospitalContext $context): array;

    /** @param array<string, mixed> $input  price, is_active? */
    public function setPrice(HospitalContext $context, string $component, array $input): array;
}
