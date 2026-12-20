<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Private records, and merging two of them.
 *
 * Both are approval-gated, and both are the kind of thing somebody is asked
 * about afterwards: who opened the staff records, and who merged whose
 * history into whose.
 */
final class PrivacyAndMergeTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $owner;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    private string $serviceId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_privacy', '2026-12-01 09:00:00');

        $this->owner   = $this->hms->owner;
        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        $this->serviceId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 40_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function patient(string $name): string
    {
        return (string) $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient']['id'];
    }

    /** @return string the id of an approved, unspent approval's subject */
    private function approve(ApprovalAction $action, HospitalContext $asker, ?string $entityId): void
    {
        $request = $this->hms->approvals()->request($asker, [
            'action'    => $action->value,
            'entity_id' => $entityId,
            'reason'    => 'Needed for this test, and recorded as such.',
        ]);

        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);
    }

    // ── Privacy ──────────────────────────────────────────────────────────────

    public function test_a_private_record_disappears_from_the_general_search(): void
    {
        $ordinary = $this->patient('Ordinary Patient');
        $vip      = $this->patient('Senior Minister');

        self::assertSame(2, $this->hms->patients()->search($this->cashier, ['q' => ''])['total']);

        $this->hms->patients()->setPrivate($this->admin, $vip, [
            'private' => true,
            'reason'  => 'Public figure; record restricted at their request.',
        ]);

        // THE ONLY WAY "PRIVATE" MEANS ANYTHING. A list that shows them to
        // whoever types three letters of a surname is not private.
        $results = $this->hms->patients()->search($this->cashier, ['q' => '']);
        self::assertSame(1, $results['total']);
        self::assertSame($ordinary, (string) $results['data'][0]['id']);

        self::assertSame(0, $this->hms->patients()->search($this->cashier, ['q' => 'Minister'])['total']);
    }

    public function test_unmarking_puts_the_record_back(): void
    {
        $vip = $this->patient('Senior Minister');

        $this->hms->patients()->setPrivate($this->admin, $vip, ['private' => true, 'reason' => 'Restricted.']);
        $this->hms->patients()->setPrivate($this->admin, $vip, ['private' => false, 'reason' => 'No longer needed.']);

        self::assertSame(1, $this->hms->patients()->search($this->cashier, ['q' => 'Minister'])['total']);
    }

    public function test_the_private_list_needs_an_approval(): void
    {
        $this->patient('Senior Minister');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('needs an approval');

        $this->hms->patients()->privatePatients($this->admin, []);
    }

    public function test_an_approved_private_list_opens_once(): void
    {
        $vip = $this->patient('Senior Minister');
        $this->hms->patients()->setPrivate($this->admin, $vip, ['private' => true, 'reason' => 'Restricted.']);

        $this->approve(ApprovalAction::ViewPrivatePatient, $this->admin, null);

        $list = $this->hms->patients()->privatePatients($this->admin, []);
        self::assertSame(1, $list['total']);
        self::assertSame('Senior Minister', (string) $list['data'][0]['full_name']);

        // ONE-TIME. Opening the list is an event somebody can be asked about,
        // and a token that could be reused would make "who looked, and when"
        // unanswerable.
        $this->expectExceptionMessage('needs an approval');
        $this->hms->patients()->privatePatients($this->admin, []);
    }

    public function test_marking_a_record_private_is_logged_with_a_reason(): void
    {
        $vip = $this->patient('Senior Minister');

        $this->hms->patients()->setPrivate($this->admin, $vip, [
            'private' => true, 'reason' => 'Public figure; restricted at their request.',
        ]);

        $audit = $this->hms->rows("SELECT details FROM hms_audit_log WHERE action = 'patient.made_private'");

        self::assertCount(1, $audit);
        self::assertStringContainsString('restricted at their request', (string) $audit[0]['details']);
    }

    public function test_marking_a_record_private_must_say_why(): void
    {
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->patients()->setPrivate($this->admin, $this->patient('Somebody'), ['private' => true]);
    }

    // ── Merging ──────────────────────────────────────────────────────────────

    /** @return array{keep: string, dupe: string, visit: string} */
    private function duplicatePair(): array
    {
        $keep = $this->patient('Moses Okello');
        $dupe = $this->patient('Moses Okelo');

        // The duplicate has the history: a visit, with a bill.
        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $dupe, 'type' => 'opd', 'service_ids' => [$this->serviceId],
        ]);

        return ['keep' => $keep, 'dupe' => $dupe, 'visit' => (string) ($visit['visit']['id'] ?? $visit['id'])];
    }

    public function test_merging_needs_an_owners_approval(): void
    {
        $pair = $this->duplicatePair();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('needs an approval');

        $this->hms->patients()->merge($this->admin, $pair['keep'], [
            'merge_id' => $pair['dupe'], 'reason' => 'Same person, registered twice.',
        ]);
    }

    public function test_a_merge_moves_the_history_and_voids_the_duplicate(): void
    {
        $pair = $this->duplicatePair();
        $this->approve(ApprovalAction::MergePatients, $this->admin, $pair['dupe']);

        $merged = $this->hms->patients()->merge($this->admin, $pair['keep'], [
            'merge_id' => $pair['dupe'],
            'reason'   => 'Same person; the second registration was a spelling mistake.',
        ]);

        self::assertGreaterThan(0, array_sum($merged['merged']));

        // The visit now belongs to the kept record.
        $visit = $this->hms->rows('SELECT patient_id FROM hms_visits WHERE id = :v', ['v' => $pair['visit']])[0];
        self::assertSame($pair['keep'], (string) $visit['patient_id']);

        // VOIDED, not deleted, and it points at where its history went — so a
        // receipt printed last year under the old number still leads
        // somewhere.
        $dupe = $this->hms->rows(
            'SELECT is_voided, merged_into_id FROM hms_patients WHERE id = :p', ['p' => $pair['dupe']],
        )[0];
        self::assertSame($pair['keep'], (string) $dupe['merged_into_id']);
        self::assertNotEquals('0', (string) $dupe['is_voided']);

        // And the duplicate is out of the search.
        self::assertSame(1, $this->hms->patients()->search($this->cashier, ['q' => 'Okel'])['total']);
    }

    public function test_the_audit_line_names_both_numbers_and_who_allowed_it(): void
    {
        $pair = $this->duplicatePair();
        $this->approve(ApprovalAction::MergePatients, $this->admin, $pair['dupe']);

        $this->hms->patients()->merge($this->admin, $pair['keep'], [
            'merge_id' => $pair['dupe'], 'reason' => 'Spelling mistake on the second registration.',
        ]);

        $details = (string) $this->hms->rows(
            "SELECT details FROM hms_audit_log WHERE action = 'patient.merged'",
        )[0]['details'];

        self::assertStringContainsString('merged_patient_no', $details);
        self::assertStringContainsString('kept_patient_no', $details);
        self::assertStringContainsString('Owner Test', $details, 'the line must name who allowed it');
    }

    public function test_a_record_cannot_be_merged_into_itself(): void
    {
        $keep = $this->patient('Only Patient');

        $this->expectExceptionMessage('cannot be merged into itself');

        $this->hms->patients()->merge($this->admin, $keep, ['merge_id' => $keep, 'reason' => 'Oops.']);
    }

    public function test_a_record_cannot_be_merged_twice(): void
    {
        $pair = $this->duplicatePair();
        $this->approve(ApprovalAction::MergePatients, $this->admin, $pair['dupe']);
        $this->hms->patients()->merge($this->admin, $pair['keep'], [
            'merge_id' => $pair['dupe'], 'reason' => 'Spelling mistake.',
        ]);

        $third = $this->patient('Third Record');
        $this->approve(ApprovalAction::MergePatients, $this->admin, $pair['dupe']);

        // And it says WHERE the history went, which is what the pointer
        // on the voided row is for.
        $this->expectExceptionMessage('was already merged into');

        $this->hms->patients()->merge($this->admin, $third, [
            'merge_id' => $pair['dupe'], 'reason' => 'Again.',
        ]);
    }

    public function test_a_merge_must_say_why(): void
    {
        $pair = $this->duplicatePair();

        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->patients()->merge($this->admin, $pair['keep'], ['merge_id' => $pair['dupe']]);
    }

    // ── "Add means create but not undo" ──────────────────────────────────────
    //
    // The December change request asked for every role to be read back against
    // the matrix so that none of them can do more than its letter allows. On
    // `patients` the front desk was 'A', which is everything: it could merge
    // two records and decide who may see a person. It is 'C' now, and these
    // four tests are the line between the two halves of that row.

    public function test_the_desk_registers_and_corrects(): void
    {
        $id = $this->patient('Desk Registered');

        $corrected = $this->hms->patients()->update($this->cashier, $id, ['phone' => '0772000111']);

        self::assertSame('0772000111', (string) $corrected['phone']);
    }

    public function test_the_desk_may_not_merge_two_records(): void
    {
        $pair = $this->duplicatePair();
        $this->approve(ApprovalAction::MergePatients, $this->cashier, $pair['dupe']);

        // Even WITH the approval: the approval answers "may this merge happen",
        // the matrix answers "may this person be the one to do it".
        $this->expectExceptionMessageMatches('/does not allow this \(patients\)/');

        $this->hms->patients()->merge($this->cashier, $pair['keep'], [
            'merge_id' => $pair['dupe'], 'reason' => 'Same person, typed twice.',
        ]);
    }

    public function test_the_desk_may_not_decide_who_is_private(): void
    {
        $id = $this->patient('Senior Official');

        $this->expectExceptionMessageMatches('/does not allow this \(patients\)/');

        $this->hms->patients()->setPrivate($this->cashier, $id, [
            'private' => true, 'reason' => 'Asked for it at the desk.',
        ]);
    }

    public function test_the_desk_may_not_take_an_allergy_off_a_record(): void
    {
        $id = $this->patient('Allergic Patient');

        $allergy = $this->hms->clinical()->recordAllergy($this->admin, $id, [
            'substance' => 'Penicillin', 'severity' => 'severe',
        ]);

        $this->expectExceptionMessageMatches('/does not allow this \(patients\)/');

        $this->hms->clinical()->removeAllergy($this->cashier, (string) $allergy['id'], [
            'reason' => 'Patient says it was a mistake.',
        ]);
    }

    public function test_the_records_office_still_holds_the_undo(): void
    {
        $records = $this->hms->user('kiggundu', [Role::Records]);
        $pair    = $this->duplicatePair();

        $this->approve(ApprovalAction::MergePatients, $records, $pair['dupe']);

        $merged = $this->hms->patients()->merge($records, $pair['keep'], [
            'merge_id' => $pair['dupe'], 'reason' => 'One person, two files.',
        ]);

        self::assertGreaterThan(0, array_sum($merged['merged']));

        $dupe = $this->hms->rows(
            'SELECT merged_into_id FROM hms_patients WHERE id = :p', ['p' => $pair['dupe']],
        )[0];

        self::assertSame($pair['keep'], (string) $dupe['merged_into_id']);
    }
}
