<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\PackageBalance;

/** What is left of a package somebody already paid for. */
final class PackageBalanceTest extends TestCase
{
    private function item(string $type, string $id, int $quantity, string $description = 'Item'): array
    {
        return ['item_type' => $type, 'item_id' => $id, 'quantity' => $quantity, 'description' => $description];
    }

    private function used(string $type, string $id, int $quantity): array
    {
        return ['item_type' => $type, 'item_id' => $id, 'quantity' => $quantity];
    }

    public function test_an_untouched_package_has_everything_left(): void
    {
        $remaining = PackageBalance::remaining(
            [$this->item('service', 'anc', 4, 'Antenatal visit')],
            [],
        );

        self::assertSame(4, $remaining[0]['allowed']);
        self::assertSame(0, $remaining[0]['used']);
        self::assertSame(4, $remaining[0]['remaining']);
    }

    public function test_usage_comes_off_the_right_line(): void
    {
        $remaining = PackageBalance::remaining([
            $this->item('service', 'anc', 4),
            $this->item('lab_test', 'hb', 2),
        ], [
            $this->used('service', 'anc', 1),
            $this->used('service', 'anc', 1),
            $this->used('lab_test', 'hb', 2),
        ]);

        self::assertSame(2, $remaining[0]['remaining']);
        self::assertSame(0, $remaining[1]['remaining']);
    }

    public function test_an_over_consumed_line_never_goes_negative(): void
    {
        // A data problem to report, not a credit to carry into the next line.
        $remaining = PackageBalance::remaining(
            [$this->item('service', 'anc', 2)],
            [$this->used('service', 'anc', 5)],
        );

        self::assertSame(0, $remaining[0]['remaining']);
    }

    public function test_covers_answers_for_one_item_and_zero_for_anything_else(): void
    {
        $remaining = PackageBalance::remaining([$this->item('service', 'anc', 4)], [$this->used('service', 'anc', 1)]);

        self::assertSame(3, PackageBalance::covers($remaining, 'service', 'anc'));
        // A package covers what it lists and nothing else.
        self::assertSame(0, PackageBalance::covers($remaining, 'service', 'delivery'));
        self::assertSame(0, PackageBalance::covers($remaining, 'medicine', 'anc'));
    }

    public function test_exhausted_means_every_line_is_gone(): void
    {
        $partly = PackageBalance::remaining([
            $this->item('service', 'anc', 4),
            $this->item('service', 'delivery', 1),
        ], [$this->used('service', 'anc', 4)]);

        self::assertFalse(PackageBalance::isExhausted($partly));

        $all = PackageBalance::remaining([
            $this->item('service', 'anc', 4),
            $this->item('service', 'delivery', 1),
        ], [$this->used('service', 'anc', 4), $this->used('service', 'delivery', 1)]);

        self::assertTrue(PackageBalance::isExhausted($all));
    }

    // ── Whether it may be used today ─────────────────────────────────────────

    public function test_a_live_package_with_something_left_is_usable(): void
    {
        $remaining = PackageBalance::remaining([$this->item('service', 'anc', 4)], []);

        self::assertNull(PackageBalance::refuse(
            ['status' => 'active', 'expires_on' => '2027-06-30'],
            $remaining,
            '2026-12-01',
        ));
    }

    public function test_a_package_is_good_through_its_last_day(): void
    {
        $remaining = PackageBalance::remaining([$this->item('service', 'anc', 4)], []);

        self::assertNull(PackageBalance::refuse(
            ['status' => 'active', 'expires_on' => '2026-12-01'], $remaining, '2026-12-01',
        ));

        self::assertSame(
            'That package expired on 2026-12-01.',
            PackageBalance::refuse(['status' => 'active', 'expires_on' => '2026-12-01'], $remaining, '2026-12-02'),
        );
    }

