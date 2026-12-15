<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Icd10Catalog;

/**
 * The ICD-10 code book's CSV. The parser is the one the four catalogues use;
 * what is tested here is the code book's own columns and rules.
 */
final class Icd10CatalogTest extends TestCase
{
    public function test_a_file_of_codes_imports_with_chapters_worked_out(): void
    {
        $csv = <<<CSV
        code,title,block,is_billable
        A09,Infectious gastroenteritis,A00-A09,yes
        k52.9,Noninfective gastroenteritis,K50-K52,no
        CSV;

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        self::assertSame([], $errors);
        self::assertSame('A09', $rows[0]['code']);
        self::assertSame('I', $rows[0]['chapter']);
        self::assertTrue($rows[0]['is_billable']);
        self::assertSame('K52.9', $rows[1]['code']);
        self::assertSame('XI', $rows[1]['chapter']);
        self::assertFalse($rows[1]['is_billable']);
    }

    public function test_a_chapter_column_in_the_file_is_not_trusted(): void
    {
        // It is not a column this book reads, so it is ignored and the code
        // decides the chapter. A file cannot file a code under the wrong one.
        $csv = "code,title,chapter\nK52.9,Gastroenteritis,II";

        ['rows' => $rows] = Icd10Catalog::parse($csv);

        self::assertSame('XI', $rows[0]['chapter']);
    }

    public function test_one_bad_code_is_reported_with_its_line_and_the_rest_import(): void
    {
        $csv = "code,title\nA09,Gastroenteritis\nD49,Not a code in any chapter\nK52.9,Gastroenteritis";

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        self::assertCount(2, $rows);
        self::assertSame(3, $errors[0]['line']);
        self::assertStringContainsString('not in any ICD-10 chapter', $errors[0]['message']);
    }

    public function test_a_code_repeated_in_the_file_is_caught_whatever_its_case_or_dot(): void
    {
        $csv = "code,title\nK52.9,First\nk529,Second";

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        self::assertCount(1, $rows);
        self::assertStringContainsString('also appears on line 2', $errors[0]['message']);
    }

    public function test_a_title_is_required(): void
    {
        $csv = "code,title\nK52.9,";

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        self::assertSame([], $rows);
        self::assertStringContainsString('no title', $errors[0]['message']);
    }

    public function test_billable_is_a_yes_or_no_and_never_a_guess(): void
    {
        $csv = "code,title,is_billable\nA09,Gastroenteritis,maybe";

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        self::assertSame([], $rows);
        self::assertStringContainsString('must be yes or no', $errors[0]['message']);
    }

    public function test_a_file_without_the_code_column_says_which_column_is_missing(): void
    {
        ['errors' => $errors] = Icd10Catalog::parse("title,block\nGastroenteritis,K50-K52");

        self::assertSame(1, $errors[0]['line']);
        self::assertStringContainsString('code', $errors[0]['message']);
    }
}
