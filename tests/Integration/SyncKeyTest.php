<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;
use Tests\Unit\Plugins\Hospital\Support\KernelProbe;

/**
 * SYNC-10: "The transport is HTTPS and each branch server authenticates to the
 * cloud with its own key."
 *
 * "Its own" is the whole requirement. One shared key plus an `X-Branch-Code`
 * header satisfies the word "authenticates" and none of the meaning: every
 * holder of that key — which is every branch server, and whoever has read one
 * of their `.env` files — could push rows claiming to be any other branch. The
 * branch must be DERIVED from the key.
 */
final class SyncKeyTest extends TestCase
{
    private HospitalHarness $hms;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_synckey');
    }

    protected function tearDown(): void
    {
        // In tearDown, not at the end of the test body: a test that ends by
        // expecting an exception never reaches its last line, and the database
        // would be left behind on disk every run.
        $this->hms->stop();
    }

    public function test_a_branch_key_identifies_its_own_branch_and_no_other(): void
    {
        $hms   = $this->hms;
        $owner = $hms->user('mwanga', [Role::Owner]);

        $second = $hms->admin()->createBranch($owner, ['code' => 'KB', 'name' => 'Kabale']);

        $first  = $hms->rows("SELECT id, code FROM hms_branches WHERE code = 'RS'")[0];
        $firstKey  = $hms->admin()->issueBranchSyncKey($owner, (string) $first['id'])['key'];
        $secondKey = $hms->admin()->issueBranchSyncKey($owner, (string) $second['id'])['key'];

        self::assertSame(64, \strlen($firstKey));
        self::assertNotSame($firstKey, $secondKey);

        // Only the digest is kept, so a copy of the database is not a set of
        // working credentials.
        $stored = $hms->rows('SELECT sync_key_hash FROM hms_branches ORDER BY code');

        foreach ($stored as $row) {
            self::assertNotSame($firstKey, $row['sync_key_hash']);
            self::assertNotSame($secondKey, $row['sync_key_hash']);
        }

        // Each key resolves to its OWN branch, and nothing else does.
        self::assertSame('RS', $hms->sync()->machineContextForKey($firstKey)?->branchCode);
        self::assertSame('KB', $hms->sync()->machineContextForKey($secondKey)?->branchCode);
        self::assertNull($hms->sync()->machineContextForKey(str_repeat('a', 64)));
        self::assertNull($hms->sync()->machineContextForKey(''));

        // Two branches exist and both hold keys, so the deployment-wide key is
        // retired — this is the check that closes the impersonation path.
        self::assertFalse($hms->sync()->sharedKeyIsAcceptable());

        // Issuing again replaces the old one, which is how a leak is revoked.
        $rotated = $hms->admin()->issueBranchSyncKey($owner, (string) $first['id'])['key'];

        self::assertSame('RS', $hms->sync()->machineContextForKey($rotated)?->branchCode);
        self::assertNull($hms->sync()->machineContextForKey($firstKey), 'the replaced key still works');

    }

    public function test_a_branch_admin_cannot_mint_their_own_branchs_key(): void
    {
        // A branch administrator who can issue the credential their own server
        // authenticates with is a branch administrator who decides what the
        // cloud believes about their branch.
        $owner  = $this->hms->user('mwanga', [Role::Owner]);
        $branch = (string) $this->hms->rows("SELECT id FROM hms_branches WHERE code = 'RS'")[0]['id'];

        $admin = $this->hms->user('batte', [Role::Admin]);

        $this->expectExceptionMessageMatches('/[Oo]nly an owner/');
        $this->hms->admin()->issueBranchSyncKey($admin, $branch);
    }

    public function test_a_branch_admin_is_refused_when_closing_a_branch_not_ignored(): void
    {
        // FR-11.3's "Owner only" applied to `is_active` by APPLYING the change
        // for a Global scope and silently discarding it for anybody else. The
        // branch administrator it was aimed at passes `hms.can:admin,all` —
        // the matrix gives role `admin` an `A` on module `admin` — so the
        // console drew the control for them, the service dropped what they
        // sent, and the form reported "Branch updated."
        //
        // A branch administrator could close a branch, be told it worked, and
        // leave it open to new work. This test is here so that cannot come
        // back: the refusal has to be LOUD, the way issueBranchSyncKey()'s is.
        $this->hms->user('mwanga', [Role::Owner]);
        $branch = (string) $this->hms->rows("SELECT id FROM hms_branches WHERE code = 'RS'")[0]['id'];

        $admin = $this->hms->user('batte', [Role::Admin]);

        // Still allowed everything that IS theirs — this is a refusal of one
        // field, not of the screen.
        $this->hms->admin()->updateBranch($admin, $branch, ['phone' => '0700000111']);
        self::assertSame(
            '0700000111',
            (string) $this->hms->rows("SELECT phone FROM hms_branches WHERE id = '{$branch}'")[0]['phone'],
        );

        // Not `expectException`: the assertion AFTER this one is the point of
        // the test, and a test that ends on a thrown exception never reaches
        // its last line.
        $refused = false;

        try {
            $this->hms->admin()->updateBranch($admin, $branch, ['is_active' => false]);
        } catch (\Throwable $e) {
            $refused = true;
            self::assertMatchesRegularExpression('/[Oo]nly an owner/', $e->getMessage());
        }

        self::assertTrue($refused, 'A branch admin was allowed to close a branch.');

        // AND IT CHANGED NOTHING. A refusal that still wrote would be the same
        // bug wearing an error message.
        self::assertSame(
            1,
            (int) $this->hms->rows("SELECT is_active FROM hms_branches WHERE id = '{$branch}'")[0]['is_active'],
        );
    }
    public function test_a_single_branch_install_may_still_use_the_shared_key(): void
    {
        // The fresh-install path: no branch has been issued a key and there is
        // one branch, which is the only arrangement in which naming your own
        // branch in a header cannot be a lie.
        self::assertTrue($this->hms->sync()->sharedKeyIsAcceptable());

        $owner  = $this->hms->user('mwanga', [Role::Owner]);
        $branch = (string) $this->hms->rows("SELECT id FROM hms_branches WHERE code = 'RS'")[0]['id'];

        $this->hms->admin()->issueBranchSyncKey($owner, $branch);

        // Issuing one retires it, so the shared key cannot linger as a second
        // way in once real credentials exist.
        self::assertFalse($this->hms->sync()->sharedKeyIsAcceptable());
    }

    public function test_over_http_the_branch_comes_from_the_key_not_the_header(): void
    {
        $app = KernelProbe::boot();

        $rs = \Plugins\Hospital\Domain\ValueObjects\Uuid::v4()->value;
        $kb = \Plugins\Hospital\Domain\ValueObjects\Uuid::v4()->value;
        $now = date('Y-m-d H:i:s');

        foreach ([[$rs, 'RS', 'Main'], [$kb, 'KB', 'Kabale']] as [$id, $code, $name]) {
            $app->db->execute(
                'INSERT INTO hms_branches (id, code, name, is_active, branch_id, sync_key_hash,'
                . ' rev, is_voided, created_at, updated_at)'
                . ' VALUES (:id, :code, :name, 1, :branch, :hash, 1, 0, :c, :u)',
                [
                    'id' => $id, 'code' => $code, 'name' => $name, 'branch' => $id,
                    'hash' => hash('sha256', 'key-for-' . $code), 'c' => $now, 'u' => $now,
                ],
            );
        }

        // KB's key, while claiming to be RS. The header is a lie and must not
        // be believed — before this change it was the only thing consulted.
        $response = $app->send('POST', '/api/hms/sync/pull', ['since' => 0, 'limit' => 10], null, [
            'X-Branch-Key'  => 'key-for-KB',
            'X-Branch-Code' => 'RS',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $rows = $app->json($response)['rows']['hms_branches'] ?? [];

        // One row came back: KB's own. RS is invisible to KB's key.
        self::assertCount(1, $rows);
        self::assertSame('KB', $rows[0]['code']);

        // An unknown key is refused whatever it claims, and the refusal does
        // not say which check failed.
        $refused = $app->send('POST', '/api/hms/sync/pull', ['since' => 0], null, [
            'X-Branch-Key'  => 'not-a-key',
            'X-Branch-Code' => 'RS',
        ]);

        self::assertSame(401, $refused->getStatusCode());
        self::assertSame('hms.sync_unauthorised', $app->json($refused)['error']['code']);
        self::assertSame('That key is not recognised.', $app->json($refused)['error']['message']);

        $app->destroy();
    }
}
