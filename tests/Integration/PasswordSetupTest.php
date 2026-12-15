<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts\PasswordSetupContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * One-time password links — the second way an account gets a password.
 *
 * The first way (an administrator types one, the account is flagged
 * `must_change_password`, and it is handed over in person) is covered by
 * {@see AuditAndPasswordPolicyTest} and is unchanged. This covers the way that
 * does not require the two people to be in the same room.
 *
 * What these tests are actually defending:
 *
 *   · the raw token is NEVER in the database, so a dump is not a set of keys;
 *   · a link works once, even when two requests race for it;
 *   · issuing a new link kills the old one;
 *   · an expired link is refused;
 *   · a bad address or username is indistinguishable from a good one that has
 *     no mailbox — because telling them apart enumerates a hospital's staff;
 *   · the password that comes out of this actually signs in afterwards.
 */
final class PasswordSetupTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_passwordsetup');
        $this->admin = $this->hms->user('batte', [Role::Admin]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function links(): PasswordSetupContract
    {
        return $this->hms->resolve(PasswordSetupContract::class);
    }

    /** The staff account every test here works against. */
    private function staff(string $email = 'amina@clinic.test'): string
    {
        $user = $this->hms->admin()->createUser($this->admin, [
            'username'  => 'amina',
            'full_name' => 'Amina Hassan',
            'email'     => $email,
            'roles'     => Role::Nurse->value,
            'password'  => 'handover-one',
        ]);

        return (string) $user['id'];
    }

    // ───────────────────────────────────────────────────── the happy path ──

    public function test_a_link_sets_a_password_that_then_signs_in(): void
    {
        $userId = $this->staff();

        $issued = $this->links()->issue($userId, PasswordSetupContract::PURPOSE_SETUP);

        self::assertNotSame('', $issued['token']);
        self::assertSame($userId, $issued['user_id']);

        // The form can read who it is for without spending the link.
        $seen = $this->links()->inspect($issued['token']);
        self::assertNotNull($seen);
        self::assertSame('amina', $seen['username']);
        self::assertSame(PasswordSetupContract::PURPOSE_SETUP, $seen['purpose']);

        $this->links()->complete($issued['token'], 'a-password-she-chose');

        // The whole point: it is now a working credential.
        $session = $this->hms->auth()->login([
            'username' => 'amina',
            'password' => 'a-password-she-chose',
        ]);

        self::assertArrayHasKey('token', $session);

        // And she is NOT sent to the change-password screen — she just chose it.
        $row = $this->hms->rows('SELECT must_change_password FROM hms_users WHERE id = :id', ['id' => $userId]);
        self::assertSame(0, (int) $row[0]['must_change_password']);
    }

    public function test_the_handover_password_stops_working_once_a_link_is_used(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        $this->links()->complete($issued['token'], 'a-password-she-chose');

        $this->expectException(\Throwable::class);
        $this->hms->auth()->login(['username' => 'amina', 'password' => 'handover-one']);
    }

    // ─────────────────────────────────────────────────────────── the token ──

    public function test_the_raw_token_is_never_stored(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        $rows = $this->hms->rows('SELECT token_hash FROM hms_password_resets');

        self::assertCount(1, $rows);
        self::assertNotSame($issued['token'], $rows[0]['token_hash']);
        self::assertSame(hash('sha256', $issued['token']), $rows[0]['token_hash']);

        // 64 hex characters of SHA-256, and nothing in the row that is the
        // token itself in any encoding.
        self::assertSame(64, strlen((string) $rows[0]['token_hash']));
    }

    public function test_a_link_can_only_be_spent_once(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        $this->links()->complete($issued['token'], 'first-choice-here');

        $this->expectException(\DomainException::class);
        $this->links()->complete($issued['token'], 'second-choice-here');
    }

    public function test_issuing_a_new_link_retires_the_old_one(): void
    {
        $userId = $this->staff();

        $first  = $this->links()->issue($userId);
        $second = $this->links()->issue($userId);

        self::assertNull(
            $this->links()->inspect($first['token']),
            'the superseded link still works — a forwarded mail would still let somebody in',
        );
        self::assertNotNull($this->links()->inspect($second['token']));
    }

    public function test_an_expired_link_is_refused(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        // Reach past the service and age the row, which is the one thing a
        // fixed clock cannot do from the outside.
        $this->hms->execute(
            'UPDATE hms_password_resets SET expires_at = :past',
            ['past' => '2020-01-01 00:00:00'],
        );

        self::assertNull($this->links()->inspect($issued['token']));

        $this->expectException(\DomainException::class);
        $this->links()->complete($issued['token'], 'too-late-for-this');
    }

    public function test_an_unknown_token_is_refused_rather_than_ignored(): void
    {
        $this->staff();

        self::assertNull($this->links()->inspect(bin2hex(random_bytes(32))));
    }

    // ──────────────────────────────────────────────── the "I forgot" path ──

    public function test_a_request_by_email_finds_the_account(): void
    {
        $userId = $this->staff('amina@clinic.test');

        $asked = $this->links()->request('amina@clinic.test');

        self::assertNotNull($asked);
        self::assertSame($userId, $asked['user_id']);
        self::assertSame('amina@clinic.test', $asked['email']);
    }

    public function test_a_request_by_username_finds_the_account(): void
    {
        $userId = $this->staff();

        $asked = $this->links()->request('amina');

        self::assertNotNull($asked);
        self::assertSame($userId, $asked['user_id']);
    }

    public function test_an_address_is_matched_whatever_case_it_is_typed_in(): void
    {
        $this->staff('amina@clinic.test');

        self::assertNotNull($this->links()->request('Amina@Clinic.TEST'));
    }

    public function test_an_unknown_identifier_answers_exactly_like_a_known_one_with_no_mailbox(): void
    {
        // Known account, no address on it.
        $this->hms->admin()->createUser($this->admin, [
            'username'  => 'silent',
            'full_name' => 'No Mailbox',
            'roles'     => Role::Nurse->value,
            'password'  => 'handover-two',
        ]);

        // Both are null. A caller cannot tell "no such user" from "no address",
        // which is what stops the sign-in page enumerating the staff list.
        self::assertNull($this->links()->request('nobody-at-all'));
        self::assertNull($this->links()->request('silent'));
    }

    public function test_an_account_cannot_ask_for_links_without_limit(): void
    {
        $this->staff();

        $granted = 0;

        for ($i = 0; $i < 12; ++$i) {
            if ($this->links()->request('amina@clinic.test') !== null) {
                ++$granted;
            }
        }

        self::assertLessThanOrEqual(
            5,
            $granted,
            'the per-account hourly cap did not hold, so one address can be mailed without limit',
        );
    }

    // ────────────────────────────────────────────────────────── refusals ──

    public function test_a_short_password_is_refused_without_spending_the_link(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        try {
            $this->links()->complete($issued['token'], 'short');
            self::fail('a five-character password was accepted');
        } catch (ValidationException) {
            // Expected.
        }

        // And the link survived the typo, so she does not need a second email.
        self::assertNotNull(
            $this->links()->inspect($issued['token']),
            'a rejected password burnt the link, so every typo costs a new email',
        );
    }

    public function test_a_deactivated_account_cannot_be_let_back_in_with_an_old_link(): void
    {
        $userId = $this->staff();
        $issued = $this->links()->issue($userId);

        $this->hms->admin()->updateUser($this->admin, $userId, ['is_active' => false]);

        self::assertNull(
            $this->links()->inspect($issued['token']),
            'a link issued before the account was deactivated still opens it',
        );
    }

    public function test_two_accounts_cannot_share_one_address(): void
    {
        $this->staff('shared@clinic.test');

        $this->expectException(ValidationException::class);

        $this->hms->admin()->createUser($this->admin, [
            'username'  => 'second',
            'full_name' => 'Second Person',
            'email'     => 'shared@clinic.test',
            'roles'     => Role::Nurse->value,
            'password'  => 'handover-three',
        ]);
    }

    public function test_a_rubbish_address_is_refused_when_the_account_is_created(): void
    {
        $this->expectException(ValidationException::class);

        $this->hms->admin()->createUser($this->admin, [
            'username'  => 'third',
            'full_name' => 'Third Person',
            'email'     => 'not-an-address',
            'roles'     => Role::Nurse->value,
            'password'  => 'handover-four',
        ]);
    }

    // ───────────────────────────────────────────────────────────── sync ──

    public function test_password_links_never_leave_the_cloud(): void
    {
        $userId = $this->staff();
        $this->links()->issue($userId);

        self::assertNotContains(
            'hms_password_resets',
            \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue::all(),
            'a live password link is being shipped to every branch server',
        );
    }
}
