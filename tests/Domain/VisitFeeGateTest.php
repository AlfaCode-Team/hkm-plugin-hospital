<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitType;

/**
 * The gate on the doctor's door, on its own.
 *
 * The journey test proves it works against the real schema and the real till.
 * What is here is the arithmetic and the three ways "no fee" arrives — cases
 * that are cheap to state directly and expensive to set up through a hospital.
 */
final class VisitFeeGateTest extends TestCase
{
    public function test_a_required_fee_is_owed_in_full_until_anything_is_paid(): void
    {
        self::assertSame(20_000, $this->charged(20_000, required: true)->feeOutstanding(0));
    }

    public function test_a_part_payment_leaves_the_rest_owed(): void
    {
        self::assertSame(8_000, $this->charged(20_000, required: true)->feeOutstanding(12_000));
    }

    public function test_paying_the_fee_clears_it(): void
    {
        self::assertSame(0, $this->charged(20_000, required: true)->feeOutstanding(20_000));
    }

    public function test_paying_more_than_the_fee_does_not_go_negative(): void
    {
        // A bill carries the WHOLE visit, so `paid` routinely exceeds the
        // consultation fee — a patient settling the lab tests as well pays
        // more than the fee at the door. A negative shortfall would read as
        // money the hospital owes the patient.
        self::assertSame(0, $this->charged(20_000, required: true)->feeOutstanding(45_000));
    }

    public function test_a_fee_nobody_required_is_never_owed(): void
    {
        // Reception's waiver: the money is still on the bill and still chased
        // by the debtors report. What was waived is the gate.
        self::assertSame(0, $this->charged(20_000, required: false)->feeOutstanding(0));
    }

    public function test_a_consultation_that_costs_nothing_is_never_owed(): void
    {
        // Asked for WITH the tick on. No payment can clear a zero balance, so a
        // visit that kept the flag would stop a doctor for ever.
        $visit = $this->charged(0, required: true);

        self::assertFalse($visit->feeRequired());
        self::assertSame(0, $visit->feeOutstanding(0));
    }

    public function test_a_visit_from_before_the_columns_existed_is_not_gated(): void
    {
        // What `reconstitute()` is handed by a SELECT written against the old
        // schema, and by a push from a branch node that has not taken the
        // migration. Both mean "no fee was recorded", which is the truth about
        // a visit opened before there was a gate — and the alternative is every
        // live visit in the building refusing its doctor on upgrade day.
        $visit = Visit::reconstitute([
            'id'         => Uuid::v4()->value,
            'visit_no'   => 'RS-V000001',
            'patient_id' => Uuid::v4()->value,
            'type'       => 'opd',
            'status'     => 'waiting_doctor',
        ]);

        self::assertFalse($visit->feeRequired());
        self::assertSame(0, $visit->consultationFee());
        self::assertNull($visit->consultationServiceId());
        self::assertSame(0, $visit->feeOutstanding(0));

        // And the gate itself opens, rather than merely reporting nothing owed.
        $visit->assertConsultationFeeCleared(0);
    }

    public function test_the_refusal_names_the_shortfall_and_the_fee(): void
    {
        // A doctor cannot do anything about "payment required". The cashier
        // needs the number, and so does the patient standing at the desk.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('8,000 of 20,000 is still owed');

        $this->charged(20_000, required: true)->assertConsultationFeeCleared(12_000);
    }

    private function charged(int $fee, bool $required): Visit
    {
        return Visit::open(
            id:          Uuid::v4(),
            visitNumber: 'RS-V000001',
            patientId:   Uuid::v4(),
            type:        VisitType::Outpatient,
            at:          new \DateTimeImmutable('2026-12-16 09:00:00'),
            consultationServiceId: Uuid::v4()->value,
            consultationFee:       $fee,
            feeRequired:           $required,
        );
    }
}
