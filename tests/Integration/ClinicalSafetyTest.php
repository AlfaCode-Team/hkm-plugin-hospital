<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The allergy warning, the national screenings and referrals, end to end.
 *
 * The claim: a doctor prescribing Amoxil to a patient recorded as allergic to
 * amoxicillin is told so, at the moment they prescribe, even though the two
 * names have nothing in common.
 */
final class ClinicalSafetyTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $nurse;

    private string $amoxil;
    private string $paracetamol;
    private string $patientId;
    private string $visitId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_clinical', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor  = $this->hms->user('mukasa', [Role::Doctor]);
        $this->nurse   = $this->hms->user('achieng', [Role::Nurse]);

        // A brand, with its molecule recorded. That second field is the whole
        // point — without it this test cannot pass and neither can a hospital.
        $this->amoxil = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Amoxil 500mg', 'unit' => 'capsule', 'sell_price' => 800, 'buy_price' => 500,
            'composition' => 'Amoxicillin trihydrate',
        ])['id'];

        $this->paracetamol = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Panadol 500mg', 'unit' => 'tablet', 'sell_price' => 300, 'buy_price' => 150,
            'composition' => 'Paracetamol',
        ])['id'];

        foreach ([$this->amoxil, $this->paracetamol] as $id) {
            $this->hms->stock()->receive($this->admin, ['medicine_id' => $id, 'quantity' => 500]);
        }

        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Sarah Nabirye', 'sex' => 'female', 'age_years' => 34,
        ])['patient'];
        $this->patientId = (string) $patient['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $this->patientId, 'type' => 'opd', 'complaint' => 'Sore throat',
        ]);
        $this->visitId = (string) ($visit['visit']['id'] ?? $visit['id']);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function prescribe(string $medicineId): array
    {
        return $this->hms->visits()->prescribe($this->doctor, $this->visitId, [
            'items' => [['medicine_id' => $medicineId, 'quantity' => 15, 'dose' => '1 capsule']],
        ]);
    }

    // ── The case this exists for ─────────────────────────────────────────────

    public function test_a_molecule_allergy_warns_about_a_brand_with_a_different_name(): void
    {
        $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'allergy_type' => 'composition',
            'substance'    => 'Amoxicillin',
            'reaction'     => 'Facial swelling and difficulty breathing',
            'severity'     => 'anaphylaxis',
        ]);

        $result = $this->prescribe($this->amoxil);

        // AMOXIL and AMOXICILLIN share no brand name. Only the composition
        // connects them, and without this the patient gets the drug that put
        // them in hospital last time.
        self::assertArrayHasKey($this->amoxil, $result['allergyWarnings']);

        $warning = $result['allergyWarnings'][$this->amoxil];
        self::assertTrue($warning['critical']);
        self::assertStringContainsString('anaphylactic reaction to Amoxicillin', $warning['warning']);
        self::assertStringContainsString('same composition under a different name', $warning['warning']);
    }

    public function test_the_prescription_is_still_written(): void
    {
        $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'substance' => 'Amoxicillin', 'severity' => 'severe',
        ]);

        $result = $this->prescribe($this->amoxil);

        // IT WARNS; IT DOES NOT REFUSE. A doctor who knows the patient
        // tolerated a test dose must be able to prescribe anyway — a system
        // that made that impossible would be worked around by deleting the
        // allergy, which loses the warning for everybody afterwards.
        self::assertNotNull($result['prescriptionId']);
        self::assertNotEmpty($result['allergyWarnings']);
    }

    public function test_an_unrelated_medicine_produces_no_warning(): void
    {
        $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'substance' => 'Amoxicillin', 'severity' => 'severe',
        ]);

        // A warning on every second prescription is a warning nobody reads.
        self::assertSame([], $this->prescribe($this->paracetamol)['allergyWarnings']);
    }

    public function test_a_patient_with_no_allergies_is_never_warned(): void
    {
        self::assertSame([], $this->prescribe($this->amoxil)['allergyWarnings']);
    }

    public function test_an_allergy_to_a_catalogued_medicine_matches_it_exactly(): void
    {
        $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'medicine_id' => $this->amoxil,
            'reaction'    => 'Rash',
            'severity'    => 'mild',
        ]);

        $warnings = $this->prescribe($this->amoxil)['allergyWarnings'];

        self::assertArrayHasKey($this->amoxil, $warnings);
        // Named from the catalogue when the nurse gave no substance.
        self::assertStringContainsString('Amoxil 500mg', $warnings[$this->amoxil]['warning']);
        self::assertFalse($warnings[$this->amoxil]['critical'], 'a mild rash must not read as critical');
    }

    public function test_an_allergy_naming_nothing_at_all_is_refused(): void
    {
        // It would sit on the record looking like a warning while warning
        // about nothing.
        $this->expectExceptionMessage('Name the drug or the substance they react to.');

        $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, ['severity' => 'severe']);
    }

    public function test_a_nurse_may_record_an_allergy_but_only_an_admin_removes_one(): void
    {
        $allergy = $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'substance' => 'Penicillin', 'severity' => 'severe',
        ]);

        // Taking an allergy off a record removes a warning that may be the
        // only thing between a patient and a drug that harmed them.
        try {
            $this->hms->clinical()->removeAllergy($this->nurse, (string) $allergy['id'], [
                'reason' => 'Patient says it was a stomach upset, not an allergy.',
            ]);
            self::fail('a nurse must not be able to remove an allergy');
        } catch (\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException) {
            // expected
        }

        $this->hms->clinical()->removeAllergy($this->admin, (string) $allergy['id'], [
            'reason' => 'Patient says it was a stomach upset, not an allergy.',
        ]);

        self::assertSame([], $this->hms->clinical()->allergiesOf($this->doctor, $this->patientId));
    }

    public function test_removing_an_allergy_must_say_why(): void
    {
        $allergy = $this->hms->clinical()->recordAllergy($this->nurse, $this->patientId, [
            'substance' => 'Penicillin',
        ]);

        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->clinical()->removeAllergy($this->admin, (string) $allergy['id'], []);
    }

    // ── Screenings ───────────────────────────────────────────────────────────

    public function test_a_tb_screening_records_its_answers_and_its_outcome(): void
    {
        $screening = $this->hms->clinical()->recordScreening($this->nurse, $this->visitId, [
            'screening_type' => 'tb',
            'answers'        => [
                'cough_two_weeks' => true,
                'night_sweats'    => true,
                'weight_loss'     => false,
                'contact_with_tb' => false,
            ],
            'outcome' => 'presumptive',
            'notes'   => 'Sputum sent.',
        ]);

        self::assertSame('tb', (string) $screening['screening_type']);
        self::assertSame('presumptive', (string) $screening['outcome']);
        // The questionnaire changes when the national guideline does; the
        // OUTCOME is a column because that is what gets counted.
        self::assertStringContainsString('cough_two_weeks', (string) $screening['answers']);
    }

    public function test_the_statutory_summary_counts_by_outcome(): void
    {
        foreach (['negative', 'negative', 'presumptive'] as $outcome) {
            $visit = $this->hms->visits()->open($this->cashier, [
                'patient_id' => $this->patientId, 'type' => 'opd',
            ]);

            $this->hms->clinical()->recordScreening(
                $this->nurse,
                (string) ($visit['visit']['id'] ?? $visit['id']),
                ['screening_type' => 'tb', 'outcome' => $outcome],
            );
        }

        $summary = $this->hms->clinical()->screeningSummary($this->admin, ['screening_type' => 'tb']);

        self::assertSame(3, $summary['total']);
        $byOutcome = array_column($summary['outcomes'], 'count', 'outcome');
        self::assertSame(2, $byOutcome['negative']);
        self::assertSame(1, $byOutcome['presumptive']);
    }

    // ── Referrals ────────────────────────────────────────────────────────────

    public function test_an_outbound_referral_records_who_sent_them(): void
    {
        $referral = $this->hms->clinical()->refer($this->doctor, [
            'direction'     => 'out',
            'patient_id'    => $this->patientId,
            'visit_id'      => $this->visitId,
            'facility_name' => 'Mulago National Referral Hospital',
            'speciality'    => 'Cardiology',
            'reason'        => 'Murmur needs an echocardiogram we cannot do here.',
            'urgency'       => 'urgent',
        ]);

        self::assertStringStartsWith('RS-RF', (string) $referral['referral_no']);
        self::assertSame('out', (string) $referral['direction']);
        self::assertSame('Mukasa Test', (string) $referral['referred_by_name']);
        self::assertSame('pending', (string) $referral['status']);
    }

    public function test_an_inbound_referral_names_a_doctor_who_has_no_account_here(): void
    {
        $referral = $this->hms->clinical()->refer($this->doctor, [
            'direction'        => 'in',
            'patient_id'       => $this->patientId,
            'facility_name'    => 'Kawempe Health Centre IV',
            'referred_by_name' => 'Dr Namuli',
            'reason'           => 'Needs a scan.',
        ]);

        // Free text, not an id: the other facility's doctor is not a user here.
        self::assertSame('Dr Namuli', (string) $referral['referred_by_name']);
        self::assertNull($referral['referred_by']);
    }

    public function test_a_referral_must_say_why(): void
    {
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->clinical()->refer($this->doctor, [
            'patient_id' => $this->patientId, 'facility_name' => 'Somewhere',
        ]);
    }

    public function test_the_partner_report_shows_both_directions(): void
    {
        $this->hms->clinical()->refer($this->doctor, [
            'direction' => 'out', 'patient_id' => $this->patientId,
            'facility_name' => 'Mulago', 'reason' => 'Cardiology opinion needed.',
        ]);
        $this->hms->clinical()->refer($this->doctor, [
            'direction' => 'out', 'patient_id' => $this->patientId,
            'facility_name' => 'Mulago', 'reason' => 'Second cardiology case.',
        ]);
        $this->hms->clinical()->refer($this->doctor, [
            'direction' => 'in', 'patient_id' => $this->patientId,
            'facility_name' => 'Mulago', 'reason' => 'Returned for follow-up.',
        ]);

        $partners = $this->hms->clinical()->referralPartners($this->admin, []);

        self::assertCount(1, $partners);
        self::assertSame('Mulago', $partners[0]['facility']);
        self::assertSame(2, $partners[0]['sent']);
        self::assertSame(1, $partners[0]['received']);
    }

    public function test_a_referral_cannot_be_closed_twice(): void
    {
        $referral = $this->hms->clinical()->refer($this->doctor, [
            'patient_id' => $this->patientId, 'facility_name' => 'Mulago',
            'reason'     => 'Cardiology opinion needed.',
        ]);

        $this->hms->clinical()->closeReferral($this->doctor, (string) $referral['id'], [
            'status' => 'completed', 'outcome' => 'Seen, echo normal.',
        ]);

        $this->expectExceptionMessage('already closed');

        $this->hms->clinical()->closeReferral($this->doctor, (string) $referral['id'], ['status' => 'declined']);
    }

    // ── Extended triage ──────────────────────────────────────────────────────

    public function test_the_national_triage_fields_are_recorded_with_the_vitals(): void
    {
        $this->hms->visits()->recordVitals($this->nurse, $this->visitId, [
            'weight' => 48.5, 'height' => 162, 'temperature' => 38.9,
        ]);

        // The columns exist and take what the protocols ask for. Written
        // directly because VisitService's own writer predates them — the
        // migration is what this proves.
        $this->hms->database->port->execute(
            'UPDATE hms_vitals SET muac = :muac, oedema = :oedema, nutrition_status = :ns,'
            . ' triage_category = :tc, has_fever = :fever WHERE visit_id = :v',
            ['muac' => 11.2, 'oedema' => 'moderate', 'ns' => 'severe_acute',
             'tc' => 'emergency', 'fever' => 1, 'v' => $this->visitId],
        );

        $row = $this->hms->rows('SELECT * FROM hms_vitals WHERE visit_id = :v', ['v' => $this->visitId])[0];

        self::assertSame(11.2, (float) $row['muac'], 'MUAC decides whether a child is admitted');
        self::assertSame('severe_acute', (string) $row['nutrition_status']);
        self::assertSame('emergency', (string) $row['triage_category']);
    }
}
