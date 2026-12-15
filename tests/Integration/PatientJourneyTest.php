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
        self::assertSame('open', $bill['bill']['status']);

        // FR-9.1: "The cashier sees the full bill on one screen."
        self::assertCount(3, $bill['items']);

        $paid = $this->hms->billing()->pay($this->cashier, (string) $bill['bill']['id'], [
            'amount'   => 47_000,
            'tendered' => 50_000,
        ]);

        self::assertSame(3_000, $paid['change']);
        self::assertSame('cleared', $paid['bill']['status']);
        self::assertSame(0, (int) $paid['bill']['balance']);

        // FR-9.3 and PRN-2: every field the receipt must carry.
        $receipt = $paid['receipt']['text'];

        self::assertStringContainsString('Red Sea Specialized Medical Service', $receipt);
        self::assertStringContainsString('RS-R000001', $receipt);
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
