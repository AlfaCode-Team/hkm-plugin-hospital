<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The hospital's final amendment list, each item proved against the real schema.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY ONE FILE AND NOT SIX
 * ────────────────────────────────────────────────────────────────────────────
 *
 * These nine changes are one conversation with one hospital, and most of them
 * touch the same journey: a patient is assigned to a doctor, the doctor orders
 * something, the cashier is told, the cashier takes the money, the department
 * is told. Split across six files, each would need the same five staff accounts
 * and the same catalogue, and the ONE thing worth asserting — that the hand-off
 * chain is unbroken end to end — would be asserted nowhere.
 *
 * What each test covers:
 *
 *   1  doctor assignment      the assigned doctor is told, and ONLY them
 *   1  queue restriction      a doctor's queue is their own patients plus the
 *                             unassigned; an administrator still sees all
 *   2  lab workflow           ordering bills and tells the cashier; settling
 *                             tells the lab; the queue says so afterwards
 *   3  procedures             a procedure can be ordered at all, and lands on
 *                             the queue the hospital was looking at
 *   4  medication             prescribing bills and tells the cashier;
 *                             dispensing is refused until the bill is settled
 *   5  grace window           a paid consultation waives the next one inside
 *                             the window, and a waived one does not chain
 *   6  clearance              closing the consultation tells the cashier
 *   7  shifts                 a till past its deadline closes uncounted; an
 *                             extension moves the deadline from the deadline
 *   8  printing               a logged print makes the next copy a DUPLICATE
 *
 * Item 9 (where pharmacy medicines are entered) is a question about an existing
 * screen and not a change, so there is nothing here to assert about it —
 * `PatientJourneyTest` already registers a medicine through that catalogue.
 */
