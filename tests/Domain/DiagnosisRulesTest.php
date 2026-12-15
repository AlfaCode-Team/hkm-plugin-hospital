<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\DiagnosisRules;
use Plugins\Hospital\Domain\ValueObjects\DiagnosisCertainty;
use Plugins\Hospital\Domain\ValueObjects\DiagnosisType;

/** One standing primary per visit: refused, not demoted. */
final class DiagnosisRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function row(string $id, string $code, DiagnosisType $type, DiagnosisCertainty $certainty): array
    {
        return ['id' => $id, 'icd10_code' => $code, 'diagnosis_type' => $type->value, 'certainty' => $certainty->value];
    }

    public function test_a_second_primary_is_refused_and_names_the_first(): void
    {
        $existing = [self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::Confirmed)];

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/already has a primary diagnosis \(B54\)/');

        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Primary, DiagnosisCertainty::Confirmed);
    }

    public function test_the_first_primary_is_allowed(): void
    {
        DiagnosisRules::assertSinglePrimary([], null, DiagnosisType::Primary, DiagnosisCertainty::Provisional);

        self::addToAssertionCount(1);
    }

    public function test_secondaries_and_complications_are_never_limited(): void
    {
        $existing = [
            self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::Confirmed),
            self::row('b', 'E11', DiagnosisType::Secondary, DiagnosisCertainty::Confirmed),
        ];

        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Secondary, DiagnosisCertainty::Confirmed);
        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Comorbidity, DiagnosisCertainty::Confirmed);
        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Complication, DiagnosisCertainty::Confirmed);

        self::addToAssertionCount(3);
    }

    public function test_a_ruled_out_primary_does_not_hold_the_slot(): void
    {
        $existing = [self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::RuledOut)];

        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Primary, DiagnosisCertainty::Confirmed);

        self::addToAssertionCount(1);
    }

    public function test_a_ruled_out_new_primary_is_not_refused_either(): void
    {
        // Recording that a primary was considered and rejected is not a second
        // primary on the visit, so it is never the thing refused.
        $existing = [self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::Confirmed)];

        DiagnosisRules::assertSinglePrimary($existing, null, DiagnosisType::Primary, DiagnosisCertainty::RuledOut);

        self::addToAssertionCount(1);
    }

    public function test_amending_the_primary_itself_is_not_a_second_primary(): void
    {
        $existing = [self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::Confirmed)];

        DiagnosisRules::assertSinglePrimary($existing, 'a', DiagnosisType::Primary, DiagnosisCertainty::Confirmed);

        self::addToAssertionCount(1);
    }

    public function test_a_visit_has_a_primary_only_while_one_stands(): void
    {
        self::assertFalse(DiagnosisRules::hasPrimary([]));
        self::assertFalse(DiagnosisRules::hasPrimary([
            self::row('a', 'E11', DiagnosisType::Secondary, DiagnosisCertainty::Confirmed),
        ]));
        self::assertFalse(DiagnosisRules::hasPrimary([
            self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::RuledOut),
        ]));
        self::assertTrue(DiagnosisRules::hasPrimary([
            self::row('a', 'B54', DiagnosisType::Primary, DiagnosisCertainty::Provisional),
        ]));
    }
}
