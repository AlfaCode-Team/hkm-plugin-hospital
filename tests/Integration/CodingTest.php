<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts\CodingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * ICD-10 coding against the real schema: the code book, the diagnoses on a
 * visit, the one-primary rule, the snapshots, and the morbidity read.
 */
final class CodingTest extends TestCase
{
    private HospitalHarness $hms;
    private CodingServiceContract $coding;
    private HospitalContext $records;
    private HospitalContext $doctor;
    private HospitalContext $nurse;
    private HospitalContext $cashier;
    private string $patientId;
    private string $visitId;

    protected function setUp(): void
    {
        $this->hms    = HospitalHarness::start('hms_coding', '2026-12-10 09:00:00');
        $this->coding = $this->hms->resolve(CodingServiceContract::class);

        $this->records = $this->hms->user('nakato', [Role::Records]);
        $this->doctor  = $this->hms->user('okello', [Role::Doctor]);
        $this->nurse   = $this->hms->user('achieng', [Role::Nurse]);
        $this->cashier = $this->hms->user('apio', [Role::Cashier]);

        $patient         = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Sarah Nabirye', 'sex' => 'female', 'age_years' => 34,
        ])['patient'];
        $this->patientId = (string) $patient['id'];

        $this->visitId = $this->openVisit();
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function openVisit(): string
    {
        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $this->patientId, 'type' => 'opd', 'complaint' => 'Abdominal pain',
        ]);

        return (string) ($visit['visit']['id'] ?? $visit['id']);
    }

    /** @return array<string, mixed> */
    private function addCode(string $code, string $title, bool $billable = false): array
    {
        return $this->coding->createCode($this->records, [
            'code' => $code, 'title' => $title, 'is_billable' => $billable,
        ]);
    }

    /** @return array<string, mixed> */
    private function code(string $code, string $type = 'primary', string $certainty = 'confirmed'): array
    {
        return $this->coding->addDiagnosis($this->doctor, $this->visitId, [
            'icd10_code' => $code, 'diagnosis_type' => $type, 'certainty' => $certainty,
        ]);
    }

    // ── The code book ────────────────────────────────────────────────────────

    public function test_the_code_book_starts_empty_because_nothing_is_seeded(): void
    {
        self::assertSame(0, $this->coding->codeBook($this->doctor, [])['total']);
    }

    public function test_a_code_is_added_with_its_chapter_worked_out(): void
    {
        $row = $this->addCode('k52.9', 'Noninfective gastroenteritis and colitis', billable: true);

        self::assertSame('K52.9', $row['code']);
        self::assertSame('XI', $row['chapter']);
        self::assertSame('Diseases of the digestive system', $row['chapter_title']);
        self::assertTrue($row['is_billable']);
        self::assertTrue($row['is_active']);
    }

    /**
     * The console draws `is_billable` on the EDIT form as a three-way select,
     * because a checkbox on an edit form posts false on every save. Its "leave
     * as it is" option posts an EMPTY STRING, and the guard here used to be a
     * bare `array_key_exists` — which reads an empty string as "no" and
     * unbilled every billable code anybody corrected the title of.
     */
    public function test_correcting_a_title_leaves_the_billable_flag_alone(): void
    {
        $row = $this->addCode('k52.9', 'Noninfective gastroenteritis', billable: true);

        $after = $this->coding->updateCode($this->records, (string) $row['id'], [
            'title'       => 'Noninfective gastroenteritis and colitis',
            // Exactly what the three-way select posts for "leave as it is".
            'is_billable' => '',
        ]);

        self::assertSame('Noninfective gastroenteritis and colitis', $after['title']);
        self::assertTrue($after['is_billable'], 'correcting the title unbilled the code');
    }

    public function test_the_billable_flag_still_changes_when_it_is_answered(): void
    {
        $row = $this->addCode('k52.9', 'Noninfective gastroenteritis', billable: true);

        self::assertFalse(
            $this->coding->updateCode($this->records, (string) $row['id'], ['is_billable' => '0'])['is_billable'],
        );
    }

    public function test_the_records_officer_maintains_the_book_and_a_doctor_cannot(): void
    {
        $this->expectException(SecurityException::class);

        $this->coding->createCode($this->doctor, ['code' => 'A09', 'title' => 'Gastroenteritis']);
    }

    public function test_a_doctor_may_read_the_book_to_pick_a_code(): void
    {
        $this->addCode('A09', 'Infectious gastroenteritis and colitis');

        self::assertCount(1, $this->coding->codeBook($this->doctor, ['q' => 'gastro'])['data']);
    }

    public function test_a_code_already_in_the_book_is_refused(): void
    {
        $this->addCode('A09', 'Infectious gastroenteritis');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already in the code book');

        $this->addCode('a09', 'Again');
    }

    public function test_a_code_no_chapter_holds_is_refused_under_its_field(): void
    {
        try {
            $this->addCode('D49', 'Not a code');
            self::fail('D49 is in no chapter and must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('code', $e->errors);
        }
    }

    public function test_a_code_is_switched_off_not_deleted_and_can_be_switched_back_on(): void
    {
        $code = (string) $this->addCode('A09', 'Infectious gastroenteritis')['id'];

        $off = $this->coding->setCodeActive($this->records, $code, false);
        self::assertFalse($off['is_active']);
        self::assertSame(0, $this->coding->codeBook($this->records, [])['total']);
        self::assertSame(1, $this->coding->codeBook($this->records, ['active_only' => false])['total']);

        self::assertTrue($this->coding->setCodeActive($this->records, $code, true)['is_active']);
    }

    public function test_a_code_cannot_be_renamed_only_replaced(): void
    {
        $code = (string) $this->addCode('A09', 'Infectious gastroenteritis')['id'];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cannot be renamed');

        $this->coding->updateCode($this->records, $code, ['code' => 'A10']);
    }

    public function test_a_csv_adds_codes_and_a_rerun_updates_them_and_reports_the_bad_line(): void
    {
        $csv = "code,title,is_billable\nA09,Gastroenteritis,no\nK52.9,Gastroenteritis noninfective,yes\nD49,Not a code,no";

        $first = $this->coding->importCodes($this->records, ['csv' => $csv]);

        self::assertSame(2, $first['created']);
        self::assertSame(0, $first['updated']);
        self::assertSame(1, $first['skipped']);
        self::assertSame(4, $first['errors'][0]['line']);

        $again = $this->coding->importCodes($this->records, ['csv' => "code,title\nA09,Infectious gastroenteritis"]);

        self::assertSame(0, $again['created']);
        self::assertSame(1, $again['updated']);
        self::assertSame(2, $this->coding->codeBook($this->records, [])['total']);
        self::assertSame(
            'Infectious gastroenteritis',
            $this->coding->codeBook($this->records, ['q' => 'A09'])['data'][0]['title'],
        );
    }

    public function test_a_rerun_does_not_switch_back_on_a_code_that_was_switched_off(): void
    {
        $this->coding->importCodes($this->records, ['csv' => "code,title\nA09,Gastroenteritis"]);
        $id = (string) $this->coding->codeBook($this->records, [])['data'][0]['id'];
        $this->coding->setCodeActive($this->records, $id, false);

        $this->coding->importCodes($this->records, ['csv' => "code,title\nA09,Gastroenteritis revised"]);

        self::assertSame(0, $this->coding->codeBook($this->records, [])['total']);
    }

    // ── Coded diagnoses ──────────────────────────────────────────────────────

    public function test_a_doctor_codes_a_diagnosis_and_the_title_is_copied_onto_it(): void
    {
        $this->addCode('K52.9', 'Noninfective gastroenteritis and colitis');

        $row = $this->code('K52.9');

        self::assertSame($this->visitId, $row['visit_id']);
        self::assertSame($this->patientId, $row['patient_id']);
        self::assertSame('Noninfective gastroenteritis and colitis', $row['icd10_title']);
        self::assertSame('XI', $row['icd10_chapter']);
        self::assertTrue($this->coding->visitDiagnoses($this->doctor, $this->visitId)['has_primary']);
    }

    public function test_a_code_switched_off_cannot_be_used_for_a_new_diagnosis(): void
    {
        $code = (string) $this->addCode('K52.9', 'Gastroenteritis')['id'];
        $this->coding->setCodeActive($this->records, $code, false);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('switched off');

        $this->code('K52.9');
    }

    public function test_a_code_not_in_the_book_cannot_be_used(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not in the code book');

        $this->code('K52.9');
    }

    public function test_a_second_primary_on_a_visit_is_refused_and_nothing_is_written(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('E11', 'Type 2 diabetes mellitus');
        $this->code('B54', 'primary');

        try {
            $this->code('E11', 'primary');
            self::fail('A second primary must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('diagnosis_type', $e->errors);
            self::assertStringContainsString('(B54)', $e->getMessage());
        }

        self::assertCount(1, $this->coding->visitDiagnoses($this->doctor, $this->visitId)['data']);
    }

    public function test_a_secondary_may_be_added_beside_the_primary(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('D50', 'Iron deficiency anaemia');
        $this->code('B54', 'primary');
        $this->code('D50', 'secondary');

        self::assertCount(2, $this->coding->visitDiagnoses($this->doctor, $this->visitId)['data']);
    }

    public function test_a_ruled_out_primary_does_not_block_a_new_primary(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('A09', 'Infectious gastroenteritis');
        $this->code('B54', 'primary', 'ruled_out');

        self::assertFalse($this->coding->visitDiagnoses($this->doctor, $this->visitId)['has_primary']);
        $this->code('A09', 'primary');
        self::assertTrue($this->coding->visitDiagnoses($this->doctor, $this->visitId)['has_primary']);
    }

    public function test_amending_a_secondary_into_a_primary_is_refused_while_one_stands(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('D50', 'Iron deficiency anaemia');
        $this->code('B54', 'primary');
        $second = (string) $this->code('D50', 'secondary')['id'];

        $this->expectException(ValidationException::class);

        $this->coding->amendDiagnosis($this->doctor, $second, ['diagnosis_type' => 'primary']);
    }

    public function test_amending_the_primary_itself_is_not_refused_as_a_second_primary(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $primary = (string) $this->code('B54', 'primary')['id'];

        $row = $this->coding->amendDiagnosis($this->doctor, $primary, ['certainty' => 'confirmed', 'notes' => 'Smear positive']);

        self::assertSame('Smear positive', $row['notes']);
    }

    public function test_retitling_a_code_leaves_diagnoses_already_coded_as_they_were(): void
    {
        $code = (string) $this->addCode('B54', 'Malaria')['id'];
        $row  = $this->code('B54');

        $this->coding->updateCode($this->records, $code, ['title' => 'Unspecified malaria, revised']);

        self::assertSame('Malaria', $this->coding->showDiagnosis($this->doctor, (string) $row['id'])['icd10_title']);
    }

    public function test_a_doctor_cannot_void_a_diagnosis_but_the_records_officer_can(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $row = $this->code('B54');

        try {
            $this->coding->voidDiagnosis($this->doctor, (string) $row['id'], ['reason' => 'Wrong patient']);
            self::fail('A doctor must not remove a clinical fact from the record.');
        } catch (SecurityException) {
            self::addToAssertionCount(1);
        }

        $this->coding->voidDiagnosis($this->records, (string) $row['id'], ['reason' => 'Coded on the wrong patient']);

        self::assertCount(0, $this->coding->visitDiagnoses($this->doctor, $this->visitId)['data']);
    }

    public function test_a_void_needs_a_reason(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $row = $this->code('B54');

        $this->expectException(ValidationException::class);

        $this->coding->voidDiagnosis($this->records, (string) $row['id'], ['reason' => '']);
    }

    public function test_the_list_across_visits_filters_by_code_type_and_patient(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('E11', 'Type 2 diabetes mellitus');
        $this->code('B54', 'primary');
        $this->code('E11', 'secondary');

        self::assertSame(1, $this->coding->diagnoses($this->records, ['code' => 'B54'])['total']);
        self::assertSame(1, $this->coding->diagnoses($this->records, ['type' => 'secondary'])['total']);
        self::assertSame(2, $this->coding->diagnoses($this->records, ['patient_id' => $this->patientId])['total']);
        self::assertSame(0, $this->coding->diagnoses($this->records, ['patient_id' => '00000000-0000-4000-8000-000000000000'])['total']);
    }

    // ── Morbidity ────────────────────────────────────────────────────────────

    public function test_morbidity_counts_cases_and_distinct_patients_by_chapter_and_code(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->addCode('A09', 'Infectious gastroenteritis');

        // Two visits for the same patient with malaria, one for another patient.
        $this->code('B54', 'primary');
        $this->openVisitAndCode('B54', 'primary');
        $this->openVisitAndCode('A09', 'primary', $this->otherPatient());

        $morbidity = $this->coding->morbidity($this->records, ['from' => '2026-12-01', 'to' => '2026-12-31']);

        self::assertSame(3, $morbidity['total_cases']);
        self::assertSame(['I'], array_column($morbidity['chapters'], 'chapter'));
        $malaria = $morbidity['chapters'][0]['codes'][0];
        self::assertSame('B54', $malaria['code']);
        self::assertSame(2, $malaria['cases']);
        self::assertSame(1, $malaria['patients'], 'the same patient twice is one patient');
    }

    public function test_morbidity_leaves_out_ruled_out_diagnoses(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->code('B54', 'primary', 'ruled_out');
        $this->openVisitAndCode('B54', 'primary');

        $morbidity = $this->coding->morbidity($this->records, ['from' => '2026-12-01', 'to' => '2026-12-31']);

        self::assertSame(1, $morbidity['total_cases'], 'the ruled-out one is not a case');
    }

    public function test_morbidity_is_by_the_visit_date_and_a_range_excludes_other_days(): void
    {
        $this->addCode('B54', 'Unspecified malaria');
        $this->code('B54', 'primary');

        $this->hms->clock->setTo('2026-11-20 09:00:00');
        $this->openVisitAndCode('B54', 'primary');
        $this->hms->clock->setTo('2026-12-10 09:00:00');

        self::assertSame(1, $this->coding->morbidity($this->records, ['from' => '2026-12-01', 'to' => '2026-12-31'])['total_cases']);
        self::assertSame(2, $this->coding->morbidity($this->records, ['from' => '2026-11-01', 'to' => '2026-12-31'])['total_cases']);
    }

    public function test_morbidity_refuses_a_range_that_ends_before_it_starts(): void
    {
        $this->expectException(ValidationException::class);

        $this->coding->morbidity($this->records, ['from' => '2026-12-31', 'to' => '2026-12-01']);
    }

    private function otherPatient(): string
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Peter Okot', 'sex' => 'male', 'age_years' => 50,
        ])['patient'];

        return (string) $patient['id'];
    }

    private function openVisitAndCode(string $code, string $type, ?string $patientId = null): void
    {
        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patientId ?? $this->patientId, 'type' => 'opd', 'complaint' => 'Fever',
        ]);
        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $this->coding->addDiagnosis($this->doctor, $visitId, [
            'icd10_code' => $code, 'diagnosis_type' => $type, 'certainty' => 'confirmed',
        ]);
    }
}