final class AmendmentsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $otherDoctor;
    private HospitalContext $lab;
    private HospitalContext $pharmacy;

    /** @var array<string, string> */
    private array $catalogue = [];

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_amendments');

        $this->admin       = $this->hms->user('batte', [Role::Admin]);
        $this->cashier     = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor      = $this->hms->user('mukasa', [Role::Doctor]);
        $this->otherDoctor = $this->hms->user('opio', [Role::Doctor]);
        $this->lab         = $this->hms->user('kato', [Role::Lab]);
        $this->pharmacy    = $this->hms->user('achan', [Role::Pharmacy]);

        $this->seedCatalogue();
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── 1. Doctor-specific assignment ───────────────────────────────────────

    public function test_the_assigned_doctor_is_notified_and_the_other_doctors_are_not(): void
    {
        $patient = $this->register('Amina Nakato');

        $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient,
            'type'       => 'opd',
            'doctor_id'  => $this->doctor->userId,
            'complaint'  => 'Fever for three days',
        ]);

        // ONE row, addressed to a USER and to no role.
        //
        // The role matters as much as the user here: `unreadFor()` matches
        // `audience_user_id = :me OR audience_role IN (...)`, so a row carrying
        // both would reach every doctor in the hospital — which is what the
        // hospital asked us to stop.
        $rows = $this->hms->rows(
            "SELECT audience_role, audience_user_id, title FROM hms_notifications WHERE kind = 'visit.assigned'",
        );

        self::assertCount(1, $rows);
        self::assertNull($rows[0]['audience_role'], 'a role here would tell every doctor');
        self::assertSame($this->doctor->userId, $rows[0]['audience_user_id']);
        self::assertStringContainsString('Amina Nakato', (string) $rows[0]['title']);

        // And read back through the published contract, from both doctors.
        self::assertSame(
            1,
            $this->unreadOf($this->doctor, 'visit.assigned'),
            'the assigned doctor was not told',
        );
        self::assertSame(
            0,
            $this->unreadOf($this->otherDoctor, 'visit.assigned'),
            'another doctor was told about a patient who is not theirs',
        );
    }

    public function test_a_doctors_queue_is_their_own_patients_plus_the_unassigned(): void
    {
        $mine     = $this->openVisit('Mine Nakato', doctorId: $this->doctor->userId);
        $theirs   = $this->openVisit('Theirs Okello', doctorId: $this->otherDoctor->userId);
        $nobodys  = $this->openVisit('Nobodys Achan', doctorId: null);

        $queue = static fn(array $rows): array => array_column($rows, 'id');

        $mineSees = $queue($this->hms->visits()->queue($this->doctor, 'doctor'));

        self::assertContains($mine, $mineSees);
        self::assertNotContains($theirs, $mineSees, "another doctor's patient is on this queue");

        // THE EXEMPTION THAT MAKES THE RULE SAFE. A visit reception did not
        // assign belongs to whoever is free; hiding it would mean nobody sees
        // it, which is worse than everybody seeing it.
        self::assertContains($nobodys, $mineSees, 'an unassigned patient is on no queue at all');

        // The other doctor's view is the mirror image.
        $theirsSees = $queue($this->hms->visits()->queue($this->otherDoctor, 'doctor'));
        self::assertContains($theirs, $theirsSees);
        self::assertNotContains($mine, $theirsSees);

        // An administrator still answers "where is this patient".
        $adminSees = $queue($this->hms->visits()->queue($this->admin, 'doctor'));
        self::assertContains($mine, $adminSees);
        self::assertContains($theirs, $adminSees);
        self::assertContains($nobodys, $adminSees);
    }

    public function test_the_queue_badge_counts_what_the_queue_shows(): void
    {
        $this->openVisit('Mine Nakato', doctorId: $this->doctor->userId);
        $this->openVisit('Theirs Okello', doctorId: $this->otherDoctor->userId);
        $this->openVisit('Nobodys Achan', doctorId: null);

        // A badge of three over a list of two sends a doctor looking for a
        // patient who is not hers. The count and the list answer one question.
        $counts = $this->hms->visits()->queueCounts($this->doctor);
        $listed = \count($this->hms->visits()->queue($this->doctor, 'doctor'));

        self::assertSame($listed, $counts['waiting_doctor']);
        self::assertSame(2, $listed, 'own patient plus the unassigned one');

        self::assertSame(3, $this->hms->visits()->queueCounts($this->admin)['waiting_doctor']);
    }

    public function test_turning_the_setting_off_restores_the_shared_queue(): void
    {
        $mine   = $this->openVisit('Mine Nakato', doctorId: $this->doctor->userId);
        $theirs = $this->openVisit('Theirs Okello', doctorId: $this->otherDoctor->userId);

        $this->hms->admin()->saveSettings($this->hms->owner, ['visits.doctor_scoped' => false]);

        $sees = array_column($this->hms->visits()->queue($this->doctor, 'doctor'), 'id');

        self::assertContains($mine, $sees);
        self::assertContains($theirs, $sees, 'the setting did not turn the restriction off');
    }

    // ── 2. Laboratory workflow ──────────────────────────────────────────────

    public function test_ordering_tests_bills_them_and_tells_the_cashier(): void
    {
        $visit = $this->openVisit('Amina Nakato', doctorId: $this->doctor->userId);
        $this->openConsultation($visit);

        $this->hms->visits()->orderLabTests($this->doctor, $visit, [
            'lab_test_ids' => $this->catalogue['Malaria slide'],
        ]);

        // The charge was always there; what was missing was anybody knowing.
        $bill = $this->hms->billing()->forVisit($this->cashier, $visit);
        self::assertSame(15_000, (int) $bill['bill']['balance']);

        self::assertSame(1, $this->unreadOf($this->cashier, 'lab.awaiting_payment'));
        self::assertSame(
            0,
            $this->unreadOf($this->lab, 'lab.awaiting_payment'),
            'the lab was told about work that has not been paid for',
        );
    }

    public function test_settling_the_bill_tells_the_lab_and_the_queue_says_paid(): void
    {
        $visit = $this->openVisit('Amina Nakato', doctorId: $this->doctor->userId);
        $this->openConsultation($visit);

        $this->hms->visits()->orderLabTests($this->doctor, $visit, [
            'lab_test_ids' => $this->catalogue['Malaria slide'],
        ]);

        // Before the money: the lab can see the order and that it is not paid.
        $before = $this->labRowFor($visit);
        self::assertSame('unpaid', $before['feeState']);
        self::assertSame(0, $this->unreadOf($this->lab, 'lab.cleared_for_collection'));

        $this->settle($visit);

        self::assertSame(
            1,
            $this->unreadOf($this->lab, 'lab.cleared_for_collection'),
            'the lab was never told the patient had paid',
        );

        // AND THE SCREEN SAYS IT EVER AFTER. A notification is a moment; an
        // attendant who was not watching the bell still has to know.
        self::assertSame('paid', $this->labRowFor($visit)['feeState']);
    }

    // ── 3. Procedures ───────────────────────────────────────────────────────

    public function test_a_procedure_can_be_ordered_and_appears_on_the_procedures_queue(): void
    {
        $visit = $this->openVisit('Amina Nakato', doctorId: $this->doctor->userId);

        // This is the whole of the hospital's third item: the endpoint existed,
        // no form reached it, so `hms_procedure_orders` was always empty and
        // Clinical → Procedures was read as a broken import.
        $this->hms->visits()->orderProcedures($this->doctor, $visit, [
            'procedure_ids' => $this->catalogue['Wound dressing'],
            'notes'         => 'Left forearm',
        ]);

        $queue = $this->hms->visits()->procedureQueue($this->doctor);

        self::assertCount(1, $queue);
        self::assertSame('Wound dressing', $queue[0]['procedure_name']);
        self::assertSame('Left forearm', $queue[0]['notes']);

        // Charged when ordered, per FR-5.3 — not when performed.
        self::assertSame(
            8_000,
            (int) $this->hms->billing()->forVisit($this->cashier, $visit)['bill']['balance'],
        );
        self::assertSame(1, $this->unreadOf($this->cashier, 'procedure.awaiting_payment'));
    }

    public function test_the_catalogue_is_readable_by_the_doctor_who_orders_from_it(): void
    {
        // The picker bug, as a test. `CatalogService::moduleFor()` governs every
        // catalogue with `admin`, which a doctor reads as the empty string — so
        // the three ordering forms pointed their pickers at a list their own
        // user could not open, and the dialog drew "This list cannot be read
        // from the console" over a required field.
        $procedures = $this->hms->visits()->orderableProcedures($this->doctor);
        $tests      = $this->hms->visits()->orderableLabTests($this->doctor);
        $services   = $this->hms->visits()->orderableServices($this->cashier);

        self::assertSame(['Wound dressing'], array_column($procedures, 'name'));
        self::assertSame(8_000, $procedures[0]['price']);

        self::assertSame(['Malaria slide'], array_column($tests, 'name'));
        self::assertSame('blood', $tests[0]['about'], 'the sample type is what a picker needs');

        self::assertContains('Consultation', array_column($services, 'name'));

        // And the admin-gated screen is still admin-gated: this adds a read for
        // the people who order, it does not open the price list.
        $this->expectExceptionMessageMatches('/does not allow this \(admin\)/i');
        $this->hms->catalog()->list($this->doctor, CatalogKind::Procedure, []);
    }

    // ── 4. Medication workflow ──────────────────────────────────────────────

    public function test_prescribing_bills_tells_the_cashier_and_blocks_dispensing_until_paid(): void
    {
        $visit = $this->openVisit('Amina Nakato', doctorId: $this->doctor->userId);

        $written = $this->hms->visits()->prescribe($this->doctor, $visit, [
            'items' => [[
                'medicine_id' => $this->catalogue['Coartem'],
                'quantity'    => 24,
                'dose'        => '4 tablets',
                'frequency'   => 'twice a day',
                'duration'    => '3 days',
            ]],
        ]);

        $prescription = (string) $written['prescriptionId'];

        self::assertSame(1, $this->unreadOf($this->cashier, 'prescription.awaiting_payment'));

        // The gate that was already there, asserted so it cannot be lost.
        try {
            $this->hms->pharmacy()->dispense($this->pharmacy, $prescription, []);
            self::fail('an unpaid prescription was dispensed');
        } catch (\Throwable $e) {
            self::assertStringContainsString('cashier', $e->getMessage());
        }

        $this->settle($visit);

        self::assertSame(
            1,
            $this->unreadOf($this->pharmacy, 'prescription.cleared_for_dispensing'),
            'the pharmacy was never told the patient had paid',
        );

        // And now it goes through.
        $dispensed = $this->hms->pharmacy()->dispense($this->pharmacy, $prescription, []);
        self::assertSame('dispensed', (string) $dispensed['prescription']['status']);
    }

    // ── 5. The two-week consultation grace period ───────────────────────────

    public function test_a_paid_consultation_waives_the_next_one_inside_the_window(): void
    {
        $patient = $this->register('Amina Nakato');
        $first   = $this->openPaidConsultation($patient);

        // Ten days later, inside the fortnight.
        $this->hms->clock->travel('+10 days');

        $second = $this->hms->visits()->open($this->cashier, [
            'patient_id'                => $patient,
            'type'                      => 'opd',
            'consultation_service_id'   => $this->catalogue['Consultation'],
        ]);

        self::assertSame(0, (int) $second['visit']['consultation_fee'], 'the fee was not waived');
        self::assertFalse((bool) $second['visit']['fee_required']);

        // NOTHING WAS CHARGED, and that is the point of waiving before billing:
        // a charge raised and then forgiven leaves a line the cashier has to
        // explain and the debtors report has to exclude.
        // NO BILL AT ALL, not a bill of zero: nothing was charged, so no bill
        // row was ever raised. That is the difference between waiving a fee and
        // forgiving one, and it is the whole reason the check happens before
        // `chargeServiceLines()` rather than after it.
        self::assertNull(
            $this->hms->billing()->forVisit($this->cashier, (string) $second['visit']['id'])['bill'],
        );

        // The waiver names the visit that earned it, or the month-end question
        // "why is this consultation on no bill" has no answer anywhere.
        $line = $this->hms->rows(
            "SELECT details FROM hms_audit_log WHERE action = 'visit.opened' ORDER BY rev DESC LIMIT 1",
        )[0];
        $details = json_decode((string) $line['details'], true);

        self::assertTrue($details['consultation_waived']);
        self::assertSame(10, $details['paid_days_ago']);
        self::assertSame($first['visitNo'], $details['paid_on_visit']);
    }

    public function test_the_window_closes_and_an_unpaid_consultation_never_opened_one(): void
    {
        $patient = $this->register('Amina Nakato');
        $this->openPaidConsultation($patient);

        // Fifteen days: one past the fortnight.
        $this->hms->clock->travel('+15 days');

        $late = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        self::assertSame(20_000, (int) $late['visit']['consultation_fee'], 'the window did not close');

        // A SECOND PATIENT, whose consultation was never paid for. An unpaid
        // visit must not open a window, or the fee is avoided by not paying it.
        $other = $this->register('Opio Okello');

        $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $other,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        $this->hms->clock->travel('+1 day');

        $again = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $other,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        self::assertSame(
            20_000,
            (int) $again['visit']['consultation_fee'],
            'an unpaid consultation opened a grace window',
        );
    }

    public function test_a_waived_consultation_does_not_itself_grant_another_window(): void
    {
        $patient = $this->register('Amina Nakato');
        $this->openPaidConsultation($patient);

        // Day 10: waived off the paid visit on day 0.
        $this->hms->clock->travel('+10 days');
        $waived = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);
        self::assertSame(0, (int) $waived['visit']['consultation_fee']);

        // Day 20: the paid visit is now out of range, and the WAIVED one on day
        // 10 must not stand in for it — otherwise one payment rolls forward for
        // ever, a fortnight at a time.
        $this->hms->clock->travel('+10 days');
        $third = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        self::assertSame(
            20_000,
            (int) $third['visit']['consultation_fee'],
            'a waived consultation chained into another free fortnight',
        );
    }

    public function test_zero_days_turns_the_grace_window_off(): void
    {
        $patient = $this->register('Amina Nakato');
        $this->openPaidConsultation($patient);

        $this->hms->admin()->saveSettings($this->hms->owner, ['consultation.grace_days' => 0]);
        $this->hms->clock->travel('+1 day');

        $next = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patient,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        self::assertSame(20_000, (int) $next['visit']['consultation_fee'], 'zero did not turn it off');
    }

    // ── 6. The doctor's clearance notification ──────────────────────────────

    public function test_closing_the_consultation_tells_the_cashier_and_saving_it_open_does_not(): void
    {
        $patient = $this->register('Amina Nakato');
        $visit   = $this->openPaidConsultation($patient)['visitId'];

        // Saved but NOT closed: the doctor is still typing, and a counter told
        // about every keystroke stops reading its notifications.
        $this->hms->visits()->saveConsultation($this->doctor, $visit, [
            'complaints' => 'Fever',
            'close'      => false,
        ]);

        self::assertSame(0, $this->unreadOf($this->cashier, 'visit.cleared'));

        $this->hms->visits()->saveConsultation($this->doctor, $visit, [
            'diagnosis' => 'Malaria',
            'close'     => true,
        ]);

        self::assertSame(1, $this->unreadOf($this->cashier, 'visit.cleared'));

        // The DIAGNOSIS IS NOT IN IT. A notification is read by a cashier, and
        // 3.4 keeps clinical detail to the people with a clinical module.
        $row = $this->hms->rows(
            "SELECT title, body FROM hms_notifications WHERE kind = 'visit.cleared'",
        )[0];

        self::assertStringContainsString('Amina Nakato', (string) $row['title']);
        self::assertStringNotContainsString('Malaria', (string) $row['body']);
    }

    // ── 7. Shift management ─────────────────────────────────────────────────

    public function test_a_till_past_its_deadline_is_closed_uncounted_and_dated_to_the_deadline(): void
    {
        $cashier = $this->openShift($this->cashier, 50_000);
        $shift   = $cashier->shiftId;

        self::assertSame([], $this->hms->shifts()->overdue($this->admin), 'a fresh till is not overdue');

        // The harness opens at 10:30, so this is the day shift of the 18th and
        // its window ends when the night shift begins at 20:00.
        $this->hms->clock->travel('+10 hours');

        self::assertSame([$shift], $this->hms->shifts()->overdue($this->admin));

        $result = $this->hms->shifts()->closeOverdue($this->admin);
        self::assertSame(1, $result['closed']);
        self::assertSame(0, $result['failed']);

        $row = $this->hms->rows('SELECT * FROM hms_shifts WHERE id = :id', ['id' => $shift])[0];

        // DATED TO THE DEADLINE, not to the sweep. A till that should have
        // closed at 20:00 and is swept at 06:00 did not take money overnight,
        // and dating the close to 06:00 would put the whole night inside the
        // day shift's span — every report summing `spanOf()` double-counts it.
        self::assertStringContainsString('20:00:00', (string) $row['closed_at']);

        // An auto-close is NOT a counted close, and says so.
        self::assertNull($row['counted_cash'], 'the sweep asserted a drawer count it did not make');
        self::assertNull($row['difference']);
        self::assertSame(50_000, (int) $row['expected_cash']);
        self::assertStringContainsString('not counted', (string) $row['close_note']);

        self::assertSame(1, $this->unreadOf($this->admin, 'shift.auto_closed'));

        // Idempotent, so a doubled cron entry is harmless.
        self::assertSame(0, $this->hms->shifts()->closeOverdue($this->admin)['closed']);
    }

    public function test_an_extension_is_measured_from_the_deadline_and_never_shortens_a_shift(): void
    {
        $cashier = $this->openShift($this->cashier, 50_000);
        $shift   = $cashier->shiftId;

        // Granted at 10:30 for one hour. The day shift ends at 20:00, so this
        // means 21:00 — NOT 11:30. The same decision has to mean the same thing
        // whenever the supervisor reaches the screen, and measuring from the
        // clock would also let repeated small grants walk the deadline all
        // night.
        $this->hms->shifts()->extend($this->admin, [
            'shift_id' => $shift,
            'minutes'  => 60,
            'note'     => 'Queue still at the counter',
        ]);

        $row = $this->hms->rows('SELECT extended_until, extended_by FROM hms_shifts WHERE id = :id', ['id' => $shift])[0];
        self::assertStringContainsString('21:00:00', (string) $row['extended_until']);
        self::assertSame($this->admin->userId, $row['extended_by']);

        // 20:30 — past the window, inside the extension.
        $this->hms->clock->travel('+10 hours');
        self::assertSame([], $this->hms->shifts()->overdue($this->admin), 'the extension was ignored');
        self::assertSame(0, $this->hms->shifts()->closeOverdue($this->admin)['closed']);

        // 21:30 — past the extension.
        $this->hms->clock->travel('+1 hour');
        self::assertSame([$shift], $this->hms->shifts()->overdue($this->admin));
    }

    public function test_a_cashier_cannot_extend_their_own_till(): void
    {
        $cashier = $this->openShift($this->cashier, 50_000);

        // The whole point of the boundary is that somebody counts the money at
        // it. A cashier who could extend their own drawer could avoid every
        // count, so this is `admin` and not "whoever holds the till".
        $this->expectExceptionMessageMatches('/does not allow this \(admin\)/i');
        $this->hms->shifts()->extend($cashier, ['shift_id' => $cashier->shiftId, 'minutes' => 60]);
    }

    public function test_the_current_till_reports_the_deadline_it_is_counting_down_to(): void
    {
        $cashier = $this->openShift($this->cashier, 50_000);

        $current = $this->hms->shifts()->current($cashier);

        self::assertStringContainsString('20:00', (string) $current['mustCloseBy']);
        self::assertFalse($current['isOverdue']);
        self::assertSame(570, $current['minutesLeft'], '10:30 to 20:00 is nine and a half hours');

        $this->hms->clock->travel('+10 hours');
        $late = $this->hms->shifts()->current($cashier);

        self::assertTrue($late['isOverdue']);
        // NEGATIVE on purpose: "closes in -30 minutes" is true, where a value
        // clamped at zero says the deadline is still ahead.
        self::assertSame(-30, $late['minutesLeft']);
    }

    // ── 8. Printing ─────────────────────────────────────────────────────────

    public function test_a_logged_print_makes_the_next_copy_a_duplicate(): void
    {
        $patient = $this->register('Amina Nakato');
        $paid    = $this->openPaidConsultation($patient);
        $visit   = $paid['visitId'];

        $bill = (string) $this->hms->billing()->forVisit($this->cashier, $visit)['bill']['id'];

        // Building a document is NOT printing it — `pay()` returns a receipt
        // with every payment, and if that counted, the first real copy would
        // come out stamped DUPLICATE.
        self::assertFalse($this->hms->billing()->invoice($this->cashier, $bill)['isDuplicate']);
        self::assertFalse($this->hms->billing()->invoice($this->cashier, $bill)['isDuplicate']);

        $this->hms->billing()->recordPrint($this->cashier, [
            'document'    => 'invoice',
            'document_id' => $bill,
            'printer'     => 'Counter 1',
        ]);

        self::assertTrue(
            $this->hms->billing()->invoice($this->cashier, $bill)['isDuplicate'],
            'a reprinted invoice carried no DUPLICATE',
        );

        // PRN-4: "Every print is logged."
        $log = $this->hms->rows("SELECT * FROM hms_print_log WHERE document = 'invoice'");
        self::assertCount(1, $log);
        self::assertSame('Counter 1', $log[0]['printer']);
        self::assertSame($this->cashier->userId, $log[0]['printed_by']);

        // The receipt keeps its own count, so printing an invoice does not make
        // the receipt a duplicate.
        $payment = (string) $this->hms->rows(
            'SELECT id FROM hms_payments WHERE bill_id = :b',
            ['b' => $bill],
        )[0]['id'];

        self::assertFalse($this->hms->billing()->receipt($this->cashier, $payment)['isDuplicate']);
    }

    public function test_a_misspelled_document_kind_is_refused(): void
    {
        // `document` is the key the count is grouped by, so a typo would start a
        // fresh series in silence and every copy would print as an original.
        $this->expectExceptionMessageMatches('/receipt, invoice, prescription, shift_summary/');
        $this->hms->billing()->recordPrint($this->cashier, [
            'document'    => 'reciept',
            'document_id' => $this->hms->owner->userId,
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /**
     * Put the visit where a doctor may order from it.
     *
     * `Visit::moveTo()` only reaches the lab from `in_consultation`, which is
     * 4.1's own order of events: the doctor sees the patient, then orders. A
     * test that skipped it would be asserting against a transition the entity
     * refuses.
     */
    private function openConsultation(string $visitId): void
    {
        $this->hms->visits()->saveConsultation($this->doctor, $visitId, [
            'complaints' => 'Fever for three days',
            'close'      => false,
        ]);
    }

    private function register(string $name): string
    {
        return (string) $this->hms->patients()->register($this->cashier, [
            'full_name' => $name,
            'sex'       => 'female',
            'age_years' => 29,
        ])['patient']['id'];
    }

    /** @return string the visit id */
    private function openVisit(string $name, ?string $doctorId): string
    {
        $input = [
            // WALK_IN, because only a walk-in may skip triage —
            // `VisitType::maySkipTriage()` — and an `opd` visit with the flag
            // set still lands on the triage queue, where none of these tests
            // would find it.
            'patient_id'  => $this->register($name),
            'type'        => 'walk_in',
            'skip_triage' => true,
        ];

        if ($doctorId !== null) {
            $input['doctor_id'] = $doctorId;
        }

        return (string) $this->hms->visits()->open($this->cashier, $input)['visit']['id'];
    }

    /**
     * A visit opened WITH a consultation fee and that fee actually settled —
     * the only thing that opens a grace window.
     *
     * @return array{visitId: string, visitNo: string}
     */
    private function openPaidConsultation(string $patientId): array
    {
        $opened = $this->hms->visits()->open($this->cashier, [
            'patient_id'              => $patientId,
            'type'                    => 'opd',
            'consultation_service_id' => $this->catalogue['Consultation'],
        ]);

        $visitId = (string) $opened['visit']['id'];
        $this->settle($visitId);

        return ['visitId' => $visitId, 'visitNo' => (string) $opened['visit']['visit_no']];
    }

    /** Pay off whatever this visit's bill currently owes. */
    private function settle(string $visitId): void
    {
        $bill    = $this->hms->billing()->forVisit($this->cashier, $visitId)['bill'];
        $balance = (int) $bill['balance'];

        if ($balance <= 0) {
            return;
        }

        $cashier = $this->cashier->shiftId === null
            ? $this->cashier = $this->openShift($this->cashier, 50_000)
            : $this->cashier;

        $this->hms->billing()->pay($cashier, (string) $bill['id'], ['amount' => $balance]);
    }

    private function openShift(HospitalContext $context, int $float): HospitalContext
    {
        return $context->withShift(
            (string) $this->hms->shifts()->open($context, ['opening_float' => $float])['id'],
        );
    }

    /** How many unread notifications of one kind this person can see. */
    private function unreadOf(HospitalContext $context, string $kind): int
    {
        $unread = $this->hms->admin()->notifications($context);
        $rows   = $unread['data'] ?? $unread;

        return \count(array_filter(
            (array) $rows,
            static fn(array $row): bool => (string) ($row['kind'] ?? '') === $kind,
        ));
    }

    /** @return array<string, mixed> the lab queue row for this visit */
    private function labRowFor(string $visitId): array
    {
        foreach ($this->hms->lab()->queue($this->lab) as $row) {
            if ((string) $row['visit_id'] === $visitId) {
                return $row;
            }
        }

        self::fail('that visit has no lab order on the queue');
    }

    private function seedCatalogue(): void
    {
        $this->catalogue['Consultation'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];

        $this->catalogue['Malaria slide'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::LabTest, [
            'name'        => 'Malaria slide',
            'price'       => 15_000,
            'sample_type' => 'blood',
            'fields'      => [['field_name' => 'Parasites', 'result_type' => 'boolean']],
        ])['id'];

        $this->catalogue['Wound dressing'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Procedure, [
            'name'  => 'Wound dressing',
            'price' => 8_000,
        ])['id'];

        $this->catalogue['Coartem'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name'       => 'Coartem',
            'form'       => 'tablet',
            'strength'   => '20/120mg',
            'unit'       => 'tablet',
            'buy_price'  => 300,
            'sell_price' => 500,
        ])['id'];

        $this->hms->stock()->receive($this->admin, [
            'medicine_id'   => $this->catalogue['Coartem'],
            'movement_type' => 'opening',
            'quantity'      => 500,
            'unit_cost'     => 300,
        ]);
    }
}
