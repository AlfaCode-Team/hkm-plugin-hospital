<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The mobile money networks this module can collect through.
 *
 * `paymentMethod()` is the value written to `hms_payments.method` when a
 * collection is credited. It is deliberately NOT `cash`: the shift reconciliation
 * sums `method = 'cash'` only, so a mobile money receipt never reaches the drawer
 * count (the same reasoning PayerService gives for `insurance`).
 */
enum MomoProvider: string
{
    case Mtn    = 'mtn';
    case Airtel = 'airtel';

    public function label(): string
    {
        return match ($this) {
            self::Mtn    => 'MTN Mobile Money',
            self::Airtel => 'Airtel Money',
        };
    }

    public function paymentMethod(): string
    {
        return match ($this) {
            self::Mtn    => 'mtn_momo',
            self::Airtel => 'airtel_money',
        };
    }

    public static function parse(string $value): self
    {
        return self::from(strtolower(trim($value)));
    }
}
