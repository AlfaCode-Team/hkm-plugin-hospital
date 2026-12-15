<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Dhis2Csv;
use Plugins\Hospital\Domain\Services\Dhis2Payload;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Uid;

/**
 * The two outputs a return is sent in: the spreadsheet a records officer
 * carries, and the DHIS2 body. Neither may carry a figure that was never
 * counted, and the spreadsheet must not run a formula.
 */
final class Dhis2OutputTest extends TestCase
{
    public function test_a_uid_is_eleven_characters_starting_with_a_letter(): void
    {
        $this->assertSame('ldbFSQyuidA', Dhis2Uid::parse(' ldbFSQyuidA '));
        $this->assertFalse(Dhis2Uid::isValid('1abcdefghij'));
        $this->assertFalse(Dhis2Uid::isValid('short'));
        $this->assertFalse(Dhis2Uid::isValid('abc def ghi'));
    }

    public function test_a_label_that_would_run_as_a_formula_is_disarmed(): void
    {
        $this->assertSame('"\'=HYPERLINK(""x"")"', Dhis2Csv::cell('=HYPERLINK("x")'));
        $this->assertSame('"\'-2+3"', Dhis2Csv::cell('-2+3'));
    }

    public function test_numbers_are_not_quoted_and_a_missing_figure_is_blank(): void
    {
        $this->assertSame('12', Dhis2Csv::cell(12));
        $this->assertSame('0', Dhis2Csv::cell(0));
        $this->assertSame('', Dhis2Csv::cell(null));
    }

    public function test_the_csv_has_a_byte_order_mark_and_crlf_lines(): void
    {
        $csv = Dhis2Csv::render([['A', 'B'], [1, null]]);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame("\xEF\xBB\xBF\"A\",\"B\"\r\n1,\r\n", $csv);
    }

    public function test_a_comma_and_a_quote_inside_a_label_are_escaped(): void
    {
        $this->assertSame('"Live births, under 2,500 g"', Dhis2Csv::cell('Live births, under 2,500 g'));
        $this->assertSame('"say ""hi"""', Dhis2Csv::cell('say "hi"'));
    }

    public function test_a_figure_with_no_value_is_left_out_of_the_payload(): void
    {
        $payload = Dhis2Payload::dataValueSets('ldbFSQyuidA', 'Ou1234567AB', '202612', [
            ['element_uid' => 'Elem0000001', 'category_option_combo_uid' => null, 'value' => 4],
            ['element_uid' => 'Elem0000002', 'category_option_combo_uid' => 'Coc00000001', 'value' => null],
            ['element_uid' => 'Elem0000003', 'category_option_combo_uid' => 'Coc00000001', 'value' => 0],
        ]);

        $this->assertSame('ldbFSQyuidA', $payload['dataSet']);
        $this->assertSame('Ou1234567AB', $payload['orgUnit']);
        $this->assertSame('202612', $payload['period']);
        $this->assertSame([
            ['dataElement' => 'Elem0000001', 'value' => '4'],
            ['dataElement' => 'Elem0000003', 'categoryOptionCombo' => 'Coc00000001', 'value' => '0'],
        ], $payload['dataValues']);
    }
}
