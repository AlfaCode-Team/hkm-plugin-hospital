<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Source;

/**
 * The closed set of figures a data element may be counted from. A key outside
 * it, or a filter outside a source's declared set, is refused when the mapping
 * is saved, so nothing that reaches a return is unknown.
 */
final class Dhis2SourceTest extends TestCase
{
    public function test_an_unknown_source_key_is_refused_by_name(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Unknown data source "select_star"');

        Dhis2Source::parse('select_star');
    }

    public function test_a_sql_fragment_is_not_a_source(): void
    {
        $this->expectException(\DomainException::class);

        Dhis2Source::parse('deliveries; DROP TABLE hms_deliveries');
    }

    public function test_every_source_is_parseable_from_its_own_key(): void
    {
        foreach (Dhis2Source::cases() as $source) {
            $this->assertSame($source, Dhis2Source::parse($source->value));
        }
    }

    public function test_a_declared_filter_is_kept_and_put_in_canonical_order(): void
    {
        $filters = Dhis2Source::Births->normaliseFilters(['outcome' => 'live_birth']);

        $this->assertSame(['outcome' => 'live_birth'], $filters);
    }

    public function test_a_filter_the_source_does_not_declare_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('"mode" is not a filter for');

        Dhis2Source::Births->normaliseFilters(['mode' => 'caesarean']);
    }

    public function test_a_source_with_no_filters_refuses_any_filter(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('takes no filter');

        Dhis2Source::Admissions->normaliseFilters(['status' => 'discharged']);
    }

    public function test_a_filter_value_outside_its_set_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('"pill" is not a value of the "mode" filter');

        Dhis2Source::Deliveries->normaliseFilters(['mode' => 'pill']);
    }

    public function test_a_filter_value_that_is_not_scalar_is_refused(): void
    {
        $this->expectException(\DomainException::class);

        Dhis2Source::Deliveries->normaliseFilters(['mode' => ['svd', 'breech']]);
    }

    public function test_the_contact_filter_takes_a_contact_number_only(): void
    {
        $this->assertSame(['contact_no' => '4'], Dhis2Source::AncContacts->normaliseFilters(['contact_no' => 4]));

        $this->expectException(\DomainException::class);
        Dhis2Source::AncContacts->normaliseFilters(['contact_no' => '9']);
    }

    public function test_a_chapter_filter_takes_a_roman_numeral_from_the_icd_book(): void
    {
        $this->assertSame(['chapter' => 'XI'], Dhis2Source::MorbidityCases->normaliseFilters(['chapter' => 'XI']));

        $this->expectException(\DomainException::class);
        Dhis2Source::MorbidityCases->normaliseFilters(['chapter' => 'XXIII']);
    }

    public function test_the_unavailable_sentence_names_the_department(): void
    {
        $this->assertStringContainsString('maternity', Dhis2Source::Deliveries->unavailableReason());
        $this->assertStringContainsString('could not be read on this branch', Dhis2Source::LabTests->unavailableReason());
    }

    public function test_radiology_and_theatre_are_not_sources_on_purpose(): void
    {
        foreach (['imaging_reports', 'theatre_cases', 'imaging_orders'] as $key) {
            $this->assertNotContains($key, Dhis2Source::keys());
        }
    }
}
