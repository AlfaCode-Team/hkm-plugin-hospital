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
 * The first test is the one that matters most: at the default of 100 per cent
 * the new rule must behave exactly like the old `balance <= 0`, because every
 * hospital upgrades into that default and a change to the rule that decides
 * whether a patient is treated must not arrive with the release notes.
 */
final class ReleaseGateTest extends TestCase
{
    public function test_at_a_hundred_per_cent_it_is_the_old_rule_exactly(): void
    {
        $this->assertFalse(ReleaseGate::decide($this->bill(total: 50_000, paid: 0))->allowed);
        $this->assertFalse(ReleaseGate::decide($this->bill(total: 50_000, paid: 49_999))->allowed);
        $this->assertTrue(ReleaseGate::decide($this->bill(total: 50_000, paid: 50_000))->allowed);

        // And the shortfall of a bill that cannot release IS its balance, which
        // is what makes the default message identical to the old one.
        $refused = ReleaseGate::decide($this->bill(total: 50_000, paid: 30_000));

        $this->assertSame(20_000, $refused->shortfall);
        $this->assertSame('owing', $refused->because);
    }

    public function test_a_deposit_releases_the_work_without_clearing_the_bill(): void
    {
        $bill = $this->bill(total: 50_000, paid: 25_000);

        $decision = ReleaseGate::decide($bill, 50);

        $this->assertTrue($decision->allowed);
        $this->assertSame('deposit', $decision->because);
        $this->assertSame(25_000, $decision->required);

        // The bill is NOT settled. That is the whole point: it stays open with
        // the balance owing, and the lab works anyway.
        $this->assertSame(25_000, (int) $bill['balance']);
    }

    public function test_the_shortfall_is_what_releases_it_not_what_is_owed(): void
    {
        // 50,000 bill, half wanted, 10,000 in. 15,000 more releases the work;
        // 40,000 is what they will still owe when they walk out.
        $decision = ReleaseGate::decide($this->bill(total: 50_000, paid: 10_000), 50);

        $this->assertFalse($decision->allowed);
        $this->assertTrue($decision->payable());
        $this->assertSame(15_000, $decision->shortfall);
        $this->assertSame(25_000, $decision->required);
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
    private function bill(int $total, int $paid): array
    {
        return [
            'id'      => '1b4a2a00-0000-4000-8000-000000000001',
            'total'   => $total,
            'paid'    => $paid,
            'balance' => max(0, $total - $paid),
            'status'  => $paid >= $total ? 'cleared' : ($paid > 0 ? 'partial' : 'open'),
        ];
    }
}
