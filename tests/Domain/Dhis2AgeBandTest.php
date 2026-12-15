<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Dhis2AgeBand;

/**
 * The age band of an outpatient on the day they attended. The age is taken on
 * the visit date, so a birthday later that day or week does not move a child
 * into the next band early or late.
 */
final class Dhis2AgeBandTest extends TestCase
{
    public function test_the_age_is_taken_on_the_visit_day_not_today(): void
    {
        // Turned five on 1 December 2026; attended on 30 November 2026: still four.
        $this->assertSame('under_5', Dhis2AgeBand::of('2021-12-01', null, '2026-11-30'));
        $this->assertSame('5_14', Dhis2AgeBand::of('2021-12-01', null, '2026-12-01'));
    }

    public function test_the_bands_follow_dhis2s_breaks(): void
    {
        $this->assertSame('5_14', Dhis2AgeBand::of('2012-06-01', null, '2026-06-01'));
        $this->assertSame('15_49', Dhis2AgeBand::of('2011-06-01', null, '2026-06-01'));
        $this->assertSame('15_49', Dhis2AgeBand::of('1977-06-01', null, '2026-06-01'));
        $this->assertSame('50_plus', Dhis2AgeBand::of('1976-06-01', null, '2026-06-01'));
    }

    public function test_the_recorded_age_is_the_fallback_when_there_is_no_birth_date(): void
    {
        $this->assertSame('15_49', Dhis2AgeBand::of(null, 34, '2026-12-13'));
    }

    public function test_nothing_recorded_is_its_own_band_so_totals_still_add_up(): void
    {
        $this->assertSame('unknown', Dhis2AgeBand::of(null, null, '2026-12-13'));
    }

    public function test_a_birth_date_after_the_visit_is_not_believed(): void
    {
        // A keying error. The recorded age is the only other evidence there is.
        $this->assertSame('15_49', Dhis2AgeBand::of('2030-01-01', 30, '2026-12-13'));
        $this->assertSame('unknown', Dhis2AgeBand::of('2030-01-01', null, '2026-12-13'));
    }
}
