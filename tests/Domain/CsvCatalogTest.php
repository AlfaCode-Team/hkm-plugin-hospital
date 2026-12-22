<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\CsvCatalog;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;

/**
 * SRS 5.6 — "with CSV import for large lists."
 *
 * A hospital's first day is somebody typing in four hundred medicines. This is
 * the file they already have.
 */
final class CsvCatalogTest extends TestCase
{
    public function test_a_medicine_file_imports(): void
    {
        $csv = <<<CSV
        name,form,strength,unit,buy_price,sell_price,reorder_level
        Paracetamol,tablet,500mg,tablet,100,200,50
        Amoxicillin,capsule,250mg,capsule,300,600,20
        CSV;

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertSame([], $errors);
        self::assertCount(2, $rows);
        self::assertSame('Paracetamol', $rows[0]['name']);
        self::assertSame(200, $rows[0]['sell_price']);
        self::assertSame(50, $rows[0]['reorder_level']);
    }

    public function test_headers_are_matched_however_they_are_spelled(): void
    {
        // "Sell Price", "sell_price" and "SELL-PRICE" are one column to
        // everyone except a computer.
        $csv = "Name,Unit,Sell Price\nParacetamol,tablet,200";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertSame([], $errors);
        self::assertSame(200, $rows[0]['sell_price']);
    }

    public function test_excels_byte_order_mark_does_not_hide_the_first_column(): void
    {
        $csv = "\u{FEFF}name,unit,sell_price\nParacetamol,tablet,200";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertSame([], $errors, 'the BOM made column one unrecognisable');
        self::assertCount(1, $rows);
    }

    public function test_one_bad_row_does_not_lose_the_other_three_hundred_and_ninety_nine(): void
    {
        $csv = <<<CSV
        name,unit,sell_price
        Paracetamol,tablet,200
        ,tablet,300
        Amoxicillin,capsule,six hundred
        Ibuprofen,tablet,400
        CSV;

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertCount(2, $rows);
        self::assertCount(2, $errors);

        // The line number is what the admin needs to fix the file.
        self::assertSame(3, $errors[0]['line']);
        self::assertStringContainsString('blank', $errors[0]['message']);
        self::assertSame(4, $errors[1]['line']);
    }

    public function test_a_missing_required_column_is_reported_once_and_not_per_row(): void
    {
        $csv = "name,form\nParacetamol,tablet\nAmoxicillin,capsule";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertSame([], $rows);
        self::assertCount(1, $errors);
        self::assertStringContainsString('sell_price', $errors[0]['message']);
    }

    public function test_transposed_price_columns_are_caught(): void
    {
        // A medicine selling below cost is legal and is almost always two
        // columns the wrong way round. The profit report would otherwise show
        // a loss on every sale of it.
        $csv = "name,unit,buy_price,sell_price\nParacetamol,tablet,600,200";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertSame([], $rows);
        self::assertStringContainsString('the right way round', $errors[0]['message']);
    }

    public function test_a_name_repeated_inside_one_file_is_rejected(): void
    {
        // Two catalogue entries a doctor then has to tell apart on the
        // prescribing screen.
        $csv = "name,unit,sell_price\nParacetamol,tablet,200\nparacetamol,tablet,250";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, $csv);

        self::assertCount(1, $rows);
        self::assertStringContainsString('line 2', $errors[0]['message']);
    }

    public function test_prices_may_be_typed_with_separators(): void
    {
        $csv = "name,price\nFull blood count,\"25,000\"";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::LabTest, $csv);

        self::assertSame([], $errors);
        self::assertSame(25000, $rows[0]['price']);
    }

    // ── result_fields: what an imported lab test reports ─────────────────────

    public function test_a_lab_test_csv_can_say_what_the_test_reports(): void
    {
        $csv = "name,price,result_fields\n"
             . "Sickling test,8000,Sickling:boolean\n"
             . "Full blood count,25000,Haemoglobin:numeric:g/dL:12:16|White cells:numeric:x10^9/L|Comment:text";

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::LabTest, $csv);

        self::assertSame([], $errors);

        self::assertSame(
            [['field_name' => 'Sickling', 'result_type' => 'boolean']],
            $rows[0]['result_fields'],
        );

        // Order is the order written, because that is the order the laboratory
        // reads them off the bench.
        self::assertSame([
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'unit' => 'g/dL',
             'normal_min' => 12.0, 'normal_max' => 16.0],
            ['field_name' => 'White cells', 'result_type' => 'numeric', 'unit' => 'x10^9/L'],
            ['field_name' => 'Comment', 'result_type' => 'text'],
        ], $rows[1]['result_fields']);
    }

    public function test_a_field_with_no_type_reports_free_text(): void
    {
        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(
            CatalogKind::LabTest,
            "name,price,result_fields\nUrinalysis,10000,Appearance",
        );

        self::assertSame([], $errors);
        self::assertSame('text', $rows[0]['result_fields'][0]['result_type']);
    }

    public function test_a_lab_test_csv_without_the_column_is_still_accepted(): void
    {
        // Every file written before the column existed. The import gives those
        // tests the generic set rather than nothing — see `CatalogService::import()`.
        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(
            CatalogKind::LabTest,
            "name,price\nMalaria slide,15000",
        );

        self::assertSame([], $errors);
        self::assertArrayNotHasKey('result_fields', $rows[0]);
    }

    public function test_an_unreadable_result_field_rejects_the_line_rather_than_half_the_test(): void
    {
        // A laboratory given half of what the file said reports half of what
        // the doctor ordered, so the LINE is refused and named.
        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(
            CatalogKind::LabTest,
            "name,price,result_fields\n"
            . "Good test,8000,Sickling:boolean\n"
            . "Bad type,9000,Sickling:yesno\n"
            . "Range on a word,9000,Appearance:text:::5:9",
        );

        self::assertCount(1, $rows);
        self::assertSame('Good test', $rows[0]['name']);
        self::assertCount(2, $errors);
        self::assertStringContainsString('unknown type', $errors[0]['message']);
        self::assertStringContainsString('only a numeric field has', $errors[1]['message']);
    }
    public function test_each_catalogue_asks_for_its_own_columns(): void
    {
        $procedures = CsvCatalog::parse(CatalogKind::Procedure, "name,price,notes\nWound dressing,15000,clean");

        self::assertSame([], $procedures['errors']);
        self::assertSame('clean', $procedures['rows'][0]['notes']);

        $services = CsvCatalog::parse(CatalogKind::Service, "name,price,type\nGeneral consultation,20000,consultation");

        self::assertSame([], $services['errors']);
        self::assertSame(20000, $services['rows'][0]['price']);
        // UNDER THE COLUMN THE SERVICE ACTUALLY READS. The header says `type`
        // and `CatalogService::columnsFrom()` reads `service_type`; emitting it
        // as `type` meant the value survived the parse and was dropped by the
        // write, so every CSV-imported service had a blank kind. This assertion
        // is the one that was missing — the price alone passed either way.
        self::assertSame('consultation', $services['rows'][0]['service_type']);
        self::assertArrayNotHasKey('type', $services['rows'][0]);
    }

    public function test_an_empty_file_says_so(): void
    {
        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse(CatalogKind::Medicine, '');

        self::assertSame([], $rows);
        self::assertStringContainsString('empty', $errors[0]['message']);
    }
}
