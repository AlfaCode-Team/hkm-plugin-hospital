<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\ShiftWindow;
use Plugins\Hospital\Domain\ValueObjects\ShiftType;

/**
 * SRS 3.3, and the one sentence in it that costs money when it is wrong:
 *
 *   "A night shift that crosses midnight is one shift with one date: the date
 *    it started."
 */
final class ShiftWindowTest extends TestCase
{
    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Africa/Kampala'));
    }

    public function test_the_default_boundaries_are_the_ones_the_srs_prints(): void
    {
        $window = ShiftWindow::of();

        self::assertSame(ShiftType::Day, $window->typeAt($this->at('2026-11-18 08:00:00')));
        self::assertSame(ShiftType::Day, $window->typeAt($this->at('2026-11-18 19:59:59')));
        self::assertSame(ShiftType::Night, $window->typeAt($this->at('2026-11-18 20:00:00')));
        self::assertSame(ShiftType::Night, $window->typeAt($this->at('2026-11-18 07:59:59')));
    }

    public function test_a_sale_at_two_in_the_morning_belongs_to_yesterday(): void
    {
        $window = ShiftWindow::of();

        // The staff on duty came in at 20:00 on the 17th. Their money is the
        // 17th's, and the count will not balance if it is filed under the 18th.
        self::assertSame('2026-11-17', $window->businessDate($this->at('2026-11-18 02:00:00')));
        self::assertSame('2026-11-17', $window->businessDate($this->at('2026-11-18 07:59:00')));

        // At 08:00 the day shift begins and the date catches up.
        self::assertSame('2026-11-18', $window->businessDate($this->at('2026-11-18 08:00:00')));
        self::assertSame('2026-11-18', $window->businessDate($this->at('2026-11-18 20:30:00')));
    }

    public function test_the_night_span_ends_on_the_following_morning(): void
    {
        $zone = new \DateTimeZone('Africa/Kampala');
        [$start, $end] = ShiftWindow::of()->spanOf('2026-11-18', ShiftType::Night, $zone);

        self::assertSame('2026-11-18 20:00:00', $start->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-19 08:00:00', $end->format('Y-m-d H:i:s'));
    }

    public function test_the_day_span_is_the_ordinary_one(): void
    {
        $zone = new \DateTimeZone('Africa/Kampala');
        [$start, $end] = ShiftWindow::of()->spanOf('2026-11-18', ShiftType::Day, $zone);

        self::assertSame('2026-11-18 08:00:00', $start->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-18 20:00:00', $end->format('Y-m-d H:i:s'));
    }

    public function test_a_hospital_may_move_the_boundaries(): void
    {
        // 3.3: "(editable in settings)".
        $window = ShiftWindow::of('07:00', '19:00');

        self::assertSame(ShiftType::Day, $window->typeAt($this->at('2026-11-18 07:00:00')));
        self::assertSame(ShiftType::Night, $window->typeAt($this->at('2026-11-18 19:00:00')));
        self::assertSame(ShiftType::Night, $window->typeAt($this->at('2026-11-18 06:30:00')));
        self::assertSame('2026-11-17', $window->businessDate($this->at('2026-11-18 06:30:00')));
    }

    public function test_a_malformed_boundary_is_refused_rather_than_guessed(): void
    {
        $this->expectException(\DomainException::class);

        ShiftWindow::of('8am', '20:00');
    }

    public function test_identical_boundaries_are_refused(): void
    {
        // Otherwise one of the two shifts can never occur, and every sale lands
        // on the other one with nothing to say why.
        $this->expectException(\DomainException::class);

        ShiftWindow::of('08:00', '08:00');
    }
}
