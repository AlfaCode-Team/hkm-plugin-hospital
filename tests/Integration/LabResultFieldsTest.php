<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * A LAB TEST THAT CANNOT REPORT A RESULT.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT WENT WRONG
 * ────────────────────────────────────────────────────────────────────────────
 *
 * A hospital added a test called "Typhoid", a doctor ordered it, the cashier
 * took the money, the laboratory collected the sample — and then could not
 * save the result:
 *
 *   "The test 'Typhoid' has no result fields configured. An administrator must
 *    add them before results can be entered."
 *
 * Three faults stacked up behind that one sentence, and the patient had paid
 * before any of them showed:
 *
 *   1. `create()` and `update()` have always accepted `fields`, but no screen
 *      ever drew them, and `import()` never carried them at all. So a lab test
 *      arrived with no fields by EVERY route a hospital actually uses, and the
 *      only way out was a direct API call.
 *   2. `enterResults()` matched a field by UUID and nothing else, and the help
 *      text sent the technician to the RESULT SHEET to read those ids — but
 *      `resultSheet()` refuses until results exist, so the id was unknowable
 *      before the moment it was needed. The reporter typed "RS002"; field ids
 *      are UUIDs and never looked like that.
 *   3. Nothing told the administrator WHERE to fix it.
 *
 * (3) is console wiring and is proved in the browser, not here. (1) and (2)
 * are service behaviour, which is what this file holds: a test is reportable
 * the moment it exists, and the person at the bench names the field in words.
 */
