<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\Services\VisitTransition;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Domain\ValueObjects\VisitType;

/** SRS 4.2 — the queue graph, and the receptionist's licence to step outside it. */
final class VisitTransitionTest extends TestCase
{
    public function test_the_normal_path_runs_forward(): void
    {
        self::assertTrue(VisitTransition::isOnward(VisitStatus::WaitingTriage, VisitStatus::WaitingDoctor));
        self::assertTrue(VisitTransition::isOnward(VisitStatus::WaitingDoctor, VisitStatus::InConsultation));
        self::assertTrue(VisitTransition::isOnward(VisitStatus::InConsultation, VisitStatus::WaitingLab));
        self::assertTrue(VisitTransition::isOnward(VisitStatus::WaitingLab, VisitStatus::LabDone));
        // 4.1 step 5: "Back to the doctor."
        self::assertTrue(VisitTransition::isOnward(VisitStatus::LabDone, VisitStatus::InConsultation));
    }

    public function test_a_doctor_cannot_skip_a_patient_back_into_triage(): void
    {
        self::assertFalse(VisitTransition::isOnward(VisitStatus::InConsultation, VisitStatus::WaitingTriage));
        self::assertFalse(VisitTransition::mayMove(
            VisitStatus::InConsultation,
            VisitStatus::WaitingTriage,
            [Role::Doctor],
        ));
    }

    public function test_a_receptionist_may_send_a_patient_anywhere(): void
    {
        // 4.2: "A receptionist can manually send a patient to any queue at any
        // time." The lab closed early, or this patient must see the doctor now.
        self::assertTrue(VisitTransition::mayMove(
            VisitStatus::InConsultation,
            VisitStatus::WaitingTriage,
            [Role::Cashier],
        ));

        self::assertTrue(VisitTransition::mayMove(
            VisitStatus::Registered,
            VisitStatus::WaitingPharmacy,
            [Role::Admin],
        ));
    }

    public function test_a_finished_visit_cannot_be_reopened_by_anybody(): void
    {
        // Its bill is settled and its receipts are printed. Reopening it would
        // put new charges behind a receipt the patient is holding; FR-9.8 says
        // corrections are a void and a new one.
        foreach ([Role::Cashier, Role::Admin, Role::Owner, Role::Doctor] as $role) {
            self::assertFalse(
                VisitTransition::mayMove(VisitStatus::Closed, VisitStatus::WaitingPayment, [$role]),
                $role->value . ' reopened a closed visit',
            );
            self::assertFalse(
                VisitTransition::mayMove(VisitStatus::Cancelled, VisitStatus::Registered, [$role]),
                $role->value . ' reopened a cancelled visit',
            );
        }
    }

    public function test_moving_a_visit_to_where_it_already_is_does_nothing(): void
    {
        self::assertFalse(VisitTransition::mayMove(
            VisitStatus::WaitingLab,
            VisitStatus::WaitingLab,
            [Role::Admin],
        ));
    }

    public function test_a_refusal_explains_itself_in_words_a_receptionist_can_act_on(): void
    {
        $message = VisitTransition::explain(VisitStatus::WaitingLab, VisitStatus::WaitingPharmacy);

        self::assertStringContainsString('Waiting lab', $message);
        self::assertStringContainsString('Lab done', $message);
        self::assertStringContainsString('lab technician', $message);
    }

    public function test_the_entity_records_who_moved_it_and_whether_it_was_manual(): void
    {
        $visit = Visit::open(
            id:          Uuid::v4(),
            visitNumber: 'RS-V000001',
            patientId:   Uuid::v4(),
            type:        VisitType::Outpatient,
            at:          new \DateTimeImmutable('2026-11-18 09:00:00'),
        );

        $visit->moveTo(VisitStatus::WaitingTriage, 'user-1', [Role::Cashier], new \DateTimeImmutable('2026-11-18 09:01:00'));
        $visit->moveTo(VisitStatus::WaitingPharmacy, 'user-1', [Role::Cashier], new \DateTimeImmutable('2026-11-18 09:02:00'), 'Sent straight to the counter');

        $changes = $visit->releaseStatusChanges();

        self::assertCount(2, $changes);
        self::assertSame('waiting_triage', $changes[0]['status']);
        self::assertFalse($changes[0]['manual'], 'the ordinary first move is not a manual override');

        self::assertSame('waiting_pharmacy', $changes[1]['status']);
        self::assertTrue($changes[1]['manual'], 'a receptionist reaching past the graph is recorded as manual');
        self::assertSame('user-1', $changes[1]['changed_by']);

        // Released AND cleared: a second write must not log the same move twice.
        self::assertSame([], $visit->releaseStatusChanges());
    }

    public function test_closing_a_visit_stamps_the_discharge_time(): void
    {
        $visit = Visit::reconstitute([
            'id'          => Uuid::v4()->value,
            'visit_no'    => 'RS-V000002',
            'patient_id'  => Uuid::v4()->value,
            'type'        => 'opd',
            'status'      => 'waiting_payment',
            'doctor_id'   => null,
            'admitted_at' => null,
            'discharged_at' => null,
        ]);

        self::assertNull($visit->dischargedAt());

        $visit->moveTo(VisitStatus::Closed, 'u1', [Role::Cashier], new \DateTimeImmutable('2026-11-18 16:40:00'));

        self::assertSame('2026-11-18 16:40:00', $visit->dischargedAt());
    }

    public function test_the_first_doctor_to_open_a_visit_keeps_it(): void
    {
        // FR-3.8: "Must record which doctor attended each visit, since several
        // doctors may work at once." A later doctor does not rewrite who saw
        // the patient.
        $visit = Visit::open(Uuid::v4(), 'RS-V3', Uuid::v4(), VisitType::Outpatient, new \DateTimeImmutable());

        $visit->attendedBy('dr-amina');
        $visit->attendedBy('dr-peter');

        self::assertSame('dr-amina', $visit->doctorId());
    }

    public function test_an_inpatient_records_an_admission_time(): void
    {
        // 4.3: no beds in v1, but the dates are stored "so a ward module can be
        // added later" without inventing dates for existing visits.
        $opd = Visit::open(Uuid::v4(), 'RS-V4', Uuid::v4(), VisitType::Outpatient, new \DateTimeImmutable('2026-11-18 09:00:00'));
        $ipd = Visit::open(Uuid::v4(), 'RS-V5', Uuid::v4(), VisitType::Inpatient, new \DateTimeImmutable('2026-11-18 09:00:00'));

        self::assertNull($opd->toRow()['admitted_at']);
        self::assertSame('2026-11-18 09:00:00', $ipd->toRow()['admitted_at']);
    }
}
