<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How often a DHIS2 data set is reported. A return on a monthly form carries a
 * monthly period string and nothing else; the rule is in {@see Dhis2Period}.
 */
enum Dhis2PeriodType: string
{
    case Monthly   = 'monthly';
    case Quarterly = 'quarterly';
    case Weekly    = 'weekly';

    public static function parse(string $raw): self
    {
        return match (strtolower(trim($raw))) {
            'monthly'   => self::Monthly,
            'quarterly' => self::Quarterly,
            'weekly'    => self::Weekly,
            default     => throw new \DomainException(
                'Choose monthly, quarterly or weekly, as the data set is reported.',
            ),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Monthly   => 'Monthly',
            self::Quarterly => 'Quarterly',
            self::Weekly    => 'Weekly',
        };
    }

    public function periodExample(): string
    {
        return match ($this) {
            self::Monthly   => '202612',
            self::Quarterly => '2026Q4',
            self::Weekly    => '2026W50',
        };
    }
}
