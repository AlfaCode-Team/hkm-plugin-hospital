<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\Services\VitalSigns;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Domain\ValueObjects\VisitType;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * The patient's path through the building — SRS 4, and 5.2 to 5.5.
 *
 * THE RULE THAT SHAPES EVERY WRITE HERE: an order and its charge are ONE
 * transaction, under ONE revision.
 *
 * 4.1 step 4 says lab tests are billed when ordered. A test ordered whose
 * charge failed to land is revenue the hospital never learns it lost; a charge
 * whose order failed is a patient paying for a test nobody will run. Both are
 * silent. So {@see BillingServiceContract::charge()} takes the stamp this
 * service is already holding, rather than opening a transaction of its own.
 */
final readonly class VisitService implements VisitServiceContract
{
    public function __construct(
        private VisitRepository $visits,
        private PatientRepository $patients,
        private OrderRepository $orders,
        private CatalogRepository $catalog,
        private StockRepository $stock,
        private BillingRepository $bills,
        private BillingServiceContract $billing,
        private SequenceRepository $sequences,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private UnitOfWork $work,
        /**
         * The allergy check. NULLABLE for the reason the other optional
         * collaborators in this module are: a deployment whose clinical-extras
         * tables have not been migrated must still be able to prescribe. No
         * check is the behaviour v1 had, and it is not made worse by this
         * class existing.
         */
        private ?ClinicalServiceContract $clinical = null,
        /**
         * Staff accounts, read-only, so reception can name the doctor a visit
         * is for. NULLABLE for the reason `clinical` is: a deployment that has
         * not wired it opens visits exactly as it did before, with the doctor
         * left for whoever writes the consultation to claim.
         */
        private ?UserRepository $users = null,
    ) {
    }

    public function queue(HospitalContext $context, string $queue): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $status = VisitStatus::forQueue($queue);
        $branch = $context->branchFilterFor('visits');
        $rows   = $this->visits->queue($branch, $status);
        $now    = $this->work->now();

        // What the cashier has taken on each of these visits, for the whole
        // page in one query. Without it the doctor's queue can say a fee is
        // required but not whether it is settled, which would make every row
        // look blocked — and asking per row is thirty queries on a screen that
        // refreshes on a timer.
        $paid = $this->bills->paidForVisits(array_column($rows, 'id'), $branch);

        return array_map(function (array $row) use ($now, $paid): array {
            // FR-3.1 wants the waiting time on the doctor's queue. Computed
            // here rather than in SQL: the four supported drivers each spell
            // date arithmetic differently and none of them portably.
            $since = new \DateTimeImmutable((string) $row['created_at']);
            $row['waitingMinutes'] = max(0, (int) floor(($now->getTimestamp() - $since->getTimestamp()) / 60));

            // Through the ENTITY, so the queue and the gate cannot disagree
            // about what is owed. A badge that said "paid" over a door that
            // refuses is worse than no badge.
            $row['feeOutstanding'] = Visit::reconstitute($row)
                ->feeOutstanding((int) ($paid[(string) $row['id']] ?? 0));

            return $row;
        }, $rows);
    }

    public function queueCounts(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        return $this->visits->queueCounts($context->branchFilterFor('visits'));
    }

    public function search(HospitalContext $context, array $filters): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $paging   = Input::paging($filters);
        $statuses = $filters['statuses'] ?? [];

        if (\is_string($statuses)) {
            $statuses = array_values(array_filter(array_map('trim', explode(',', $statuses))));
        }

        // Validated against the enum before they reach SQL, so a typo is a
        // clear refusal rather than a query that quietly matches nothing.
        $statuses = array_map(static fn(string $s): string => VisitStatus::parse($s)->value, (array) $statuses);

        $result = $this->visits->search(
            $context->branchFilterFor('visits'),
            [
                'statuses'   => $statuses,
                'patient_id' => $filters['patient_id'] ?? null,
                'type'       => ($filters['type'] ?? '') === '' ? null : VisitType::parse((string) $filters['type'])->value,
                'doctor_id'  => $filters['doctor_id'] ?? null,
                'from'       => Input::date($filters, 'from', required: false),
                'to'         => Input::date($filters, 'to', required: false),
                'q'          => (string) ($filters['q'] ?? ''),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function show(HospitalContext $context, string $id): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $visit  = $this->requireVisit($context, $id);
        $branch = $context->branchFilterFor('visits');

        $labOrders = $this->orders->labOrdersFor($id);

        // The results ride along with their order. A lab screen that fetched
        // them per row would be one query per test on a queue of thirty.
        foreach ($labOrders as $i => $order) {
            $labOrders[$i]['results'] = $this->orders->resultsFor((string) $order['id']);
        }

        $prescriptions = $this->orders->prescriptionsFor($id);

        foreach ($prescriptions as $i => $prescription) {
            $prescriptions[$i]['items'] = $this->orders->prescriptionItems((string) $prescription['id']);
        }

        $bill = $this->bills->findForVisit($id, $branch);

        // What the gate on the doctor's door would say, carried on the visit
        // itself so the screen can show it beside the status rather than
        // leaving the doctor to compare a fee against a bill by eye. Zero
        // whenever nothing is owed, which includes every visit opened before
        // the fee existed.
        $visit['feeOutstanding'] = Visit::reconstitute($visit)
            ->feeOutstanding((int) ($bill['paid'] ?? 0));

        return [
            'visit'         => $visit,
            'vitals'        => $this->visits->vitalsFor($id),
            'consultations' => $this->visits->consultationsFor($id),
            'labOrders'     => $labOrders,
            'procedures'    => $this->orders->procedureOrdersFor($id),
            'prescriptions' => $prescriptions,
            'bill'          => $bill,
            'statusHistory' => $this->visits->statusHistory($id),
            // FR-3.2: "vitals and previous visit history on one screen."
            'history'       => $this->visits->historyFor((string) $visit['patient_id'], $branch, 10),
        ];
    }

    /**
     * The doctors this branch can hand a visit to.
     *
     * Gated on `visits`/view, NOT on `admin`: the person who needs this list
     * is the clerk opening the visit, and `AdminService::users()` is the staff
     * administration screen, which reception rightly cannot reach. Naming the
     * doctor on a visit is part of opening a visit, so it is `visits` that
     * decides — the same permission as the form the picker sits on.
     *
     * @return list<array{id: string, full_name: string, username: string}>
     */
    public function doctors(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        if ($this->users === null) {
            return [];
        }

        return $this->users->listByRole($context->branchFilterFor('visits'), Role::Doctor->value);
    }

    /**
     * The consultations this branch charges for, and what each one costs.
     *
     * FR-6.4 names them: "registration, general consultation, specialist
     * consultation, admission and others". They are `hms_services` rows — there
     * is no second catalogue — and the administrator adds them on the Services
     * price list, which is where a fee belongs: it has a price history (6.5),
     * it is snapshotted onto the bill at sale time, and it is already reported
     * on. A separate consultations table would have been a fifth catalogue with
     * none of that.
     *
     * Gated on `visits`/view and NOT on `admin`, for the reason {@see doctors()}
     * is: the person who needs this list is the clerk opening the visit, and
     * `admin` is the owner and the branch administrator only. A cashier or a
     * triage nurse opening a visit can read nothing from the Services screen,
     * and asking them to type a fee's uuid is not an answer.
     *
     * ACTIVE ONLY. A consultation the hospital has withdrawn is still named on
     * last month's bills (6.5 deactivates rather than deletes), and must not be
     * sellable today.
     *
     * @return list<array<string, mixed>>
     */
    public function consultationFees(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $found = $this->catalog->search(
            CatalogKind::Service,
            $context->branchFilterFor('visits'),
            ['active_only' => true, 'service_type' => VisitServiceContract::CONSULTATION_SERVICE_TYPE],
            // Every consultation a branch offers, on one page. A price list of
            // consultations is a handful of rows — "general", "specialist",
            // "review", "antenatal" — and a picker that paged would hide the
            // one at the bottom behind a control the dialog does not draw.
            200,
            0,
        );

        return array_map(static fn(array $row): array => [
            'id'    => (string) $row['id'],
            'name'  => (string) $row['name'],
            'price' => (int) $row['price'],
        ], $found['data']);
    }

    public function open(HospitalContext $context, array $input): array
    {
        $context->assertCan('visits', AccessLevel::Create);

        if ($context->branchId === null) {
            throw new ServiceException(
                'This account is not attached to a branch, so a visit number cannot be issued.',
                layer: 'service.hospital.visits',
            );
        }

        $patientId = Input::uuid($input, 'patient_id');
        $patient   = $this->patients->find($patientId, $context->branchFilterFor('patients'));

        if ($patient === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $type = VisitType::parse((string) ($input['type'] ?? VisitType::Outpatient->value));

        // 4.3: a walk-in "may skip triage". Everyone else goes to triage, and
        // only a walk-in can be sent straight on.
        $skipTriage = Input::bool($input, 'skip_triage') && $type->maySkipTriage();
        $firstQueue = $skipTriage ? VisitStatus::WaitingDoctor : VisitStatus::WaitingTriage;

        $serviceIds = $this->uuidList($input, 'service_ids');

        // FR-3.8, from the other end. `doctor_id` has always been on the visit
        // row, but nothing could SET it until a consultation was written: the
        // first doctor to open the visit claimed it. That answers "who saw the
        // patient" and not "who is this visit for", and reception needs the
        // second one — to send a patient to the doctor they came for, and to
        // let a doctor see their own list before anyone has written anything.
        //
        // Both meanings live in the one column, and they do not fight:
        // `Visit::attendedBy()` is `??=`, so a doctor named here is NOT
        // overwritten by whoever writes the consultation, and a visit opened
        // with nobody named still behaves exactly as it did before.
        //
        // Validated against the staff list rather than trusted: an id that is
        // not an active doctor at this branch is a visit queued to nobody.
        $doctorId = Input::optionalUuid($input, 'doctor_id');

        if ($doctorId !== null) {
            $doctors = array_column($this->doctors($context), 'id');

            if (!\in_array($doctorId, $doctors, true)) {
                throw Input::refuse('doctor_id', 'That is not a doctor at this branch.');
            }
        }

        // ── THE CONSULTATION, AND WHETHER IT HAS TO BE PAID FOR FIRST ──────
        //
        // 4.1 step 1 already charged "the registration or consultation fee if
        // applicable" through `service_ids`. What that could not say is which
        // of those lines is the fee AT THE DOOR, and the doctor's gate needs
        // exactly that — see {@see Visit::feeOutstanding()} for why a bill's
        // balance cannot answer it.
        //
        // So the consultation is picked by itself, from the list this branch
        // actually charges for, and its price is SNAPSHOTTED onto the visit the
        // same way `hms_bill_items` snapshots a unit price (5.6): a fee raised
        // tomorrow must not change what this visit was gated on, and a fee cut
        // tomorrow must not clear it retrospectively.
        //
        // Validated against `consultationFees()` rather than the whole
        // catalogue, which refuses two different mistakes with one check: a
        // service id that is not a consultation at all (the admission fee), and
        // one that was withdrawn from the price list.
        $consultationId  = Input::optionalUuid($input, 'consultation_service_id');
        $consultationFee = 0;

        if ($consultationId !== null) {
            $fees  = $this->consultationFees($context);
            $index = array_column($fees, 'price', 'id');

            if (!\array_key_exists($consultationId, $index)) {
                throw Input::refuse(
                    'consultation_service_id',
                    'That is not a consultation on this branch\'s price list.',
                );
            }

            $consultationFee = (int) $index[$consultationId];

            // Charged on the SAME transaction as the visit, through the same
            // path as any other fee — so there is no visit without its fee and
            // no fee without its visit, and the double-click guard in
            // `chargeServiceLines()` covers it too. Merged rather than charged
            // separately so that naming the consultation in `service_ids` as
            // well cannot bill it twice.
            $serviceIds = array_values(array_unique([...$serviceIds, $consultationId]));
        }

        // THE TICK, AND WHY ITS DEFAULT IS "YES". Reception decides, because
        // reception is who knows: a staff member's review, a follow-up inside
        // the free window and an NGO-funded clinic day are all consultations
        // that are seen without money changing hands, and none of them is
        // visible from the catalogue row.
        //
        // The default is true because forgetting the tick in the two cases
        // fails very differently. Defaulting it OFF means a clerk who forgets
        // lets every patient through free, silently, and the hospital finds out
        // in the month-end report. Defaulting it ON means a clerk who forgets
        // sends a patient who should not have paid to the cashier, who is
        // standing there and can say so. `Visit::open()` then drops the flag
        // when the fee is zero, so a free consultation is never "awaiting" a
        // payment that could not exist.
        $feeRequired = Input::bool($input, 'fee_required', default: true);

        $visitId = $this->work->write($context, 'Opening a visit', function (WriteStamp $stamp) use ($context, $patientId, $type, $firstQueue, $serviceIds, $doctorId, $consultationId, $consultationFee, $feeRequired, $input): string {
            $id    = Uuid::v4()->value;
            $visit = Visit::open(
                id:          Uuid::from($id),
                visitNumber: $this->sequences->nextNumber(
                    (string) $context->branchId,
                    $context->branchCode,
                    'visit',
                    $stamp->at,
                ),
                patientId:   Uuid::from($patientId),
                type:        $type,
                at:          $stamp->instant(),
                consultationServiceId: $consultationId,
                consultationFee:       $consultationFee,
                feeRequired:           $feeRequired,
            );

            $visit->moveTo($firstQueue, $context->userId, $context->roles, $stamp->instant(), 'Registered at reception');

            if ($doctorId !== null) {
                $visit->attendedBy($doctorId);
            }

            $row = $visit->toRow();
            $row['complaint'] = Input::optionalString($input, 'complaint', 255);

            $this->visits->insert($row, $stamp);

            foreach ($visit->releaseStatusChanges() as $change) {
                $this->visits->logStatus([
                    'id'          => Uuid::v4()->value,
                    'visit_id'    => $id,
                    'from_status' => $change['from'],
                    'status'      => $change['status'],
                    'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                    'changed_at'  => $change['changed_at'],
                    'note'        => $change['note'],
                    'is_manual'   => $change['manual'] ? 1 : 0,
                ], $stamp);
            }

            // 4.1 step 1: "Charge the registration or consultation fee if
            // applicable." Inside the same transaction as the visit, so there
            // is no visit without its fee and no fee without its visit.
            if ($serviceIds !== []) {
                $this->chargeServiceLines($context, $stamp, $id, $serviceIds);
            }

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'visit.opened',
            'visit', $visitId, ['patient_id' => $patientId, 'type' => $type->value],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId);
    }

    public function moveTo(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('visits', AccessLevel::Create);

        $row    = $this->requireVisit($context, $id);
        $target = VisitStatus::parse(Input::string($input, 'status', 24));
        $note   = Input::optionalString($input, 'note', 255) ?? '';

        // THE GATE, on the other door into the consultation. `saveConsultation()`
        // is how a doctor normally opens a visit, and it is guarded there — but
        // the status can also be moved by hand (4.2 lets a receptionist step
        // outside the normal path), and a visit parked on `in_consultation`
        // while the fee is unpaid is the same patient in the same chair with a
        // status that says the gate was passed.
        //
        // Only this one target. Moving an unpaid visit onward to the CASHIER is
        // the whole point of the queue, and gating `waiting_payment` would trap
        // the visit where it stands.
        if ($target === VisitStatus::InConsultation) {
            $this->assertFeeCleared($context, Visit::reconstitute($row), $id);
        }

        $this->work->write($context, 'Moving a visit', function (WriteStamp $stamp) use ($context, $id, $row, $target, $note): void {
            // Reconstituted and moved through the entity, not by writing the
            // column: the entity is where "a finished visit cannot be
            // reopened" lives, and a direct UPDATE would walk straight past it.
            $visit = Visit::reconstitute($row);
            $visit->moveTo($target, $context->userId, $context->roles, $stamp->instant(), $note);

            $this->visits->update($id, [
                'status'        => $visit->status()->value,
                'discharged_at' => $visit->dischargedAt(),
            ], $stamp);

            foreach ($visit->releaseStatusChanges() as $change) {
                $this->visits->logStatus([
                    'id'          => Uuid::v4()->value,
                    'visit_id'    => $id,
                    'from_status' => $change['from'],
                    'status'      => $change['status'],
                    'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                    'changed_at'  => $change['changed_at'],
                    'note'        => $change['note'],
                    'is_manual'   => $change['manual'] ? 1 : 0,
                ], $stamp);
            }
        });

        return $this->show($context, $id);
    }

    public function recordVitals(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('vitals', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Recording vitals');

        $weight = Input::decimal($input, 'weight', min: 0.1, max: 500.0);
        $height = Input::decimal($input, 'height', min: 10.0, max: 260.0);

        $measurements = [
            'weight'       => $weight,
            'height'       => $height,
            'bmi'          => VitalSigns::bmi($weight, $height),
            'temperature'  => Input::decimal($input, 'temperature', min: 25.0, max: 45.0),
            'bp_systolic'  => Input::int($input, 'bp_systolic', min: 40, max: 300, required: false),
            'bp_diastolic' => Input::int($input, 'bp_diastolic', min: 20, max: 200, required: false),
            'pulse'        => Input::int($input, 'pulse', min: 20, max: 300, required: false),
            'resp_rate'    => Input::int($input, 'resp_rate', min: 4, max: 90, required: false),
            'spo2'         => Input::decimal($input, 'spo2', min: 30.0, max: 100.0),
            'blood_sugar'  => Input::decimal($input, 'blood_sugar', min: 0.5, max: 60.0),
            // Mid-upper arm circumference, in cm. A MEASUREMENT like the
            // others, so it belongs in this array and not with the assessment
            // below: it counts toward "record at least one", and a nurse who
            // took only a MUAC on a child has recorded vitals.
            'muac'         => Input::decimal($input, 'muac', min: 5.0, max: 60.0),
        ];

        if (array_filter($measurements, static fn(mixed $v): bool => $v !== null) === []) {
            throw Input::refuse('weight', 'Record at least one measurement.');
        }

        // ── THE NURSE'S ASSESSMENT, WHICH IS NOT A MEASUREMENT ──────────────
        // Graded by looking rather than read off an instrument, which is why
        // each is a word and not a number — see the column comments in
        // `2026_12_01_000007_create_hms_clinical_extras`. They are kept out of
        // `$measurements` on purpose: an assessment alone is not a set of
        // vitals, so it must not satisfy the "at least one measurement" check
        // above, and `VitalSigns::abnormal()` has no range to compare it to.
        //
        // Each is written ONLY when its key is present. A missing key is
        // "not assessed", which is a different claim from "no oedema" and from
        // "no fever" — and the two booleans are nullable in the table for
        // exactly that reason.
        $assessment = [];

        foreach ([
            'oedema'           => 16,
            'nutrition_status' => 24,
            'nutrition_reason' => 255,
            'triage_category'  => 16,
        ] as $field => $max) {
            if (\array_key_exists($field, $input)) {
                $assessment[$field] = Input::optionalString($input, $field, $max);
            }
        }

        foreach (['has_fever', 'pv_bleeding'] as $field) {
            if (\array_key_exists($field, $input)) {
                $assessment[$field] = Input::bool($input, $field) ? 1 : 0;
            }
        }

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $abnormal = VitalSigns::abnormal($measurements, $settings->vitalRanges());

        $vitalsId = $this->work->write($context, 'Recording vitals', function (WriteStamp $stamp) use ($context, $visitId, $visit, $measurements, $assessment, $input): string {
            $id = Uuid::v4()->value;

            $this->visits->insertVitals([
                'id'          => $id,
                'visit_id'    => $visitId,
                'notes'       => Input::optionalString($input, 'notes', 2000),
                'recorded_at' => $stamp->at,
                'recorded_by' => $context->userId,
            ] + $measurements + $assessment, $stamp);

            // 4.1 step 2: "The visit moves to the Doctor queue." Only from the
            // triage queue — vitals taken again on an inpatient must not drag
            // the visit back out of the lab.
            if ($visit->status() === VisitStatus::WaitingTriage) {
                $visit->moveTo(VisitStatus::WaitingDoctor, $context->userId, $context->roles, $stamp->instant(), 'Vitals recorded');

                $this->visits->update($visitId, ['status' => $visit->status()->value], $stamp);

                foreach ($visit->releaseStatusChanges() as $change) {
                    $this->visits->logStatus([
                        'id'          => Uuid::v4()->value,
                        'visit_id'    => $visitId,
                        'from_status' => $change['from'],
                        'status'      => $change['status'],
                        'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                        'changed_at'  => $change['changed_at'],
                        'note'        => $change['note'],
                        'is_manual'   => $change['manual'] ? 1 : 0,
                    ], $stamp);
                }
            }

            return $id;
        });

        $vitals = $this->visits->vitalsFor($visitId);

        return [
            'vitals'   => $vitals[0] ?? ['id' => $vitalsId],
            // FR-2.4: what to show in a warning colour. Returned rather than
            // stored, so changing a threshold re-colours the history too.
            'abnormal' => $abnormal,
            'visit'    => $this->requireVisit($context, $visitId),
        ];
    }

    public function saveConsultation(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('A consultation');

        // THE GATE. Before the entity is touched and before the transaction is
        // opened, so an unpaid visit is refused having written nothing — not
        // even the consultation row that would have claimed the doctor's name.
        $this->assertFeeCleared($context, $visit, $visitId);

        $fields = [
            'complaints'  => Input::optionalString($input, 'complaints', 4000),
            'examination' => Input::optionalString($input, 'examination', 4000),
            'diagnosis'   => Input::optionalString($input, 'diagnosis', 4000),
            'notes'       => Input::optionalString($input, 'notes', 4000),
        ];

        $close = Input::bool($input, 'close');

        $this->work->write($context, 'Saving a consultation', function (WriteStamp $stamp) use ($context, $visitId, $visit, $fields, $close): void {
            $existing = $this->visits->openConsultation($visitId);

            if ($existing === null) {
                $this->visits->insertConsultation([
                    'id'         => Uuid::v4()->value,
                    'visit_id'   => $visitId,
                    'doctor_id'  => $context->userId,
                    'started_at' => $stamp->at,
                    'closed_at'  => $close ? $stamp->at : null,
                ] + $fields, $stamp);
            } else {
                $this->visits->updateConsultation((string) $existing['id'], $fields + [
                    'closed_at' => $close ? $stamp->at : null,
                ], $stamp);
            }

            // FR-3.8: record which doctor attended. The FIRST doctor to open
            // it owns it — a later doctor picking the visit up does not rewrite
            // who saw the patient.
            $visit->attendedBy($context->userId);

            $columns = ['doctor_id' => $visit->doctorId()];

            if ($visit->status() === VisitStatus::WaitingDoctor || $visit->status() === VisitStatus::LabDone) {
                $visit->moveTo(VisitStatus::InConsultation, $context->userId, $context->roles, $stamp->instant(), 'Doctor opened the visit');
                $columns['status'] = $visit->status()->value;
            }

            $this->visits->update($visitId, $columns, $stamp);

            $this->logChanges($visitId, $visit, $stamp);
        });

        return $this->show($context, $visitId);
    }

    public function orderLabTests(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('lab', AccessLevel::Create);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Ordering a lab test');

        $testIds = $this->uuidList($input, 'lab_test_ids', min: 1);
        $tests   = $this->catalog->findMany(CatalogKind::LabTest, $testIds, $context->branchFilterFor('lab'));

        $missing = array_values(array_diff($testIds, array_keys($tests)));

        if ($missing !== []) {
            throw Input::refuse('lab_test_ids', sprintf('%d of the tests chosen are not in the catalogue.', \count($missing)));
        }

        $this->work->write($context, 'Ordering lab tests', function (WriteStamp $stamp) use ($context, $visitId, $row, $visit, $testIds, $tests): void {
            $lines = [];

            foreach ($testIds as $testId) {
                $test    = $tests[$testId];
                $orderId = Uuid::v4()->value;

                $this->orders->insertLabOrder([
                    'id'           => $orderId,
                    'order_no'     => $this->sequences->nextNumber(
                        (string) $context->branchId,
                        $context->branchCode,
                        'lab_order',
                        $stamp->at,
                    ),
                    'visit_id'     => $visitId,
                    'patient_id'   => (string) $row['patient_id'],
                    'lab_test_id'  => $testId,
                    // Snapshotted: renaming a test next month must not change
                    // what this order says it was.
                    'test_name'    => (string) $test['name'],
                    'ordered_by'   => $context->userId,
                    'status'       => 'ordered',
                    'ordered_at'   => $stamp->at,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::LabTest,
                    itemId:      $testId,
                    description: (string) $test['name'],
                    quantity:    1,
                    unitPrice:   Money::of((int) $test['price']),
                    sourceId:    $orderId,
                );
            }

            // 4.1 step 4: "Lab tests are billed when ordered." Same stamp, same
            // transaction — see the class note.
            $this->billing->charge($context, $stamp, $visitId, $lines);

            $visit->moveTo(VisitStatus::WaitingLab, $context->userId, $context->roles, $stamp->instant(), 'Lab tests ordered');
            $this->visits->update($visitId, ['status' => $visit->status()->value], $stamp);
            $this->logChanges($visitId, $visit, $stamp);
        });

        return $this->show($context, $visitId);
    }

    public function orderProcedures(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('procedures', AccessLevel::Create);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Ordering a procedure');

        $procedureIds = $this->uuidList($input, 'procedure_ids', min: 1);
        $procedures   = $this->catalog->findMany(CatalogKind::Procedure, $procedureIds, $context->branchFilterFor('procedures'));

        if (array_diff($procedureIds, array_keys($procedures)) !== []) {
            throw Input::refuse('procedure_ids', 'One or more procedures are not in the catalogue.');
        }

        $notes = Input::optionalString($input, 'notes', 2000);

        $this->work->write($context, 'Ordering procedures', function (WriteStamp $stamp) use ($context, $visitId, $row, $procedureIds, $procedures, $notes): void {
            $lines = [];

            foreach ($procedureIds as $procedureId) {
                $procedure = $procedures[$procedureId];
                $orderId   = Uuid::v4()->value;

                $this->orders->insertProcedureOrder([
                    'id'             => $orderId,
                    'visit_id'       => $visitId,
                    'patient_id'     => (string) $row['patient_id'],
                    'procedure_id'   => $procedureId,
                    'procedure_name' => (string) $procedure['name'],
                    'ordered_by'     => $context->userId,
                    'ordered_at'     => $stamp->at,
                    'status'         => 'ordered',
                    'notes'          => $notes,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::Procedure,
                    itemId:      $procedureId,
                    description: (string) $procedure['name'],
                    quantity:    1,
                    unitPrice:   Money::of((int) $procedure['price']),
                    sourceId:    $orderId,
                );
            }

            // FR-5.3: "Must add the procedure charge to the visit bill when
            // ordered." Not when performed — a dressing ordered and then
            // refused by the patient is still a conversation at the counter,
            // not a charge that silently never appeared.
            $this->billing->charge($context, $stamp, $visitId, $lines);
        });

        return $this->show($context, $visitId);
    }

    public function performProcedure(HospitalContext $context, string $orderId, array $input): array
    {
        $context->assertCan('procedures', AccessLevel::All);

        $order = $this->orders->findProcedureOrder($orderId, $context->branchFilterFor('procedures'));

        if ($order === null) {
            throw new ServiceException('That procedure order was not found.', layer: 'service.hospital.procedures', code: 404);
        }

        if ($order['status'] === 'done') {
            throw new \DomainException('That procedure is already recorded as done.');
        }

        $notes = Input::optionalString($input, 'notes', 2000);

        $this->work->write($context, 'Recording a procedure', function (WriteStamp $stamp) use ($context, $orderId, $order, $notes): void {
            $this->orders->updateProcedureOrder($orderId, [
                'status'       => 'done',
                'performed_by' => $context->userId,
                'performed_at' => $stamp->at,
                // The nurse's note is APPENDED to the doctor's, not written
                // over it: the order said what to do and the note says what was
                // done, and both belong in the record.
                'notes'        => $this->mergeNotes($order['notes'] ?? null, $notes),
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'procedure.performed',
            'procedure_order', $orderId, ['procedure' => $order['procedure_name']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->orders->findProcedureOrder($orderId, $context->branchFilterFor('procedures')) ?? [];
    }

    public function procedureQueue(HospitalContext $context): array
    {
        $context->assertCan('procedures', AccessLevel::View);

        return $this->orders->procedureQueue($context->branchFilterFor('procedures'), ['ordered']);
    }

    public function prescribe(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Prescribing');

        $items       = Input::rows($input, 'items', min: 1, max: 50);
        $medicineIds = [];

        foreach ($items as $i => $item) {
            $medicineIds[] = Input::uuid($item, 'medicine_id');

            if (Input::int($item, 'quantity', min: 1, max: 10000) === null) {
                throw Input::refuse('items', sprintf('Line %d needs a quantity.', $i + 1));
            }
        }

        $medicines = $this->catalog->findMany(CatalogKind::Medicine, $medicineIds, $context->branchFilterFor('stock'));

        if (array_diff($medicineIds, array_keys($medicines)) !== []) {
            throw Input::refuse('items', 'One or more medicines are not in the catalogue.');
        }

        // FR-3.6: "show current stock status while prescribing". Read, reported
        // and NOT enforced: a doctor must be able to prescribe what the patient
        // needs even when the pharmacy is out of it, and FR-7.6's block belongs
        // at the point of DISPENSING, where the shelf is actually emptied.
        $onHand = $this->stock->onHandFor($medicineIds, $context->branchFilterFor('stock'));

        $prescriptionId = $this->work->write($context, 'Prescribing', function (WriteStamp $stamp) use ($context, $visitId, $row, $items, $medicines): string {
            $id    = Uuid::v4()->value;
            $lines = [];

            $this->orders->insertPrescription([
                'id'            => $id,
                'visit_id'      => $visitId,
                'patient_id'    => (string) $row['patient_id'],
                'prescribed_by' => $context->userId,
                'prescribed_at' => $stamp->at,
                'status'        => 'pending',
            ], $stamp);

            foreach ($items as $item) {
                $medicineId = Input::uuid($item, 'medicine_id');
                $medicine   = $medicines[$medicineId];
                $itemId     = Uuid::v4()->value;
                $quantity   = (int) Input::int($item, 'quantity', min: 1, max: 10000);

                $this->orders->insertPrescriptionItem([
                    'id'                 => $itemId,
                    'prescription_id'    => $id,
                    'medicine_id'        => $medicineId,
                    'medicine_name'      => trim(sprintf(
                        '%s %s %s',
                        (string) $medicine['name'],
                        (string) ($medicine['strength'] ?? ''),
                        (string) ($medicine['form'] ?? ''),
                    )),
                    'quantity'           => $quantity,
                    'dose'               => Input::optionalString($item, 'dose', 64),
                    'frequency'          => Input::optionalString($item, 'frequency', 64),
                    'duration'           => Input::optionalString($item, 'duration', 64),
                    'unit_price'         => (int) $medicine['sell_price'],
                    'dispensed'          => 0,
                    'dispensed_quantity' => 0,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::Medicine,
                    itemId:      $medicineId,
                    description: (string) $medicine['name'],
                    quantity:    $quantity,
                    unitPrice:   Money::of((int) $medicine['sell_price']),
                    sourceId:    $itemId,
                    // Snapshotted so 8.2's "medicine margin (sell minus buy
                    // price)" uses the cost that applied on the day, not
                    // whatever the supplier charges by the time the report runs.
                    unitCost:    Money::of((int) ($medicine['buy_price'] ?? 0)),
                );
            }

            // 4.1 step 6: the cashier sees "consultation, tests, procedures and
            // prescribed medicine" on one bill, and step 7 dispenses only AFTER
            // payment. So the charge belongs here, at prescribing — not at
            // dispensing, which would leave the cashier with nothing to charge
            // for and the pharmacy handing out medicine on credit.
            //
            // A prescription the patient chooses to fill elsewhere is handled
            // the way FR-9.8 handles every correction: the line is voided with
            // a reason. It is not handled by never charging in the first place.
            $this->billing->charge($context, $stamp, $visitId, $lines);

            return $id;
        });

        return $this->show($context, $visitId) + [
            'prescriptionId' => $prescriptionId,
            'stockOnHand'    => $onHand,
            // WARNS, never refuses. A doctor who knows the patient tolerated a
            // test dose last month must be able to prescribe anyway — a system
            // that made that impossible would be worked around by deleting the
            // allergy, which loses the warning for everybody afterwards.
            //
            // Returned WITH the prescription rather than instead of it, so the
            // client shows the warning beside what was written and the doctor
            // can act on it now.
            'allergyWarnings' => $this->allergyWarnings($context, (string) $row['patient_id'], $medicineIds),
        ];
    }

    public function chargeServices(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::Create);

        $this->requireVisit($context, $visitId);
        $serviceIds = $this->uuidList($input, 'service_ids', min: 1);

        $this->work->write($context, 'Adding a charge', function (WriteStamp $stamp) use ($context, $visitId, $serviceIds): void {
            $this->chargeServiceLines($context, $stamp, $visitId, $serviceIds);
        });

        return $this->show($context, $visitId);
    }

    /**
     * Refuse to open a consultation that has not been paid for.
     *
     * The rule itself is {@see Visit::assertConsultationFeeCleared()} — in the
     * entity, with "a finished visit cannot be reopened", because it is a fact
     * about a visit and not a policy of this service. What lives here is the
     * one thing the entity cannot know: how much the cashier has taken.
     *
     * READ WITH THE `visits` FILTER, not `billing`. A doctor holds nothing at
     * all on `billing` (the matrix is blank for the role), so a billing-scoped
     * read would hand back null for the very bill the gate is about and the
     * fee would read as unpaid for every doctor in the building. The bill is
     * being read here as part of the visit — the same way {@see show()} reads
     * it — not as a billing screen, and the only field taken off it is `paid`.
     *
     * A VOIDED BILL reads as null and therefore as nothing paid, which is
     * correct: voiding a bill (6.6) unwinds the charge, so there is no longer a
     * settled consultation fee behind it.
     */
    private function assertFeeCleared(HospitalContext $context, Visit $visit, string $visitId): void
    {
        if (!$visit->feeRequired()) {
            return;
        }

        $bill = $this->bills->findForVisit($visitId, $context->branchFilterFor('visits'));

        $visit->assertConsultationFeeCleared((int) ($bill['paid'] ?? 0));
    }

    /**
     * Put a set of catalogue services on a visit's bill.
     *
     * Called from inside an open transaction. Each line's `sourceId` is the
     * visit plus the service, so charging the same consultation fee twice by a
     * double-click charges once — while a GENUINE second fee (a second
     * consultation on an inpatient's stay) is a different service id or a
     * different visit and still lands.
     *
     * @param list<string> $serviceIds
     */
    private function chargeServiceLines(HospitalContext $context, WriteStamp $stamp, string $visitId, array $serviceIds): void
    {
        $services = $this->catalog->findMany(CatalogKind::Service, $serviceIds, $context->branchFilterFor('billing'));

        if (array_diff($serviceIds, array_keys($services)) !== []) {
            throw Input::refuse('service_ids', 'One or more fees are not in the catalogue.');
        }

        $lines = [];

        foreach ($serviceIds as $serviceId) {
            $service = $services[$serviceId];

            $lines[] = ChargeLine::of(
                type:        BillItemType::Service,
                itemId:      $serviceId,
                description: (string) $service['name'],
                quantity:    1,
                unitPrice:   Money::of((int) $service['price']),
                sourceId:    substr(hash('sha256', $visitId . '|' . $serviceId), 0, 36),
            );
        }

        $this->billing->charge($context, $stamp, $visitId, $lines);
    }

    private function logChanges(string $visitId, Visit $visit, WriteStamp $stamp): void
    {
        foreach ($visit->releaseStatusChanges() as $change) {
            $this->visits->logStatus([
                'id'          => Uuid::v4()->value,
                'visit_id'    => $visitId,
                'from_status' => $change['from'],
                'status'      => $change['status'],
                'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                'changed_at'  => $change['changed_at'],
                'note'        => $change['note'],
                'is_manual'   => $change['manual'] ? 1 : 0,
            ], $stamp);
        }
    }

    /**
     * @param  array<string, mixed> $input
     * @return list<string>
     */
    private function uuidList(array $input, string $field, int $min = 0): array
    {
        $raw = $input[$field] ?? [];

        if (\is_string($raw)) {
            $raw = array_filter(array_map('trim', explode(',', $raw)));
        }

        if (!\is_array($raw)) {
            throw Input::refuse($field, 'Expected a list.');
        }

        $ids = [];

        foreach (array_values($raw) as $value) {
            $id = trim((string) $value);

            if ($id === '') {
                continue;
            }

            if (!Uuid::looksValid($id)) {
                throw Input::refuse($field, 'One of the references is not valid.');
            }

            $ids[] = strtolower($id);
        }

        $ids = array_values(array_unique($ids));

        if (\count($ids) < $min) {
            throw Input::refuse($field, 'Choose at least one.');
        }

        return $ids;
    }

    private function mergeNotes(?string $existing, ?string $added): ?string
    {
        $existing = trim((string) $existing);
        $added    = trim((string) $added);

        return match (true) {
            $added === ''    => $existing === '' ? null : $existing,
            $existing === '' => $added,
            default          => mb_substr($existing . "\n" . $added, 0, 4000),
        };
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $id): array
    {
        $visit = $this->visits->findWithPatient($id, $context->branchFilterFor('visits'));

        if ($visit === null) {
            throw new ServiceException(
                'That visit was not found.',
                layer:   'service.hospital.visits',
                context: ['id' => $id],
                code:    404,
            );
        }

        return $visit;
    }

    /**
     * What this patient's allergies say about what was just prescribed.
     *
     * NEVER THROWS. A failure to check is not a reason to lose the
     * prescription — the medicines are already written and the stock is
     * already reserved by the time this runs. An empty list is the same
     * answer v1 gave, and the client shows no warning rather than an error.
     *
     * @param  list<string> $medicineIds
     * @return array<string, array<string, mixed>>
     */
    private function allergyWarnings(HospitalContext $context, string $patientId, array $medicineIds): array
    {
        if ($this->clinical === null) {
            return [];
        }

        try {
            return $this->clinical->allergyWarningsFor($context, $patientId, $medicineIds);
        } catch (\Throwable) {
            return [];
        }
    }
}
