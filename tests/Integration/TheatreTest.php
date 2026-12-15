<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Services\TheatreService;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\TheatreRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The operating list, on the real schema.
 *
 * The claims, in the order they matter most:
 *   - a room is never double-booked;
 *   - nobody goes into theatre without consent;
 *   - the procedure is charged when the patient goes in, never at booking, so
 *     a cancelled list leaves nothing on the bill;
 *   - a case that has been in theatre is closed by its note, not erased;
 *   - a count that does not reconcile stays visible on the case.
 *
 * The service is built here from the same collaborators Provider uses, because
 * Provider does not yet bind it.
 */
final class TheatreTest extends TestCase
{
    private HospitalHarness $hms;
    private TheatreService $theatre;

    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $surgeon;
    private HospitalContext $nurse;

    private string $surgeonId;
    private string $visitId;
    private string $patientId;
    private string $roomA;
    private string $roomB;
    private string $appendectomy;
    private string $consultation;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_theatre', '2026-12-14 07:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->surgeon = $this->hms->user('okello', [Role::Doctor]);
        $this->nurse   = $this->hms->user('apio', [Role::Nurse]);
        $this->surgeonId = $this->surgeon->userId;

        $db = $this->hms->makeInScope(Connection::class)->db;

        $this->theatre = new TheatreService(
            theatre:     new TheatreRepository($db),
            visits:      $this->hms->makeInScope(VisitRepository::class),
            inpatient:   $this->hms->makeInScope(InpatientRepository::class),
            orders:      $this->hms->makeInScope(OrderRepository::class),
            catalog:     $this->hms->makeInScope(CatalogRepository::class),
            users:       $this->hms->makeInScope(UserRepository::class),
            billing:     $this->hms->makeInScope(BillingServiceContract::class),
            audit:       $this->hms->makeInScope(AuditTrail::class),
            work:        $this->hms->makeInScope(UnitOfWork::class),
        );

        $this->roomA = (string) $this->theatre->createTheatre($this->admin, [
            'code' => 'OT1', 'name' => 'Main theatre', 'theatre_type' => 'major',
        ])['id'];

        $this->roomB = (string) $this->theatre->createTheatre($this->admin, [
            'code' => 'OT2', 'name' => 'Minor room', 'theatre_type' => 'minor',
        ])['id'];

