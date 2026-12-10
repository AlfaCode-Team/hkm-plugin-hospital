<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\CoverSplit;

/**
 * Who pays what.
 *
 * Arithmetic that is wrong in production for months, because every individual
 * bill looks plausible and the error only shows as a claims reconciliation
 * that will not balance.
 */
final class CoverSplitTest extends TestCase
{
    public function test_with_no_copay_the_payer_pays_everything(): void
    {
        $split = CoverSplit::split(120_000, 0, 0);

        self::assertSame(120_000, $split['payer']);
        self::assertSame(0, $split['patient']);
        self::assertFalse($split['limited']);
    }

    public function test_a_percentage_copay_comes_off_the_payers_share(): void
    {
        $split = CoverSplit::split(120_000, 20, 0);

        self::assertSame(24_000, $split['patient']);
        self::assertSame(96_000, $split['payer']);
    }

    public function test_a_fixed_copay_is_a_flat_amount(): void
    {
        $split = CoverSplit::split(120_000, 0, 5_000);

        self::assertSame(5_000, $split['patient']);
        self::assertSame(115_000, $split['payer']);
    }

    public function test_both_copay_terms_apply_together(): void
    {
        // "10% and the first 5,000" is a real product. A rule of "whichever is
        // greater" would charge 12,000 here instead of 17,000 — undercharging
        // the patient on every bill above 50,000, invisibly.
        $split = CoverSplit::split(120_000, 10, 5_000);

        self::assertSame(17_000, $split['patient']);
        self::assertSame(103_000, $split['payer']);
    }

    public function test_the_copay_can_never_exceed_the_bill(): void
    {
        $split = CoverSplit::split(3_000, 0, 5_000);

        self::assertSame(3_000, $split['patient']);
        self::assertSame(0, $split['payer'], 'the payer is never owed money by the hospital');
    }

    public function test_a_hundred_percent_copay_is_a_cash_patient_with_a_card(): void
    {
        $split = CoverSplit::split(80_000, 100, 0);

        self::assertSame(80_000, $split['patient']);
        self::assertSame(0, $split['payer']);
    }

    public function test_a_percentage_is_rounded_to_the_shilling(): void
    {
        // 33% of 10,001 is 3300.33. The hospital deals in whole shillings, and
        // a fraction here is a reconciliation difference months later.
        $split = CoverSplit::split(10_001, 33, 0);

        self::assertSame(3_300, $split['patient']);
        self::assertSame(6_701, $split['payer']);
        self::assertSame(10_001, $split['payer'] + $split['patient'], 'the two shares must still add up');
    }

    public function test_the_shares_always_add_up_to_the_bill(): void
    {
        foreach ([1, 7, 999, 10_001, 123_457] as $total) {
            foreach ([0, 1, 17, 33, 50, 99, 100] as $percent) {
                $split = CoverSplit::split($total, $percent, 13);

                self::assertSame(
                    $total,
                    $split['payer'] + $split['patient'],
                    sprintf('%d at %d%% did not add up', $total, $percent),
                );
            }
        }
    }

    // ── The cover limit ──────────────────────────────────────────────────────

    public function test_an_unused_limit_changes_nothing(): void
    {
        $split = CoverSplit::split(50_000, 10, 0, coverLimit: 1_000_000, usedAmount: 0);

        self::assertSame(45_000, $split['payer']);
        self::assertFalse($split['limited']);
        self::assertNull($split['note']);
    }

    public function test_what_the_limit_will_not_take_falls_to_the_patient(): void
    {
        // 200,000 cover, 180,000 already used: only 20,000 left. The bill is
        // 50,000 with no co-pay, so the patient pays the other 30,000 — AT THE
        // DESK, where they can be told, rather than in a rejection letter.
        $split = CoverSplit::split(50_000, 0, 0, coverLimit: 200_000, usedAmount: 180_000);

        self::assertSame(20_000, $split['payer']);
        self::assertSame(30_000, $split['patient']);
        self::assertTrue($split['limited']);
        self::assertStringContainsString('20,000 of cover is left', (string) $split['note']);
    }

    public function test_an_exhausted_limit_makes_them_a_cash_patient_and_says_so(): void
    {
        $split = CoverSplit::split(50_000, 10, 0, coverLimit: 200_000, usedAmount: 200_000);

        self::assertSame(0, $split['payer']);
        self::assertSame(50_000, $split['patient']);
        self::assertTrue($split['limited']);
        self::assertSame(
            'The cover limit is already used up, so the patient pays the whole bill.',
            $split['note'],
        );
    }

    public function test_an_overdrawn_limit_is_treated_as_exhausted_not_as_credit(): void
    {
        $split = CoverSplit::split(50_000, 0, 0, coverLimit: 200_000, usedAmount: 250_000);

        self::assertSame(0, $split['payer']);
        self::assertSame(50_000, $split['patient']);
    }

    public function test_a_zero_limit_means_unlimited(): void
    {
        $split = CoverSplit::split(900_000, 0, 0, coverLimit: 0, usedAmount: 500_000);

        self::assertSame(900_000, $split['payer']);
        self::assertFalse($split['limited']);
    }

    // ── Where each term comes from ───────────────────────────────────────────

    public function test_the_member_overrides_the_scheme_which_overrides_the_payer(): void
    {
        self::assertSame(5, CoverSplit::term(5, 10, 20));
        self::assertSame(10, CoverSplit::term(null, 10, 20));
        self::assertSame(20, CoverSplit::term(null, null, 20));
        self::assertSame(0, CoverSplit::term(null, null, null));
    }

    public function test_zero_means_none_and_does_not_fall_through(): void
    {
        // A staff scheme with NO co-pay must be expressible. If zero fell
        // through to the payer's 20%, it could not be.
        self::assertSame(0, CoverSplit::term(null, 0, 20));
        self::assertSame(0, CoverSplit::term(0, 10, 20));
    }

    // ── Whether the card may be used at all ──────────────────────────────────

    /** @return array<string, mixed> */
    private function member(array $overrides = []): array
    {
        return $overrides + ['status' => 'active', 'valid_from' => null, 'valid_to' => null];
    }

    public function test_an_active_card_inside_its_dates_is_accepted(): void
    {
        self::assertNull(CoverSplit::refuse(
            $this->member(['valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']),
            '2026-12-01',
        ));
    }

    public function test_a_card_is_good_all_of_its_last_day(): void
    {
        // Compared as DATES. An instant comparison refuses the card at one
        // minute past midnight on the day it is still valid.
        self::assertNull(CoverSplit::refuse($this->member(['valid_to' => '2026-12-31']), '2026-12-31'));
        self::assertNotNull(CoverSplit::refuse($this->member(['valid_to' => '2026-12-31']), '2027-01-01'));
    }

    public function test_a_suspended_or_expired_membership_is_refused_in_words(): void
    {
        self::assertSame('That membership is suspended.', CoverSplit::refuse($this->member(['status' => 'suspended']), '2026-12-01'));
        self::assertSame('That membership has expired.', CoverSplit::refuse($this->member(['status' => 'expired']), '2026-12-01'));
    }

    public function test_cover_that_has_not_started_yet_is_refused_with_the_date(): void
    {
        self::assertSame(
            'That cover does not start until 2027-01-01.',
            CoverSplit::refuse($this->member(['valid_from' => '2027-01-01']), '2026-12-01'),
        );
    }

    public function test_a_card_with_no_dates_at_all_never_expires(): void
    {
        self::assertNull(CoverSplit::refuse($this->member(), '2099-01-01'));
    }
}
