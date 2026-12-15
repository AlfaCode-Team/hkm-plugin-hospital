<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The three moments of the WHO surgical safety checklist.
 *
 * A checklist is worth something only because it is answered at three
 * distinct points in the operation, so the phase is a value on every answer
 * rather than three sets of columns: a sign-out answer cannot be mistaken for
 * a sign-in one, and a case with only two of the three phases shows as such.
 */
enum ChecklistPhase: string
{
    case SignIn  = 'sign_in';
    case TimeOut = 'time_out';
    case SignOut = 'sign_out';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown checklist phase "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    public function label(): string
    {
        return match ($this) {
            self::SignIn  => 'Sign in (before anaesthesia)',
            self::TimeOut => 'Time out (before the incision)',
            self::SignOut => 'Sign out (before the patient leaves)',
        };
    }
}
