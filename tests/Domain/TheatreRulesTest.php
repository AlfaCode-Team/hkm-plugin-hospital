<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\SafetyChecklist;
use Plugins\Hospital\Domain\Services\TheatreRules;
use Plugins\Hospital\Domain\ValueObjects\ChecklistPhase;
use Plugins\Hospital\Domain\ValueObjects\TheatreCaseStatus;

/** The pure rules of the operating list: no database, no clock. */
final class TheatreRulesTest extends TestCase
{
    public function test_a_count_reconciles_only_when_it_is_exactly_the_same(): void
    {
        self::assertTrue(TheatreRules::countReconciles(10, 10));
        self::assertFalse(TheatreRules::countReconciles(10, 9), 'a swab not counted back is a retained foreign body');
        self::assertFalse(TheatreRules::countReconciles(9, 10));
    }

    public function test_the_planned_and_performed_procedure_are_compared_without_case_or_spacing(): void
    {
        self::assertFalse(TheatreRules::procedureDiffers('Appendicectomy', '  appendicectomy '));
        self::assertFalse(TheatreRules::procedureDiffers('Hernia  repair', 'Hernia repair'));
        self::assertTrue(TheatreRules::procedureDiffers('Appendicectomy', 'Laparoscopic appendicectomy'));
    }

    public function test_rooms_clash_on_a_half_open_window(): void
    {
        $holders = [['id' => 'a', 'scheduled_start' => '2026-12-15 08:00:00', 'scheduled_end' => '2026-12-15 09:30:00']];

        self::assertNotNull(TheatreRules::clash($holders, '2026-12-15 09:00:00', '2026-12-15 10:00:00'));
        self::assertNull(TheatreRules::clash($holders, '2026-12-15 09:30:00', '2026-12-15 10:30:00'), 'back to back is not a clash');
    }

    public function test_a_case_does_not_clash_with_itself_when_it_is_moved(): void
    {
        $holders = [['id' => 'a', 'scheduled_start' => '2026-12-15 08:00:00', 'scheduled_end' => '2026-12-15 09:30:00']];

        self::assertNull(TheatreRules::clash($holders, '2026-12-15 08:15:00', '2026-12-15 09:45:00', 'a'));
    }

    public function test_only_the_states_that_hold_the_room_are_in_the_list_of_holders(): void
    {
        self::assertTrue(TheatreCaseStatus::Booked->holdsTheatre());
        self::assertTrue(TheatreCaseStatus::InTheatre->holdsTheatre());
        self::assertFalse(TheatreCaseStatus::Postponed->holdsTheatre());
        self::assertFalse(TheatreCaseStatus::Cancelled->holdsTheatre());
    }

    public function test_a_case_cannot_be_cancelled_once_the_patient_is_in_theatre(): void
    {
        self::assertTrue(TheatreCaseStatus::Booked->canMoveTo(TheatreCaseStatus::Cancelled));
        self::assertTrue(TheatreCaseStatus::Consented->canMoveTo(TheatreCaseStatus::Cancelled));
        self::assertFalse(TheatreCaseStatus::InTheatre->canMoveTo(TheatreCaseStatus::Cancelled));
        self::assertFalse(TheatreCaseStatus::Recovery->canMoveTo(TheatreCaseStatus::Cancelled));
        self::assertTrue(TheatreCaseStatus::InTheatre->reachedTheatre());
    }

    public function test_a_finished_case_moves_nowhere(): void
    {
        foreach ([TheatreCaseStatus::Completed, TheatreCaseStatus::Cancelled] as $final) {
            self::assertTrue($final->isFinal());

            foreach (TheatreCaseStatus::cases() as $to) {
                self::assertFalse($final->canMoveTo($to));
            }
        }
    }

    public function test_a_postponed_case_can_come_back_onto_the_list(): void
    {
        self::assertTrue(TheatreCaseStatus::Postponed->canMoveTo(TheatreCaseStatus::Booked));
        self::assertFalse(TheatreCaseStatus::Postponed->canMoveTo(TheatreCaseStatus::InTheatre));
    }

    public function test_an_unknown_status_is_refused_by_name(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Unknown theatre status "discharged"');

        TheatreCaseStatus::parse('discharged');
    }

    public function test_every_checklist_phase_has_items_and_no_code_is_shared_between_phases(): void
    {
        $seen = [];

        foreach (ChecklistPhase::cases() as $phase) {
            $items = SafetyChecklist::itemsFor($phase);

            self::assertNotEmpty($items, $phase->value . ' has no questions');

            foreach (array_keys($items) as $code) {
                self::assertArrayNotHasKey($code, $seen, 'code ' . $code . ' appears in two phases');
                $seen[$code] = true;
            }
        }
    }

    public function test_a_question_belongs_to_its_own_phase_only(): void
    {
        self::assertTrue(SafetyChecklist::isItem(ChecklistPhase::SignOut, 'counts_correct'));
        self::assertFalse(SafetyChecklist::isItem(ChecklistPhase::SignIn, 'counts_correct'));
        self::assertFalse(SafetyChecklist::isItem(ChecklistPhase::TimeOut, 'no_such_question'));
    }
}
