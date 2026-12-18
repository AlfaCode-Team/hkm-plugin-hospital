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
     * The `hms_services.service_type` that marks a price-list row as a
     * consultation, and therefore as something {@see consultationFees()} offers
     * and {@see open()} will accept.
     *
     * Declared here rather than in the service because three places have to
     * agree on the spelling: the picker that reads the list, the form on which
     * an administrator adds a consultation, and the validation that refuses a
     * service that is not one. FR-6.4 leaves `service_type` a free label, so
     * nothing in the schema can hold them together.
     */
    public const string CONSULTATION_SERVICE_TYPE = 'consultation';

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
     * `doctor_id` is OPTIONAL and names the doctor the visit is for. Left
     * out, the visit behaves exactly as it always has: the first doctor to
     * write the consultation claims it.
     *
     * `consultation_service_id` is OPTIONAL and names the consultation from
     * {@see consultationFees()} this visit is for. Given, its price is charged
     * to the visit's bill in the same transaction and SNAPSHOTTED onto the
     * visit, and `fee_required` — which DEFAULTS TO TRUE — decides whether a
     * doctor may open the visit before it is settled. A free consultation (a
     * price of zero) is never gated, whatever the tick says.
     *
     * @param  array<string, mixed> $input  patient_id, type, complaint, service_ids[], skip_triage, doctor_id, consultation_service_id, fee_required
     * @return array<string, mixed>
     */
    public function open(HospitalContext $context, array $input): array;

    /**
     * The doctors at this branch a visit can be handed to.
     *
     * Gated on `visits`/view rather than `admin`, because the person who needs
     * it is the clerk opening the visit. Active accounts only — a visit
     * assigned to somebody who cannot sign in is a visit nobody is coming for.
     *
     * @return list<array{id: string, full_name: string, username: string}>
     */
    public function doctors(HospitalContext $context): array;

    /**
     * The consultations this branch charges for, with their current prices.
     *
     * Gated on `visits`/view rather than `admin`, for the same reason
     * {@see doctors()} is: reception fills the form and cannot read the
     * Services price list. Active rows only.
     *
     * @return list<array{id: string, name: string, price: int}>
     */
    public function consultationFees(HospitalContext $context): array;

    /**
     * The lab tests this branch offers, for the doctor ordering them.
     *
     * Gated on `lab`/view, NOT `admin`. The catalogue screen is governed by
     * `CatalogService::moduleFor()`, which gives all four catalogues to the
     * owner and the branch administrator alone — so the doctor filling the
     * order form cannot read the list the form identifies rows from. Same
     * problem and same answer as {@see consultationFees()}.
     *
     * `about` carries the one extra column worth showing beside the price:
     * the sample type here, the notes on a procedure, the service type on a
     * service. One shape across the three so the console needs one row spec.
     *
     * @return list<array{id: string, name: string, price: int, about: ?string}>
     */
    public function orderableLabTests(HospitalContext $context): array;

    /**
     * The procedures this branch offers, for the doctor ordering them.
     *
     * Gated on `procedures`/view. See {@see orderableLabTests()}.
     *
     * @return list<array{id: string, name: string, price: int, about: ?string}>
     */
    public function orderableProcedures(HospitalContext $context): array;

    /**
     * The services this branch sells, for the cashier charging them.
     *
     * Gated on `billing`/view: putting a service on a bill is a billing
     * action, not clinical care. See {@see orderableLabTests()}.
     *
     * @return list<array{id: string, name: string, price: int, about: ?string}>
     */
    public function orderableServices(HospitalContext $context): array;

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
