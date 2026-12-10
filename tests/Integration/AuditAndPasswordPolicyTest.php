<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 3.4 asks for two things this covers:
 *
 *   "Audit log of logins, edits, voids, price changes and stock adjustments."
 *   "Admin can reset a password; the user must change it at next login."
 *
 * The audit log is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue}
 * TRANSACTIONAL list, so the owner reads it in the cloud — which means every
 * line of it has to actually get there.
 */
final class AuditAndPasswordPolicyTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_auditpolicy');
        $this->admin = $this->hms->user('batte', [Role::Admin]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_every_audit_line_carries_a_revision_so_it_reaches_the_cloud(): void
    {
        $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD]);

        try {
            $this->hms->auth()->login(['username' => 'batte', 'password' => 'wrong']);
        } catch (\Throwable) {
            // The failed attempt is the point — it must be logged.
        }

        $lines = $this->hms->rows('SELECT action, rev FROM hms_audit_log ORDER BY created_at');

        self::assertNotSame([], $lines, 'nothing was audited at all');

        foreach ($lines as $line) {
            self::assertGreaterThan(
                0,
                (int) $line['rev'],
                sprintf('audit line "%s" has rev 0, so a sync pull (rev > cursor) can never see it', $line['action']),
            );
        }

        // And the whole-truth check: a push from revision zero must contain them.
        $page = $this->hms->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        self::assertCount(
            \count($lines),
            $page['rows']['hms_audit_log'] ?? [],
            'the audit log did not travel with the push',
        );
    }

    public function test_a_user_given_a_temporary_password_must_change_it_before_working(): void
    {
        $created = $this->hms->admin()->createUser($this->admin, [
            'username'  => 'nurse',
            'full_name' => 'Grace Akello',
            'password'  => 'temporary-one',
            'roles'     => [Role::Nurse->value],
        ]);

        self::assertTrue(
            (bool) ($created['must_change_password'] ?? false),
            'createUser did not flag the temporary password',
        );

        $login = $this->hms->auth()->login(['username' => 'nurse', 'password' => 'temporary-one']);

        // The client cannot prompt for a change it is never told about.
        self::assertTrue(
            (bool) ($login['user']['mustChangePassword'] ?? false),
            'the sign-in response does not say the password must change',
        );

        // And the context the rest of the system runs on must carry it, so the
        // gate is enforced server-side and not left to a well-behaved client.
        $context = $this->hms->auth()->resolve($login['token']);

        self::assertNotNull($context);
        self::assertTrue(
            $context->mustChangePassword,
            'the session context does not carry the flag, so nothing can enforce it',
        );
    }
}
