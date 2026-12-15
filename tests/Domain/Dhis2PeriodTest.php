<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Period;
use Plugins\Hospital\Domain\ValueObjects\Dhis2PeriodType;

/**
 * DHIS2 period strings and the dates each one covers. The notation is DHIS2's;
 * the weekly rule (ISO weeks, Monday first) is an assumption stated in
 * Dhis2Period and not yet checked against a live instance's calendar.
 */
final class Dhis2PeriodTest extends TestCase
{
    public function test_a_monthly_period_covers_the_whole_month(): void
    {
        $p = Dhis2Period::parse(Dhis2PeriodType::Monthly, '202612');

        $this->assertSame('202612', $p->code);
        $this->assertSame('2026-12-01', $p->from);
        $this->assertSame('2026-12-31', $p->to);
    }

    public function test_february_takes_its_length_from_the_year(): void
    {
        $this->assertSame('2027-02-28', Dhis2Period::parse(Dhis2PeriodType::Monthly, '202702')->to);
        $this->assertSame('2028-02-29', Dhis2Period::parse(Dhis2PeriodType::Monthly, '202802')->to);
    }

    public function test_a_quarter_runs_three_months(): void
    {
        $q4 = Dhis2Period::parse(Dhis2PeriodType::Quarterly, '2026Q4');

        $this->assertSame('2026Q4', $q4->code);
        $this->assertSame('2026-10-01', $q4->from);
        $this->assertSame('2026-12-31', $q4->to);
    }

    public function test_a_week_runs_monday_to_sunday(): void
    {
        $w = Dhis2Period::parse(Dhis2PeriodType::Weekly, '2026W50');

        $this->assertSame('2026-12-07', $w->from);
        $this->assertSame('2026-12-13', $w->to);
    }

    public function test_week_53_exists_in_2026_and_not_in_2027(): void
    {
        $this->assertSame('2026-12-28', Dhis2Period::parse(Dhis2PeriodType::Weekly, '2026W53')->from);

        $this->expectException(\DomainException::class);
        Dhis2Period::parse(Dhis2PeriodType::Weekly, '2027W53');
    }

    /** @return iterable<string, array{Dhis2PeriodType, string}> */
    public static function malformed(): iterable
    {
        yield 'month 13'      => [Dhis2PeriodType::Monthly, '202613'];
        yield 'month written with a dash' => [Dhis2PeriodType::Monthly, '2026-12'];
        yield 'quarter 5'     => [Dhis2PeriodType::Quarterly, '2026Q5'];
        yield 'quarter given as a month' => [Dhis2PeriodType::Quarterly, '202612'];
        yield 'week 0'        => [Dhis2PeriodType::Weekly, '2026W0'];
        yield 'a monthly string on a weekly form' => [Dhis2PeriodType::Weekly, '202612'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function test_a_period_of_the_wrong_shape_is_refused(Dhis2PeriodType $type, string $raw): void
    {
        $this->expectException(\DomainException::class);

        Dhis2Period::parse($type, $raw);
    }

    public function test_the_period_containing_a_day_is_found_for_each_type(): void
    {
        $this->assertSame('202612', Dhis2Period::containing(Dhis2PeriodType::Monthly, '2026-12-13')->code);
        $this->assertSame('2026Q4', Dhis2Period::containing(Dhis2PeriodType::Quarterly, '2026-11-02')->code);
        $this->assertSame('2026Q1', Dhis2Period::containing(Dhis2PeriodType::Quarterly, '2026-03-31')->code);
        $this->assertSame('2026W50', Dhis2Period::containing(Dhis2PeriodType::Weekly, '2026-12-09')->code);
    }

    public function test_a_period_type_is_refused_when_unknown(): void
    {
        $this->expectException(\DomainException::class);

        Dhis2PeriodType::parse('daily');
    }
}
