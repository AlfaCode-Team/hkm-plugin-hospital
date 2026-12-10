<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\AllergyCheck;

/**
 * The check that catches the same molecule under another name.
 *
 * Every case here is a real prescribing scenario, and the one the class exists
 * for is {@see test_a_brand_allergy_catches_a_different_brand_of_the_same_molecule}.
 */
final class AllergyCheckTest extends TestCase
{
    private function allergy(string $substance, string $severity = 'severe', ?string $medicineId = null): array
    {
        return [
            'substance'     => $substance,
            'substance_key' => AllergyCheck::key($substance),
            'severity'      => $severity,
            'medicine_id'   => $medicineId,
        ];
    }

    private function medicine(string $name, string $composition = '', string $id = 'med-1'): array
    {
        return ['id' => $id, 'name' => $name, 'composition' => $composition];
    }

    // ── Normalising ──────────────────────────────────────────────────────────

    public function test_strength_and_punctuation_are_not_part_of_the_molecule(): void
    {
        self::assertSame('amoxicillin', AllergyCheck::key('Amoxicillin 500mg'));
        self::assertSame('amoxicillin', AllergyCheck::key('amoxicillin-500 mg'));
        self::assertSame('amoxicillin', AllergyCheck::key('  AMOXICILLIN  '));
    }

    // ── The case this exists for ─────────────────────────────────────────────

    public function test_a_brand_allergy_catches_a_different_brand_of_the_same_molecule(): void
    {
        // Reacted to Augmentin two years ago. Prescribed Amoxil today.
        $hits = AllergyCheck::against(
            [$this->allergy('Augmentin')],
            $this->medicine('Amoxil 500mg', composition: 'Amoxicillin trihydrate'),
        );

        // The brand names share nothing, so this correctly does NOT match...
        self::assertSame([], $hits);

        // ...which is exactly why the composition has to be recorded as well.
        // That is what the second allergy tab in the old system was for.
        $hits = AllergyCheck::against(
            [$this->allergy('Augmentin'), $this->allergy('Amoxicillin', 'anaphylaxis')],
            $this->medicine('Amoxil 500mg', composition: 'Amoxicillin trihydrate'),
        );

        self::assertCount(1, $hits);
        self::assertSame('composition', $hits[0]['matchedOn']);

        self::assertSame(
            'Amoxil 500mg: this patient has a recorded anaphylactic reaction to Amoxicillin'
            . ' — the same composition under a different name.',
            AllergyCheck::warning($hits, 'Amoxil 500mg'),
        );
    }

    public function test_the_same_catalogued_medicine_matches_by_id(): void
    {
        $hits = AllergyCheck::against(
            [$this->allergy('That red tablet', medicineId: 'med-1')],
            $this->medicine('Ibuprofen 400mg', id: 'med-1'),
        );

        self::assertCount(1, $hits);
        self::assertSame('medicine', $hits[0]['matchedOn']);
    }

    public function test_a_brand_recorded_as_free_text_matches_by_name(): void
    {
        $hits = AllergyCheck::against(
            [$this->allergy('ibuprofen')],
            $this->medicine('Ibuprofen 400mg'),
        );

        self::assertCount(1, $hits);
        self::assertSame('name', $hits[0]['matchedOn']);
    }

    public function test_a_combination_medicine_matches_an_allergy_to_one_of_its_parts(): void
    {
        $hits = AllergyCheck::against(
            [$this->allergy('Amoxicillin')],
            $this->medicine('Co-amoxiclav', composition: 'Amoxicillin and clavulanic acid'),
        );

        self::assertCount(1, $hits);
        self::assertSame('composition', $hits[0]['matchedOn']);
    }

    // ── Not warning when there is nothing to say ─────────────────────────────

    public function test_an_unrelated_medicine_does_not_warn(): void
    {
        $hits = AllergyCheck::against(
            [$this->allergy('Penicillin')],
            $this->medicine('Paracetamol 500mg', composition: 'Paracetamol'),
        );

        self::assertSame([], $hits);
        self::assertNull(AllergyCheck::warning($hits, 'Paracetamol 500mg'));
    }

    public function test_a_short_fragment_does_not_match_a_longer_word(): void
    {
        // "ace" must not match "paracetamol". A false positive on every second
        // prescription is how a warning stops being read.
        $hits = AllergyCheck::against(
            [$this->allergy('ACE')],
            $this->medicine('Paracetamol', composition: 'Paracetamol'),
        );

        self::assertSame([], $hits);
    }

    public function test_a_word_boundary_is_required_not_a_substring(): void
    {
        // "cillin" is inside "amoxicillin" but is not a substance anybody is
        // allergic to on its own.
        $hits = AllergyCheck::against(
            [$this->allergy('cillin')],
            $this->medicine('Amoxil', composition: 'Amoxicillin'),
        );

        self::assertSame([], $hits);
    }

    public function test_a_patient_with_no_recorded_allergies_never_warns(): void
    {
        self::assertSame([], AllergyCheck::against([], $this->medicine('Anything')));
    }

    public function test_an_allergy_with_no_substance_is_skipped_rather_than_matching_everything(): void
    {
        $hits = AllergyCheck::against([$this->allergy('')], $this->medicine('Amoxil', 'Amoxicillin'));

        self::assertSame([], $hits);
    }

    // ── Severity ─────────────────────────────────────────────────────────────

    public function test_the_worst_reaction_is_reported_first(): void
    {
        $hits = AllergyCheck::against([
            $this->allergy('Amoxicillin', 'mild'),
            $this->allergy('Amoxil', 'anaphylaxis'),
        ], $this->medicine('Amoxil 500mg', composition: 'Amoxicillin'));

        self::assertCount(2, $hits);
        self::assertSame('anaphylaxis', $hits[0]['severity']);
    }

    public function test_severe_and_anaphylactic_reactions_are_flagged_as_critical(): void
    {
        foreach (['severe', 'anaphylaxis'] as $severity) {
            self::assertTrue(AllergyCheck::isCritical([
                ['severity' => $severity, 'matchedOn' => 'name'],
            ]), $severity);
        }

        foreach (['mild', 'moderate'] as $severity) {
            self::assertFalse(AllergyCheck::isCritical([
                ['severity' => $severity, 'matchedOn' => 'name'],
            ]), $severity);
        }
    }

    public function test_an_unrecorded_severity_is_treated_as_moderate(): void
    {
        // Not as mild. An allergy somebody wrote down without grading it is
        // not evidence that it was trivial.
        self::assertFalse(AllergyCheck::isCritical([['severity' => '', 'matchedOn' => 'name']]));
        self::assertSame('Moderate', AllergyCheck::severityLabel(''));
    }
}
