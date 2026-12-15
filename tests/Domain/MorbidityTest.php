<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Morbidity;

/** The shape a morbidity return is compiled from. */
final class MorbidityTest extends TestCase
{
    public function test_chapters_come_in_who_order_not_text_order(): void
    {
        // As text, "IX" sorts before "V" and "IV" after "IX". The return must
        // follow the chapter numbers, so IV comes before V and V before IX.
        $shaped = Morbidity::shape([
            ['chapter' => 'IX', 'code' => 'I10', 'title' => 'Hypertension', 'cases' => 4, 'patients' => 4],
            ['chapter' => 'IV', 'code' => 'E11', 'title' => 'Diabetes', 'cases' => 2, 'patients' => 2],
            ['chapter' => 'V',  'code' => 'F32', 'title' => 'Depression', 'cases' => 1, 'patients' => 1],
        ]);

        self::assertSame(['IV', 'V', 'IX'], array_column($shaped['chapters'], 'chapter'));
    }

    public function test_codes_within_a_chapter_are_most_frequent_first_then_alphabetical(): void
    {
        $shaped = Morbidity::shape([
            ['chapter' => 'XI', 'code' => 'K30', 'title' => 'Dyspepsia', 'cases' => 2, 'patients' => 2],
            ['chapter' => 'XI', 'code' => 'K52.9', 'title' => 'Gastroenteritis', 'cases' => 5, 'patients' => 4],
            ['chapter' => 'XI', 'code' => 'K21', 'title' => 'Reflux', 'cases' => 2, 'patients' => 2],
        ]);

        self::assertSame(['K52.9', 'K21', 'K30'], array_column($shaped['chapters'][0]['codes'], 'code'));
    }

    public function test_the_total_is_the_sum_of_cases_and_chapters_carry_their_own_subtotal(): void
    {
        $shaped = Morbidity::shape([
            ['chapter' => 'XI', 'code' => 'K52.9', 'title' => 'Gastroenteritis', 'cases' => 5, 'patients' => 4],
            ['chapter' => 'IX', 'code' => 'I10', 'title' => 'Hypertension', 'cases' => 3, 'patients' => 3],
        ]);

        self::assertSame(8, $shaped['total_cases']);
        self::assertSame('Diseases of the digestive system', $shaped['chapters'][1]['title']);
        self::assertSame(5, $shaped['chapters'][1]['cases']);
    }

    public function test_no_diagnoses_is_an_empty_return_not_an_error(): void
    {
        self::assertSame(['total_cases' => 0, 'chapters' => []], Morbidity::shape([]));
    }
}
