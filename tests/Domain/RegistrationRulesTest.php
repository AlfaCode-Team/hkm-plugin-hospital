<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\CashReconciliation;
use Plugins\Hospital\Domain\Services\DuplicateMatch;
use Plugins\Hospital\Domain\Services\SequenceFormat;
use Plugins\Hospital\Domain\ValueObjects\Money;

/** SRS 5.1's duplicate warning, 6.3's numbering and 3.3's cash count. */
final class RegistrationRulesTest extends TestCase
{
    public function test_one_phone_written_three_ways_is_one_phone(): void
    {
        // A Ugandan number reaches the desk as 0772…, +256772… or 256772…
        self::assertSame('772123456', DuplicateMatch::phoneKey('0772123456'));
        self::assertSame('772123456', DuplicateMatch::phoneKey('+256 772 123 456'));
        self::assertSame('772123456', DuplicateMatch::phoneKey('256772123456'));
    }

    public function test_a_name_survives_how_it_is_typed(): void
    {
        self::assertSame(
            DuplicateMatch::nameKey('  AMINA   Nakato '),
            DuplicateMatch::nameKey('amina nakato'),
        );
    }

    public function test_the_same_person_registered_twice_is_warned_about(): void
    {
        // FR-1.3: "warn about likely duplicates (same name and phone)."
        self::assertTrue(DuplicateMatch::isLikely(
            ['full_name' => 'Amina Nakato', 'phone' => '0772123456'],
            ['full_name' => 'AMINA NAKATO', 'phone' => '+256772123456'],
        ));
    }

    public function test_two_brothers_on_one_household_phone_are_not_the_same_person(): void
    {
        // WARN, not refuse — and here, not even warn. A desk that cannot
        // register the second brother sends a patient away.
        self::assertFalse(DuplicateMatch::isLikely(
            ['full_name' => 'Peter Okello', 'phone' => '0772123456'],
            ['full_name' => 'James Okello', 'phone' => '0772123456'],
        ));
    }

    public function test_a_middle_name_appearing_once_is_still_close(): void
    {
        $score = DuplicateMatch::score(
            ['full_name' => 'Amina Nakato', 'phone' => '0772123456'],
            ['full_name' => 'Amina Grace Nakato', 'phone' => '0772123456'],
        );

        self::assertGreaterThanOrEqual(0.75, $score);
        self::assertLessThan(1.0, $score);
    }

    public function test_matches_come_back_closest_first(): void
    {
        $hits = DuplicateMatch::among(
            ['full_name' => 'Amina Nakato', 'phone' => '0772123456'],
            [
                ['id' => 'b', 'full_name' => 'Amina Grace Nakato', 'phone' => '0772123456'],
                ['id' => 'a', 'full_name' => 'Amina Nakato', 'phone' => '0772123456'],
                ['id' => 'c', 'full_name' => 'Peter Okello', 'phone' => '0700000000'],
            ],
        );

        self::assertCount(2, $hits);
        self::assertSame('a', $hits[0]['patient']['id']);
    }

    public function test_a_patient_number_looks_the_way_fr_1_2_prints_it(): void
    {
        self::assertSame('RS-000123', SequenceFormat::render('RS', 'patient', 123));
    }

    public function test_every_other_number_is_tagged_so_paper_can_be_told_apart(): void
    {
        self::assertSame('RS-V000001', SequenceFormat::render('RS', 'visit', 1));
        self::assertSame('RS-B000001', SequenceFormat::render('RS', 'bill', 1));
        self::assertSame('RS-R000001', SequenceFormat::render('RS', 'receipt', 1));
    }

    public function test_two_branches_never_produce_the_same_number(): void
    {
        // 6.3, the whole reason for the prefix.
        self::assertNotSame(
            SequenceFormat::render('RS', 'receipt', 1),
            SequenceFormat::render('KB', 'receipt', 1),
        );
    }

    public function test_a_blank_branch_code_is_refused_rather_than_defaulted(): void
    {
        // Silently falling back to no prefix is exactly the collision 6.3
        // exists to prevent, and it would only show up the day a second branch
        // opened.
        $this->expectException(\DomainException::class);

        SequenceFormat::render('', 'receipt', 1);
    }

    public function test_a_branch_code_is_stripped_to_what_can_be_typed_back(): void
    {
        self::assertSame('RS-000007', SequenceFormat::render('r/s', 'patient', 7));
    }

    public function test_expected_cash_is_float_plus_takings_minus_payouts(): void
    {
        // 3.3 plus FR-10.2: an expense paid from the drawer reduces expected
        // cash; one paid by transfer must not.
        $cash = CashReconciliation::of(
            openingFloat: Money::of(50000),
            received:     Money::of(430000),
            paidOut:      Money::of(30000),
            counted:      Money::of(450000),
        );

        self::assertSame(450000, $cash->expected->amount);
        self::assertSame(0, $cash->difference);
        self::assertTrue($cash->isBalanced());
        self::assertFalse($cash->needsAttention());
    }

    public function test_a_surplus_is_as_much_a_discrepancy_as_a_shortfall(): void
    {
        $over = CashReconciliation::of(Money::of(50000), Money::of(100000), Money::zero(), Money::of(155000));
        $short = CashReconciliation::of(Money::of(50000), Money::of(100000), Money::zero(), Money::of(145000));

        self::assertSame(5000, $over->difference);
        self::assertSame(-5000, $short->difference);
        self::assertTrue($over->needsAttention());
        self::assertTrue($short->needsAttention());
    }

    public function test_an_open_shift_has_no_difference_yet(): void
    {
        // Showing a difference of zero would read as "it balances" when the
        // drawer has not been counted.
        $open = CashReconciliation::of(Money::of(50000), Money::of(100000), Money::zero());

        self::assertNull($open->counted);
        self::assertNull($open->difference);
        self::assertFalse($open->needsAttention());
    }

    public function test_a_drawer_that_paid_out_more_than_it_took_does_not_throw(): void
    {
        // Alarming, and real. It has to be reportable rather than fatal.
        $cash = CashReconciliation::of(Money::of(50000), Money::zero(), Money::of(60000), Money::zero());

        self::assertSame(0, $cash->expected->amount);
        self::assertSame(10000, $cash->difference);
    }
}
