<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\ReleaseGate;

/**
 * WHEN A PART-PAID BILL RELEASES THE WORK.
 *
 * "Let a patient pay part of a bill now and the rest later. … The lab, pharmacy
 * or nurse should be released once a set deposit is paid, or when an
 * administrator approves it."
 *
 * WHAT is being paid for decides, not how much. After testing, the hospital's
 * answer was that the deposit percentage was the wrong rule rather than the
 * wrong number:
 *
 *   "The consultation fee (paid before the doctor) and lab tests (paid before
 *   the laboratory is notified) must still be paid in full. Treatment and
 *   medicine should accept part payment. The balance should be recorded
 *   against the patient as a debt, to collect later."
 *
 * So the tests below are about the GATED amount — `pay_first`, the sum of the
 * bill's consultation and laboratory lines. The deposit percentage survives
 * only as a floor for a bill with nothing gated and nothing paid.
 */
final class ReleaseGateTest extends TestCase
{
    public function test_nothing_paid_releases_nothing(): void
    {
        // The one thing that has not changed, and the reason "part payment"
        // never means "no payment": a bill nobody has paid anything against
        // releases no work, gated lines or not.
        $this->assertFalse(ReleaseGate::decide($this->bill(total: 50_000, paid: 0))->allowed);
        $this->assertFalse(ReleaseGate::decide($this->bill(total: 50_000, paid: 0, payFirst: 20_000))->allowed);

        // And a settled bill always releases, by the oldest rule of the four.
        $settled = ReleaseGate::decide($this->bill(total: 50_000, paid: 50_000, payFirst: 20_000));

        $this->assertTrue($settled->allowed);
        $this->assertSame('paid', $settled->because);
    }

    public function test_a_part_payment_releases_the_work_without_clearing_the_bill(): void
    {
        // THE REPORTED FAULT, in miniature: "a bill of 619,500 with 350,000
        // handed over is refused". 25,000 of 50,000, nothing gated — treatment
        // and medicine go out and the rest is the patient's debt.
        $bill = $this->bill(total: 50_000, paid: 25_000);

        $decision = ReleaseGate::decide($bill);

        $this->assertTrue($decision->allowed);
        $this->assertSame('part_paid', $decision->because);

        // The bill is NOT settled. That is the whole point: it stays open with
        // the balance owing, and the pharmacy works anyway.
        $this->assertSame(25_000, (int) $bill['balance']);
    }

    public function test_the_consultation_and_the_lab_must_be_covered_in_full_first(): void
    {
        // 50,000 bill of which 25,000 is consultation and tests, 10,000 in.
        // 15,000 more releases the work; 40,000 is what they will still owe
        // when they walk out. The shortfall is the first number, because that
        // is what the cashier has to collect to get the sample picked up.
        $decision = ReleaseGate::decide($this->bill(total: 50_000, paid: 10_000, payFirst: 25_000));

        $this->assertFalse($decision->allowed);
        $this->assertTrue($decision->payable());
        $this->assertSame('pay_first', $decision->because);
        $this->assertSame(15_000, $decision->shortfall);
        $this->assertSame(25_000, $decision->required);
    }

    public function test_a_deposit_policy_cannot_release_an_unpaid_lab_test(): void
    {
        // A hospital that set a 30% deposit did not thereby say "run a 25,000
        // panel on 15,000". The gated amount outranks the percentage; it is
        // never averaged with it.
        $decision = ReleaseGate::decide($this->bill(total: 50_000, paid: 15_000, payFirst: 25_000), 30);

        $this->assertFalse($decision->allowed);
        $this->assertSame('pay_first', $decision->because);
        $this->assertSame(10_000, $decision->shortfall);
    }

    public function test_once_the_gated_charges_are_covered_the_rest_goes_out(): void
    {
        $decision = ReleaseGate::decide($this->bill(total: 50_000, paid: 25_000, payFirst: 25_000));

        $this->assertTrue($decision->allowed);
        $this->assertSame('part_paid', $decision->because);
        $this->assertSame(25_000, $decision->required);
    }

