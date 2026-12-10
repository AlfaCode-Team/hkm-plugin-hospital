<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * What the cloud owns, and therefore what a branch may neither read nor write.
 *
 * Three separate leaks, all of the same shape: data the cloud is the sole
 * author of, travelling somewhere it is not needed, where the only thing
 * stopping it being misused is that nobody has tried.
 */
final class OwnerOwnedDataTest extends TestCase
{
    private HospitalHarness $hms;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_ownerowned');
    }

    protected function tearDown(): void
    {
        unset($_ENV['HMS_SYNC_ROLE'], $_SERVER['HMS_SYNC_ROLE']);
        $this->hms->stop();
    }

    /**
     * A branch row never carries the digest of that branch's sync key.
     *
     * Every read of a branch fans out to somewhere a person can see: the
     * Branches screen, the sign-in response, `GET /auth/me`. The digest is not
     * the key, so holding one does not let anybody sync — but it is an offline
     * guessing target handed to every receptionist who logs in, and useful to
     * none of them.
     */
    public function test_a_branch_row_never_carries_the_sync_key_digest(): void
    {
        $hms   = $this->hms;
        $owner = $hms->user('mwanga', [Role::Owner]);

        $branches = $hms->admin()->branches($owner);
        self::assertNotSame([], $branches);

        foreach ($branches as $branch) {
            self::assertArrayNotHasKey('sync_key_hash', $branch);
            self::assertFalse($branch['has_sync_key'], 'no key has been issued yet');
        }

        $id       = (string) $branches[0]['id'];
        $issued   = $hms->admin()->issueBranchSyncKey($owner, $id);

        // The key itself comes back ONCE, from the call that minted it.
        self::assertSame(64, \strlen((string) $issued['key']));
        self::assertArrayNotHasKey('sync_key_hash', $issued['branch']);
        self::assertTrue($issued['branch']['has_sync_key']);

        // The digest IS in the database — it has to be, to authenticate a
        // branch — and still does not come back out.
        $stored = $hms->rows('SELECT sync_key_hash FROM hms_branches WHERE id = :id', ['id' => $id]);
        self::assertNotNull($stored[0]['sync_key_hash']);

        self::assertArrayNotHasKey('sync_key_hash', $hms->admin()->branches($owner)[0]);
        self::assertSame(
            'RS',
            $hms->sync()->machineContextForKey((string) $issued['key'])?->branchCode,
            'the key still authenticates — nothing that needs the digest reads it from a row',
        );
    }

    /**
     * A branch cannot overwrite a staff password hash by pushing one up.
     *
     * This is the failure the guard exists for, and it is not hypothetical: a
     * branch replica deliberately holds `hms_users` with the hash blanked,
     * because it never authenticates anybody locally. That makes its copy of
     * the row untrue, and a shared-table collision from a branch is settled on
     * `updated_at` — so a redacted row with a newer stamp WINS and replaces
     * every real bcrypt hash with an empty string. Every member of staff is
     * then locked out of the entire system, by a node that was syncing exactly
     * as designed.
     */
    public function test_a_branch_cannot_blank_a_password_hash_by_pushing_it(): void
    {
        $_ENV['HMS_SYNC_ROLE'] = 'cloud';

        $hms   = $this->hms;
        $owner = $hms->user('mwanga', [Role::Owner]);

        $before = $hms->rows("SELECT id, username, password_hash, updated_at FROM hms_users WHERE username = 'mwanga'")[0];
        self::assertStringStartsWith('$2y$', (string) $before['password_hash']);

        $result = $hms->sync()->receive($owner, ['rows' => ['hms_users' => [[
            'id'            => (string) $before['id'],
            'username'      => 'mwanga',
            'password_hash' => '',
            // Unambiguously newer, so the tie-break would hand it the win.
            'updated_at'    => '2099-01-01 00:00:00',
        ]]]]);

        $after = $hms->rows("SELECT password_hash FROM hms_users WHERE username = 'mwanga'")[0];

        self::assertSame(
            (string) $before['password_hash'],
            (string) $after['password_hash'],
            'a branch push replaced the real hash with the blank one',
        );
        self::assertSame(0, $result['inserted']);
        self::assertSame(0, $result['updated']);
        self::assertSame(1, $result['ignored'], 'the row should be ignored, not rejected as an error');
    }

    /** A branch cannot grant itself cloud access by pushing a key digest. */
    public function test_a_branch_cannot_write_its_own_sync_key_digest(): void
    {
        $_ENV['HMS_SYNC_ROLE'] = 'cloud';

        $hms   = $this->hms;
        $owner = $hms->user('mwanga', [Role::Owner]);
        $row   = $hms->rows("SELECT * FROM hms_branches WHERE code = 'RS'")[0];

        $hms->sync()->receive($owner, ['rows' => ['hms_branches' => [
            ['id' => (string) $row['id'], 'code' => 'RS', 'name' => 'Red Sea renamed',
             'sync_key_hash' => hash('sha256', 'a key the branch chose itself'),
             'updated_at' => '2099-01-01 00:00:00'],
        ]]]);

        $after = $hms->rows("SELECT name, sync_key_hash FROM hms_branches WHERE code = 'RS'")[0];

        // The branch's own details still travel up — only the credential does not.
        self::assertSame('Red Sea renamed', (string) $after['name']);
        self::assertNull($after['sync_key_hash'], 'a branch minted itself a cloud credential');
        self::assertNull($hms->sync()->machineContextForKey('a key the branch chose itself'));
    }

    /** Saving a setting nothing reads is a typo, and says so. */
    public function test_a_setting_the_module_does_not_read_is_refused(): void
    {
        $hms   = $this->hms;
        $owner = $hms->user('mwanga', [Role::Owner]);

        $hms->admin()->saveSettings($owner, ['receipt.footer' => 'Get well soon.']);
        self::assertSame(
            'Get well soon.',
            $hms->admin()->settings($owner)['stored']['receipt.footer'],
        );

        try {
            $hms->admin()->saveSettings($owner, ['recipt.footer' => 'Typed by hand at 7am.']);
            self::fail('a misspelled setting was accepted');
        } catch (\Throwable $e) {
            self::assertStringContainsString('recipt.footer', $e->getMessage());
        }

        self::assertArrayNotHasKey('recipt.footer', $hms->admin()->settings($owner)['stored']);

        // A form posts more than its settings — a submit button is not a typo.
        $hms->admin()->saveSettings($owner, ['receipt.footer' => 'Thank you.', 'submit' => 'Save']);
        self::assertSame('Thank you.', $hms->admin()->settings($owner)['stored']['receipt.footer']);
    }

    /**
     * The allowlist and the accessors cannot drift.
     *
     * {@see HospitalSettings::KEYS} is what the write side will accept, and the
     * accessors below it are what is actually read. A key in one and not the
     * other is either a setting nobody can save or a setting nobody reads, and
     * both failures are silent.
     */
    public function test_the_settings_allowlist_matches_what_the_accessors_read(): void
    {
        $source = (string) file_get_contents(
            \dirname(__DIR__, 2) . '/Application/Support/HospitalSettings.php',
        );
        $body = explode('];', explode('public const array KEYS = [', $source, 2)[1], 2)[1];

        preg_match_all(
            '/\$this->(?:text|flag|number)\(\s*\x27([a-z][a-z0-9_.]+)\x27|\$this->values\[\s*\x27([a-z][a-z0-9_.]+)\x27/',
            $body,
            $matches,
        );

        $read = array_values(array_unique(array_filter([...$matches[1], ...$matches[2]])));

        self::assertNotSame([], $read, 'the accessor scan found nothing — the pattern has gone stale');
        self::assertSame([], array_diff($read, HospitalSettings::KEYS), 'read but not saveable');
        self::assertSame([], array_diff(HospitalSettings::KEYS, $read), 'saveable but never read');
    }
}
