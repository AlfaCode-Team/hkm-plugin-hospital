<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\ApprovalRules;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Role;

/** Who may say yes, and whether a yes is still good. */
final class ApprovalRulesTest extends TestCase
{
    public function test_an_admin_may_approve_an_ordinary_action(): void
    {
        self::assertNull(ApprovalRules::refuseDecision(
            ApprovalAction::OpenClosedVisit, [Role::Admin], 'requester', 'admin',
        ));
    }

    public function test_only_the_owner_writes_money_off(): void
    {
        self::assertSame(
            'Only the owner can approve this.',
            ApprovalRules::refuseDecision(ApprovalAction::WriteOffBill, [Role::Admin], 'r', 'a'),
        );

        self::assertNull(ApprovalRules::refuseDecision(
            ApprovalAction::WriteOffBill, [Role::Owner], 'r', 'owner',
        ));
    }

    public function test_the_owner_outranks_everything(): void
    {
        foreach (ApprovalAction::cases() as $action) {
            // A different person asking, so the self-approval rule is not what
            // is being measured here.
            self::assertNull(
                ApprovalRules::refuseDecision($action, [Role::Owner], 'somebody', 'owner'),
                $action->value,
            );
        }
    }

    public function test_a_cashier_cannot_approve_anything(): void
    {
        self::assertSame(
            'Only an administrator can approve this.',
            ApprovalRules::refuseDecision(ApprovalAction::OpenClosedVisit, [Role::Cashier], 'r', 'c'),
        );
    }

    public function test_the_actions_that_exist_for_a_second_pair_of_eyes_cannot_be_self_approved(): void
    {
        // An admin reopening a closed visit to fix a typo is ordinary. An
        // admin writing off their own till shortage is the thing this stops.
        self::assertSame(
            'Somebody else has to approve this one.',
            ApprovalRules::refuseDecision(ApprovalAction::WriteOffBill, [Role::Owner], 'same', 'same'),
        );

        self::assertNull(
            ApprovalRules::refuseDecision(ApprovalAction::OpenClosedVisit, [Role::Admin], 'same', 'same'),
        );
    }

    public function test_seniority_is_checked_before_self_approval(): void
    {
        // So a junior gets "you are not senior enough" rather than a message
        // about second opinions, which they would read as a bug.
        self::assertSame(
            'Only the owner can approve this.',
            ApprovalRules::refuseDecision(ApprovalAction::WriteOffBill, [Role::Admin], 'same', 'same'),
        );
    }

    // ── Using an approval ────────────────────────────────────────────────────

    private function request(array $overrides = []): array
    {
        return $overrides + [
            'status' => 'approved', 'consumed_at' => null, 'expires_at' => '2026-12-01 11:00:00',
        ];
    }

    public function test_an_approved_unexpired_request_may_be_used(): void
    {
        self::assertNull(ApprovalRules::refuseUse($this->request(), '2026-12-01 10:00:00'));
    }

    public function test_a_pending_request_may_not(): void
    {
        self::assertSame(
            'That request has not been approved yet.',
            ApprovalRules::refuseUse($this->request(['status' => 'pending']), '2026-12-01 10:00:00'),
        );
    }

    public function test_a_declined_request_says_so(): void
    {
        self::assertSame(
            'That request was declined.',
            ApprovalRules::refuseUse($this->request(['status' => 'declined']), '2026-12-01 10:00:00'),
        );
    }

    public function test_an_approval_is_one_time(): void
    {
        // An approval reused is an approval for something the approver never
        // saw.
        self::assertSame(
            'That approval has already been used.',
            ApprovalRules::refuseUse($this->request(['consumed_at' => '2026-12-01 10:05:00']), '2026-12-01 10:30:00'),
        );
    }

    public function test_an_expired_approval_is_refused_and_says_to_ask_again(): void
    {
        self::assertSame(
            'That approval has expired. Ask again.',
            ApprovalRules::refuseUse($this->request(), '2026-12-01 11:00:01'),
        );

        // Still good on the boundary.
        self::assertNull(ApprovalRules::refuseUse($this->request(), '2026-12-01 11:00:00'));
    }

    public function test_an_approval_with_no_expiry_never_expires(): void
    {
        self::assertNull(ApprovalRules::refuseUse($this->request(['expires_at' => null]), '2099-01-01 00:00:00'));
    }

    // ── Temporary grants ─────────────────────────────────────────────────────

    private function grant(string $module, string $level, string $expires, ?string $revoked = null): array
    {
        return ['module' => $module, 'level' => $level, 'expires_at' => $expires, 'revoked_at' => $revoked];
    }

    public function test_a_live_grant_is_returned_and_an_expired_one_is_not(): void
    {
        $live = ApprovalRules::liveGrants([
            $this->grant('billing', 'all', '2026-12-01 18:00:00'),
            $this->grant('stock', 'view', '2026-12-01 08:00:00'),
        ], '2026-12-01 12:00:00');

        self::assertSame(['billing' => AccessLevel::All], $live);
    }

    public function test_a_revoked_grant_is_dead_even_before_it_expires(): void
    {
        $live = ApprovalRules::liveGrants([
            $this->grant('billing', 'all', '2026-12-01 18:00:00', revoked: '2026-12-01 10:00:00'),
        ], '2026-12-01 12:00:00');

        self::assertSame([], $live);
    }

    public function test_two_grants_on_one_module_take_the_wider(): void
    {
        $live = ApprovalRules::liveGrants([
            $this->grant('pos', 'view', '2026-12-01 18:00:00'),
            $this->grant('pos', 'all', '2026-12-01 18:00:00'),
        ], '2026-12-01 12:00:00');

        self::assertSame(['pos' => AccessLevel::All], $live);
    }

    public function test_a_grant_only_ever_widens(): void
    {
        // Somebody standing in for a cashier gains the till; they do not lose
        // their own ward.
        self::assertSame(AccessLevel::All, ApprovalRules::widen(AccessLevel::All, AccessLevel::View));
        self::assertSame(AccessLevel::All, ApprovalRules::widen(AccessLevel::View, AccessLevel::All));
        self::assertSame(AccessLevel::Create, ApprovalRules::widen(AccessLevel::None, AccessLevel::Create));
    }

    public function test_a_grant_of_nothing_is_ignored_rather_than_taking_access_away(): void
    {
        self::assertSame([], ApprovalRules::liveGrants([
            $this->grant('billing', '', '2026-12-01 18:00:00'),
        ], '2026-12-01 12:00:00'));
    }

    public function test_a_nonsense_level_is_skipped_not_fatal(): void
    {
        // A grant row that arrived from a sync with a level this version does
        // not know must not take down every request that user makes.
        self::assertSame([], ApprovalRules::liveGrants([
            $this->grant('billing', 'superuser', '2026-12-01 18:00:00'),
        ], '2026-12-01 12:00:00'));
    }
}
