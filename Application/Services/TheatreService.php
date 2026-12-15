<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\TheatreServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\Services\SafetyChecklist;
use Plugins\Hospital\Domain\Services\TheatreRules;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\AdmissionStatus;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\ChecklistPhase;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\TheatreCaseStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\TheatreRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * The operating list.
 *
 * FOUR DECISIONS WORTH KNOWING
 * ----------------------------
 * 1. THE CHARGE IS RAISED AT `in_theatre`, NOT AT BOOKING. A booked case that
 *    is cancelled or postponed has not been done to the patient and has not
 *    been billed. Billing has no withdrawCharge(), so raising the charge at
 *    booking would leave a cancelled list still on the bill. Moving the patient
 *    into theatre is also the moment the hospital has really incurred the cost.
 *
 * 2. A CASE THAT HAS REACHED THEATRE CANNOT BE CANCELLED OR VOIDED. The
 *    operation has happened. It is closed by its operation note, and a
 *    mistake in the list is corrected by writing that down, not by erasing it.
 *
 * 3. THE ROOM IS CHECKED INSIDE THE TRANSACTION, against the scheduled window,
 *    and refused the way the diary refuses a clash: a DomainException whose
 *    message names the time the room is already taken.
 *
 * 4. A PROCEDURE ORDER IS REFERENCED, NOT RESTATED. Its charge was already made
 *    when it was placed (FR-5.3), so a case that names an order does not charge
 *    again. A case with no order names a catalogue procedure and is charged
 *    from it at `in_theatre`.
 */
