<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The kinds of study a branch can offer. A closed list, because the matrix
 * and the worklist both group on it: a free-text modality is a study nobody
 * can filter for.
 */
enum ImagingModalityType: string
{
    case Xray        = 'xray';
    case Ultrasound  = 'ultrasound';
    case Ct          = 'ct';
    case Mri         = 'mri';
    case Echo        = 'echo';
    case Mammography = 'mammography';
    case Fluoroscopy = 'fluoroscopy';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown modality type "%s". Expected one of: %s.',
                $value,
                implode(', ', self::values()),
            ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Xray        => 'X-ray',
            self::Ultrasound  => 'Ultrasound',
            self::Ct          => 'CT',
            self::Mri         => 'MRI',
            self::Echo        => 'Echocardiography',
            self::Mammography => 'Mammography',
            self::Fluoroscopy => 'Fluoroscopy',
        };
    }
}