final class LabResultFieldsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $lab;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_lab_fields');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor  = $this->hms->user('mukasa', [Role::Doctor]);
        $this->lab     = $this->hms->user('kato', [Role::Lab]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── 1. A test is reportable the moment it exists ────────────────────────

    public function test_a_lab_test_added_without_result_fields_gets_one(): void
    {
        $id = $this->addTest('Typhoid', fields: null);

        $fields = $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'];

        self::assertCount(1, $fields, 'a test with no fields can never be reported');
        self::assertSame('Result', (string) $fields[0]['field_name']);

        // FREE TEXT, deliberately. A placeholder unit or normal range would be
        // a clinical claim nobody made — and a wrong range flags a healthy
        // result as abnormal on a printed sheet.
        self::assertSame('text', (string) $fields[0]['result_type']);
        self::assertNull($fields[0]['unit']);
        self::assertNull($fields[0]['normal_min']);
        self::assertNull($fields[0]['normal_max']);
    }

    public function test_the_default_never_displaces_fields_an_administrator_gave(): void
    {
        $id = $this->addTest('Full blood count', fields: [
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'unit' => 'g/dL',
             'normal_min' => 12.0, 'normal_max' => 16.0],
            ['field_name' => 'White cell count', 'result_type' => 'numeric', 'unit' => 'cells/µL'],
        ]);

        $names = array_column(
            $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'],
            'field_name',
        );

        self::assertSame(['Haemoglobin', 'White cell count'], $names, 'a "Result" here would be the backstop firing when it should not');
    }

    public function test_an_imported_lab_test_is_reportable_and_a_rerun_does_not_resurrect_the_default(): void
    {
        $csv = "name,price,sample_type\nTyphoid (Widal),20000,blood\n";

        self::assertSame(1, (int) $this->hms->catalog()->import($this->admin, CatalogKind::LabTest, ['csv' => $csv])['imported']);

        $id = $this->idOf('Typhoid (Widal)');

        self::assertSame(
            ['Result'],
            array_column($this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'], 'field_name'),
            'a CSV carries no fields, so the import has to supply one',
        );

        // The administrator replaces it through "Set what a lab test reports".
        $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, [
            'fields' => [['field_name' => 'Widal titre', 'result_type' => 'text']],
        ]);

        // AND THEN SOMEBODY RE-IMPORTS THE SAME FILE — which hospitals do, after
        // fixing three rows. The default must not come back and sit beside the
        // real field, or every re-import grows the sheet by one blank line.
        $this->hms->catalog()->import($this->admin, CatalogKind::LabTest, ['csv' => $csv]);

        self::assertSame(
            ['Widal titre'],
            array_column($this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'], 'field_name'),
            're-importing resurrected a field the administrator had replaced',
        );
    }

    // ── 2. Naming the field in words ────────────────────────────────────────

    public function test_a_result_is_accepted_when_the_field_is_named_rather_than_numbered(): void
    {
        $test  = $this->addTest('Malaria slide', fields: [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
            ['field_name' => 'Parasite density', 'result_type' => 'numeric', 'unit' => '/µL',
             'normal_min' => 0.0, 'normal_max' => 200.0],
        ]);
        $order = $this->orderAndCollect($test);

        // CASE AND SPACING AS TYPED AT THE BENCH, not as stored. Somebody
        // reading a worksheet writes "parasites seen"; refusing that and then
        // demanding a UUID instead is how this defect was reported.
        $entered = $this->hms->lab()->enterResults($this->lab, $order, [
            'results' => [
                ['field_id' => '  parasites seen ', 'value' => 'Positive'],
                ['field_id' => 'Parasite density', 'value' => '1200'],
            ],
        ]);

        self::assertSame('done', $entered['order']['status']);

        $byName = array_column($entered['results'], null, 'field_name');

        self::assertSame('Positive', (string) $byName['Parasites seen']['value']);
        self::assertTrue((bool) $byName['Parasites seen']['is_abnormal'], 'a positive must still be flagged');
        self::assertTrue((bool) $byName['Parasite density']['is_abnormal'], '1200 is above the normal maximum');
    }

    public function test_a_test_that_reports_one_thing_takes_a_result_with_no_field_named(): void
    {
        // The exact shape the reporter was in: a test that took the default.
        $order = $this->orderAndCollect($this->addTest('Typhoid', fields: null));

        $entered = $this->hms->lab()->enterResults($this->lab, $order, [
            'results' => [['value' => 'Typhoid found']],
        ]);

        self::assertSame('done', $entered['order']['status']);
        self::assertCount(1, $entered['results']);
        self::assertSame('Result', (string) $entered['results'][0]['field_name']);
        self::assertSame('Typhoid found', (string) $entered['results'][0]['value']);
    }

    public function test_a_blank_field_is_refused_when_the_test_reports_more_than_one_thing(): void
    {
        // Guessing here would file a haemoglobin under a white cell count.
        $order = $this->orderAndCollect($this->addTest('Full blood count', fields: [
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric'],
            ['field_name' => 'White cell count', 'result_type' => 'numeric'],
        ]));

        $this->expectExceptionMessageMatches('/Haemoglobin, White cell count/');
        $this->hms->lab()->enterResults($this->lab, $order, [
            'results' => [['field_id' => '', 'value' => '11.2']],
        ]);
    }

    public function test_an_unknown_field_is_refused_with_the_choices_in_the_message(): void
    {
        $order = $this->orderAndCollect($this->addTest('Malaria slide', fields: [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
        ]));

        // "RS002" is what the reporter typed. The refusal has to answer its own
        // question, because the result sheet — where the old help text sent
        // them — refuses to open until a result exists.
        $this->expectExceptionMessageMatches('/Line 1 does not name a field of this test\. This test reports: Parasites seen\./');
        $this->hms->lab()->enterResults($this->lab, $order, [
            'results' => [['field_id' => 'RS002', 'value' => 'Typhoid found']],
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>>|null $fields */
    private function addTest(string $name, ?array $fields): string
    {
        $input = ['name' => $name, 'price' => 20_000, 'sample_type' => 'blood'];

        if ($fields !== null) {
            $input['fields'] = $fields;
        }

        return (string) $this->hms->catalog()->create($this->admin, CatalogKind::LabTest, $input)['id'];
    }

    private function idOf(string $name): string
    {
        foreach ($this->hms->catalog()->list($this->admin, CatalogKind::LabTest, [])['data'] as $row) {
            if ((string) $row['name'] === $name) {
                return (string) $row['id'];
            }
        }

        self::fail(sprintf('no lab test called "%s" in the catalogue', $name));
    }

    /** Order this test on a fresh visit and collect the sample. @return string the order id */
    private function orderAndCollect(string $testId): string
    {
        $patient = (string) $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Amina Nakato',
            'sex'       => 'female',
            'age_years' => 29,
        ])['patient']['id'];

        // WALK_IN with `skip_triage`, because only a walk-in may skip triage —
        // `VisitType::maySkipTriage()`.
        $visit = (string) $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient,
            'type'        => 'walk_in',
            'skip_triage' => true,
            'doctor_id'   => $this->doctor->userId,
        ])['visit']['id'];

        // A test may only be ordered from an OPEN consultation.
        $this->hms->visits()->saveConsultation($this->doctor, $visit, [
            'complaints' => 'Fever for three days',
            'close'      => false,
        ]);

        $this->hms->visits()->orderLabTests($this->doctor, $visit, ['lab_test_ids' => [$testId]]);

        foreach ($this->hms->lab()->queue($this->lab) as $row) {
            if ((string) $row['visit_id'] === $visit) {
                $this->hms->lab()->collect($this->lab, (string) $row['id']);

                return (string) $row['id'];
            }
        }

        self::fail('that visit has no lab order on the queue');
    }
}
