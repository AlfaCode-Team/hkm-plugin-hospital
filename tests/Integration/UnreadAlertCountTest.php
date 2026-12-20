<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * THE CHIP BESIDE ALERTS.
 *
 * "Show an unread count beside Alerts, updating in real time and clearing once
 * read."
 *
 * ── WHY A COUNT AND NOT `count(notifications())` ──────────────────────────
 * `unreadFor()` stops at fifty rows. A console asking "how many" by counting
 * what that returns reports fifty for a desk with more than fifty waiting, and
 * reports it as though it were the answer — the one failure here that no
 * eyeball on a demo tenant would ever see, because a demo tenant never has
 * fifty of anything. So the last test crosses that boundary deliberately.
 *
 * It also reads every column of every row to arrive at one integer, on every
 * page render of every open tab, which is the other reason this is a COUNT.
 */
final class UnreadAlertCountTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $manager;
    private HospitalContext $nurse;

    protected function setUp(): void
    {
        $this->hms     = HospitalHarness::start('hms_unread_alerts');
        $this->manager = $this->hms->user('batte', [Role::Admin]);
        $this->nurse   = $this->hms->user('apio', [Role::Nurse]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_it_counts_only_what_is_addressed_to_this_person(): void
    {
        $this->assertSame(0, $this->hms->admin()->unreadNotificationCount($this->manager));

        // Addressed to a role the manager does not hold.
        $this->raise(3, role: 'nurse');

        $this->assertSame(3, $this->hms->admin()->unreadNotificationCount($this->nurse));
        $this->assertSame(0, $this->hms->admin()->unreadNotificationCount($this->manager));

        $this->raise(2, userId: $this->manager->userId);

        $this->assertSame(2, $this->hms->admin()->unreadNotificationCount($this->manager));
    }

    public function test_reading_one_clears_it_from_the_count(): void
    {
        $this->raise(2, userId: $this->manager->userId);

        $unread = $this->hms->admin()->notifications($this->manager);
        $this->assertCount(2, $unread);

        $this->hms->admin()->markNotificationRead($this->manager, (string) $unread[0]['id']);

        $this->assertSame(1, $this->hms->admin()->unreadNotificationCount($this->manager));
    }

    public function test_the_count_runs_past_the_row_limit(): void
    {
        $this->raise(57, userId: $this->manager->userId);

        // What the rows say, and what is actually waiting.
        $this->assertCount(50, $this->hms->admin()->notifications($this->manager));
        $this->assertSame(57, $this->hms->admin()->unreadNotificationCount($this->manager));
    }

    public function test_a_voided_notice_is_not_waiting(): void
    {
        $this->raise(4, userId: $this->manager->userId);

        $this->hms->execute(
            'UPDATE hms_notifications SET is_voided = :yes WHERE audience_user_id = :me',
            ['yes' => 1, 'me' => $this->manager->userId],
        );

        $this->assertSame(0, $this->hms->admin()->unreadNotificationCount($this->manager));
    }

    private int $raised = 0;

    private function raise(int $many, ?string $role = null, ?string $userId = null): void
    {
        for ($i = 0; $i < $many; $i++) {
            // Unique ACROSS calls, not within one: two `raise()` calls in the
            // same test both start at zero, and the second collided on the
            // primary key the first time this ran.
            $n = ++$this->raised;
            $this->hms->execute(
                'INSERT INTO hms_notifications'
                . ' (id, audience_role, audience_user_id, kind, title, body, branch_id, rev,'
                . '  is_voided, created_at, updated_at)'
                . ' VALUES (:id, :role, :user, :kind, :title, :body, :branch, :rev,'
                . '  :voided, :created, :updated)',
                [
                    'id'      => sprintf('%08x-0000-4000-8000-%012x', $n, $n),
                    'role'    => $role,
                    'user'    => $userId,
                    'kind'    => 'info',
                    'title'   => 'Notice ' . $n,
                    'body'    => 'Something happened.',
                    'branch'  => $this->hms->branchId,
                    'rev'     => 1,
                    'voided'  => 0,
                    'created' => '2026-12-20 09:0' . ($n % 10) . ':00',
                    'updated' => '2026-12-20 09:0' . ($n % 10) . ':00',
                ],
            );
        }
    }
}
