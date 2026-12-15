<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Gestation;

/**
 * Due dates and gestational age. The due date is Naegele's rule (LMP + 280
 * days); the age is always read from the STORED due date, so a scan that
 * revises the date changes every age that follows.
 */
final class GestationTest extends TestCase
{
    public function test_due_date_is_lmp_plus_280_days(): void
    {
        // 1 January 2026 + 280 days = 8 October 2026.
        $this->assertSame('2026-10-08', Gestation::dueDateFromLmp('2026-01-01'));
    }

    public function test_the_lmp_day_itself_is_zero_weeks(): void
    {
        $age = Gestation::ageAt('2026-01-01', '2026-10-08');

        $this->assertSame(0, $age['weeks']);
        $this->assertSame(0, $age['totalDays']);
        $this->assertSame(1, $age['trimester']);
        $this->assertFalse($age['overdue']);
    }

    public function test_ninety_one_days_in_is_thirteen_weeks_and_first_trimester(): void
    {
        $age = Gestation::ageAt('2026-04-02', '2026-10-08');

        $this->assertSame(13, $age['weeks']);
        $this->assertSame(0, $age['days']);
        $this->assertSame(1, $age['trimester']);
    }

    public function test_weeks_and_days_are_split_correctly(): void
    {
        // 100 days in: 14 weeks and 2 days, which is the second trimester.
        $age = Gestation::ageAt('2026-04-11', '2026-10-08');

        $this->assertSame(100, $age['totalDays']);
        $this->assertSame(14, $age['weeks']);
        $this->assertSame(2, $age['days']);
        $this->assertSame(2, $age['trimester']);
    }

    public function test_trimester_boundaries(): void
    {
        $this->assertSame(1, Gestation::trimester(13));
        $this->assertSame(2, Gestation::trimester(14));
        $this->assertSame(2, Gestation::trimester(27));
        $this->assertSame(3, Gestation::trimester(28));
    }

    public function test_past_the_due_date_by_more_than_two_weeks_is_overdue(): void
    {
        // Due date + 14 days is 294 days in: not yet overdue.
        $this->assertFalse(Gestation::ageAt('2026-10-22', '2026-10-08')['overdue']);

        // Due date + 15 days is 295 days in: overdue.
        $age = Gestation::ageAt('2026-10-23', '2026-10-08');
        $this->assertTrue($age['overdue']);
        $this->assertSame(42, $age['weeks']);
        $this->assertSame(1, $age['days']);
    }

    public function test_a_day_before_conception_is_null_not_a_negative_age(): void
    {
        // More than 280 days before the due date: the pregnancy cannot have begun.
        $this->assertNull(Gestation::ageAt('2025-12-01', '2026-10-08'));
    }

    public function test_a_revised_due_date_moves_the_age(): void
    {
        // The same day, read against two due dates: the scan that moved it
        // by two weeks makes her two weeks younger.
        $before = Gestation::ageAt('2026-06-01', '2026-10-08');
        $after  = Gestation::ageAt('2026-06-01', '2026-10-22');

        $this->assertSame($before['totalDays'] - 14, $after['totalDays']);
    }

    public function test_revision_band_is_eight_weeks_either_side_of_the_lmp_date(): void
    {
        $band = Gestation::revisionBand('2026-01-01', '2026-06-01');

        $this->assertSame('2026-08-13', $band['min']); // 2026-10-08 - 56 days
        $this->assertSame('2026-12-03', $band['max']); // 2026-10-08 + 56 days
    }

    public function test_revision_band_without_an_lmp_is_about_a_year_around_today(): void
    {
        $band = Gestation::revisionBand(null, '2026-12-13');

        $this->assertSame(Gestation::daysBetween('2026-12-13', $band['min']), -294);
        $this->assertSame(Gestation::daysBetween('2026-12-13', $band['max']), 294);
    }

    public function test_days_between_is_signed(): void
    {
        $this->assertSame(10, Gestation::daysBetween('2026-01-01', '2026-01-11'));
        $this->assertSame(-10, Gestation::daysBetween('2026-01-11', '2026-01-01'));
        $this->assertSame(0, Gestation::daysBetween('2026-01-01', '2026-01-01'));
    }
}
