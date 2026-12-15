<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Icd10Chapter;
use Plugins\Hospital\Domain\ValueObjects\Icd10Code;

/** The code, and the chapter a code is filed under. */
final class Icd10CodeTest extends TestCase
{
    public function test_a_dotted_code_is_normalised_and_chaptered(): void
    {
        $code = Icd10Code::parse('  k52.9 ');

        self::assertSame('K52.9', $code->value);
        self::assertSame(Icd10Chapter::XI, $code->chapter);
    }

    public function test_a_code_written_without_its_dot_gets_one(): void
    {
        self::assertSame('A09.9', Icd10Code::parse('A099')->value);
        self::assertSame('A09', Icd10Code::parse('A09')->value);
    }

    public function test_a_code_no_chapter_holds_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('not in any ICD-10 chapter');

        // D49 falls between the neoplasm and blood chapters, and V00 before the
        // external-cause chapter begins. Both are typos, and both are refused.
        Icd10Code::parse('D49');
    }

    public function test_a_gap_in_the_chapter_ranges_is_refused_by_code(): void
    {
        $this->expectException(\DomainException::class);

        Icd10Code::parse('V00');
    }

    public function test_something_that_is_not_a_code_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('does not look like an ICD-10 code');

        Icd10Code::parse('malaria');
    }

    /** @return iterable<string, array{string, Icd10Chapter}> */
    public static function boundaries(): iterable
    {
        // The first and last category of every chapter that changes hands.
        yield 'first of I'            => ['A00', Icd10Chapter::I];
        yield 'last of I'             => ['B99', Icd10Chapter::I];
        yield 'D48 stays in neoplasms' => ['D48', Icd10Chapter::II];
        yield 'D50 starts blood'      => ['D50', Icd10Chapter::III];
        yield 'H59 eye, H60 ear'      => ['H60', Icd10Chapter::VIII];
        yield 'S00 starts injury'     => ['S00', Icd10Chapter::XIX];
        yield 'T98 ends injury'       => ['T98', Icd10Chapter::XIX];
        yield 'V01 starts external'   => ['V01', Icd10Chapter::XX];
        yield 'Y98 ends external'     => ['Y98', Icd10Chapter::XX];
        yield 'Z00 factors'           => ['Z00', Icd10Chapter::XXI];
        yield 'U07 special purposes'  => ['U07', Icd10Chapter::XXII];
    }

    #[DataProvider('boundaries')]
    public function test_chapter_boundaries_fall_where_the_who_puts_them(string $code, Icd10Chapter $expected): void
    {
        self::assertSame($expected, Icd10Chapter::of($code));
    }

    public function test_a_chapter_has_a_title_and_a_roman_numeral(): void
    {
        self::assertSame('XI', Icd10Chapter::XI->value);
        self::assertSame('Diseases of the digestive system', Icd10Chapter::XI->title());
        self::assertSame(Icd10Chapter::XXII, Icd10Chapter::parse('xxii'));
    }
}
