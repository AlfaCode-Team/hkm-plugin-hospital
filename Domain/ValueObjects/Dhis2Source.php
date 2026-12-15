<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The figures this system can compute for a DHIS2 return.
 *
 * THIS IS THE CLOSED SET. A data element's number is one of these names, and
 * nothing else. A mapping that names another key is refused when it is saved,
 * because a key nobody can compute is a return that fails at the worst moment.
 *
 * Each source reads ONE department, through that department's published
 * contract, so the indicator is defined once. {@see department()} names the
 * department in the sentence shown when its tables are not installed.
 *
 * NOT MAPPED, on purpose. Radiology and theatre list their work by BOOKING date
 * (a scan requested, a case booked for), and a DHIS2 "examinations done" count
 * needs the date the work was PERFORMED. Counting booking dates would report a
 * number that is close and wrong, so neither is offered until the performed
 * date is read.
 *
 * Filter parameters are optional. A source that declares a filter takes ONE of
 * its listed values; the element with no filter reports the total.
 */
enum Dhis2Source: string
{
    case AncContacts          = 'anc_contacts';
    case Deliveries           = 'deliveries';
    case Births               = 'births';
    case LowWeightLiveBirths  = 'low_weight_live_births';
    case MaternalDeaths       = 'maternal_deaths';
    case OpdAttendances       = 'opd_attendances';
    case Admissions           = 'admissions';
    case LabTests             = 'lab_tests';
    case MorbidityCases       = 'morbidity_cases';

    /** The keys, in the order the screen lists them. */
    public static function keys(): array
    {
        return array_map(static fn(self $s): string => $s->value, self::cases());
    }

    public static function parse(string $raw): self
    {
        $key = strtolower(trim($raw));

        return self::tryFrom($key) ?? throw new \DomainException(sprintf(
            'Unknown data source "%s". Choose one of: %s.',
            $raw,
            implode(', ', self::keys()),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::AncContacts         => 'Antenatal contacts, by contact number',
            self::Deliveries          => 'Deliveries, by mode',
            self::Births              => 'Births, by outcome',
            self::LowWeightLiveBirths => 'Live births under 2,500 g',
            self::MaternalDeaths      => 'Maternal deaths',
            self::OpdAttendances      => 'Outpatient attendances, by age band',
            self::Admissions          => 'Inpatient admissions',
            self::LabTests            => 'Laboratory tests completed',
            self::MorbidityCases      => 'Diagnosed cases, by ICD-10 chapter',
        };
    }

    /** The department this figure reads, named as a records officer would name it. */
    public function department(): string
    {
        return match ($this) {
            self::AncContacts, self::Deliveries, self::Births,
            self::LowWeightLiveBirths, self::MaternalDeaths => 'maternity',
            self::OpdAttendances => 'outpatient visits',
            self::Admissions     => 'inpatient',
            self::LabTests       => 'laboratory',
            self::MorbidityCases => 'ICD-10 coding',
        };
    }

    /**
     * The sentence given when this figure cannot be counted on a branch.
     * Same shape as ReportService's refusals: a sentence a person can act on.
     */
    public function unavailableReason(): string
    {
        return sprintf(
            'Not available: the %s figures could not be read on this branch. Its tables may not be installed.',
            $this->department(),
        );
    }

    /**
     * The filter names this source accepts, each with its closed set of values.
     * Value => label. Empty when the source takes no filter.
     *
     * @return array<string, array<string, string>>
     */
    public function filters(): array
    {
        return match ($this) {
            self::AncContacts => ['contact_no' => [
                '1' => 'First contact', '2' => 'Second contact', '3' => 'Third contact', '4' => 'Fourth contact',
                '5' => 'Fifth contact', '6' => 'Sixth contact', '7' => 'Seventh contact', '8' => 'Eighth contact',
            ]],
            self::Deliveries => ['mode' => [
                'svd'              => 'Normal delivery (SVD)',
                'assisted_vaginal' => 'Assisted vaginal',
                'caesarean'        => 'Caesarean section',
                'breech'           => 'Breech',
            ]],
            self::Births => ['outcome' => [
                'live_birth'           => 'Live birth',
                'fresh_stillbirth'     => 'Fresh stillbirth',
                'macerated_stillbirth' => 'Macerated stillbirth',
                'neonatal_death'       => 'Died in the first 28 days',
            ]],
            self::OpdAttendances => ['age_band' => [
                'under_5' => 'Under 5 years',
                '5_14'    => '5 to 14 years',
                '15_49'   => '15 to 49 years',
                '50_plus' => '50 years and over',
                'unknown' => 'Age not recorded',
            ]],
            self::MorbidityCases => ['chapter' => array_combine(
                array_map(static fn(Icd10Chapter $c): string => $c->value, Icd10Chapter::cases()),
                array_map(static fn(Icd10Chapter $c): string => $c->value . ' ' . $c->title(), Icd10Chapter::cases()),
            )],
            default => [],
        };
    }

    /**
     * Refuse filters this source does not declare, or values outside its set.
     * Returns the canonical form: string values, keys sorted, so the same
     * mapping always serialises to the same JSON.
     *
     * @param  array<mixed> $raw
     * @return array<string, string>
     * @throws \DomainException  naming the filter or the value at fault
     */
    public function normaliseFilters(array $raw): array
    {
        $declared = $this->filters();
        $out      = [];

        foreach ($raw as $name => $value) {
            $name = (string) $name;

            if (!\array_key_exists($name, $declared)) {
                throw new \DomainException($declared === []
                    ? sprintf('%s takes no filter. Remove "%s".', $this->label(), $name)
                    : sprintf('"%s" is not a filter for %s. Use: %s.', $name, $this->label(), implode(', ', array_keys($declared))));
            }

            if (!\is_scalar($value)) {
                throw new \DomainException(sprintf('The "%s" filter takes one value.', $name));
            }

            $text = trim((string) $value);

            if (!\array_key_exists($text, $declared[$name])) {
                throw new \DomainException(sprintf(
                    '"%s" is not a value of the "%s" filter. Choose one of: %s.',
                    $text,
                    $name,
                    implode(', ', array_keys($declared[$name])),
                ));
            }

            $out[$name] = $text;
        }

        ksort($out);

        return $out;
    }
}
