<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How a stay ended, in the words a discharge summary uses.
 *
 * Each one implies an {@see AdmissionStatus}, and the mapping is here rather
 * than at the call site so that recording a death cannot leave the admission
 * reading "discharged".
 */
enum DischargeType: string
{
    case Home          = 'home';
    case Referred      = 'referred';
    case AgainstAdvice = 'against_advice';
    case Absconded     = 'absconded';
    case Died          = 'died';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown discharge type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    public function status(): AdmissionStatus
    {
        return match ($this) {
            self::Home, self::AgainstAdvice => AdmissionStatus::Discharged,
            self::Referred                  => AdmissionStatus::Transferred,
            self::Absconded                 => AdmissionStatus::Absconded,
            self::Died                      => AdmissionStatus::Died,
        };
    }

    /**
     * Does the hospital still expect to be paid?
     *
     * An absconder does — the debt stands and the debtors list is how it is
     * chased. This exists so the question is asked once, here, rather than
     * being decided differently by the discharge screen and the debtors
     * report.
     */
    public function stillBillable(): bool
    {
        return true;
    }

    public function label(): string
    {
        return match ($this) {
            self::Home          => 'Discharged home',
            self::Referred      => 'Referred to another facility',
            self::AgainstAdvice => 'Left against medical advice',
            self::Absconded     => 'Absconded',
            self::Died          => 'Died',
        };
    }
}
