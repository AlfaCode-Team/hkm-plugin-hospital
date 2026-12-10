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