    public function test_a_bill_built_without_the_gated_column_gates_nothing(): void
    {
        // A fixture, a sync payload, or a read that predates the column: the
        // key is absent and the gate behaves as it did before it existed,
        // rather than refusing everything or releasing everything.
        $bill = $this->bill(total: 50_000, paid: 1);

        unset($bill['pay_first']);

        $this->assertTrue(ReleaseGate::decide($bill)->allowed);
    }

    public function test_an_administrator_release_outranks_the_deposit(): void
    {
        $bill = $this->bill(total: 50_000, paid: 0);
        $bill['released_at'] = '2026-12-20 09:14:00';
        $bill['released_by'] = 'a073af78-d73d-4438-aedd-6417450109e2';
        $bill['release_reason'] = 'Staff member, deducted from salary.';

        $decision = ReleaseGate::decide($bill, 50);

        $this->assertTrue($decision->allowed);
        $this->assertSame('approved', $decision->because);
    }

    public function test_an_empty_released_at_is_not_an_approval(): void
    {
        // A driver that writes '' where NULL was meant must not read as an
        // authorisation nobody gave.
        $bill = $this->bill(total: 50_000, paid: 0);
        $bill['released_at'] = '';

        $this->assertFalse(ReleaseGate::decide($bill, 50)->allowed);

        $bill['released_at'] = '   ';

        $this->assertFalse(ReleaseGate::decide($bill, 50)->allowed);
    }

    public function test_no_bill_and_a_voided_bill_are_refusals_money_cannot_fix(): void
    {
        $none = ReleaseGate::decide(null, 0);

        $this->assertFalse($none->allowed);
        $this->assertSame('no_bill', $none->because);
        $this->assertFalse($none->payable());
        $this->assertSame(0, $none->shortfall);

        $voided = $this->bill(total: 50_000, paid: 0);
        $voided['status'] = 'voided';

        $this->assertSame('voided', ReleaseGate::decide($voided, 0)->because);

        // `is_voided` says the same thing in the other column, and 6.1 voids
        // rather than deletes, so both have to be stepped over.
        $soft = $this->bill(total: 50_000, paid: 0);
        $soft['is_voided'] = 1;

        $this->assertSame('voided', ReleaseGate::decide($soft, 0)->because);
    }

    public function test_zero_per_cent_releases_everything_and_is_not_treated_as_unset(): void
    {
        $decision = ReleaseGate::decide($this->bill(total: 50_000, paid: 0), 0);

        $this->assertTrue($decision->allowed);
        $this->assertSame('deposit', $decision->because);
    }

    public function test_the_deposit_rounds_up_and_never_exceeds_the_bill(): void
    {
        // "At least half" of 999 is 500. A rounding that let a bill release one
        // unit short is a rounding somebody finds.
        $this->assertSame(500, ReleaseGate::depositOn(999, 50));
        $this->assertSame(1, ReleaseGate::depositOn(1, 1));
        $this->assertSame(0, ReleaseGate::depositOn(0, 50));
        $this->assertSame(0, ReleaseGate::depositOn(50_000, 0));

        // A settings box can be typed into. Neither end may ask for more than
        // the bill, or for less than nothing.
        $this->assertSame(50_000, ReleaseGate::depositOn(50_000, 250));
        $this->assertSame(0, ReleaseGate::depositOn(50_000, -40));
    }

    public function test_a_bill_of_nothing_releases(): void
    {
        // A visit with no charges on it yet: total 0, balance 0. The nurse is
        // not waiting for a payment of nothing.
        $this->assertTrue(ReleaseGate::decide($this->bill(total: 0, paid: 0), 50)->allowed);
    }

    /** @return array<string, mixed> */
    private function bill(int $total, int $paid, int $payFirst = 0): array
    {
        return [
            'id'      => '1b4a2a00-0000-4000-8000-000000000001',
            'total'   => $total,
            'paid'    => $paid,
            // What a consultation and lab lines on this bill come to. Zero
            // means a bill of treatment and medicine only.
            'pay_first' => $payFirst,
            'balance' => max(0, $total - $paid),
            'status'  => $paid >= $total ? 'cleared' : ($paid > 0 ? 'partial' : 'open'),
        ];
    }
}
