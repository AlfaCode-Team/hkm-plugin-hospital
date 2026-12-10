<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Asking somebody else first, against the real schema.
 *
 * Proved end to end on a real operation — writing a debt off — because an
 * approvals desk that nothing actually consults is a screen, not a control.
 */
final class ApprovalsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $owner;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    private string $serviceId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_approvals', '2026-12-01 09:00:00');

        $this->owner   = $this->hms->owner;
        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        $this->serviceId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 80_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function unpaidBill(): string
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Debtor Patient'])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => [$this->serviceId],
        ]);

        return (string) $this->hms->billing()
            ->forVisit($this->cashier, (string) ($visit['visit']['id'] ?? $visit['id']))['bill']['id'];
    }

    // ── The desk ─────────────────────────────────────────────────────────────

    public function test_anybody_may_ask_and_only_an_administrator_decides(): void
    {
        $request = $this->hms->approvals()->request($this->cashier, [
            'action' => ApprovalAction::OpenClosedVisit->value,
            'reason' => 'The lab result came back after the visit was closed.',
        ]);

        self::assertStringStartsWith('RS-AR', (string) $request['request_no']);
        self::assertSame('pending', (string) $request['status']);

        $this->expectException(SecurityException::class);

        $this->hms->approvals()->decide($this->cashier, (string) $request['id'], ['status' => 'approved']);
    }

    public function test_a_request_with_no_reason_is_refused(): void
    {
        // A request with no reason is one the approver cannot decide, so they
        // will approve it to clear the screen.
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->approvals()->request($this->cashier, [
            'action' => ApprovalAction::OpenClosedVisit->value,
        ]);
    }

    public function test_an_admin_cannot_approve_a_write_off(): void
    {
        $request = $this->hms->approvals()->request($this->cashier, [
            'action' => ApprovalAction::WriteOffBill->value,
            'reason' => 'Patient died; the family cannot pay.',
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Only the owner can approve this.');

        $this->hms->approvals()->decide($this->admin, (string) $request['id'], ['status' => 'approved']);
    }

    public function test_nobody_approves_their_own_write_off(): void
    {
        // The owner asking AND approving defeats the point: the whole purpose
        // is that a second pair of eyes saw it.
        $request = $this->hms->approvals()->request($this->owner, [
            'action' => ApprovalAction::WriteOffBill->value,
            'reason' => 'Bad debt.',
        ]);

        $this->expectExceptionMessage('Somebody else has to approve this one.');

        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);
    }

    public function test_a_refusal_must_say_why(): void
    {
        $request = $this->hms->approvals()->request($this->cashier, [
            'action' => ApprovalAction::OpenClosedVisit->value,
            'reason' => 'Typo in the diagnosis.',
        ]);

        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->approvals()->decide($this->admin, (string) $request['id'], ['status' => 'declined']);
    }

    public function test_staff_see_only_their_own_requests(): void
    {
        $this->hms->approvals()->request($this->cashier, [
            'action' => ApprovalAction::OpenClosedVisit->value, 'reason' => 'Mine',
        ]);

        $other = $this->hms->user('okello', [Role::Triage]);
        $this->hms->approvals()->request($other, [
            'action' => ApprovalAction::OpenClosedVisit->value, 'reason' => 'Theirs',
        ]);

        // The desk lists why colleagues wanted a debt written off, which is
        // not everybody's business.
        self::assertSame(1, $this->hms->approvals()->requests($this->cashier, [])['total']);
        self::assertSame(2, $this->hms->approvals()->requests($this->admin, [])['total']);
    }

    // ── Spending an approval ─────────────────────────────────────────────────

    public function test_a_write_off_without_an_approval_is_refused(): void
    {
        $billId = $this->unpaidBill();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('needs an approval');

        // The BRANCH ADMIN, not the owner: 3.2 gives the owner only `V` on
        // billing, so an owner attempting this is refused by the matrix before
        // the approvals desk is ever reached.
        $this->hms->billing()->writeOff($this->admin, $billId, ['reason' => 'Bad debt.']);
    }

    public function test_an_approved_write_off_clears_the_balance_and_names_who_allowed_it(): void
    {
        $billId = $this->unpaidBill();

        $request = $this->hms->approvals()->request($this->admin, [
            'action'    => ApprovalAction::WriteOffBill->value,
            'entity'    => 'bill',
            'entity_id' => $billId,
            'reason'    => 'Patient died; the family cannot pay.',
        ]);

        $this->hms->approvals()->decide($this->owner, (string) $request['id'], [
            'status' => 'approved',
            'notes'  => 'Agreed. Record as a bad debt.',
        ]);

        $result = $this->hms->billing()->writeOff($this->admin, $billId, [
            'reason' => 'Bad debt, approved by the owner.',
        ]);

        self::assertSame(80_000, $result['writtenOff']);
        self::assertSame(0, (int) $result['bill']['balance']);
        self::assertSame('cleared', (string) $result['bill']['status']);

        // Recorded as its own method, so no drawer is asked to account for
        // money nobody handed over.
        $payments = $this->hms->rows(
            'SELECT method, amount, shift_id FROM hms_payments WHERE bill_id = :b', ['b' => $billId],
        );
        self::assertSame('write_off', (string) $payments[0]['method']);
        self::assertNull($payments[0]['shift_id']);

        // The audit line names WHO ALLOWED IT, not only who typed it.
        $audit = $this->hms->rows(
            "SELECT details FROM hms_audit_log WHERE action = 'bill.written_off'",
        );
        self::assertStringContainsString('Owner Test', (string) $audit[0]['details']);
    }

    public function test_an_approval_can_only_be_spent_once(): void
    {
        $first  = $this->unpaidBill();
        $second = $this->unpaidBill();

        // Approved for the FIRST bill.
        $request = $this->hms->approvals()->request($this->admin, [
            'action' => ApprovalAction::WriteOffBill->value, 'entity_id' => $first, 'reason' => 'Bad debt.',
        ]);
        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);

        $this->hms->billing()->writeOff($this->admin, $first, ['reason' => 'Approved bad debt.']);

        // The second bill was never approved, and the spent token must not
        // stretch to cover it.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('needs an approval');

        $this->hms->billing()->writeOff($this->admin, $second, ['reason' => 'Also bad.']);
    }

    public function test_one_clerks_approval_cannot_be_picked_up_by_another(): void
    {
        $billId = $this->unpaidBill();

        $request = $this->hms->approvals()->request($this->admin, [
            'action' => ApprovalAction::WriteOffBill->value, 'entity_id' => $billId, 'reason' => 'Bad debt.',
        ]);
        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);

        // A second administrator, with exactly the same rights — and still
        // not this approval, because it belongs to the person who asked.
        $other = $this->hms->user('nalwoga', [Role::Admin]);

        $this->expectExceptionMessage('needs an approval');

        $this->hms->billing()->writeOff($other, $billId, ['reason' => 'Using somebody else\'s approval.']);
    }

    public function test_an_expired_approval_tells_the_clerk_to_ask_again(): void
    {
        $billId = $this->unpaidBill();

        $request = $this->hms->approvals()->request($this->admin, [
            'action' => ApprovalAction::WriteOffBill->value, 'entity_id' => $billId, 'reason' => 'Bad debt.',
        ]);
        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);

        // An approval is permission to act NOW, in front of the person who
        // gave it. Two hours later it is not.
        $this->hms->clock->setTo('2026-12-01 12:00:00');

        $this->expectExceptionMessage('That approval has expired. Ask again.');

        $this->hms->billing()->writeOff($this->admin, $billId, ['reason' => 'Late.']);
    }

    public function test_a_declined_request_cannot_be_spent(): void
    {
        $billId = $this->unpaidBill();

        $request = $this->hms->approvals()->request($this->admin, [
            'action' => ApprovalAction::WriteOffBill->value, 'entity_id' => $billId, 'reason' => 'Bad debt.',
        ]);
        $this->hms->approvals()->decide($this->owner, (string) $request['id'], [
            'status' => 'declined', 'notes' => 'Chase the family first.',
        ]);

        $this->expectExceptionMessage('needs an approval');

        $this->hms->billing()->writeOff($this->admin, $billId, ['reason' => 'Declined anyway.']);
    }

    public function test_holds_answers_without_spending_the_approval(): void
    {
        $billId = $this->unpaidBill();

        self::assertFalse($this->hms->approvals()->holds($this->admin, ApprovalAction::WriteOffBill, $billId));

        $request = $this->hms->approvals()->request($this->admin, [
            'action' => ApprovalAction::WriteOffBill->value, 'entity_id' => $billId, 'reason' => 'Bad debt.',
        ]);
        $this->hms->approvals()->decide($this->owner, (string) $request['id'], ['status' => 'approved']);

        // Asked twice, and still spendable afterwards — this is for a screen
        // deciding whether to show a button.
        self::assertTrue($this->hms->approvals()->holds($this->admin, ApprovalAction::WriteOffBill, $billId));
        self::assertTrue($this->hms->approvals()->holds($this->admin, ApprovalAction::WriteOffBill, $billId));

        $this->hms->billing()->writeOff($this->admin, $billId, ['reason' => 'Approved.']);

        self::assertFalse($this->hms->approvals()->holds($this->admin, ApprovalAction::WriteOffBill, $billId));
    }

    public function test_a_settled_bill_has_nothing_to_write_off(): void
    {
        $billId  = $this->unpaidBill();
        // The shift has to be ON THE CONTEXT: 3.3 ties every payment to the
        // cash session that took it, and opening one is not the same as
        // standing at it.
        $cashier = $this->cashier->withShift(
            (string) $this->hms->shifts()->open($this->cashier, ['opening_float' => 0])['id'],
        );
        $this->hms->billing()->pay($cashier, $billId, ['amount' => 80_000, 'tendered' => 80_000]);

        $this->expectExceptionMessage('nothing outstanding');

        $this->hms->billing()->writeOff($this->admin, $billId, ['reason' => 'Already paid.']);
    }

    // ── Temporary access ─────────────────────────────────────────────────────

    public function test_a_grant_widens_the_matrix_and_expires_by_itself(): void
    {
        $nurse = $this->hms->user('achieng', [Role::Nurse]);

        // A nurse has no access to the till at all.
        self::assertFalse($nurse->can('billing', AccessLevel::Create));

        $grant = $this->hms->approvals()->grantAccess($this->admin, [
            'user_id' => $nurse->userId,
            'module'  => 'billing',
            'level'   => 'create',
            'hours'   => 2,
            'reason'  => 'Covering the cashier over lunch.',
        ]);

        self::assertSame('billing', (string) $grant['module']);
        self::assertSame('2026-12-01 11:00:00', (string) $grant['expires_at']);

        // The grant is loaded at the door, so this is what the nurse's context
        // looks like on their next request.
        $withGrant = $nurse->withGrants(['billing' => AccessLevel::Create]);

        self::assertTrue($withGrant->can('billing', AccessLevel::Create));
        // It WIDENS and never narrows: the ward is still theirs.
        self::assertTrue($withGrant->can('vitals', AccessLevel::All));
        // And it does not make them an administrator.
        self::assertFalse($withGrant->can('billing', AccessLevel::All));

        // The client is told, so the till appears in their menu rather than
        // being discovered as a 403.
        self::assertSame(['billing' => 'create'], $withGrant->toArray()['temporaryAccess']);
        self::assertArrayHasKey('billing', $withGrant->toArray()['permissions']);
    }

    public function test_nobody_grants_themselves_access(): void
    {
        $this->expectExceptionMessage('Somebody else has to grant you access.');

        $this->hms->approvals()->grantAccess($this->admin, [
            'user_id' => $this->admin->userId, 'module' => 'billing', 'reason' => 'Covering myself.',
        ]);
    }

    public function test_a_grant_is_bounded_to_a_day_at_most(): void
    {
        $nurse = $this->hms->user('achieng', [Role::Nurse]);

        // A "temporary" grant measured in days is a permanent one nobody
        // remembers issuing.
        $this->expectExceptionMessage('cannot be above 24');

        $this->hms->approvals()->grantAccess($this->admin, [
            'user_id' => $nurse->userId, 'module' => 'billing', 'hours' => 720,
            'reason'  => 'Long-term cover.',
        ]);
    }

    public function test_an_unknown_module_is_refused_with_the_list(): void
    {
        $nurse = $this->hms->user('achieng', [Role::Nurse]);

        $this->expectExceptionMessageMatches('/Expected one of: patients, visits/');

        $this->hms->approvals()->grantAccess($this->admin, [
            'user_id' => $nurse->userId, 'module' => 'everything', 'reason' => 'All of it.',
        ]);
    }

    public function test_a_withdrawn_grant_stops_counting_immediately(): void
    {
        $nurse = $this->hms->user('achieng', [Role::Nurse]);

        $grant = $this->hms->approvals()->grantAccess($this->admin, [
            'user_id' => $nurse->userId, 'module' => 'billing', 'hours' => 8,
            'reason'  => 'Covering the cashier.',
        ]);

        $this->hms->approvals()->revokeAccess($this->admin, (string) $grant['id'], [
            'reason' => 'Cashier came back early.',
        ]);

        $live = $this->hms->approvals()->grants($this->admin, ['live_only' => true]);
        self::assertSame(0, $live['total']);
    }
}
