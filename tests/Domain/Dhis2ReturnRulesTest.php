<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Dhis2ReturnRules;

/**
 * Which figure a return sends, and which figures are missing. An override is a
 * human's figure and wins; it is not added to the count.
 */
final class Dhis2ReturnRulesTest extends TestCase
{
    public function test_an_override_wins_over_the_count(): void
    {
        $this->assertSame(7, Dhis2ReturnRules::effective(12, 7));
    }

    public function test_the_count_stands_when_there_is_no_override(): void
    {
        $this->assertSame(12, Dhis2ReturnRules::effective(12, null));
    }

    public function test_a_zero_override_is_a_figure_not_an_absence(): void
    {
        $this->assertSame(0, Dhis2ReturnRules::effective(12, 0));
        $this->assertSame(0, Dhis2ReturnRules::effective(null, 0));
    }

    public function test_a_figure_with_neither_count_nor_override_is_a_gap(): void
    {
        $gaps = Dhis2ReturnRules::gaps([
            ['label' => 'Deliveries', 'computed_value' => null, 'override_value' => null],
            ['label' => 'Admissions', 'computed_value' => 4, 'override_value' => null],
            ['label' => 'Maternal deaths', 'computed_value' => null, 'override_value' => 0],
        ]);

        $this->assertSame(['Deliveries'], $gaps);
    }
}
