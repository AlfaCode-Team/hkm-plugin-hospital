<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\BedBoard;
use Plugins\Hospital\Domain\Services\StayCalculator;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\AdmissionStatus;
use Plugins\Hospital\Domain\ValueObjects\BedStatus;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\DischargeType;
use Plugins\Hospital\Domain\ValueObjects\MedicationStatus;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitType;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * The ward, as a service.
 *
 * THE THREE RULES THIS CLASS EXISTS TO HOLD
 * -----------------------------------------
 * 1. A bed holds one patient. The occupancy read and the assignment write
 *    happen in ONE transaction ({@see admit()}), because the gap between
 *    "is it free" and "take it" is exactly where two clerks at handover put
 *    two patients in one bed.
 *
 * 2. The stay is charged ONCE. `charged_at` is set in the same transaction
 *    that writes the charge, and a second discharge finds it set and charges
 *    nothing. A double-clicked discharge button is a thing that happens.
 *
 * 3. Only a dose actually GIVEN moves stock. Scheduling a dose moves nothing —
 *    a chart full of due doses would otherwise empty the pharmacy on paper
 *    while the trolley is still full.
 */
final readonly class InpatientService implements InpatientServiceContract
{
    public function __construct(
        private InpatientRepository $inpatient,
        private VisitRepository $visits,
        private OrderRepository $orders,
        private CatalogRepository $catalog,
        private SettingsRepository $settingsRepository,
        private BillingServiceContract $billing,
        private StockServiceContract $stockService,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Wards and beds ───────────────────────────────────────────────────────

    public function wards(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        return $this->inpatient->wards(
            $context->branchFilterFor('inpatient'),
            Input::bool($filters, 'active_only'),
        );
    }

    public function createWard(HospitalContext $context, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::All);

        $id = Uuid::v4()->value;

        $columns = [
            'id'         => $id,
            'code'       => strtoupper(Input::string($input, 'code', 24)),
            'name'       => Input::string($input, 'name', 120),
            'ward_type'  => Input::oneOf($input, 'ward_type', [
                'general', 'private', 'maternity', 'paediatric', 'hdu', 'icu', 'isolation',
            ], default: 'general'),
            'sex_policy' => $this->sexPolicy($input),
            'floor'      => Input::optionalString($input, 'floor', 32),
            'daily_rate' => Input::money($input, 'daily_rate', required: false) ?? 0,
            'is_active'  => 1,
            'notes'      => Input::optionalString($input, 'notes', 1000),
        ];

        $this->work->write($context, 'Creating a ward', function (WriteStamp $stamp) use ($columns): void {
            $this->inpatient->insertWard($columns, $stamp);
        });

        $this->log($context, 'ward.created', 'ward', $id, ['name' => $columns['name']]);

        return $this->requireWard($context, $id);
    }

    public function updateWard(HospitalContext $context, string $wardId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::All);

        $this->requireWard($context, $wardId);

        $columns = $this->present($input, [
            'name'       => fn(): ?string => Input::optionalString($input, 'name', 120),
            'ward_type'  => fn(): string  => Input::oneOf($input, 'ward_type', [
                'general', 'private', 'maternity', 'paediatric', 'hdu', 'icu', 'isolation',
            ], default: 'general'),
            'sex_policy' => fn(): ?string => $this->sexPolicy($input),
            'floor'      => fn(): ?string => Input::optionalString($input, 'floor', 32),
            'daily_rate' => fn(): ?int    => Input::money($input, 'daily_rate', required: false),
            'notes'      => fn(): ?string => Input::optionalString($input, 'notes', 1000),
        ]);

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a ward', function (WriteStamp $stamp) use ($wardId, $columns): void {
                $this->inpatient->updateWard($wardId, $columns, $stamp);
            });

            $this->log($context, 'ward.updated', 'ward', $wardId, array_keys($columns));
        }

        return $this->requireWard($context, $wardId);
    }

    public function beds(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        return $this->inpatient->beds(
            $context->branchFilterFor('inpatient'),
            Input::optionalUuid($filters, 'ward_id'),
            Input::bool($filters, 'free_only'),
        );
    }

    public function createBed(HospitalContext $context, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::All);

        $wardId = Input::uuid($input, 'ward_id');
        $this->requireWard($context, $wardId);

        $id = Uuid::v4()->value;

        $columns = [
            'id'         => $id,
            'ward_id'    => $wardId,
            'bed_no'     => Input::string($input, 'bed_no', 24),
            'status'     => BedStatus::parse(
                Input::oneOf($input, 'status', ['available', 'cleaning', 'maintenance', 'reserved'], default: 'available'),
            )->value,
            // Absent means "inherit the ward's rate"; a typed zero means free.
            // Input::money returns null for both, so presence is what decides.
            'daily_rate' => \array_key_exists('daily_rate', $input) && trim((string) $input['daily_rate']) !== ''
                ? Input::money($input, 'daily_rate')
                : null,
            'is_active'  => 1,
            'notes'      => Input::optionalString($input, 'notes', 255),
        ];

        $this->work->write($context, 'Creating a bed', function (WriteStamp $stamp) use ($columns): void {
            $this->inpatient->insertBed($columns, $stamp);
        });

        $this->log($context, 'bed.created', 'bed', $id, ['bed_no' => $columns['bed_no'], 'ward_id' => $wardId]);

        return $this->requireBed($context, $id);
    }

    public function updateBed(HospitalContext $context, string $bedId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::All);

        $bed = $this->requireBed($context, $bedId);

        $columns = [];

        if (\array_key_exists('bed_no', $input)) {
            $columns['bed_no'] = Input::string($input, 'bed_no', 24);
        }

        if (\array_key_exists('status', $input)) {
            $status = BedStatus::parse(
                Input::oneOf($input, 'status', ['available', 'cleaning', 'maintenance', 'reserved']),
            );

            // Taking a bed out of service under a patient would leave the board
            // showing a free bed that is not free. Move the patient first.
            if (!$status->admitsPatients() && $this->inpatient->occupantOf($bedId) !== null) {
                throw Input::refuse('status', sprintf(
                    'There is a patient in %s. Move them before taking the bed out of use.',
                    BedBoard::label($bed),
                ));
            }

            $columns['status'] = $status->value;
        }

        if (\array_key_exists('daily_rate', $input)) {
            $columns['daily_rate'] = trim((string) $input['daily_rate']) === ''
                ? null
                : Input::money($input, 'daily_rate');
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 255);
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a bed', function (WriteStamp $stamp) use ($bedId, $columns): void {
                $this->inpatient->updateBed($bedId, $columns, $stamp);
            });

            $this->log($context, 'bed.updated', 'bed', $bedId, array_keys($columns));
        }

        return $this->requireBed($context, $bedId);
    }

    public function board(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $branch = $context->branchFilterFor('inpatient');
        $wardId = Input::optionalUuid($filters, 'ward_id');
        $counts = $this->inpatient->bedCounts($branch, $wardId);
        $beds   = $this->inpatient->beds($branch, $wardId);
        $now    = $this->work->stampedNow();

        // The running charge beside each occupied bed, in ONE extra query for
        // the whole board rather than one per patient.
        $admissionIds = array_values(array_filter(array_map(
            static fn(array $bed): ?string => $bed['admission_id'] === null ? null : (string) $bed['admission_id'],
            $beds,
        )));

        $assignments = $this->inpatient->assignmentsForMany($admissionIds);

        foreach ($beds as $i => $bed) {
            $beds[$i]['dailyRate'] = BedBoard::dailyRate($bed);
            $beds[$i]['occupied']  = $bed['admission_id'] !== null;

            $beds[$i]['stay'] = $bed['admission_id'] === null
                ? null
                : StayCalculator::price($assignments[(string) $bed['admission_id']] ?? [], $now);
        }

        return [
            'occupancy' => BedBoard::occupancy($counts['total'], $counts['occupied']),
            'wards'     => $this->inpatient->wards($branch, activeOnly: true),
            'beds'      => $beds,
        ];
    }

    // ── Admitting ────────────────────────────────────────────────────────────

    public function admit(HospitalContext $context, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $branch  = $context->branchFilterFor('inpatient');
        $visitId = Input::uuid($input, 'visit_id');
        $visit   = $this->visits->findWithPatient($visitId, $branch);

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        if ($this->inpatient->liveAdmissionForVisit($visitId, $branch) !== null) {
            throw Input::refuse('visit_id', 'This visit already has a patient on the ward.');
        }

        $bedId = Input::uuid($input, 'bed_id');
        $bed   = $this->requireBed($context, $bedId);

        $expectedDays = Input::int($input, 'expected_days', min: 1, max: 365, required: false);

        $admissionId = $this->work->write($context, 'Admitting a patient', function (WriteStamp $stamp) use (
            $context, $visit, $visitId, $bed, $bedId, $expectedDays, $input
        ): string {
            // THE OCCUPANCY CHECK, INSIDE THE TRANSACTION. Read any earlier and
            // two admissions racing for the last bed both see it free.
            $refusal = BedBoard::refuse(
                $bed,
                // `findWithPatient` aliases the patient's column as `sex`;
                // `admission()` aliases it as `patient_sex`. Checked, not assumed.
                $visit['sex'] ?? null,
                occupied: $this->inpatient->occupantOf($bedId) !== null,
            );

            if ($refusal !== null) {
                throw new \DomainException($refusal);
            }

            $id   = Uuid::v4()->value;
            $rate = BedBoard::dailyRate($bed);

            $this->inpatient->insertAdmission([
                'id'                    => $id,
                'admission_no'          => $this->sequences->nextNumber(
                    (string) $context->branchId,
                    $context->branchCode,
                    'admission',
                    $stamp->at,
                ),
                'visit_id'              => $visitId,
                'patient_id'            => (string) $visit['patient_id'],
                'ward_id'               => (string) $bed['ward_id'],
                'bed_id'                => $bedId,
                'admitting_doctor_id'   => $context->userId === '' ? null : $context->userId,
                'attending_doctor_id'   => Input::optionalUuid($input, 'attending_doctor_id')
                    ?? ($visit['doctor_id'] === null ? null : (string) $visit['doctor_id']),
                'admitted_at'           => $stamp->at,
                'admitted_by'           => $context->userId === '' ? null : $context->userId,
                'admission_reason'      => Input::optionalString($input, 'reason', 1000),
                'expected_days'         => $expectedDays,
                'expected_discharge_on' => $expectedDays === null
                    ? null
                    : $stamp->instant()->modify('+' . $expectedDays . ' days')->format('Y-m-d'),
                'status'                => AdmissionStatus::Admitted->value,
                'discharged_at'         => null,
                'discharged_by'         => null,
                'discharge_type'        => null,
                'discharge_notes'       => null,
                'charged_at'            => null,
                'charged_amount'        => 0,
                'charged_days'          => 0,
            ], $stamp);

            $this->inpatient->insertAssignment([
                'id'           => Uuid::v4()->value,
                'admission_id' => $id,
                'bed_id'       => $bedId,
                'ward_id'      => (string) $bed['ward_id'],
                'bed_label'    => BedBoard::label($bed),
                'daily_rate'   => $rate,
                'from_at'      => $stamp->at,
                'to_at'        => null,
                'reason'       => 'Admitted',
                'moved_by'     => $context->userId === '' ? null : $context->userId,
            ], $stamp);

            // The visit becomes an in-patient visit. 4.3 kept these two columns
            // on the visit for exactly this, and the queues read them.
            $this->visits->update($visitId, [
                'type'        => VisitType::Inpatient->value,
                'admitted_at' => $stamp->at,
            ], $stamp);

            return $id;
        });

        $this->log($context, 'admission.created', 'admission', $admissionId, [
            'visit_id' => $visitId,
            'bed'      => BedBoard::label($bed),
        ]);

        return $this->show($context, $admissionId);
    }

    public function show(HospitalContext $context, string $admissionId): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $admission   = $this->requireAdmission($context, $admissionId);
        $assignments = $this->inpatient->assignmentsFor($admissionId);
        $now         = $this->work->stampedNow();

        $pricedTo = $admission['discharged_at'] === null
            ? $now
            : (string) $admission['discharged_at'];

        return [
            'admission' => $admission + [
                'overstayDays' => StayCalculator::overstayDays(
                    $admission['expected_discharge_on'] === null ? null : (string) $admission['expected_discharge_on'],
                    $now,
                ),
            ],
            'beds'      => $assignments,
            'stay'      => StayCalculator::price($assignments, $pricedTo),
            'rounds'    => $this->inpatient->roundsFor($admissionId, 20, 0),
            'doses'     => $this->inpatient->doses(
                $context->branchFilterFor('inpatient'),
                ['admission_id' => $admissionId],
                100,
                0,
            ),
        ];
    }

    public function admissions(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $paging = Input::paging($filters);
        $where  = [
            'status'     => Input::optionalString($filters, 'status', 24),
            'ward_id'    => Input::optionalUuid($filters, 'ward_id'),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
        ];

        $from = Input::date($filters, 'from', required: false);
        $to   = Input::date($filters, 'to', required: false);

        if ($from !== null) {
            $where['from'] = $from . ' 00:00:00';
        }

        if ($to !== null) {
            $where['to'] = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
        }

        // The over-stay list. Compared against TODAY in SQL so the page total
        // is the filtered total — filtering in PHP would paginate the whole
        // ward and hand back short pages.
        if (Input::bool($filters, 'overstay_only')) {
            $where['overstay_before'] = $this->work->today();
        }

        $page = $this->inpatient->admissions(
            $context->branchFilterFor('inpatient'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        $today = $this->work->stampedNow();

        return [
            'data' => array_map(static fn(array $row): array => $row + [
                'overstayDays' => StayCalculator::overstayDays(
                    $row['expected_discharge_on'] === null ? null : (string) $row['expected_discharge_on'],
                    $today,
                ),
            ], $page['data']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
        ];
    }

    public function transferBed(HospitalContext $context, string $admissionId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $admission = $this->requireAdmission($context, $admissionId);

        if (!AdmissionStatus::parse((string) $admission['status'])->isLive()) {
            throw Input::refuse('admission', 'That patient is no longer on the ward.');
        }

        $bedId = Input::uuid($input, 'bed_id');

        if ($bedId === (string) $admission['bed_id']) {
            throw Input::refuse('bed_id', 'The patient is already in that bed.');
        }

        $bed    = $this->requireBed($context, $bedId);
        $reason = Input::optionalString($input, 'reason', 255) ?? 'Moved';

        $this->work->write($context, 'Moving a patient', function (WriteStamp $stamp) use (
            $context, $admissionId, $admission, $bed, $bedId, $reason
        ): void {
            $refusal = BedBoard::refuse(
                $bed,
                $admission['patient_sex'] ?? null,
                occupied: $this->inpatient->occupantOf($bedId) !== null,
            );

            if ($refusal !== null) {
                throw new \DomainException($refusal);
            }

            // Close the old assignment AT THE SAME INSTANT the new one opens,
            // so the midnight that decides the night's charge belongs to
            // exactly one of them. See StayCalculator.
            $this->inpatient->closeOpenAssignment($admissionId, $stamp->at, $stamp);

            $this->inpatient->insertAssignment([
                'id'           => Uuid::v4()->value,
                'admission_id' => $admissionId,
                'bed_id'       => $bedId,
                'ward_id'      => (string) $bed['ward_id'],
                'bed_label'    => BedBoard::label($bed),
                'daily_rate'   => BedBoard::dailyRate($bed),
                'from_at'      => $stamp->at,
                'to_at'        => null,
                'reason'       => $reason,
                'moved_by'     => $context->userId === '' ? null : $context->userId,
            ], $stamp);

            $this->inpatient->updateAdmission($admissionId, [
                'ward_id' => (string) $bed['ward_id'],
                'bed_id'  => $bedId,
            ], $stamp);
        });

        $this->log($context, 'admission.moved', 'admission', $admissionId, [
            'to'     => BedBoard::label($bed),
            'reason' => $reason,
        ]);

        return $this->show($context, $admissionId);
    }

    public function discharge(HospitalContext $context, string $admissionId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $admission = $this->requireAdmission($context, $admissionId);

        if (!AdmissionStatus::parse((string) $admission['status'])->isLive()) {
            throw Input::refuse('admission', 'That patient has already been discharged.');
        }

        $type  = DischargeType::parse(Input::oneOf($input, 'discharge_type', array_column(
            DischargeType::cases(),
            'value',
        ), default: 'home'));

        $notes = Input::optionalString($input, 'notes', 2000);

        // Doses still due at discharge are not left hanging on the chart: they
        // did not happen, and a chart that says "due" for ever cannot be read.
        $outstanding = $this->inpatient->doses(
            $context->branchFilterFor('inpatient'),
            ['admission_id' => $admissionId, 'status' => MedicationStatus::Due->value],
            500,
            0,
        );

        $result = $this->work->write($context, 'Discharging a patient', function (WriteStamp $stamp) use (
            $context, $admissionId, $admission, $type, $notes, $outstanding
        ): array {
            $this->inpatient->closeOpenAssignment($admissionId, $stamp->at, $stamp);

            $assignments = $this->inpatient->assignmentsFor($admissionId);
            $priced      = StayCalculator::price($assignments, $stamp->at);

            $billId = null;

            // CHARGED ONCE. `charged_at` is written in this same transaction,
            // so a discharge retried after a timeout finds it set.
            if ($admission['charged_at'] === null && $priced['amount'] > 0) {
                $lines = [];

                foreach ($priced['lines'] as $index => $line) {
                    $lines[] = ChargeLine::of(
                        BillItemType::Service,
                        null,
                        sprintf('Bed — %s (%d night%s)', $line['label'], $line['days'], $line['days'] === 1 ? '' : 's'),
                        $line['days'],
                        Money::of($line['rate']),
                        // Idempotent per BED, not per admission: a stay that
                        // moved ward produces two lines and both must survive.
                        //
                        // HASHED TO FIT. `hms_bill_items.source_id` is
                        // char(36) — one UUID wide — and `$admissionId . ':0'`
                        // is 38. SQLite's TEXT has no length, so it stored the
                        // overflow silently; MariaDB in strict mode refuses it
                        // with "Data too long for column 'source_id'" and the
                        // whole DISCHARGE fails. A deterministic digest of the
                        // same composite key keeps the per-bed idempotency and
                        // fits, which is what VisitService already does for a
                        // visit's service charges.
                        sourceId: substr(hash('sha256', $admissionId . '|' . $index), 0, 36),
                    );
                }

                $billId = $this->billing->charge($context, $stamp, (string) $admission['visit_id'], $lines);
            }

            $this->inpatient->updateAdmission($admissionId, [
                'status'          => $type->status()->value,
                'discharged_at'   => $stamp->at,
                'discharged_by'   => $context->userId === '' ? null : $context->userId,
                'discharge_type'  => $type->value,
                'discharge_notes' => $notes,
                'charged_at'      => $admission['charged_at'] ?? ($priced['amount'] > 0 ? $stamp->at : null),
                'charged_amount'  => (int) ($admission['charged_amount'] ?? 0) + $priced['amount'],
                'charged_days'    => (int) ($admission['charged_days'] ?? 0) + $priced['days'],
            ], $stamp);

            foreach ($outstanding as $dose) {
                $this->inpatient->updateDose((string) $dose['id'], [
                    'status' => MedicationStatus::Missed->value,
                    'notes'  => 'Not given — patient discharged.',
                ], $stamp);
            }

            $this->visits->update((string) $admission['visit_id'], [
                'discharged_at' => $stamp->at,
            ], $stamp);

            return ['stay' => $priced, 'billId' => $billId];
        });

        $this->log($context, 'admission.discharged', 'admission', $admissionId, [
            'type'   => $type->value,
            'days'   => $result['stay']['days'],
            'amount' => $result['stay']['amount'],
        ]);

        return $this->show($context, $admissionId) + ['charged' => $result['stay'], 'billId' => $result['billId']];
    }

    // ── Nursing ──────────────────────────────────────────────────────────────

    public function recordRound(HospitalContext $context, string $admissionId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $admission = $this->requireAdmission($context, $admissionId);
        $settings  = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $id        = Uuid::v4()->value;

        $this->work->write($context, 'Recording a nursing round', function (WriteStamp $stamp) use (
            $context, $id, $admissionId, $admission, $input, $settings
        ): void {
            $this->inpatient->insertRound([
                'id'             => $id,
                'admission_id'   => $admissionId,
                'visit_id'       => (string) $admission['visit_id'],
                'rounded_at'     => $stamp->at,
                'rounded_by'     => $context->userId === '' ? null : $context->userId,
                'shift'          => $settings->shiftWindow()->typeAt($stamp->instant())->value,
                'observations'   => Input::optionalString($input, 'observations', 4000),
                'care_given'     => Input::optionalString($input, 'care_given', 4000),
                'handover_notes' => Input::optionalString($input, 'handover_notes', 4000),
                'is_handover'    => Input::bool($input, 'is_handover') ? 1 : 0,
            ], $stamp);
        });

        return $this->inpatient->roundsFor($admissionId, 20, 0)[0] ?? [];
    }

    public function rounds(HospitalContext $context, string $admissionId, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $this->requireAdmission($context, $admissionId);
        $paging = Input::paging($filters, default: 50);

        return $this->inpatient->roundsFor($admissionId, $paging['perPage'], $paging['offset']);
    }

    public function handover(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $hours = Input::int($filters, 'hours', min: 1, max: 168, required: false) ?? 12;

        return $this->inpatient->handover(
            $context->branchFilterFor('inpatient'),
            $this->work->now()->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s'),
        );
    }

    // ── The medication record ────────────────────────────────────────────────

    public function scheduleDoses(HospitalContext $context, string $admissionId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $admission = $this->requireAdmission($context, $admissionId);

        if (!AdmissionStatus::parse((string) $admission['status'])->isLive()) {
            throw Input::refuse('admission', 'That patient is no longer on the ward.');
        }

        $rows = $this->plannedDoses($context, $input);

        $this->work->write($context, 'Scheduling doses', function (WriteStamp $stamp) use ($admissionId, $rows): void {
            foreach ($rows as $row) {
                $this->inpatient->insertDose(['admission_id' => $admissionId] + $row, $stamp);
            }
        });

        $this->log($context, 'mar.scheduled', 'admission', $admissionId, ['doses' => \count($rows)]);

        return $this->inpatient->doses(
            $context->branchFilterFor('inpatient'),
            ['admission_id' => $admissionId],
            200,
            0,
        );
    }

    public function doses(HospitalContext $context, array $filters): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $paging = Input::paging($filters, default: 100);
        $where  = [
            'admission_id' => Input::optionalUuid($filters, 'admission_id'),
            'status'       => Input::optionalString($filters, 'status', 16),
        ];

        // The default window is the shift in front of the nurse holding the
        // trolley, not everything ever charted.
        $from = Input::optionalString($filters, 'from', 19);
        $to   = Input::optionalString($filters, 'to', 19);

        if ($from === null && $to === null) {
            $where['from'] = $this->work->now()->modify('-12 hours')->format('Y-m-d H:i:s');
            $where['to']   = $this->work->now()->modify('+12 hours')->format('Y-m-d H:i:s');
        } else {
            $where['from'] = $from;
            $where['to']   = $to;
        }

        return $this->inpatient->doses(
            $context->branchFilterFor('inpatient'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );
    }

    public function recordDose(HospitalContext $context, string $doseId, array $input): array
    {
        $context->assertCan('inpatient', AccessLevel::Create);

        $branch = $context->branchFilterFor('inpatient');
        $dose   = $this->inpatient->dose($doseId, $branch);

        if ($dose === null) {
            throw Input::refuse('dose', 'That dose is not on the chart.');
        }

        if (!MedicationStatus::parse((string) $dose['status'])->isOutstanding()) {
            throw Input::refuse('dose', sprintf(
                'That dose was already recorded as %s.',
                MedicationStatus::parse((string) $dose['status'])->label(),
            ));
        }

        $status   = MedicationStatus::parse(Input::oneOf($input, 'status', [
            'given', 'missed', 'refused', 'held',
        ], default: 'given'));

        $quantity = Input::int($input, 'quantity', min: 1, max: 100, required: false)
            ?? (int) ($dose['quantity'] ?? 1);

        // A dose not given needs a reason. "Missed" with no explanation is a
        // line a doctor cannot act on and a ward cannot answer for.
        $notes = $status === MedicationStatus::Given
            ? Input::optionalString($input, 'notes', 1000)
            : Input::reason($input, 'notes');

        $this->work->write($context, 'Recording a dose', function (WriteStamp $stamp) use (
            $context, $doseId, $dose, $status, $quantity, $notes, $input
        ): void {
            $this->inpatient->updateDose($doseId, [
                'status'          => $status->value,
                'administered_at' => $stamp->at,
                'administered_by' => $context->userId === '' ? null : $context->userId,
                'quantity'        => $quantity,
                'route'           => Input::optionalString($input, 'route', 32) ?? $dose['route'],
                'notes'           => $notes,
            ], $stamp);

            // ONLY a dose actually given moves stock — see the class note.
            if ($status->consumesStock() && $dose['medicine_id'] !== null) {
                $this->stockService->take(
                    $context,
                    $stamp,
                    [['medicine_id' => (string) $dose['medicine_id'], 'quantity' => $quantity]],
                    $doseId,
                    'medication_administration',
                );
            }
        });

        $this->log($context, 'mar.recorded', 'dose', $doseId, [
            'status'   => $status->value,
            'medicine' => (string) $dose['medicine_name'],
        ]);

        return $this->inpatient->dose($doseId, $branch) ?? [];
    }

    public function doseBalances(HospitalContext $context, string $admissionId): array
    {
        $context->assertCan('inpatient', AccessLevel::View);

        $this->requireAdmission($context, $admissionId);

        return $this->inpatient->doseBalances($admissionId);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Turn the request into dose rows: either every item of a prescription, or
     * one medicine typed in directly.
     *
     * @param  array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    private function plannedDoses(HospitalContext $context, array $input): array
    {
        $branch = $context->branchFilterFor('inpatient');
        $times  = $this->doseTimes($input);
        $rows   = [];

        $prescriptionId = Input::optionalUuid($input, 'prescription_id');

        if ($prescriptionId !== null) {
            $prescription = $this->orders->findPrescription($prescriptionId, $branch);

            if ($prescription === null) {
                throw Input::refuse('prescription_id', 'That prescription was not found.');
            }

            foreach ($this->orders->prescriptionItems($prescriptionId) as $item) {
                foreach ($times as $due) {
                    $rows[] = [
                        'id'                   => Uuid::v4()->value,
                        'prescription_item_id' => (string) $item['id'],
                        'medicine_id'          => (string) $item['medicine_id'],
                        'medicine_name'        => (string) $item['medicine_name'],
                        'dose'                 => $item['dose'] === null ? null : (string) $item['dose'],
                        'due_at'               => $due,
                        'status'               => MedicationStatus::Due->value,
                        'administered_at'      => null,
                        'administered_by'      => null,
                        'quantity'             => 1,
                        'route'                => Input::optionalString($input, 'route', 32),
                        'notes'                => null,
                    ];
                }
            }

            if ($rows === []) {
                throw Input::refuse('prescription_id', 'That prescription has no items to chart.');
            }

            return $rows;
        }

        $medicineId = Input::uuid($input, 'medicine_id');
        $medicine   = $this->catalog->find(CatalogKind::Medicine, $medicineId, $branch);

        if ($medicine === null) {
            throw Input::refuse('medicine_id', 'That medicine is not in the catalogue.');
        }

        foreach ($times as $due) {
            $rows[] = [
                'id'                   => Uuid::v4()->value,
                'prescription_item_id' => null,
                'medicine_id'          => $medicineId,
                'medicine_name'        => (string) $medicine['name'],
                'dose'                 => Input::optionalString($input, 'dose', 64),
                'due_at'               => $due,
                'status'               => MedicationStatus::Due->value,
                'administered_at'      => null,
                'administered_by'      => null,
                'quantity'             => Input::int($input, 'quantity', min: 1, max: 100, required: false) ?? 1,
                'route'                => Input::optionalString($input, 'route', 32),
                'notes'                => null,
            ];
        }

        return $rows;
    }

    /**
     * When the doses fall due — either listed exactly, or generated from a
     * frequency over a number of days.
     *
     * @param  array<string, mixed> $input
     * @return list<string>
     */
    private function doseTimes(array $input): array
    {
        $explicit = $input['due_at'] ?? null;

        if (\is_array($explicit) && $explicit !== []) {
            $times = [];

            foreach (array_slice($explicit, 0, 200) as $raw) {
                $when = trim((string) $raw);

                try {
                    $times[] = (new \DateTimeImmutable($when))->format('Y-m-d H:i:s');
                } catch (\Throwable) {
                    throw Input::refuse('due_at', sprintf('"%s" is not a time I can read.', $when));
                }
            }

            return $times;
        }

        $perDay = Input::int($input, 'times_per_day', min: 1, max: 12, required: false) ?? 3;
        $days   = Input::int($input, 'days', min: 1, max: 60, required: false) ?? 1;

        // Spread across the waking day from 06:00, which is what "three times a
        // day" means on a ward: 06:00, 14:00, 22:00 — not every eight hours
        // from whenever the doctor happened to press the button.
        $start    = $this->work->now()->setTime(6, 0);
        $interval = intdiv(18, max(1, $perDay - 1 > 0 ? $perDay - 1 : 1));
        $times    = [];

        for ($day = 0; $day < $days; $day++) {
            for ($n = 0; $n < $perDay; $n++) {
                $times[] = $start
                    ->modify('+' . $day . ' days')
                    ->modify('+' . ($n * ($perDay === 1 ? 0 : $interval)) . ' hours')
                    ->format('Y-m-d H:i:s');
            }
        }

        return $times;
    }

    /**
     * Only the keys the caller actually sent, so a partial update does not
     * blank the fields it said nothing about.
     *
     * @param  array<string, mixed>            $input
     * @param  array<string, callable(): mixed> $readers
     * @return array<string, mixed>
     */
    private function present(array $input, array $readers): array
    {
        $columns = [];

        foreach ($readers as $column => $read) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $read();
            }
        }

        return $columns;
    }

    /** @param array<string, mixed> $input */
    private function sexPolicy(array $input): ?string
    {
        $value = strtolower(trim((string) ($input['sex_policy'] ?? '')));

        if ($value === '' || $value === 'mixed' || $value === 'any') {
            return null;
        }

        if (!\in_array($value, ['male', 'female'], true)) {
            throw Input::refuse('sex_policy', 'Choose one of: male, female, mixed.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function requireWard(HospitalContext $context, string $wardId): array
    {
        $ward = $this->inpatient->ward($wardId, $context->branchFilterFor('inpatient'));

        if ($ward === null) {
            throw Input::refuse('ward_id', 'That ward was not found.');
        }

        return $ward;
    }

    /** @return array<string, mixed> */
    private function requireBed(HospitalContext $context, string $bedId): array
    {
        $bed = $this->inpatient->bed($bedId, $context->branchFilterFor('inpatient'));

        if ($bed === null) {
            throw Input::refuse('bed_id', 'That bed was not found.');
        }

        return $bed;
    }

    /** @return array<string, mixed> */
    private function requireAdmission(HospitalContext $context, string $admissionId): array
    {
        $admission = $this->inpatient->admission($admissionId, $context->branchFilterFor('inpatient'));

        if ($admission === null) {
            throw Input::refuse('admission_id', 'That admission was not found.');
        }

        return $admission;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