        $this->appendectomy = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Procedure, [
            'name' => 'Appendicectomy', 'price' => 450_000,
        ])['id'];

        $this->consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 30_000,
        ])['id'];

        $this->patientId = (string) $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Sarah Nabirye', 'sex' => 'female', 'age_years' => 34, 'phone' => '0772000333',
        ])['patient']['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $this->patientId,
            'type'        => 'opd',
            'service_ids' => [$this->consultation],
        ]);

        $this->visitId = (string) $visit['visit']['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** @param array<string, mixed> $extra */
    private function book(string $roomId, string $start = '2026-12-15 08:00:00', array $extra = []): array
    {
        return $this->theatre->book($this->admin, $extra + [
            'visit_id'          => $this->visitId,
            'theatre_id'        => $roomId,
            'procedure_id'      => $this->appendectomy,
            'laterality'        => 'not_applicable',
            'anaesthesia_type'  => 'general',
            'scheduled_start'   => $start,
            'estimated_minutes' => 90,
            'surgeon_id'        => $this->surgeonId,
        ]);
    }

    private function billTotal(): int
    {
        return (int) $this->hms->billing()->forVisit($this->cashier, $this->visitId)['bill']['total'];
    }

    private function consent(string $caseId, array $extra = []): void
    {
        $this->theatre->recordConsent($this->nurse, $caseId, $extra + [
            'consent_by'          => 'patient',
            'consenter_name'      => 'Sarah Nabirye',
            'procedure_explained' => 'Removal of the appendix through a small cut in the right lower abdomen.',
            'risks_explained'     => true,
        ]);
    }

    /**
     * The consent CORRECTION form draws `risks_explained` as a three-way
     * select, because an edit form cannot use a checkbox — and its "leave as
     * it is" option posts an EMPTY STRING. `consentColumns()` merges the input
     * over the stored row, so that empty string used to beat the stored 1 and
     * the correction was refused with "Consent is not valid until the risks
     * have been explained" — on a consent that records them as explained,
     * because somebody fixed the spelling of a name.
     */
    public function test_correcting_a_consent_does_not_re_ask_whether_risks_were_explained(): void
    {
        $case = $this->book($this->roomA);
        $this->consent((string) $case['id']);

        $consentId = (string) $this->theatre->consents($this->nurse, (string) $case['id'])[0]['id'];

        $after = $this->theatre->updateConsent($this->nurse, $consentId, [
            'consenter_name'  => 'Sarah Nabirye-Mukasa',
            // Exactly what the three-way select posts for "leave as it is".
            'risks_explained' => '',
        ]);

        self::assertSame('Sarah Nabirye-Mukasa', $after['consenter_name']);
        self::assertTrue((bool) $after['risks_explained']);
    }

    // ── Booking and the room ─────────────────────────────────────────────────

    public function test_a_booked_case_takes_the_patient_and_the_visit_from_the_visit(): void
    {
        $case = $this->book($this->roomA);

        self::assertSame('booked', (string) $case['status']);
        self::assertSame($this->patientId, (string) $case['patient_id']);
        self::assertSame('Appendicectomy', (string) $case['planned_procedure']);
        self::assertSame('2026-12-15 09:30:00', (string) $case['scheduled_end']);
    }

    public function test_booking_charges_nothing_because_the_charge_waits_for_theatre(): void
    {
        $before = $this->billTotal();

        $this->book($this->roomA);

        // THE POINT OF LATE CHARGING. A booked list that is later cancelled must
        // not have left a charge behind, and billing has no way to take one back.
        self::assertSame($before, $this->billTotal());
    }

    public function test_the_same_room_cannot_be_double_booked(): void
    {
        $this->book($this->roomA, '2026-12-15 08:00:00');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('That theatre is already booked from 08:00 to 09:30 on 2026-12-15.');

        $this->book($this->roomA, '2026-12-15 09:00:00');
    }

    public function test_back_to_back_cases_in_one_room_do_not_clash(): void
    {
        $this->book($this->roomA, '2026-12-15 08:00:00');
        $second = $this->book($this->roomA, '2026-12-15 09:30:00');

        self::assertSame('booked', (string) $second['status']);
    }

    public function test_a_different_room_at_the_same_time_is_free(): void
    {
        $this->book($this->roomA, '2026-12-15 08:00:00');
        $other = $this->book($this->roomB, '2026-12-15 08:00:00');

        self::assertSame($this->roomB, (string) $other['theatre_id']);
    }

    public function test_a_cancelled_case_gives_its_room_back(): void
    {
        $first = $this->book($this->roomA, '2026-12-15 08:00:00');
        $this->theatre->cancelCase($this->admin, (string) $first['id'], ['reason' => 'Patient has a chest infection']);

        $second = $this->book($this->roomA, '2026-12-15 08:00:00');

        self::assertSame('booked', (string) $second['status']);
    }

    public function test_moving_a_case_does_not_clash_with_the_window_it_is_leaving(): void
    {
        $case = $this->book($this->roomA, '2026-12-15 08:00:00');

        $moved = $this->theatre->reschedule($this->admin, (string) $case['id'], [
            'scheduled_start' => '2026-12-15 08:15:00',
        ]);

        self::assertSame('2026-12-15 08:15:00', (string) $moved['scheduled_start']);
    }

    public function test_a_switched_off_room_takes_no_bookings(): void
    {
        $this->theatre->setTheatreActive($this->admin, $this->roomB, false);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('That theatre is switched off.');

        $this->book($this->roomB);
    }

    public function test_a_room_with_cases_still_booked_cannot_be_switched_off(): void
    {
        $this->book($this->roomA);

        $this->expectException(ValidationException::class);

        $this->theatre->setTheatreActive($this->admin, $this->roomA, false);
    }

    // ── A procedure order is referenced, not restated ────────────────────────

    public function test_a_case_names_the_procedure_order_and_does_not_charge_it_again(): void
    {
        $this->hms->visits()->orderProcedures($this->surgeon, $this->visitId, [
            'procedure_ids' => [$this->appendectomy],
        ]);

        $billed = $this->billTotal();
        $order  = $this->hms->visits()->procedureQueue($this->surgeon)[0];

        $case = $this->theatre->book($this->admin, [
            'visit_id'           => $this->visitId,
            'theatre_id'         => $this->roomA,
            'procedure_order_id' => (string) $order['id'],
            'laterality'         => 'right',
            'anaesthesia_type'   => 'spinal',
            'scheduled_start'    => '2026-12-15 08:00:00',
        ]);

        self::assertSame((string) $order['id'], (string) $case['procedure_order_id']);
        self::assertSame('Appendicectomy', (string) $case['planned_procedure']);
        self::assertSame($billed, $this->billTotal(), 'the order was already charged; the case adds nothing');
    }

    public function test_a_case_must_name_a_procedure_order_or_a_catalogue_procedure(): void
    {
        $this->expectException(ValidationException::class);

        $this->theatre->book($this->admin, [
            'visit_id'          => $this->visitId,
            'theatre_id'        => $this->roomA,
            'laterality'        => 'left',
            'anaesthesia_type'  => 'general',
            'scheduled_start'   => '2026-12-15 08:00:00',
        ]);
    }

    // ── Consent gate and the charge ──────────────────────────────────────────

    public function test_nobody_goes_into_theatre_without_consent(): void
    {
        $case = $this->book($this->roomA);

        try {
            $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'in_theatre']);
            self::fail('a booked case went into theatre');
        } catch (ValidationException $e) {
            // A booked case cannot reach in_theatre at all; the consent gate is the second guard, at consented.
            self::assertStringContainsString('cannot be moved to in theatre', $e->getMessage());
        }

        $after = $this->theatre->showCase($this->nurse, (string) $case['id']);
        self::assertSame('booked', (string) $after['status']);
        self::assertNull($after['actual_start']);
    }

    public function test_consent_moves_a_booked_case_to_consented(): void
    {
        $case = $this->book($this->roomA);

        $this->consent((string) $case['id']);

        self::assertSame('consented', (string) $this->theatre->showCase($this->nurse, (string) $case['id'])['status']);
    }

    public function test_consent_is_refused_until_the_risks_have_been_explained(): void
    {
        $case = $this->book($this->roomA);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Consent is not valid until the risks have been explained.');

        $this->consent((string) $case['id'], ['risks_explained' => false]);
    }

    public function test_a_guardian_must_be_named_by_their_relationship(): void
    {
        $case = $this->book($this->roomA);

        try {
            $this->consent((string) $case['id'], ['consent_by' => 'guardian', 'consenter_name' => 'Mary Nabirye']);
            self::fail('a guardian consent was accepted with no relationship');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('relationship', $e->errors);
        }
    }

    public function test_going_into_theatre_raises_the_procedure_charge_once(): void
    {
        $case = $this->book($this->roomA);
        $this->consent((string) $case['id']);

        $before = $this->billTotal();

        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'in_theatre']);
        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'recovery']);

        self::assertSame($before + 450_000, $this->billTotal());

        $after = $this->theatre->showCase($this->nurse, (string) $case['id']);
        self::assertSame('recovery', (string) $after['status']);
        self::assertNotNull($after['charged_at']);
    }

    public function test_cancelling_before_theatre_leaves_the_bill_exactly_as_it_was(): void
    {
        $case = $this->book($this->roomA);
        $this->consent((string) $case['id']);
        $before = $this->billTotal();

        $this->theatre->cancelCase($this->admin, (string) $case['id'], ['reason' => 'Patient declined surgery after a second opinion']);

        self::assertSame($before, $this->billTotal());
        self::assertSame('cancelled', (string) $this->theatre->showCase($this->admin, (string) $case['id'])['status']);
    }

    public function test_a_case_that_has_been_in_theatre_cannot_be_cancelled_or_voided(): void
    {
        $case = $this->book($this->roomA);
        $this->consent((string) $case['id']);
        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'in_theatre']);

        try {
            $this->theatre->cancelCase($this->admin, (string) $case['id'], ['reason' => 'Changed my mind']);
            self::fail('an operation that happened was cancelled');
        } catch (ValidationException $e) {
            self::assertStringContainsString('cannot be cancelled', $e->getMessage());
        }

        $this->expectException(ValidationException::class);
        $this->theatre->voidCase($this->admin, (string) $case['id'], ['reason' => 'Entered in error']);
    }

    public function test_a_booking_entered_in_error_can_be_voided_with_a_reason(): void
    {
        $case = $this->book($this->roomA);

        $result = $this->theatre->voidCase($this->admin, (string) $case['id'], ['reason' => 'Wrong patient']);

        self::assertTrue($result['voided']);

        $this->expectException(ValidationException::class);
        $this->theatre->showCase($this->admin, (string) $case['id']);
    }

    public function test_the_side_is_fixed_once_the_patient_has_consented(): void
    {
        $case = $this->book($this->roomA);

        $this->theatre->updateCase($this->surgeon, (string) $case['id'], ['laterality' => 'left']);
        self::assertSame('left', (string) $this->theatre->showCase($this->surgeon, (string) $case['id'])['laterality']);

        $this->consent((string) $case['id']);

        $this->expectException(ValidationException::class);
        $this->theatre->updateCase($this->surgeon, (string) $case['id'], ['laterality' => 'right']);
    }

    // ── The operation note ───────────────────────────────────────────────────

    public function test_the_operation_note_waits_until_the_patient_has_been_in_theatre(): void
    {
        $case = $this->book($this->roomA);

        $this->expectException(ValidationException::class);

        $this->theatre->recordOperationNote($this->surgeon, (string) $case['id'], $this->noteInput());
    }

    public function test_a_different_procedure_performed_is_flagged_and_a_matching_one_is_not(): void
    {
        $case = $this->inTheatre();

        $note = $this->theatre->recordOperationNote($this->surgeon, $case, $this->noteInput([
            'procedure_performed' => 'Laparoscopic appendicectomy',
        ]));

        self::assertTrue((bool) $note['differs_from_planned']);

        $same = $this->inTheatre($this->roomB, '2026-12-15 08:00:00');
        $matching = $this->theatre->recordOperationNote($this->surgeon, $same, $this->noteInput([
            'procedure_performed' => '  appendicectomy ',
        ]));

        self::assertFalse((bool) $matching['differs_from_planned']);
    }

    public function test_only_one_live_note_is_allowed_per_case(): void
    {
        $case = $this->inTheatre();
        $this->theatre->recordOperationNote($this->surgeon, $case, $this->noteInput());

        $this->expectException(ValidationException::class);
        $this->theatre->recordOperationNote($this->surgeon, $case, $this->noteInput());
    }

    public function test_an_amendment_keeps_the_old_wording_and_counts_itself(): void
    {
        $case = $this->inTheatre();
        $note = $this->theatre->recordOperationNote($this->surgeon, $case, $this->noteInput([
            'findings' => 'Gangrenous appendix, no perforation.',
        ]));

        $amended = $this->theatre->amendOperationNote($this->surgeon, (string) $note['id'], [
            'reason'   => 'Pathology report added a detail',
            'findings' => 'Gangrenous appendix with a small perforation.',
        ]);

        self::assertSame(1, (int) $amended['amendment_count']);
        self::assertCount(1, $amended['amendments']);
        self::assertSame('Gangrenous appendix, no perforation.', (string) $amended['amendments'][0]['old_value']);
        self::assertSame('Gangrenous appendix with a small perforation.', (string) $amended['findings']);
    }

    public function test_an_amendment_with_nothing_changed_is_refused(): void
    {
        $case = $this->inTheatre();
        $note = $this->theatre->recordOperationNote($this->surgeon, $case, $this->noteInput());

        $this->expectException(ValidationException::class);

        $this->theatre->amendOperationNote($this->surgeon, (string) $note['id'], [
            'reason' => 'Looked again', 'findings' => 'Gangrenous appendix, no perforation.',
        ]);
    }

    public function test_finishing_a_case_closes_the_procedure_order_it_came_from(): void
    {
        $this->hms->visits()->orderProcedures($this->surgeon, $this->visitId, [
            'procedure_ids' => [$this->appendectomy],
        ]);
        $order = $this->hms->visits()->procedureQueue($this->surgeon)[0];

        $case = $this->theatre->book($this->admin, [
            'visit_id'           => $this->visitId,
            'theatre_id'         => $this->roomA,
            'procedure_order_id' => (string) $order['id'],
            'laterality'         => 'right',
            'anaesthesia_type'   => 'general',
            'scheduled_start'    => '2026-12-15 08:00:00',
        ]);
        $this->consent((string) $case['id']);
        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'in_theatre']);
        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'completed']);

        $queue = array_column($this->hms->visits()->procedureQueue($this->surgeon), 'id');

        self::assertNotContains((string) $order['id'], $queue, 'a finished operation stays on the procedures queue');
    }

    // ── Counts, checklist ────────────────────────────────────────────────────

    public function test_a_count_that_does_not_reconcile_is_recorded_and_visible_on_the_case(): void
    {
        $case = $this->inTheatre();

        $count = $this->theatre->recordCount($this->nurse, $case, [
            'item' => 'swabs', 'count_before' => 10, 'count_after' => 9, 'notes' => 'One swab not found',
        ]);

        self::assertFalse((bool) $count['reconciled']);

        $shown = $this->theatre->showCase($this->nurse, $case);
        self::assertCount(1, $shown['unreconciledCounts']);
        self::assertSame('swabs', (string) $shown['unreconciledCounts'][0]['item']);
    }

    public function test_a_reconciled_count_is_not_flagged(): void
    {
        $case = $this->inTheatre();

        $count = $this->theatre->recordCount($this->nurse, $case, [
            'item' => 'needles', 'count_before' => 2, 'count_after' => 2,
        ]);

        self::assertTrue((bool) $count['reconciled']);
        self::assertSame([], $this->theatre->unreconciledCounts($this->nurse, $case));
    }

    public function test_correcting_a_count_works_the_reconciliation_out_again(): void
    {
        $case = $this->inTheatre();
        $count = $this->theatre->recordCount($this->nurse, $case, [
            'item' => 'swabs', 'count_before' => 10, 'count_after' => 9,
        ]);

        $fixed = $this->theatre->updateCount($this->nurse, (string) $count['id'], ['count_after' => 10]);

        self::assertTrue((bool) $fixed['reconciled']);
    }

    public function test_each_phase_of_the_checklist_is_a_separate_answer(): void
    {
        $case = $this->book($this->roomA);

        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'sign_in', 'item_code' => 'known_allergy', 'answer' => 'no',
            'notes' => 'Checked against the allergy list',
        ]);
        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'time_out', 'item_code' => 'team_introduced', 'answer' => 'yes',
        ]);

        $phases = array_column($this->theatre->checklists($this->nurse, (string) $case['id']), 'phase');

        self::assertSame(['sign_in', 'time_out'], $phases);
    }

    public function test_a_checklist_question_is_answered_once_per_phase(): void
    {
        $case = $this->book($this->roomA);
        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'sign_in', 'item_code' => 'site_marked', 'answer' => 'yes',
        ]);

        $this->expectException(ValidationException::class);

        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'sign_in', 'item_code' => 'site_marked', 'answer' => 'no', 'notes' => 'Changed',
        ]);
    }

    public function test_a_question_from_another_phase_is_refused(): void
    {
        $case = $this->book($this->roomA);

        $this->expectException(ValidationException::class);

        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'sign_in', 'item_code' => 'counts_correct', 'answer' => 'yes',
        ]);
    }

    public function test_a_no_answer_needs_its_reason(): void
    {
        $case = $this->book($this->roomA);

        $this->expectException(ValidationException::class);

        $this->theatre->recordChecklistItem($this->nurse, (string) $case['id'], [
            'phase' => 'sign_in', 'item_code' => 'oximeter_on_and_working', 'answer' => 'no',
        ]);
    }

    // ── Rooms and the list ───────────────────────────────────────────────────

    public function test_a_room_code_is_unique_in_the_branch(): void
    {
        $this->expectException(ValidationException::class);

        $this->theatre->createTheatre($this->admin, ['code' => 'OT1', 'name' => 'Another', 'theatre_type' => 'major']);
    }

    /** Book, consent and take a case into theatre; returns its id. */
    private function inTheatre(string $roomId = '', string $start = '2026-12-15 08:00:00'): string
    {
        $case = $this->book($roomId === '' ? $this->roomA : $roomId, $start);
        $this->consent((string) $case['id']);
        $this->theatre->advance($this->nurse, (string) $case['id'], ['status' => 'in_theatre']);

        return (string) $case['id'];
    }

    /** @param array<string, mixed> $overrides */
    private function noteInput(array $overrides = []): array
    {
        return $overrides + [
            'findings'            => 'Gangrenous appendix, no perforation.',
            'procedure_performed' => 'Appendicectomy',
            'blood_loss_ml'       => 30,
        ];
    }
}
