<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 9.4, acceptance criterion one:
 *
 *   "A new patient can be registered, sent through triage, doctor, lab, back to
 *    the doctor, billed and dispensed with receipts printed on the thermal
 *    printer."
 *
 * Run end to end, through the published contracts, against the real schema,
 * with a different member of staff at each step — because 9.4's fifth
 * criterion ("Every role sees only the screens allowed for it") has to hold
 * while the first one is happening.
 */
final class PatientJourneyTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $triage;
    private HospitalContext $doctor;
    private HospitalContext $lab;
    private HospitalContext $pharmacy;

    /** @var array<string, string> catalogue ids, by name */
    private array $catalogue = [];

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_journey');

        // The catalogues are the BRANCH ADMIN's, not the owner's: 3.2 gives
        // the owner only `V` on "Medicine and stock", and 3.1 describes the
        // owner as someone who "views all reports", not someone who prices
        // medicine. The fixture obeys the matrix like everybody else.
        $this->admin    = $this->hms->user('batte', [Role::Admin]);
        $this->cashier  = $this->hms->user('nakato', [Role::Cashier]);
        $this->triage   = $this->hms->user('okello', [Role::Triage]);
        $this->doctor   = $this->hms->user('mukasa', [Role::Doctor]);
        $this->lab      = $this->hms->user('kato', [Role::Lab]);
        $this->pharmacy = $this->hms->user('achan', [Role::Pharmacy]);

        $this->seedCatalogue();
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_the_whole_journey(): void
    {
        $owner = $this->hms->owner;

        // ── 1. Registration (4.1 step 1) ─────────────────────────────────────
        $registered = $this->hms->patients()->register($this->cashier, [
            'full_name'         => 'Amina Nakato',
            'sex'               => 'female',
            'age_years'         => 29,
            'phone'             => '0772123456',
            'address'           => 'Kawempe',
            'next_of_kin_name'  => 'Peter Nakato',
            'next_of_kin_phone' => '0772999888',
        ]);

        $patient = $registered['patient'];

        // FR-1.2: "a unique patient number per branch (for example RS-000123)".
        self::assertSame('RS-000001', $patient['patient_no']);
        self::assertSame([], $registered['possibleDuplicates']);

        // The cashier opens their till before any money moves (3.3).
        $this->cashier = $this->openShift($this->cashier, 50_000);

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient['id'],
            'type'       => 'opd',
            'complaint'  => 'Fever and headache for three days',
            // 4.1 step 1: "Charge the registration or consultation fee".
            'service_ids' => [$this->catalogue['Consultation']],
        ]);

        $visitId = (string) $visit['visit']['id'];

        self::assertSame('RS-V000001', $visit['visit']['visit_no']);
        self::assertSame('waiting_triage', $visit['visit']['status']);
        self::assertSame(20_000, (int) $visit['bill']['total'], 'the consultation fee was not charged');

        // ── 2. Triage (4.1 step 2) ───────────────────────────────────────────
        self::assertCount(1, $this->hms->visits()->queue($this->triage, 'triage'));

        $vitals = $this->hms->visits()->recordVitals($this->triage, $visitId, [
            'weight'       => 68.0,
            'height'       => 165.0,
            'temperature'  => 38.9,
            'bp_systolic'  => 150,
            'bp_diastolic' => 95,
            'pulse'        => 96,
            'spo2'         => 97.0,
            'notes'        => 'Looks unwell.',
        ]);

        // FR-2.3: BMI from weight and height.
        self::assertEqualsWithDelta(25.0, (float) $vitals['vitals']['bmi'], 0.1);

        // FR-2.4: the abnormal values, for the warning colour.
        self::assertArrayHasKey('temperature', $vitals['abnormal']);
        self::assertArrayHasKey('bp_systolic', $vitals['abnormal']);
        self::assertSame('high', $vitals['abnormal']['bp_systolic']['direction']);

        // FR-2.5: "visible to the doctor as soon as they are saved" — and the
        // visit has moved on by itself.
        self::assertSame('waiting_doctor', $vitals['visit']['status']);
        self::assertSame([], $this->hms->visits()->queue($this->triage, 'triage'));

        // ── 2b. THE CONSULTATION FEE, AT THE CASHIER, BEFORE THE DOCTOR ──────
        //
        // 4.1 step 1 charges the fee and the doctor's gate holds the patient
        // until it is cleared. This journey used to walk straight past it: the
        // consultation was charged through `service_ids`, which raised the line
        // but named no door fee, so `feeOutstanding()` read zero and the doctor
        // opened a visit nobody had paid for. `VisitService::open()` now adopts
        // a charged consultation as the gate, so the journey pays here — which
        // is where the hospital always said the money changes hands.
        $atTheDoor = $this->hms->billing()->forVisit($this->cashier, $visitId);

        $this->hms->billing()->pay($this->cashier, (string) $atTheDoor['bill']['id'], [
            'amount' => 20_000,
        ]);

        // ── 3. Doctor (4.1 step 3) ───────────────────────────────────────────
        $queue = $this->hms->visits()->queue($this->doctor, 'doctor');

        self::assertCount(1, $queue);
        // FR-3.1: "patient name, age, visit type and waiting time".
        self::assertSame('Amina Nakato', $queue[0]['patient_name']);
        self::assertArrayHasKey('waitingMinutes', $queue[0]);

        $this->hms->visits()->saveConsultation($this->doctor, $visitId, [
            'complaints'  => 'Fever, headache, joint pain',
            'examination' => 'Temperature 38.9, BP 150/95',
            'diagnosis'   => 'Suspected malaria — confirm by blood slide',
        ]);

        $afterConsult = $this->hms->visits()->show($this->doctor, $visitId);

        self::assertSame('in_consultation', $afterConsult['visit']['status']);
        // FR-3.8: which doctor attended.
        self::assertSame($this->doctor->userId, $afterConsult['visit']['doctor_id']);

        // ── 4. Laboratory (4.1 step 4) ───────────────────────────────────────
        $ordered = $this->hms->visits()->orderLabTests($this->doctor, $visitId, [
            'lab_test_ids' => [$this->catalogue['Malaria slide']],
        ]);

        self::assertSame('waiting_lab', $ordered['visit']['status']);
        // "Lab tests are billed when ordered."
        self::assertSame(35_000, (int) $ordered['bill']['total'], '20,000 consultation + 15,000 test');

        $labQueue = $this->hms->lab()->queue($this->lab);

        self::assertCount(1, $labQueue);
        $orderId = (string) $labQueue[0]['id'];

        $this->hms->lab()->collect($this->lab, $orderId);

        $order  = $this->hms->lab()->show($this->lab, $orderId);
        $fields = $order['fields'];

        self::assertCount(2, $fields, 'the test should define two result fields');

        $results = $this->hms->lab()->enterResults($this->lab, $orderId, [
            'results' => [
                ['field_id' => $this->fieldNamed($fields, 'Parasites'), 'value' => 'Positive'],
                ['field_id' => $this->fieldNamed($fields, 'Parasite density'), 'value' => '4200'],
            ],
        ]);

        self::assertSame('done', $results['order']['status']);

        // FR-4.4: outside the normal range, flagged.
        $byName = [];
        foreach ($results['results'] as $row) {
            $byName[(string) $row['field_name']] = $row;
        }

        self::assertTrue($byName['Parasites']['is_abnormal'], 'a positive result must be flagged');
        self::assertTrue($byName['Parasite density']['is_abnormal'], '4200 is above the normal maximum');

        // FR-4.5: the printable sheet.
        $sheet = $this->hms->lab()->resultSheet($this->lab, $orderId);

        self::assertStringContainsString('Malaria slide', $sheet['text']);
        self::assertStringContainsString('Amina Nakato', $sheet['text']);
        self::assertStringContainsString('outside the normal range', $sheet['text']);
        self::assertNotSame('', $sheet['escpos']);

        // ── 5. Back to the doctor (4.1 step 5) ───────────────────────────────
        $backToDoctor = $this->hms->visits()->show($this->doctor, $visitId);

        self::assertSame('lab_done', $backToDoctor['visit']['status'], 'the visit should leave the lab queue');

        $this->hms->visits()->saveConsultation($this->doctor, $visitId, [
            'diagnosis' => 'Malaria, confirmed by slide',
            'notes'     => 'Treat with ACT.',
        ]);

        $this->hms->visits()->prescribe($this->doctor, $visitId, [
            'items' => [[
                'medicine_id' => $this->catalogue['Coartem'],
                'quantity'    => 24,
                'dose'        => '4 tablets',
                'frequency'   => 'twice a day',
                'duration'    => '3 days',
            ]],
        ]);

        // ── 6. Billing (4.1 step 6) ──────────────────────────────────────────
        $bill = $this->hms->billing()->forVisit($this->cashier, $visitId);

        // 20,000 consultation + 15,000 test + 24 × 500 medicine.
        self::assertSame(47_000, (int) $bill['bill']['total']);
        // PARTIAL, not open: the 20,000 consultation was paid at the door in
        // step 2b, because the doctor's gate does not let the patient through
        // until it is. The bill is one bill for the whole visit, so what is
        // left here is the work done after the consultation.
        self::assertSame('partial', $bill['bill']['status']);
        self::assertSame(27_000, (int) $bill['bill']['balance']);

        // FR-9.1: "The cashier sees the full bill on one screen."
        self::assertCount(3, $bill['items']);

        $paid = $this->hms->billing()->pay($this->cashier, (string) $bill['bill']['id'], [
            'amount'   => 27_000,
            'tendered' => 30_000,
        ]);

        self::assertSame(3_000, $paid['change']);
        self::assertSame('cleared', $paid['bill']['status']);
        self::assertSame(0, (int) $paid['bill']['balance']);

        // FR-9.3 and PRN-2: every field the receipt must carry.
        $receipt = $paid['receipt']['text'];

        self::assertStringContainsString('Red Sea Specialized Medical Service', $receipt);
        // R000002: the consultation was receipted at the door in step 2b, so
        // this is the visit's SECOND receipt.
        self::assertStringContainsString('RS-R000002', $receipt);
        self::assertStringContainsString('Amina Nakato', $receipt);
        self::assertStringContainsString('UGX 47,000', $receipt);
        self::assertStringContainsString('UGX 3,000', $receipt, 'the change is not on the receipt');
        self::assertStringContainsString($this->cashier->fullName, $receipt);
        self::assertStringContainsString('Thank you', $receipt);
        self::assertFalse($paid['receipt']['isDuplicate']);

        // ── 7. Dispensing (4.1 step 7) ───────────────────────────────────────
        $pharmacyQueue = $this->hms->pharmacy()->queue($this->pharmacy);

        self::assertCount(1, $pharmacyQueue);
        self::assertSame('cleared', $pharmacyQueue[0]['bill_status'], 'the pharmacy must see it is paid');

        $before = $this->onHand('Coartem');

        $dispensed = $this->hms->pharmacy()->dispense($this->pharmacy, (string) $pharmacyQueue[0]['id'], []);

        self::assertSame('dispensed', $dispensed['prescription']['status']);
        self::assertTrue($dispensed['items'][0]['dispensed']);
        self::assertSame(24, (int) $dispensed['items'][0]['dispensed_quantity']);

        // FR-7.2: "Must reduce stock automatically on every sale or dispensing."
        self::assertSame($before - 24, $this->onHand('Coartem'));

        // ── 8. Close (4.1 step 8) ────────────────────────────────────────────
        $closed = $this->hms->billing()->closeVisit($this->cashier, $visitId, []);

        self::assertSame('closed', $closed['visit']['status']);
        self::assertNotNull($closed['visit']['discharged_at']);

        // ── And the trail the whole thing left behind ────────────────────────
        $history = $this->hms->patients()->history($owner, (string) $patient['id']);

        self::assertCount(1, $history['visits']);
        self::assertCount(1, $history['visits'][0]['vitals']);
        self::assertCount(1, $history['visits'][0]['labOrders']);
        self::assertCount(1, $history['visits'][0]['prescriptions']);
        self::assertSame(0, $history['owed'], 'nothing should be outstanding');

        $audit = $this->hms->admin()->auditLog($owner, ['per_page' => 100]);
        $actions = array_column($audit['data'], 'action');

        // 3.4: "Audit log of logins, edits, voids, price changes and stock
        // adjustments" — plus every step of the money.
        self::assertContains('patient.registered', $actions);
        self::assertContains('visit.opened', $actions);
        self::assertContains('lab.results_entered', $actions);
        self::assertContains('payment.received', $actions);
        self::assertContains('pharmacy.dispensed', $actions);
        self::assertContains('visit.closed', $actions);
    }

    public function test_a_reprinted_receipt_is_marked_duplicate(): void
    {
        // FR-9.7: "Must reprint any receipt, marked 'DUPLICATE'."
        $this->cashier = $this->openShift($this->cashier, 0);

        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Joseph Ssemakula'])['patient'];
        $visit   = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'walk_in',
            'service_ids' => [$this->catalogue['Consultation']],
        ]);

        $paid = $this->hms->billing()->pay($this->cashier, (string) $visit['bill']['id'], ['amount' => 20_000]);

        self::assertFalse($paid['receipt']['isDuplicate']);
        self::assertStringNotContainsString('DUPLICATE', $paid['receipt']['text']);

        // The first receipt was handed over; this is the reprint.
        $paymentId = (string) $paid['payment']['id'];
        $this->logPrint('receipt', $paymentId);

        $reprint = $this->hms->billing()->receipt($this->cashier, $paymentId);

        self::assertTrue($reprint['isDuplicate']);
        self::assertStringContainsString('DUPLICATE', $reprint['text']);
    }

    public function test_a_walk_in_may_go_straight_to_the_doctor(): void
    {
        // 4.3: "Walk-in: quick registration (name, phone, age, sex are enough),
        // may skip triage."
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Grace Atim'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'walk_in',
            'skip_triage' => true,
        ]);

        self::assertSame('waiting_doctor', $visit['visit']['status']);
    }

    public function test_an_outpatient_may_not_skip_triage(): void
    {
        // Only a walk-in may. An OPD visit asking to skip is sent to triage
        // anyway rather than refused — the desk is busy and the rule is the
        // system's to keep.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'skip_triage' => true,
        ]);

        self::assertSame('waiting_triage', $visit['visit']['status']);
    }

    public function test_reception_can_name_the_doctor_a_visit_is_for(): void
    {
        // FR-3.8 from the reception end. Until this, `doctor_id` could only be
        // set by writing a consultation — so a patient who came to see one
        // named doctor was queued to nobody, and that doctor could not see
        // their own list until they had already started work.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $doctors = $this->hms->visits()->doctors($this->cashier);

        // The CASHIER can read the list: the picker sits on the form they
        // fill in, so it is gated on `visits` and not on `admin`.
        self::assertSame([$this->doctor->userId], array_column($doctors, 'id'));

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient['id'],
            'type'       => 'opd',
            'doctor_id'  => $this->doctor->userId,
        ]);

        self::assertSame($this->doctor->userId, $visit['visit']['doctor_id']);
    }

    public function test_a_named_doctor_is_not_overwritten_by_whoever_consults(): void
    {
        // `Visit::attendedBy()` is `??=`, and that is what lets one column
        // carry both meanings: reception names who the visit is FOR, and when
        // nobody was named the first doctor to write the consultation claims
        // it. A second doctor stepping in does not rewrite the assignment.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];
        $other   = $this->hms->user('wasswa', [Role::Doctor]);

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'walk_in',
            'skip_triage' => true,
            'doctor_id'   => $this->doctor->userId,
        ])['visit'];

        $this->hms->visits()->saveConsultation($other, $visit['id'], ['diagnosis' => 'Malaria']);

        self::assertSame(
            $this->doctor->userId,
            $this->hms->visits()->show($this->cashier, $visit['id'])['visit']['doctor_id'],
        );
    }

    public function test_a_visit_cannot_be_assigned_to_somebody_who_is_not_a_doctor(): void
    {
        // An id that is not an active doctor at this branch is a visit queued
        // to nobody, which is worse than no assignment at all.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $this->expectExceptionMessage('That is not a doctor at this branch.');

        $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient['id'],
            'type'       => 'opd',
            'doctor_id'  => $this->cashier->userId,
        ]);
    }

    // ────────────────────────────── the consultation fee, and the gate ──

    public function test_reception_is_offered_the_consultations_this_branch_charges_for(): void
    {
        // The picker on the visit form. Gated on `visits`/view and not on
        // `admin`, so the CASHIER filling the form can read it — the Services
        // price list it comes from is the administrator's screen and reception
        // cannot open it at all.
        $fees = $this->hms->visits()->consultationFees($this->cashier);

        self::assertSame(
            [['id' => $this->catalogue['Consultation'], 'name' => 'Consultation', 'price' => 20_000]],
            $fees,
        );
    }

    public function test_the_picker_offers_consultations_and_not_the_other_fees(): void
    {
        // FR-6.4 puts registration, consultation and admission fees in ONE
        // catalogue, separated only by a free `service_type` label. A picker
        // that offered all of them would invite a clerk to gate a visit on the
        // admission fee.
        $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Registration',
            'service_type' => 'registration',
            'price'        => 5_000,
        ]);

        self::assertSame(
            ['Consultation'],
            array_column($this->hms->visits()->consultationFees($this->cashier), 'name'),
        );
    }

    public function test_a_withdrawn_consultation_is_no_longer_offered(): void
    {
        // 6.5 deactivates rather than deletes, because the fee is still named
        // on last month's bills. It must not be sellable today.
        $this->hms->catalog()->setActive(
            $this->admin,
            CatalogKind::Service,
            $this->catalogue['Consultation'],
            false,
        );

        self::assertSame([], $this->hms->visits()->consultationFees($this->cashier));
    }

    public function test_opening_a_visit_for_a_consultation_charges_and_records_the_fee(): void
    {
        $visit = $this->openFeeVisit();

        // SNAPSHOTTED on the visit, not looked up: raising the fee tomorrow
        // must not change what this visit was gated on.
        self::assertSame($this->catalogue['Consultation'], $visit['visit']['consultation_service_id']);
        self::assertSame(20_000, $visit['visit']['consultation_fee']);
        self::assertTrue($visit['visit']['fee_required']);
        self::assertSame(20_000, $visit['visit']['feeOutstanding']);

        // And on the bill, in the same transaction as the visit — 4.1 step 1.
        self::assertSame(20_000, (int) $visit['bill']['balance']);
    }

    public function test_a_consultation_charged_as_an_ordinary_line_still_gates_the_door(): void
    {
        // THE LOOPHOLE. `service_ids` raises the charge; `consultation_service_id`
        // says which line is the fee AT THE DOOR. Reception that charged a
        // consultation and named nothing produced a visit with the money on the
        // bill and no gate on it, so the patient reached the doctor unpaid.
        $patient = (string) $this->hms->patients()->register($this->cashier, ['full_name' => 'Grace Apio'])['patient']['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient,
            'type'        => 'opd',
            'service_ids' => [$this->catalogue['Consultation']],
        ]);

        // ADOPTED: the charged consultation became the gate, snapshot and all.
        self::assertSame($this->catalogue['Consultation'], $visit['visit']['consultation_service_id']);
        self::assertSame(20_000, $visit['visit']['consultation_fee']);
        self::assertSame(20_000, $visit['visit']['feeOutstanding']);

        // Charged ONCE — the adoption must not raise a second line.
        self::assertSame(20_000, (int) $visit['bill']['total']);

        $refused = false;

        try {
            $this->hms->visits()->saveConsultation($this->doctor, (string) $visit['visit']['id'], [
                'diagnosis' => 'Malaria',
            ]);
        } catch (\DomainException $e) {
            $refused = true;
            self::assertStringContainsString('has not been cleared', $e->getMessage());
        }

        self::assertTrue($refused, 'the doctor opened a visit whose consultation was never paid');
    }

    public function test_an_outpatient_opened_from_the_form_with_the_box_left_empty_is_refused(): void
    {
        // THE REPORTED FAULT. The console posts a required field even when it
        // is blank, so an empty `consultation_service_id` is a person who was
        // shown the box and saved without choosing.
        $patient = (string) $this->hms->patients()->register($this->cashier, ['full_name' => 'Betty Among'])['patient']['id'];

        $this->expectExceptionMessage('Choose a consultation.');

        $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'opd',
            'consultation_service_id' => '',
        ]);
    }

    public function test_a_walk_in_may_still_be_opened_with_the_box_left_empty(): void
    {
        // A lab-only attendance and a dressing change have no consultation to
        // charge, and the form leaves the box optional for them. The refusal
        // above must not reach this.
        $patient = (string) $this->hms->patients()->register($this->cashier, ['full_name' => 'Peter Oloya'])['patient']['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'walk_in',
            'consultation_service_id' => '',
        ]);

        self::assertNull($visit['visit']['consultation_service_id']);
        self::assertSame(0, $visit['visit']['feeOutstanding']);
    }

    public function test_a_visit_opened_by_another_caller_needs_no_consultation(): void
    {
        // An admission, a theatre list or a sync batch opens a visit without
        // ever offering the field. That caller is not reception and owes no
        // consultation — the key is absent, not empty.
        $patient = (string) $this->hms->patients()->register($this->cashier, ['full_name' => 'Janet Akello'])['patient']['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient,
            'type'       => 'opd',
        ]);

        self::assertNull($visit['visit']['consultation_service_id']);
    }
    public function test_two_consultations_on_one_visit_must_say_which_is_the_door_fee(): void
    {
        // Picking one here would gate the patient on a price nobody chose, so
        // the refusal asks rather than guesses.
        $patient = (string) $this->hms->patients()->register($this->cashier, ['full_name' => 'Moses Okot'])['patient']['id'];

        $review = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Review',
            'service_type' => 'consultation',
            'price'        => 10_000,
        ])['id'];

        $this->expectExceptionMessage('This visit charges more than one consultation.');

        $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient,
            'type'        => 'opd',
            'service_ids' => [$this->catalogue['Consultation'], $review],
        ]);
    }
    public function test_a_doctor_cannot_open_a_visit_whose_consultation_fee_is_unpaid(): void
    {
        $visit = $this->openFeeVisit();

        $this->expectExceptionMessage('The consultation fee on this visit has not been cleared.');

        $this->hms->visits()->saveConsultation($this->doctor, (string) $visit['visit']['id'], [
            'diagnosis' => 'Malaria',
        ]);
    }

    public function test_the_doctor_opens_the_visit_once_the_cashier_has_been_paid(): void
    {
        $visit   = $this->openFeeVisit();
        $visitId = (string) $visit['visit']['id'];

        // Cash is counted per shift (FR-9.2), so the till has to be open
        // before it can take the fee.
        $till = $this->openShift($this->cashier, 50_000);

        $this->hms->billing()->pay($till, (string) $visit['bill']['id'], ['amount' => 20_000]);

        $after = $this->hms->visits()->saveConsultation($this->doctor, $visitId, ['diagnosis' => 'Malaria']);

        self::assertSame('in_consultation', (string) $after['visit']['status']);
        self::assertSame(0, $after['visit']['feeOutstanding']);
    }

    public function test_a_part_payment_does_not_open_the_door(): void
    {
        // The gate is the WHOLE fee. Half of it buys half a consultation,
        // which is not a thing a hospital sells.
        $visit = $this->openFeeVisit();

        $till = $this->openShift($this->cashier, 50_000);

        $this->hms->billing()->pay($till, (string) $visit['bill']['id'], ['amount' => 12_000]);

        $this->expectExceptionMessage('8,000 of 20,000 is still owed');

        $this->hms->visits()->saveConsultation($this->doctor, (string) $visit['visit']['id'], [
            'diagnosis' => 'Malaria',
        ]);
    }

    public function test_reception_can_open_a_visit_whose_consultation_is_free_of_charge(): void
    {
        // The case the tick exists for: a staff review, a follow-up inside the
        // free window, an NGO clinic day. Reception knows; the catalogue does
        // not. The fee is still CHARGED and still owed on the bill — what is
        // waived is the gate, not the money.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'walk_in',
            'skip_triage'             => true,
            'consultation_service_id' => $this->catalogue['Consultation'],
            'fee_required'            => false,
        ]);

        self::assertFalse($visit['visit']['fee_required']);
        self::assertSame(0, $visit['visit']['feeOutstanding']);

        $after = $this->hms->visits()->saveConsultation(
            $this->doctor,
            (string) $visit['visit']['id'],
            ['diagnosis' => 'Malaria'],
        );

        self::assertSame('in_consultation', (string) $after['visit']['status']);
    }

    public function test_a_consultation_that_costs_nothing_is_never_gated(): void
    {
        // A fee of zero cannot be cleared by any payment, so a visit that
        // claimed to be waiting for one would stop a doctor for ever. The
        // entity drops the flag rather than trusting the tick.
        $free = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Free review',
            'service_type' => 'consultation',
            'price'        => 0,
        ])['id'];

        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'walk_in',
            'skip_triage'             => true,
            'consultation_service_id' => $free,
            'fee_required'            => true,
        ]);

        self::assertFalse($visit['visit']['fee_required']);

        $after = $this->hms->visits()->saveConsultation(
            $this->doctor,
            (string) $visit['visit']['id'],
            ['diagnosis' => 'Malaria'],
        );

        self::assertSame('in_consultation', (string) $after['visit']['status']);
    }

    public function test_the_fee_is_required_unless_reception_says_otherwise(): void
    {
        // The default is YES. Forgetting the tick has to fail towards the
        // cashier, who is standing there, and not towards a month-end report.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        self::assertTrue($visit['visit']['fee_required']);
    }

    public function test_an_unpaid_visit_cannot_be_moved_into_consultation_by_hand(): void
    {
        // The other door. 4.2 lets a receptionist step outside the normal path,
        // and a visit parked on `in_consultation` with the fee unpaid is the
        // same patient in the same chair behind a status that says otherwise.
        $visit = $this->openFeeVisit();

        $this->expectExceptionMessage('The consultation fee on this visit has not been cleared.');

        $this->hms->visits()->moveTo($this->cashier, (string) $visit['visit']['id'], [
            'status' => 'in_consultation',
        ]);
    }

    public function test_an_unpaid_visit_can_still_be_sent_to_the_cashier(): void
    {
        // Gating the payment queue would trap the visit where it stands: the
        // only way out of an unpaid consultation is the till.
        $visit = $this->openFeeVisit();

        $moved = $this->hms->visits()->moveTo($this->cashier, (string) $visit['visit']['id'], [
            'status' => 'waiting_payment',
        ]);

        self::assertSame('waiting_payment', (string) $moved['visit']['status']);
    }

    public function test_the_doctors_queue_says_which_visits_are_waiting_on_the_cashier(): void
    {
        // So a doctor reading a queue of thirty is not told thirty times by a
        // refusal. Computed through the entity, so the badge and the gate
        // cannot disagree.
        $blocked = $this->openFeeVisit(name: 'Sarah Nabirye');
        $paid    = $this->openFeeVisit(name: 'Peter Okello');

        $till = $this->openShift($this->cashier, 50_000);

        $this->hms->billing()->pay($till, (string) $paid['bill']['id'], ['amount' => 20_000]);

        $queue = [];

        foreach ($this->hms->visits()->queue($this->doctor, 'doctor') as $row) {
            $queue[(string) $row['visit_no']] = $row['feeOutstanding'];
        }

        self::assertSame(20_000, $queue[(string) $blocked['visit']['visit_no']]);
        self::assertSame(0, $queue[(string) $paid['visit']['visit_no']]);
    }

    public function test_a_visit_cannot_be_gated_on_a_fee_that_is_not_a_consultation(): void
    {
        // A service id that is not on the consultation list is either the
        // admission fee or a withdrawn row. Both are refused by the one check.
        $registration = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Registration',
            'service_type' => 'registration',
            'price'        => 5_000,
        ])['id'];

        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $this->expectExceptionMessage('That is not a consultation on this branch\'s price list.');

        $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'opd',
            'consultation_service_id' => $registration,
        ]);
    }

    public function test_naming_the_consultation_twice_charges_it_once(): void
    {
        // `service_ids` has always been able to charge the fee, and the picker
        // now names it too. The merge means a clerk who does both is billed
        // once — the idempotency key in `chargeServiceLines()` is the visit and
        // the service, so the second line is the same line.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Sarah Nabirye'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
            'service_ids'             => [$this->catalogue['Consultation']],
        ]);

        self::assertSame(20_000, (int) $visit['bill']['total']);
    }

    /**
     * A visit opened for the seeded 20,000 consultation, with the fee required.
     *
     * @return array<string, mixed>  the `show()` bundle, so the bill is to hand
     */
    private function openFeeVisit(string $name = 'Sarah Nabirye'): array
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient'];

        return $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient['id'],
            'type'                    => 'walk_in',
            // Straight to the doctor's queue, which is where the gate is.
            'skip_triage'             => true,
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);
    }

    public function test_registering_the_same_person_twice_warns_but_does_not_refuse(): void
    {
        // FR-1.3. Both registrations succeed; the desk is told.
        $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Amina Nakato',
            'phone'     => '0772123456',
        ]);

        $second = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'AMINA NAKATO',
            'phone'     => '+256772123456',
        ]);

        self::assertNotSame('', (string) $second['patient']['id']);
        self::assertCount(1, $second['possibleDuplicates']);
        self::assertSame('RS-000001', $second['possibleDuplicates'][0]['patient']['patient_no']);
    }

    public function test_the_duplicate_search_answers_flat_rows_a_screen_can_draw(): void
    {
        // `possibleDuplicates()` answers `{score, patient}`, which the desk
        // reads and a LIST cannot: a console row is built from a record's own
        // scalar columns, so a nested patient is dropped and the screen draws
        // a column of bare scores. `duplicateSearch()` is the flat twin, and
        // this is the shape the Possible duplicates screen depends on.
        $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Amina Nakato',
            'phone'     => '0772123456',
        ]);

        $rows = $this->hms->patients()->duplicateSearch($this->cashier, [
            'full_name' => 'AMINA NAKATO',
            'phone'     => '+256772123456',
        ]);

        self::assertCount(1, $rows);

        $row = $rows[0];

        // FLAT: the patient's own columns sit at the top level, so the row
        // spec's `full_name`/`patient_no`/`phone` resolve.
        self::assertSame('RS-000001', $row['patient_no']);
        self::assertSame('Amina Nakato', $row['full_name']);
        self::assertArrayNotHasKey('patient', $row);
        self::assertArrayNotHasKey('score', $row);

        // The two things only the comparison knows.
        self::assertGreaterThan(0.0, $row['match_score']);
        self::assertSame('Name and phone', $row['matched_on']);
    }

    public function test_the_duplicate_search_is_empty_until_it_is_asked(): void
    {
        // The screen opens with no name and no phone, and must answer an
        // empty list rather than the whole register — which is why its nav row
        // says so in its `empty` line instead of looking broken.
        $this->hms->patients()->register($this->cashier, ['full_name' => 'Amina Nakato']);

        self::assertSame([], $this->hms->patients()->duplicateSearch($this->cashier, []));
    }

    public function test_a_doctor_cannot_take_money_and_a_cashier_cannot_enter_a_diagnosis(): void
    {
        // 9.4: "Every role sees only the screens allowed for it."
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Test Patient'])['patient'];
        $visit   = $this->hms->visits()->open($this->cashier, ['patient_id' => $patient['id'], 'type' => 'opd']);
        $visitId = (string) $visit['visit']['id'];

        $this->expectExceptionMessageMatches('/does not allow this \(consultations\)/');
        $this->hms->visits()->saveConsultation($this->cashier, $visitId, ['diagnosis' => 'Malaria']);
    }

    public function test_a_triage_nurse_cannot_read_the_cash_report(): void
    {
        $this->expectExceptionMessageMatches('/does not allow this \(reports\)/');

        $this->hms->reports()->run($this->triage, 'sales_summary', []);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function seedCatalogue(): void
    {
        $owner = $this->admin;

        $this->catalogue['Consultation'] = (string) $this->hms->catalog()->create($owner, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];

        $this->catalogue['Malaria slide'] = (string) $this->hms->catalog()->create($owner, CatalogKind::LabTest, [
            'name'        => 'Malaria slide',
            'price'       => 15_000,
            'sample_type' => 'blood',
            'fields'      => [
                ['field_name' => 'Parasites', 'result_type' => 'boolean'],
                [
                    'field_name'  => 'Parasite density',
                    'result_type' => 'numeric',
                    'unit'        => '/µL',
                    'normal_min'  => 0,
                    'normal_max'  => 200,
                ],
            ],
        ])['id'];

        $this->catalogue['Coartem'] = (string) $this->hms->catalog()->create($owner, CatalogKind::Medicine, [
            'name'          => 'Coartem',
            'form'          => 'tablet',
            'strength'      => '20/120mg',
            'unit'          => 'tablet',
            'buy_price'     => 300,
            'sell_price'    => 500,
            'reorder_level' => 50,
        ])['id'];

        // FR-7.1: opening stock.
        $this->hms->stock()->receive($owner, [
            'medicine_id'   => $this->catalogue['Coartem'],
            'movement_type' => 'opening',
            'quantity'      => 500,
            'unit_cost'     => 300,
        ]);
    }

    private function openShift(HospitalContext $context, int $float): HospitalContext
    {
        $shift = $this->hms->shifts()->open($context, ['opening_float' => $float]);

        return $context->withShift((string) $shift['id']);
    }

    private function onHand(string $medicine): int
    {
        return $this->hms->stock()->movements(
            $this->hms->owner,
            $this->catalogue[$medicine],
            [],
        )['onHand'];
    }

    /** @param list<array<string, mixed>> $fields */
    private function fieldNamed(array $fields, string $name): string
    {
        foreach ($fields as $field) {
            if ((string) $field['field_name'] === $name) {
                return (string) $field['id'];
            }
        }

        self::fail('No result field named ' . $name);
    }

    /** Stand in for the till having printed something, so the next read is a reprint. */
    private function logPrint(string $document, string $documentId): void
    {
        $this->hms->database->port->execute(
            'INSERT INTO hms_print_log (id, document, document_id, is_duplicate, printed_by, printed_at,'
            . ' branch_id, rev, is_voided, created_at, updated_at)'
            . ' VALUES (:id, :doc, :docid, :dup, :by, :at, :branch, :rev, :voided, :c, :u)',
            [
                'id'     => \Plugins\Hospital\Domain\ValueObjects\Uuid::v4()->value,
                'doc'    => $document,
                'docid'  => $documentId,
                'dup'    => 0,
                'by'     => $this->cashier->userId,
                'at'     => '2026-11-18 10:30:00',
                'branch' => $this->hms->branchId,
                'rev'    => 0,
                'voided' => 0,
                'c'      => '2026-11-18 10:30:00',
                'u'      => '2026-11-18 10:30:00',
            ],
        );
    }
}
