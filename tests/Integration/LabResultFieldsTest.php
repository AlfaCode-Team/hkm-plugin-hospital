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

    public function test_editing_a_test_with_an_empty_field_set_is_refused_not_obeyed(): void
    {
        // THE FOURTH WAY A TEST LOST ITS FIELDS, found after the three above.
        //
        // `update()` replaces result fields wholesale — it voids every existing
        // definition and inserts the ones it was given — because a field is
        // referenced by every result ever entered against it. Given an EMPTY
        // set it did the first half and not the second, leaving a test that
        // `enterResults()` refuses outright and whose picker offers nothing.
        //
        // It was reachable by accident, which is what makes it serious. The
        // console drops a row nobody typed in, so opening "Set result fields"
        // and pressing Save sent `fields: []` — and a test that had reported
        // correctly for months was silently unreportable, with "Lab test
        // updated." on the screen.
        $id = $this->addTest('Full blood count', fields: [
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'unit' => 'g/dL'],
            ['field_name' => 'White cell count', 'result_type' => 'numeric'],
        ]);

        $refused = false;

        try {
            $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, ['fields' => []]);
        } catch (\Throwable $e) {
            $refused = true;
            self::assertMatchesRegularExpression('/at least one result field/i', $e->getMessage());
        }

        self::assertTrue($refused, 'an empty field set wiped the test instead of being refused');

        // AND NOTHING WAS VOIDED ON THE WAY TO THE REFUSAL. A refusal that
        // still emptied the table would be the same bug with better manners.
        $names = array_column(
            $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'],
            'field_name',
        );

        self::assertSame(['Haemoglobin', 'White cell count'], $names);
    }

    public function test_a_catalogue_edit_leaves_an_audit_line(): void
    {
        // Until now only `create()` audited. A catalogue edit changes what the
        // hospital charges and what the laboratory can report, and it left no
        // trace at all — which is why the field wipe was invisible: the audit
        // log had nothing in it, and the only record was `voided_at` on the
        // rows. An owner asking "who changed this price" had no answer either.
        $id = $this->addTest('Malaria slide', fields: [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
        ]);

        $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, ['price' => 9000]);

        $lines = $this->hms->rows(
            'SELECT action, entity_id, details FROM hms_audit_log'
            . " WHERE action = 'catalog.updated' AND entity_id = :id",
            ['id' => $id],
        );

        self::assertCount(1, $lines);
        self::assertStringContainsString('price', (string) $lines[0]['details']);

        // The line records the SHAPE of the change, never the definitions
        // themselves — the rows are the record of what they became.
        $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, ['fields' => [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
            ['field_name' => 'Parasite density', 'result_type' => 'numeric'],
        ]]);

        $after = $this->hms->rows(
            'SELECT details FROM hms_audit_log'
            . " WHERE action = 'catalog.updated' AND entity_id = :id ORDER BY rowid DESC",
            ['id' => $id],
        );

        self::assertStringContainsString('"fields":2', (string) $after[0]['details']);
    }
    // ── Finding and repairing tests damaged BEFORE the guard existed ────────

    public function test_field_loss_finds_a_wiped_test_and_says_what_it_can_put_back(): void
    {
        $id = $this->addTest('Full blood count', fields: [
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'unit' => 'g/dL',
             'normal_min' => 12.0, 'normal_max' => 16.0],
            ['field_name' => 'White cell count', 'result_type' => 'numeric', 'unit' => 'cells/µL'],
        ]);

        // The damage as it was actually done: every field voided, nothing
        // inserted. `update()` refuses this now, so the only way to produce the
        // historical state is to write it directly — which is exactly what a
        // database recovered from before the guard looks like.
        $this->hms->execute(
            'UPDATE hms_lab_test_fields SET is_voided = 1, void_reason = :why, voided_at = :at'
            . ' WHERE lab_test_id = :id AND is_voided = 0',
            ['why' => 'Result fields redefined', 'at' => '2026-12-20 09:15:00', 'id' => $id],
        );

        $loss = $this->hms->catalog()->fieldLoss($this->admin);

        self::assertCount(1, $loss);
        self::assertSame($id, $loss[0]['id']);
        self::assertSame('Full blood count', $loss[0]['name']);
        self::assertTrue($loss[0]['recoverable'], 'the definitions are still on disk');
        self::assertTrue($loss[0]['isActive'], 'it is still orderable, which is what makes it urgent');
        self::assertSame(
            ['Haemoglobin', 'White cell count'],
            array_column($loss[0]['fields'], 'field_name'),
        );
    }

    public function test_a_wiped_test_is_restored_exactly_as_it_was(): void
    {
        $id = $this->addTest('Full blood count', fields: [
            ['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'unit' => 'g/dL',
             'normal_min' => 12.0, 'normal_max' => 16.0],
            ['field_name' => 'White cell count', 'result_type' => 'numeric', 'unit' => 'cells/µL'],
        ]);

        $this->hms->execute(
            'UPDATE hms_lab_test_fields SET is_voided = 1, void_reason = :why, voided_at = :at'
            . ' WHERE lab_test_id = :id AND is_voided = 0',
            ['why' => 'Result fields redefined', 'at' => '2026-12-20 09:15:00', 'id' => $id],
        );

        $this->hms->catalog()->restoreFields($this->admin, $id);

        $fields = $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'];

        self::assertSame(['Haemoglobin', 'White cell count'], array_column($fields, 'field_name'));

        // THE DETAIL, not just the names — a repair that lost the unit or the
        // range would flag a healthy result as abnormal on a printed sheet.
        self::assertSame('g/dL', (string) $fields[0]['unit']);
        self::assertSame(12.0, (float) $fields[0]['normal_min']);
        self::assertSame(16.0, (float) $fields[0]['normal_max']);
        self::assertSame('numeric', (string) $fields[1]['result_type']);

        // The old rows stay voided. Results already reported point at them and
        // snapshot their name, unit and range, so history still reads right.
        self::assertSame(
            2,
            (int) $this->hms->rows(
                'SELECT COUNT(*) AS n FROM hms_lab_test_fields WHERE lab_test_id = :id AND is_voided = 1',
                ['id' => $id],
            )[0]['n'],
        );

        // And it is reportable again, which is the whole point.
        self::assertSame([], $this->hms->catalog()->fieldLoss($this->admin));
    }

    public function test_restoring_a_test_that_already_has_fields_is_refused(): void
    {
        // Replacing a working set with an older generation would be the bug
        // again, in reverse: it would undo a deliberate redefinition.
        $id = $this->addTest('Malaria slide', fields: [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/already has result fields/i');

        $this->hms->catalog()->restoreFields($this->admin, $id);
    }

    public function test_only_the_last_generation_of_voided_fields_comes_back(): void
    {
        // A test legitimately redefined, then wiped. Restoring must return what
        // it had LAST — not everything it has ever had.
        $id = $this->addTest('Urinalysis', fields: [
            ['field_name' => 'Old field', 'result_type' => 'text'],
        ]);

        $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, ['fields' => [
            ['field_name' => 'Protein', 'result_type' => 'text'],
            ['field_name' => 'Glucose', 'result_type' => 'text'],
        ]]);

        // Now the wipe, voiding only what is currently live.
        $this->hms->execute(
            'UPDATE hms_lab_test_fields SET is_voided = 1, void_reason = :why, voided_at = :at'
            . ' WHERE lab_test_id = :id AND is_voided = 0',
            ['why' => 'Result fields redefined', 'at' => '2026-12-21 11:00:00', 'id' => $id],
        );

        $this->hms->catalog()->restoreFields($this->admin, $id);

        $names = array_column(
            $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'],
            'field_name',
        );

        // IN THE ADMINISTRATOR'S OWN ORDER, not alphabetical: `sort_order` is
        // carried through the restore, so a sheet prints its fields the way
        // somebody arranged them rather than the way the alphabet does.
        self::assertSame(['Protein', 'Glucose'], $names, '"Old field" was replaced on purpose and must stay gone');
    }
    public function test_an_edit_that_does_not_mention_fields_leaves_them_alone(): void
    {
        // The other half of the rule, and the reason the guard tests `=== []`
        // rather than "empty": an edit that changes only the PRICE sends no
        // `fields` key at all, resolves to null, and must not be refused.
        $id = $this->addTest('Malaria slide', fields: [
            ['field_name' => 'Parasites seen', 'result_type' => 'boolean'],
        ]);

        $this->hms->catalog()->update($this->admin, CatalogKind::LabTest, $id, ['price' => 12000]);

        $names = array_column(
            $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $id)['fields'],
            'field_name',
        );

        self::assertSame(['Parasites seen'], $names);
    }
    public function test_an_imported_lab_test_reports_what_the_csv_said(): void
    {
        // "Please add Result fields to the Edit form, and let the CSV import
        // carry them." A generic default made an imported test reportable; it
        // did not make it report the right thing, and nobody imports two
        // hundred tests in order to open two hundred forms and say so.
        $csv = "name,price,sample_type,result_fields\n"
             . "Sickling test,8000,blood,Sickling:boolean\n"
             . "Haemogram,25000,blood,Haemoglobin:numeric:g/dL:12:16|Comment:text\n";

        self::assertSame(2, (int) $this->hms->catalog()->import($this->admin, CatalogKind::LabTest, ['csv' => $csv])['imported']);

        $sickling = $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $this->idOf('Sickling test'))['fields'];

        self::assertSame(['Sickling'], array_column($sickling, 'field_name'));
        self::assertSame('boolean', (string) $sickling[0]['result_type']);

        $haemogram = $this->hms->catalog()->show($this->admin, CatalogKind::LabTest, $this->idOf('Haemogram'))['fields'];

        self::assertSame(['Haemoglobin', 'Comment'], array_column($haemogram, 'field_name'));
        self::assertSame('g/dL', (string) $haemogram[0]['unit']);
        self::assertSame(12.0, (float) $haemogram[0]['normal_min']);
        self::assertSame(16.0, (float) $haemogram[0]['normal_max']);

        // And the laboratory can report against it, which is the whole point.
        self::assertSame([], $this->hms->catalog()->fieldLoss($this->admin));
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
