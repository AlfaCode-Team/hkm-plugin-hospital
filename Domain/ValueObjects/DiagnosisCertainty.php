<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How sure the clinician is of a coded diagnosis.
 *
 * A RULED_OUT diagnosis is kept on the record (it was considered, and that
 * matters to the next clinician) but it is not a case: it does not count as a
 * primary, and it is excluded from the morbidity count.
 */
enum DiagnosisCertainty: string
{
    case Provisional = 'provisional';
    case Confirmed   = 'confirmed';
    case RuledOut    = 'ruled_out';


    /** Does this diagnosis stand — is it a case at all? */
    public function stands(): bool
    {
        return $this !== self::RuledOut;
    }
}