final readonly class TheatreService implements TheatreServiceContract
{
    private const array ROOM_TYPES     = ['major', 'minor', 'day_case', 'emergency'];
    private const array LATERALITY     = ['left', 'right', 'bilateral', 'not_applicable'];
    private const array ANAESTHESIA    = ['general', 'spinal', 'regional', 'local', 'sedation'];
    private const array PRIORITY       = ['elective', 'urgent', 'emergency'];
    private const array CONSENT_BY     = ['patient', 'guardian', 'next_of_kin'];
    private const array COUNT_ITEMS    = ['swabs', 'instruments', 'needles', 'sharps'];
    private const array ANSWERS        = ['yes', 'no', 'not_applicable'];
    private const array NOTE_FIELDS    = [
        'findings', 'procedure_performed', 'implants', 'specimens',
        'blood_loss_ml', 'complications', 'post_op_instructions',
    ];

    public function __construct(
        private TheatreRepository $theatre,
        private VisitRepository $visits,
        private InpatientRepository $inpatient,
        private OrderRepository $orders,
        private CatalogRepository $catalog,
        private UserRepository $users,
        // The billing CONTRACT, not its repository: the procedure charge has
        // to follow billing's own rules, and it lands inside this transaction
        // by passing the stamp down.
        private BillingServiceContract $billing,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Rooms ────────────────────────────────────────────────────────────────

    public function theatres(HospitalContext $context, array $filters): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $page   = $this->theatre->theatres(
            $context->branchFilterFor('theatre'),
            [
                'is_active'    => ($filters['is_active'] ?? '') === '' ? null : Input::bool($filters, 'is_active'),
                'theatre_type' => Input::optionalString($filters, 'theatre_type', 16),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showTheatre(HospitalContext $context, string $theatreId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        return $this->requireTheatre($context, $theatreId);
    }

    public function createTheatre(HospitalContext $context, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $branch = $context->branchFilterFor('theatre');
        $id     = Uuid::v4()->value;

        $columns = [
            'id'           => $id,
            'code'         => Input::string($input, 'code', 16),
            'name'         => Input::string($input, 'name', 120),
            'theatre_type' => Input::oneOf($input, 'theatre_type', self::ROOM_TYPES),
            'is_active'    => 1,
            'notes'        => Input::optionalString($input, 'notes', 255),
        ];

        $this->work->write($context, 'Adding a theatre', function (WriteStamp $stamp) use ($context, $columns, $branch): void {
            if ($this->theatre->theatreCodeTaken($columns['code'], $branch)) {
                throw Input::refuse('code', 'A theatre with that code already exists.');
            }

            $this->theatre->insertTheatre($columns, $stamp);
        });

        $this->log($context, 'theatre.added', 'theatre', $id, ['code' => $columns['code']]);

        return $this->requireTheatre($context, $id);
    }

    public function updateTheatre(HospitalContext $context, string $theatreId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $this->requireTheatre($context, $theatreId);
        $columns = [];

        if (\array_key_exists('name', $input)) {
            $columns['name'] = Input::string($input, 'name', 120);
        }

        if (\array_key_exists('theatre_type', $input)) {
            $columns['theatre_type'] = Input::oneOf($input, 'theatre_type', self::ROOM_TYPES);
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 255);
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a theatre', function (WriteStamp $stamp) use ($theatreId, $columns): void {
                $this->theatre->updateTheatre($theatreId, $columns, $stamp);
            });

            $this->log($context, 'theatre.updated', 'theatre', $theatreId, array_keys($columns));
        }

        return $this->requireTheatre($context, $theatreId);
    }

    public function setTheatreActive(HospitalContext $context, string $theatreId, bool $active): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $theatre = $this->requireTheatre($context, $theatreId);

        if ((bool) $theatre['is_active'] === $active) {
            return $theatre;
        }

        // A room cannot be switched off under cases still booked into it. They
        // would be left pointing at a room nobody will open.
        if (!$active) {
            $booked = \count($this->theatre->holdersOf(
                $theatreId, $context->branchFilterFor('theatre'), $this->work->stampedNow(), '9999-12-31 23:59:59',
            ));

            if ($booked > 0) {
                throw Input::refuse('is_active', sprintf(
                    '%d case(s) are still booked into this theatre. Move them before switching it off.',
                    $booked,
                ));
            }
        }

        $this->work->write($context, 'Changing a theatre', function (WriteStamp $stamp) use ($theatreId, $active): void {
            $this->theatre->updateTheatre($theatreId, ['is_active' => $active ? 1 : 0], $stamp);
        });

        $this->log($context, $active ? 'theatre.activated' : 'theatre.deactivated', 'theatre', $theatreId, []);

        return $this->requireTheatre($context, $theatreId);
    }

    // ── The list ─────────────────────────────────────────────────────────────

    public function cases(HospitalContext $context, array $filters): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);

        // A list with no window is the whole history. The default is today,
        // which is the question the theatre staff are asking when they open it.
        $from = Input::date($filters, 'from', required: false) ?? $this->work->today();
        $to   = Input::date($filters, 'to', required: false) ?? $from;

        $page = $this->theatre->cases(
            $context->branchFilterFor('theatre'),
            [
                'from'       => $from,
                'to'         => $to,
                'theatre_id' => Input::optionalUuid($filters, 'theatre_id'),
                'status'     => Input::optionalString($filters, 'status', 16),
                'surgeon_id' => Input::optionalUuid($filters, 'surgeon_id'),
                'priority'   => Input::optionalString($filters, 'priority', 16),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showCase(HospitalContext $context, string $caseId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $case = $this->requireCase($context, $caseId);

        return $case + ['unreconciledCounts' => $this->theatre->counts(
            $caseId, $context->branchFilterFor('theatre'), unreconciledOnly: true,
        )];
    }

    public function book(HospitalContext $context, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $branch = $context->branchFilterFor('theatre');
        $visit  = $this->visits->findWithPatient(Input::uuid($input, 'visit_id'), $branch);

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        Visit::reconstitute($visit)->assertOpen('Booking a theatre case');

        $patientId = (string) $visit['patient_id'];
        $theatreId = Input::uuid($input, 'theatre_id');
        $room      = $this->requireTheatre($context, $theatreId);

        if (!(bool) $room['is_active']) {
            throw Input::refuse('theatre_id', 'That theatre is switched off.');
        }

        $admissionId = Input::optionalUuid($input, 'admission_id');

        if ($admissionId !== null) {
            $admission = $this->inpatient->admission($admissionId, $branch);

            if ($admission === null) {
                throw Input::refuse('admission_id', 'That admission was not found.');
            }

            if ((string) $admission['patient_id'] !== $patientId) {
                throw Input::refuse('admission_id', 'That admission belongs to another patient.');
            }

            if (!AdmissionStatus::parse((string) $admission['status'])->isLive()) {
                throw Input::refuse('admission_id', 'That admission is no longer live.');
            }
        }

        [$procedureOrderId, $procedureId, $planned] = $this->procedureFor($context, $input, $visit, $branch);

        [$start, $end, $minutes] = $this->window($input, 60);

        $surgeonId     = $this->staffId($input, 'surgeon_id');
        $anaesthetistId = $this->staffId($input, 'anaesthetist_id');
        $scrubNurseId  = $this->staffId($input, 'scrub_nurse_id');

        $id      = Uuid::v4()->value;
        $columns = [
            'id'                  => $id,
            'patient_id'          => $patientId,
            'visit_id'            => (string) $visit['id'],
            'admission_id'        => $admissionId,
            'theatre_id'          => $theatreId,
            'procedure_order_id'  => $procedureOrderId,
            'procedure_id'        => $procedureId,
            'planned_procedure'   => $planned,
            'laterality'          => Input::oneOf($input, 'laterality', self::LATERALITY),
            'surgeon_id'          => $surgeonId,
            'anaesthetist_id'     => $anaesthetistId,
            'scrub_nurse_id'      => $scrubNurseId,
            'anaesthesia_type'    => Input::oneOf($input, 'anaesthesia_type', self::ANAESTHESIA),
            'priority'            => Input::oneOf($input, 'priority', self::PRIORITY, default: 'elective'),
            'scheduled_start'     => $start,
            'scheduled_end'       => $end,
            'estimated_minutes'   => $minutes,
            'status'              => TheatreCaseStatus::Booked->value,
            'actual_start'        => null,
            'actual_end'          => null,
            'charged_at'          => null,
            'cancelled_at'        => null,
            'cancelled_by'        => null,
            'cancel_reason'       => null,
            'postponed_at'        => null,
            'postponed_by'        => null,
            'postpone_reason'     => null,
            'blood_request_id'    => Input::optionalUuid($input, 'blood_request_id'),
            'notes'               => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Booking a theatre case', function (WriteStamp $stamp) use (
            $context, $id, $theatreId, $start, $end, $columns, $branch
        ): void {
            // THE CLASH CHECK, INSIDE THE TRANSACTION. Two clerks booking the
            // same room for the same morning is the ordinary race, and a check
            // made before the transaction does not see the other booking.
            $this->assertRoomFree($theatreId, $branch, $start, $end, null);

            $this->theatre->insertCase($columns, $stamp);
        });

        $this->log($context, 'theatre.booked', 'theatre_case', $id, [
            'visit_id' => (string) $visit['id'], 'starts_at' => $start,
        ]);

        return $this->requireCase($context, $id);
    }

    public function updateCase(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        if ($status->reachedTheatre() || $status->isFinal()) {
            throw Input::refuse('status', sprintf(
                'This case is %s, so its details can no longer be changed.',
                strtolower($status->label()),
            ));
        }

        $columns = [];

        foreach (['surgeon_id', 'anaesthetist_id', 'scrub_nurse_id', 'blood_request_id'] as $column) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $column === 'blood_request_id'
                    ? Input::optionalUuid($input, $column)
                    : $this->staffId($input, $column);
            }
        }

        if (\array_key_exists('anaesthesia_type', $input)) {
            $columns['anaesthesia_type'] = Input::oneOf($input, 'anaesthesia_type', self::ANAESTHESIA);
        }

        if (\array_key_exists('priority', $input)) {
            $columns['priority'] = Input::oneOf($input, 'priority', self::PRIORITY);
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 2000);
        }

        if (\array_key_exists('laterality', $input)) {
            $laterality = Input::oneOf($input, 'laterality', self::LATERALITY);

            if ($laterality !== (string) $case['laterality']) {
                // Once the patient has consented to a side, changing the side
                // makes that consent a consent to something else.
                if ($status !== TheatreCaseStatus::Booked) {
                    throw Input::refuse('laterality', 'The side is fixed once the patient has consented. Cancel this case and book it again to change the side.');
                }

                $columns['laterality'] = $laterality;
            }
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a theatre case', function (WriteStamp $stamp) use ($caseId, $columns): void {
                $this->theatre->updateCase($caseId, $columns, $stamp);
            });

            $this->log($context, 'theatre.updated', 'theatre_case', $caseId, array_keys($columns));
        }

        return $this->requireCase($context, $caseId);
    }

    public function reschedule(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        if (!\in_array($status, [TheatreCaseStatus::Booked, TheatreCaseStatus::Consented, TheatreCaseStatus::Postponed], true)) {
            throw Input::refuse('scheduled_start', sprintf(
                'A case that is %s cannot be moved.',
                strtolower($status->label()),
            ));
        }

        $branch    = $context->branchFilterFor('theatre');
        $theatreId = Input::optionalUuid($input, 'theatre_id') ?? (string) $case['theatre_id'];

        if ($theatreId !== (string) $case['theatre_id']) {
            if (!(bool) $this->requireTheatre($context, $theatreId)['is_active']) {
                throw Input::refuse('theatre_id', 'That theatre is switched off.');
            }
        }

        [$start, $end, $minutes] = $this->window($input, (int) $case['estimated_minutes']);

        // A postponed case goes back on the list. It is consented again only if
        // consent was already on record: a postponement does not undo consent.
        $next = $status;

        if ($status === TheatreCaseStatus::Postponed) {
            $next = $this->theatre->consents($caseId, $branch) === []
                ? TheatreCaseStatus::Booked
                : TheatreCaseStatus::Consented;
        }

        $this->work->write($context, 'Moving a theatre case', function (WriteStamp $stamp) use (
            $caseId, $theatreId, $start, $end, $minutes, $next, $branch
        ): void {
            $this->assertRoomFree($theatreId, $branch, $start, $end, $caseId);

            $this->theatre->updateCase($caseId, [
                'theatre_id'        => $theatreId,
                'scheduled_start'   => $start,
                'scheduled_end'     => $end,
                'estimated_minutes' => $minutes,
                'status'            => $next->value,
            ], $stamp);
        });

        $this->log($context, 'theatre.moved', 'theatre_case', $caseId, ['starts_at' => $start]);

        return $this->requireCase($context, $caseId);
    }

    public function postpone(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        if (!$status->canMoveTo(TheatreCaseStatus::Postponed)) {
            throw Input::refuse('status', sprintf('A case that is %s cannot be postponed.', strtolower($status->label())));
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Postponing a theatre case', function (WriteStamp $stamp) use ($context, $caseId, $reason): void {
            $this->theatre->updateCase($caseId, [
                'status'           => TheatreCaseStatus::Postponed->value,
                'postponed_at'     => $stamp->at,
                'postponed_by'     => $context->userId === '' ? null : $context->userId,
                'postpone_reason'  => $reason,
            ], $stamp);
        });

        $this->log($context, 'theatre.postponed', 'theatre_case', $caseId, ['reason' => $reason]);

        return $this->requireCase($context, $caseId);
    }

    public function cancelCase(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        // Nothing has been charged before `in_theatre`, so there is nothing to
        // take back here. That is the reason for the rule in the class note.
        if (!$status->canMoveTo(TheatreCaseStatus::Cancelled)) {
            throw Input::refuse('status', sprintf('A case that is %s cannot be cancelled.', strtolower($status->label())));
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Cancelling a theatre case', function (WriteStamp $stamp) use ($context, $caseId, $reason): void {
            $this->theatre->updateCase($caseId, [
                'status'        => TheatreCaseStatus::Cancelled->value,
                'cancelled_at'  => $stamp->at,
                'cancelled_by'  => $context->userId === '' ? null : $context->userId,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'theatre.cancelled', 'theatre_case', $caseId, ['reason' => $reason]);

        return $this->requireCase($context, $caseId);
    }

    public function advance(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $from   = TheatreCaseStatus::parse((string) $case['status']);
        $to     = TheatreCaseStatus::parse(Input::oneOf($input, 'status', ['in_theatre', 'recovery', 'completed']));
        $branch = $context->branchFilterFor('theatre');

        if (!$from->canMoveTo($to)) {
            throw Input::refuse('status', sprintf(
                'A case that is %s cannot be moved to %s.',
                strtolower($from->label()),
                strtolower($to->label()),
            ));
        }

        $line = null;

        if ($to === TheatreCaseStatus::InTheatre) {
            // THE CONSENT GATE. The patient does not go into theatre on a case
            // with no consent on record. Nothing in this method can override it.
            if ($this->theatre->consents($caseId, $branch) === []) {
                throw Input::refuse('status', 'No consent is on record for this case. Record the patient\'s consent before they go into theatre.');
            }

            // A case that names an order was charged when the order was placed.
            // A case that names only a catalogue procedure is charged now.
            if ($case['procedure_order_id'] === null) {
                $procedure = $this->catalog->find(CatalogKind::Procedure, (string) $case['procedure_id'], $branch);

                if ($procedure === null || !(bool) $procedure['is_active']) {
                    throw Input::refuse('status', 'The procedure this case is booked as is no longer in the catalogue. Restore it before the patient goes in.');
                }

                $line = ['procedure' => $procedure];
            }
        }

        $this->work->write($context, 'Moving a theatre case along', function (WriteStamp $stamp) use (
            $context, $caseId, $case, $to, $line, $branch
        ): void {
            $columns = ['status' => $to->value];

            if ($to === TheatreCaseStatus::InTheatre) {
                $columns['actual_start'] = $stamp->at;

                if ($line !== null) {
                    $procedure = $line['procedure'];
                    $this->billing->charge($context, $stamp, (string) $case['visit_id'], [
                        ChargeLine::of(
                            type:        BillItemType::Procedure,
                            itemId:      (string) $case['procedure_id'],
                            description: (string) $procedure['name'],
                            quantity:    1,
                            unitPrice:   Money::of((int) $procedure['price']),
                            // Idempotent per case: a double-clicked "in theatre"
                            // charges once.
                            sourceId:    $caseId,
                        ),
                    ]);

                    $columns['charged_at'] = $stamp->at;
                }
            }

            if ($to === TheatreCaseStatus::Completed) {
                $columns['actual_end'] = $stamp->at;

                // Close the procedure order this case came from, so the
                // procedures queue does not ask a nurse to perform it again.
                if ($case['procedure_order_id'] !== null) {
                    $order = $this->orders->findProcedureOrder((string) $case['procedure_order_id'], $branch);

                    if ($order !== null && (string) $order['status'] === 'ordered') {
                        $this->orders->updateProcedureOrder((string) $case['procedure_order_id'], [
                            'status'       => 'done',
                            'performed_by' => $context->userId === '' ? null : $context->userId,
                            'performed_at' => $stamp->at,
                        ], $stamp);
                    }
                }
            }

            $this->theatre->updateCase($caseId, $columns, $stamp);
        });

        $this->log($context, 'theatre.' . $to->value, 'theatre_case', $caseId, ['from' => $from->value]);

        return $this->requireCase($context, $caseId);
    }

    public function voidCase(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        // Once the patient has been in theatre the list is a record of
        // something that happened, and it is closed by the operation note.
        if ($status->reachedTheatre() || $case['charged_at'] !== null) {
            throw Input::refuse('status', 'This case has reached theatre, so it cannot be voided. Record what happened in the operation note.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a theatre case', function (WriteStamp $stamp) use ($caseId, $reason): void {
            $this->theatre->voidCase($caseId, $reason, $stamp);
        });

        $this->log($context, 'theatre.voided', 'theatre_case', $caseId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $caseId];
    }

    // ── Consent ──────────────────────────────────────────────────────────────

    public function consents(HospitalContext $context, string $caseId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $this->requireCase($context, $caseId);

        return $this->theatre->consents($caseId, $context->branchFilterFor('theatre'));
    }

    public function recordConsent(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        if ($status->reachedTheatre() || $status->isFinal()) {
            throw Input::refuse('consent_by', 'Consent is recorded before the patient goes into theatre.');
        }

        $id      = Uuid::v4()->value;
        $columns = $this->consentColumns($input, [], $input['consented_at'] ?? null);
        $columns = ['id' => $id, 'case_id' => $caseId] + $columns;

        $this->work->write($context, 'Recording consent', function (WriteStamp $stamp) use ($context, $caseId, $columns, $status): void {
            $this->theatre->insertConsent($columns + ['consented_at' => $columns['consented_at'] ?? $stamp->at], $stamp);

            if ($status === TheatreCaseStatus::Booked) {
                $this->theatre->updateCase($caseId, ['status' => TheatreCaseStatus::Consented->value], $stamp);
            }
        });

        $this->log($context, 'theatre.consent_recorded', 'theatre_consent', $id, [
            'case_id' => $caseId, 'consent_by' => $columns['consent_by'],
        ]);

        return $this->requireConsent($context, $id);
    }

    public function showConsent(HospitalContext $context, string $consentId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        return $this->requireConsent($context, $consentId);
    }

    public function updateConsent(HospitalContext $context, string $consentId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $consent = $this->requireConsent($context, $consentId);
        $case    = $this->requireCase($context, (string) $consent['case_id']);

        if (TheatreCaseStatus::parse((string) $case['status'])->reachedTheatre()) {
            throw Input::refuse('consent_by', 'The consent is part of the record now the patient has been in theatre.');
        }

        $columns = $this->consentColumns($input, $consent, null);

        $this->work->write($context, 'Correcting consent', function (WriteStamp $stamp) use ($consentId, $columns): void {
            $this->theatre->updateConsent($consentId, $columns, $stamp);
        });

        $this->log($context, 'theatre.consent_corrected', 'theatre_consent', $consentId, array_keys($columns));

        return $this->requireConsent($context, $consentId);
    }

    public function voidConsent(HospitalContext $context, string $consentId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $consent = $this->requireConsent($context, $consentId);
        $case    = $this->requireCase($context, (string) $consent['case_id']);
        $status  = TheatreCaseStatus::parse((string) $case['status']);

        if ($status->reachedTheatre()) {
            throw Input::refuse('reason', 'The patient has been in theatre, so the consent cannot be removed.');
        }

        $reason = Input::reason($input);
        $caseId = (string) $case['id'];
        $branch = $context->branchFilterFor('theatre');

        $this->work->write($context, 'Voiding consent', function (WriteStamp $stamp) use ($consentId, $reason, $caseId, $status, $branch): void {
            $this->theatre->voidConsent($consentId, $reason, $stamp);

            // Taking the last consent off a consented case puts the case back
            // on the list as booked. Its status must say what is true.
            if ($status === TheatreCaseStatus::Consented && $this->theatre->consents($caseId, $branch) === []) {
                $this->theatre->updateCase($caseId, ['status' => TheatreCaseStatus::Booked->value], $stamp);
            }
        });

        $this->log($context, 'theatre.consent_voided', 'theatre_consent', $consentId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $consentId];
    }

    // ── Safety checklist ─────────────────────────────────────────────────────

    public function checklists(HospitalContext $context, string $caseId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $this->requireCase($context, $caseId);

        return $this->theatre->checklists($caseId, $context->branchFilterFor('theatre'));
    }

    public function recordChecklistItem(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $branch = $context->branchFilterFor('theatre');
        $this->refuseIfCancelled($case, 'phase');

        $phase = ChecklistPhase::parse(Input::oneOf($input, 'phase', array_column(ChecklistPhase::cases(), 'value')));
        $code  = Input::oneOf($input, 'item_code', array_keys(SafetyChecklist::itemsFor($phase)));
        $answer = Input::oneOf($input, 'answer', self::ANSWERS);

        // A "no" is a stop, and a stop with no reason is a line nobody can act on.
        $notes = $answer === 'no'
            ? Input::reason($input, 'notes')
            : Input::optionalString($input, 'notes', 255);

        if ($this->theatre->checklistItem($caseId, $phase->value, $code, $branch) !== null) {
            throw Input::refuse('item_code', 'That question is already answered for this phase. Correct the answer instead.');
        }

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a checklist answer', function (WriteStamp $stamp) use (
            $context, $id, $caseId, $phase, $code, $answer, $notes
        ): void {
            $this->theatre->insertChecklist([
                'id'           => $id,
                'case_id'      => $caseId,
                'phase'        => $phase->value,
                'item_code'    => $code,
                'answer'       => $answer,
                'notes'        => $notes,
                'completed_by' => $context->userId === '' ? null : $context->userId,
                'completed_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'theatre.checklist_answered', 'theatre_checklist', $id, [
            'case_id' => $caseId, 'phase' => $phase->value, 'answer' => $answer,
        ]);

        return $this->requireChecklistItem($context, $id);
    }

    public function showChecklistItem(HospitalContext $context, string $itemId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        return $this->requireChecklistItem($context, $itemId);
    }

    public function updateChecklistItem(HospitalContext $context, string $itemId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $item = $this->requireChecklistItem($context, $itemId);
        $case = $this->requireCase($context, (string) $item['case_id']);
        $this->refuseIfCancelled($case, 'answer');

        $merged = array_merge($item, $input);
        $answer = Input::oneOf($merged, 'answer', self::ANSWERS);
        $notes  = $answer === 'no'
            ? Input::reason($merged, 'notes')
            : Input::optionalString($merged, 'notes', 255);

        $this->work->write($context, 'Correcting a checklist answer', function (WriteStamp $stamp) use ($itemId, $answer, $notes): void {
            $this->theatre->updateChecklist($itemId, ['answer' => $answer, 'notes' => $notes], $stamp);
        });

        $this->log($context, 'theatre.checklist_corrected', 'theatre_checklist', $itemId, ['answer' => $answer]);

        return $this->requireChecklistItem($context, $itemId);
    }

    public function voidChecklistItem(HospitalContext $context, string $itemId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $this->requireChecklistItem($context, $itemId);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a checklist answer', function (WriteStamp $stamp) use ($itemId, $reason): void {
            $this->theatre->voidChecklist($itemId, $reason, $stamp);
        });

        $this->log($context, 'theatre.checklist_voided', 'theatre_checklist', $itemId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $itemId];
    }

    // ── Counts ───────────────────────────────────────────────────────────────

    public function counts(HospitalContext $context, string $caseId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $this->requireCase($context, $caseId);

        return $this->theatre->counts($caseId, $context->branchFilterFor('theatre'));
    }

    public function unreconciledCounts(HospitalContext $context, string $caseId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $this->requireCase($context, $caseId);

        return $this->theatre->counts($caseId, $context->branchFilterFor('theatre'), unreconciledOnly: true);
    }

    public function recordCount(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case = $this->requireCase($context, $caseId);
        $this->refuseIfCancelled($case, 'item');

        $item   = Input::oneOf($input, 'item', self::COUNT_ITEMS);
        $before = Input::int($input, 'count_before', min: 0, max: 999);
        $after  = Input::int($input, 'count_after', min: 0, max: 999);
        $notes  = Input::optionalString($input, 'notes', 255);

        // Computed here and never taken from the request: a client that could
        // say "reconciled" could also hide a retained swab.
        $reconciled = TheatreRules::countReconciles((int) $before, (int) $after);
        $id         = Uuid::v4()->value;

        $this->work->write($context, 'Recording a count', function (WriteStamp $stamp) use (
            $context, $id, $caseId, $item, $before, $after, $reconciled, $notes
        ): void {
            $this->theatre->insertCount([
                'id'           => $id,
                'case_id'      => $caseId,
                'item'         => $item,
                'count_before' => $before,
                'count_after'  => $after,
                'reconciled'   => $reconciled ? 1 : 0,
                'notes'        => $notes,
                'counted_by'   => $context->userId === '' ? null : $context->userId,
                'counted_at'   => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'theatre.count_recorded', 'theatre_count', $id, [
            'case_id' => $caseId, 'item' => $item, 'reconciled' => $reconciled,
        ]);

        // A count that does not reconcile is RECORDED, not refused. Refusing it
        // would lose the one fact that matters. It is surfaced on the case.
        return $this->requireCount($context, $id);
    }

    public function showCount(HospitalContext $context, string $countId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        return $this->requireCount($context, $countId);
    }

    public function updateCount(HospitalContext $context, string $countId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $count = $this->requireCount($context, $countId);
        $case  = $this->requireCase($context, (string) $count['case_id']);
        $this->refuseIfCancelled($case, 'count_before');

        $merged = array_merge($count, $input);
        $before = (int) Input::int($merged, 'count_before', min: 0, max: 999);
        $after  = (int) Input::int($merged, 'count_after', min: 0, max: 999);
        $notes  = Input::optionalString($merged, 'notes', 255);

        $this->work->write($context, 'Correcting a count', function (WriteStamp $stamp) use (
            $countId, $before, $after, $notes
        ): void {
            $this->theatre->updateCount($countId, [
                'count_before' => $before,
                'count_after'  => $after,
                'reconciled'   => TheatreRules::countReconciles($before, $after) ? 1 : 0,
                'notes'        => $notes,
            ], $stamp);
        });

        $this->log($context, 'theatre.count_corrected', 'theatre_count', $countId, [
            'reconciled' => TheatreRules::countReconciles($before, $after),
        ]);

        return $this->requireCount($context, $countId);
    }

    public function voidCount(HospitalContext $context, string $countId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $this->requireCount($context, $countId);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a count', function (WriteStamp $stamp) use ($countId, $reason): void {
            $this->theatre->voidCount($countId, $reason, $stamp);
        });

        $this->log($context, 'theatre.count_voided', 'theatre_count', $countId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $countId];
    }

    // ── Operation note ───────────────────────────────────────────────────────

    public function operationNoteOf(HospitalContext $context, string $caseId): ?array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $this->requireCase($context, $caseId);
        $note = $this->theatre->noteOfCase($caseId, $context->branchFilterFor('theatre'));

        if ($note === null) {
            return null;
        }

        return $note + ['amendments' => $this->theatre->amendments((string) $note['id'])];
    }

    public function recordOperationNote(HospitalContext $context, string $caseId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $case   = $this->requireCase($context, $caseId);
        $status = TheatreCaseStatus::parse((string) $case['status']);

        if (!$status->reachedTheatre()) {
            throw Input::refuse('case_id', 'The operation note is written once the patient has been in theatre.');
        }

        if ($this->theatre->noteOfCase($caseId, $context->branchFilterFor('theatre')) !== null) {
            throw Input::refuse('case_id', 'This case already has an operation note. Amend it instead.');
        }

        $performed = Input::string($input, 'procedure_performed', 255);
        $id        = Uuid::v4()->value;

        $columns = [
            'id'                    => $id,
            'case_id'               => $caseId,
            'findings'              => Input::string($input, 'findings', 4000),
            'procedure_performed'   => $performed,
            // The difference between the procedure planned and the one done is
            // the fact this note exists to surface, so it is computed here.
            'differs_from_planned'  => TheatreRules::procedureDiffers((string) $case['planned_procedure'], $performed) ? 1 : 0,
            'implants'              => Input::optionalString($input, 'implants', 1000),
            'specimens'             => Input::optionalString($input, 'specimens', 1000),
            'blood_loss_ml'         => Input::int($input, 'blood_loss_ml', min: 0, max: 20000, required: false),
            'complications'         => Input::optionalString($input, 'complications', 2000),
            'post_op_instructions'  => Input::optionalString($input, 'post_op_instructions', 4000),
            'written_by'            => $context->userId === '' ? null : $context->userId,
            'amendment_count'       => 0,
        ];

        $this->work->write($context, 'Writing the operation note', function (WriteStamp $stamp) use ($columns): void {
            $this->theatre->insertNote($columns + ['written_at' => $stamp->at], $stamp);
        });

        $this->log($context, 'theatre.note_written', 'operation_note', $id, [
            'case_id' => $caseId, 'differs_from_planned' => $columns['differs_from_planned'] === 1,
        ]);

        return $this->requireNote($context, $id);
    }

    public function operationNotes(HospitalContext $context, array $filters): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $page   = $this->theatre->notes(
            $context->branchFilterFor('theatre'),
            [
                'from'         => Input::date($filters, 'from', required: false),
                'to'           => Input::date($filters, 'to', required: false),
                'differs_only' => Input::bool($filters, 'differs_only'),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showOperationNote(HospitalContext $context, string $noteId): array
    {
        $context->assertCan('theatre', AccessLevel::View);

        return $this->requireNote($context, $noteId);
    }

    public function amendOperationNote(HospitalContext $context, string $noteId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::Create);

        $note   = $this->requireNote($context, $noteId);
        $reason = Input::reason($input);

        // Only the fields actually sent are considered. Each one that is
        // different from what is on record is a change, and each change keeps
        // the old wording in the amendment trail.
        $changes = [];

        foreach (self::NOTE_FIELDS as $field) {
            if (!\array_key_exists($field, $input)) {
                continue;
            }

            $old = $note[$field] ?? null;
            $new = match ($field) {
                'findings'             => Input::string($input, $field, 4000),
                'procedure_performed'  => Input::string($input, $field, 255),
                'implants', 'specimens' => Input::optionalString($input, $field, 1000),
                'complications'        => Input::optionalString($input, $field, 2000),
                'post_op_instructions' => Input::optionalString($input, $field, 4000),
                'blood_loss_ml'        => Input::int($input, $field, min: 0, max: 20000, required: false),
            };

            if ((string) ($old ?? '') !== (string) ($new ?? '')) {
                $changes[$field] = [$old, $new];
            }
        }

        if ($changes === []) {
            throw Input::refuse('findings', 'Nothing has changed. Change a field, or leave the note as it is.');
        }

        $performed = \array_key_exists('procedure_performed', $changes)
            ? (string) $changes['procedure_performed'][1]
            : (string) $note['procedure_performed'];

        $columns = [
            'amendment_count'      => (int) $note['amendment_count'] + 1,
            'differs_from_planned' => TheatreRules::procedureDiffers((string) $note['planned_procedure'], $performed) ? 1 : 0,
        ];

        foreach ($changes as $field => [, $new]) {
            $columns[$field] = $new;
        }

        $this->work->write($context, 'Amending the operation note', function (WriteStamp $stamp) use (
            $noteId, $note, $columns, $changes, $reason, $context
        ): void {
            $this->theatre->updateNote($noteId, $columns, $stamp);

            foreach ($changes as $field => [$old, $new]) {
                $this->theatre->insertAmendment([
                    'id'          => Uuid::v4()->value,
                    'note_id'     => $noteId,
                    'field'       => $field,
                    'old_value'   => $old === null ? null : (string) $old,
                    'new_value'   => $new === null ? null : (string) $new,
                    'reason'      => $reason,
                    'amended_by'  => $context->userId === '' ? null : $context->userId,
                    'amended_at'  => $stamp->at,
                ], $stamp);
            }
        });

        $this->log($context, 'theatre.note_amended', 'operation_note', $noteId, [
            'fields' => array_keys($changes), 'reason' => $reason,
        ]);

        return $this->requireNote($context, $noteId);
    }

    public function voidOperationNote(HospitalContext $context, string $noteId, array $input): array
    {
        $context->assertCan('theatre', AccessLevel::All);

        $this->requireNote($context, $noteId);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding the operation note', function (WriteStamp $stamp) use ($noteId, $reason): void {
            $this->theatre->voidNote($noteId, $reason, $stamp);
        });

        $this->log($context, 'theatre.note_voided', 'operation_note', $noteId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $noteId];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Who is doing the procedure: either the order it came from, or the
     * catalogue procedure it will be charged as.
     *
     * @param  array<string, mixed> $input
     * @param  array<string, mixed> $visit
     * @return array{0: ?string, 1: ?string, 2: string}  order id, procedure id, planned name
     */
    private function procedureFor(HospitalContext $context, array $input, array $visit, ?string $branch): array
    {
        $orderId     = Input::optionalUuid($input, 'procedure_order_id');
        $procedureId = Input::optionalUuid($input, 'procedure_id');

        if ($orderId !== null) {
            $order = $this->orders->findProcedureOrder($orderId, $branch);

            if ($order === null) {
                throw Input::refuse('procedure_order_id', 'That procedure order was not found.');
            }

            if ((string) $order['visit_id'] !== (string) $visit['id']) {
                throw Input::refuse('procedure_order_id', 'That procedure order belongs to another visit.');
            }

            if ((string) $order['status'] === 'done') {
                throw Input::refuse('procedure_order_id', 'That procedure has already been performed.');
            }

            return [$orderId, (string) $order['procedure_id'], (string) $order['procedure_name']];
        }

        if ($procedureId !== null) {
            $procedure = $this->catalog->find(CatalogKind::Procedure, $procedureId, $branch);

            if ($procedure === null) {
                throw Input::refuse('procedure_id', 'That procedure is not in the catalogue.');
            }

            if (!(bool) $procedure['is_active']) {
                throw Input::refuse('procedure_id', 'That procedure is switched off in the catalogue.');
            }

            return [null, $procedureId, (string) $procedure['name']];
        }

        throw Input::refuse('procedure_id', 'Name the procedure: pick the procedure order it came from, or a procedure from the catalogue.');
    }

    /**
     * The window as the diary reads it: a start, and a length in minutes.
     *
     * @param  array<string, mixed> $input
     * @return array{0: string, 1: string, 2: int}
     */
    private function window(array $input, int $defaultMinutes): array
    {
        $raw = trim((string) ($input['scheduled_start'] ?? ''));

        if ($raw === '') {
            throw Input::refuse('scheduled_start', 'A start time is required.');
        }

        try {
            $start = new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw Input::refuse('scheduled_start', 'Write the time as YYYY-MM-DD HH:MM.');
        }

        $minutes = Input::int($input, 'estimated_minutes', min: 5, max: 720, required: false) ?? $defaultMinutes;

        return [
            $start->format('Y-m-d H:i:s'),
            $start->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s'),
            $minutes,
        ];
    }

    /**
     * A clash is a DomainException, as the diary refuses one, so the message
     * reaches the clerk unchanged.
     */
    private function assertRoomFree(string $theatreId, ?string $branch, string $start, string $end, ?string $ignoreId): void
    {
        $clash = TheatreRules::clash(
            $this->theatre->holdersOf($theatreId, $branch, $start, $end),
            $start,
            $end,
            $ignoreId,
        );

        if ($clash !== null) {
            throw new \DomainException(sprintf(
                'That theatre is already booked from %s to %s on %s.',
                substr((string) $clash['scheduled_start'], 11, 5),
                substr((string) $clash['scheduled_end'], 11, 5),
                substr((string) $clash['scheduled_start'], 0, 10),
            ));
        }
    }

    /**
     * @param  array<string, mixed> $input
     * @param  array<string, mixed> $current  the row being corrected, or [] for a new consent
     * @return array<string, mixed>
     */
    private function consentColumns(array $input, array $current, mixed $consentedAt): array
    {
        // Input wins over the stored row. `+` would keep the stored value.
        $merged = array_merge($current, $input);

        // ── EXCEPT AN EMPTY THREE-WAY SELECT ─────────────────────────────
        // The correction form draws `risks_explained` as a three-way select
        // (an edit form cannot use a checkbox), and its "leave as it is"
        // option posts an EMPTY STRING. `array_merge` lets that empty string
        // beat the stored 1, and the refusal below then reads it as "the risks
        // were never explained" — so correcting the spelling of a consenter's
        // name was refused with a message about the risks, on a consent that
        // records them as explained. A stored consent always has 1 there; it
        // is written as 1 below and refused otherwise, so there is nothing an
        // empty value could mean except "unchanged".
        if (($input['risks_explained'] ?? null) === '' && \array_key_exists('risks_explained', $current)) {
            $merged['risks_explained'] = $current['risks_explained'];
        }

        $consentBy = Input::oneOf($merged, 'consent_by', self::CONSENT_BY);
        $relation  = Input::optionalString($merged, 'relationship', 80);

        // Anybody but the patient signing for them must say who they are.
        if ($consentBy !== 'patient' && $relation === null) {
            throw Input::refuse('relationship', 'Say how this person is related to the patient.');
        }

        // A consent is not valid until the risks have been explained. Ticking
        // the box afterwards is not the same thing, so it is refused here.
        if (!Input::bool($merged, 'risks_explained')) {
            throw Input::refuse('risks_explained', 'Consent is not valid until the risks have been explained. Tick this once they have been.');
        }

        $columns = [
            'consent_by'          => $consentBy,
            'consenter_name'      => Input::string($merged, 'consenter_name', 160),
            'relationship'        => $relation,
            'procedure_explained' => Input::string($merged, 'procedure_explained', 2000),
            'risks_explained'     => 1,
            'witnessed_by'        => Input::optionalString($merged, 'witnessed_by', 160),
        ];

        if ($consentedAt !== null && $consentedAt !== '') {
            $columns['consented_at'] = $this->instant((string) $consentedAt, 'consented_at');
        }

        return $columns;
    }

    private function instant(string $raw, string $field): string
    {
        try {
            return (new \DateTimeImmutable(trim($raw)))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            throw Input::refuse($field, 'Write the time as YYYY-MM-DD HH:MM.');
        }
    }

    /** @param array<string, mixed> $input */
    private function staffId(array $input, string $field): ?string
    {
        $staffId = Input::optionalUuid($input, $field);

        if ($staffId !== null && $this->users->find($staffId) === null) {
            throw Input::refuse($field, 'That member of staff was not found.');
        }

        return $staffId;
    }

    /** @param array<string, mixed> $case */
    private function refuseIfCancelled(array $case, string $field): void
    {
        if ((string) $case['status'] === TheatreCaseStatus::Cancelled->value) {
            throw Input::refuse($field, 'This case was cancelled.');
        }
    }

    /** @return array<string, mixed> */
    private function requireTheatre(HospitalContext $context, string $theatreId): array
    {
        $theatre = $this->theatre->theatre($theatreId, $context->branchFilterFor('theatre'));

        if ($theatre === null) {
            throw Input::refuse('theatre_id', 'That theatre was not found.');
        }

        return $theatre;
    }

    /** @return array<string, mixed> */
    private function requireCase(HospitalContext $context, string $caseId): array
    {
        $case = $this->theatre->findCase($caseId, $context->branchFilterFor('theatre'));

        if ($case === null) {
            throw Input::refuse('case_id', 'That theatre case was not found.');
        }

        return $case;
    }

    /** @return array<string, mixed> */
    private function requireConsent(HospitalContext $context, string $id): array
    {
        $row = $this->theatre->consent($id, $context->branchFilterFor('theatre'));

        if ($row === null) {
            throw Input::refuse('consent_id', 'That consent was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireChecklistItem(HospitalContext $context, string $id): array
    {
        $row = $this->theatre->checklist($id, $context->branchFilterFor('theatre'));

        if ($row === null) {
            throw Input::refuse('item_id', 'That checklist answer was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireCount(HospitalContext $context, string $id): array
    {
        $row = $this->theatre->count($id, $context->branchFilterFor('theatre'));

        if ($row === null) {
            throw Input::refuse('count_id', 'That count was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireNote(HospitalContext $context, string $id): array
    {
        $note = $this->theatre->note($id, $context->branchFilterFor('theatre'));

        if ($note === null) {
            throw Input::refuse('note_id', 'That operation note was not found.');
        }

        return $note + ['amendments' => $this->theatre->amendments($id)];
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id === '' ? null : $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
