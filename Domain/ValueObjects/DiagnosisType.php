<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The role a coded diagnosis plays on a visit.
 *
 * Exactly one PRIMARY is the rule the coding service enforces (see
 * {@see \Plugins\Hospital\Domain\Services\DiagnosisRules}). The others may be
 * any number.
 */
enum DiagnosisType: string
{
    case Primary      = 'primary';
    case Secondary    = 'secondary';
    case Complication = 'complication';
    case Comorbidity  = 'comorbidity';
}