    public function test_a_package_with_no_expiry_never_expires(): void
    {
        $remaining = PackageBalance::remaining([$this->item('service', 'clean', 5)], []);

        self::assertNull(PackageBalance::refuse(['status' => 'active'], $remaining, '2099-01-01'));
    }

    public function test_a_fully_used_package_is_refused_even_while_marked_active(): void
    {
        // THE REASON THIS IS THREE CONDITIONS AND NOT A STATUS CHECK. The last
        // line was consumed this morning; nothing has yet updated the status.
        $remaining = PackageBalance::remaining(
            [$this->item('service', 'anc', 1)],
            [$this->used('service', 'anc', 1)],
        );

        self::assertSame(
            'That package has been fully used.',
            PackageBalance::refuse(['status' => 'active'], $remaining, '2026-12-01'),
        );
    }

    public function test_an_exited_package_is_closed(): void
    {
        $remaining = PackageBalance::remaining([$this->item('service', 'anc', 4)], []);

        self::assertSame(
            'That package was closed.',
            PackageBalance::refuse(['status' => 'exited'], $remaining, '2026-12-01'),
        );
    }

    // ── Exiting mid-course ───────────────────────────────────────────────────

    private function priced(array $lines): array
    {
        return array_map(static fn(array $l): array => $l + ['unitPrice' => $l['price']], $lines);
    }

    public function test_a_refund_is_pro_rata_on_VALUE_not_on_the_number_of_lines(): void
    {
        // One scan at 400,000 and four visits at 50,000 — 600,000 the lot.
        // The scan is done and the four visits are not. By LINE COUNT that is
        // 80% unused; by value it is a third, and the value is what the
        // patient actually has left.
        $remaining = [
            ['allowed' => 1, 'remaining' => 0, 'unitPrice' => 400_000],
            ['allowed' => 4, 'remaining' => 4, 'unitPrice' => 50_000],
        ];

        self::assertSame(200_000, PackageBalance::refundDue(600_000, $remaining));
    }

    public function test_an_untouched_package_refunds_everything(): void
    {
        $remaining = [['allowed' => 4, 'remaining' => 4, 'unitPrice' => 50_000]];

        self::assertSame(200_000, PackageBalance::refundDue(200_000, $remaining));
    }

    public function test_a_fully_used_package_refunds_nothing(): void
    {
        $remaining = [['allowed' => 4, 'remaining' => 0, 'unitPrice' => 50_000]];

        self::assertSame(0, PackageBalance::refundDue(200_000, $remaining));
    }

    public function test_a_refund_rounds_down(): void
    {
        // Rounding a refund up gives money away on every exit, and the
        // shilling belongs to the hospital that carried the risk.
        $remaining = [
            ['allowed' => 3, 'remaining' => 1, 'unitPrice' => 1_000],
        ];

        self::assertSame(3_333, PackageBalance::refundDue(10_000, $remaining));
    }

    public function test_a_package_of_free_items_refunds_nothing_rather_than_dividing_by_zero(): void
    {
        $remaining = [['allowed' => 4, 'remaining' => 2, 'unitPrice' => 0]];

        self::assertSame(0, PackageBalance::refundDue(200_000, $remaining));
    }

    public function test_not_in_the_package_and_all_used_up_are_different_answers(): void
    {
        // Two zeroes that mean opposite things at the desk: "your package does
        // not include a scan" is a conversation about what was bought, and
        // "you have used all four visits" is one about what is left. One
        // message for both makes the clerk argue the wrong case.
        $remaining = PackageBalance::remaining(
            [$this->item('service', 'anc', 4)],
            [$this->used('service', 'anc', 4)],
        );

        self::assertSame(0, PackageBalance::covers($remaining, 'service', 'anc'));
        self::assertTrue(PackageBalance::includes($remaining, 'service', 'anc'));

        self::assertSame(0, PackageBalance::covers($remaining, 'service', 'scan'));
        self::assertFalse(PackageBalance::includes($remaining, 'service', 'scan'));
    }
}
