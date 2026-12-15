<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\DiagnosisCertainty;
use Plugins\Hospital\Domain\ValueObjects\DiagnosisType;

/**
 * The rule about primary diagnoses, as a pure function so it can be tested
 * without a database.
 *
 * THE RULE: a visit has at most one PRIMARY diagnosis that stands. A second
 * one is REFUSED, not demoted. The reasons, in order of weight:
 *
 *   - Demoting rewrites a record somebody else made. The first primary may
 *     belong to a different clinician, and a silent change to their coding is
 *     exactly the kind of edit nobody reviews.
 *   - Refusal makes the clinician decide, and says which diagnosis is in the
 *     way, so the decision is theirs and it is visible.
 *
 * "EXACTLY one" cannot be enforced on every write — the first diagnosis of a
 * visit is necessarily secondary to nothing, and a visit may be coded one row
 * at a time. What can be enforced on every write is "not two". The count of
 * visits that have no primary is available from the list read, for whoever
 * needs to close a visit with a complete coding.
 *
 * A RULED_OUT primary is not a diagnosis that stands, so it does not occupy
 * the slot: it may be replaced by a new primary without first being demoted.
 */
final class DiagnosisRules
{
    /**
     * @param  list<array<string, mixed>> $existing  the visit's live diagnoses
     * @param  ?string                    $ignoreId  the row being amended, which must not count against itself
     * @throws \DomainException
     */
    public static function assertSinglePrimary(
        array $existing,
        ?string $ignoreId,
        DiagnosisType $type,
        DiagnosisCertainty $certainty,
    ): void {
        if ($type !== DiagnosisType::Primary || !$certainty->stands()) {
            return;
        }

        foreach ($existing as $row) {
            if ((string) ($row['id'] ?? '') === $ignoreId) {
                continue;
            }

            if (self::isStandingPrimary($row)) {
                throw new \DomainException(sprintf(
                    'This visit already has a primary diagnosis (%s). Change that one to secondary first, or amend it here, '
                    . 'so the visit has one main reason for the visit.',
                    (string) $row['icd10_code'],
                ));
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    public static function hasPrimary(array $rows): bool
    {
        foreach ($rows as $row) {
            if (self::isStandingPrimary($row)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    private static function isStandingPrimary(array $row): bool
    {
        return (string) ($row['diagnosis_type'] ?? '') === DiagnosisType::Primary->value
            && (string) ($row['certainty'] ?? '') !== DiagnosisCertainty::RuledOut->value;
    }
}
