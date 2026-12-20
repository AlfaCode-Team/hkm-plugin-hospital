<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Tests\Unit\Plugins\Hospital\Support\KernelProbe;

/**
 * The module as an APPLICATION: a real kernel boot, the real route manifest,
 * the real filter registry, real requests through `HttpPipeline`.
 *
 * Every other test in this suite drives the services directly. That is the
 * right way to test behaviour and it is blind to an entire layer — the boot
 * compiler, the route grammar, and whether the three filter aliases this
 * module publishes are registered and actually run.
 *
 * It is not a hypothetical blindness. The first run of this test found a route
 * declaring `"requires": ["http.client"]`, meant to mark an optional
 * dependency, which instead failed the WHOLE BOOT on any deployment without
 * that plugin. 216 passing tests said nothing; the application would not have
 * started.
 */
final class HttpPipelineTest extends TestCase
{
    private KernelProbe $app;

    protected function setUp(): void
    {
        $this->app = KernelProbe::boot();
    }

    protected function tearDown(): void
    {
        $this->app->destroy();
    }

    public function test_the_kernel_boots_and_the_pipeline_builds(): void
    {
        // Reaching setUp() without throwing means the boot pipeline compiled
        // all eighty-nine routes and validated every `requires[]` domain.
        // Sending anything at all means HttpPipeline built, which is where an
        // unregistered filter alias fails.
        $response = $this->app->send('GET', '/api/hms/nothing-here');

        self::assertSame(404, $response->getStatusCode());
    }

    public function test_a_protected_route_without_a_token_is_401_from_the_auth_filter(): void
    {
        $response = $this->app->send('GET', '/api/hms/patients');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('hms.unauthenticated', $this->app->json($response)['error']['code']);
    }

    public function test_the_login_route_is_reachable_without_a_token(): void
    {
        // The one route that must NOT carry hms.auth, or nobody can ever sign
        // in — the kind of circularity that is obvious in hindsight and
        // invisible in a service test.
        $response = $this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nobody',
            'password' => 'wrong',
        ]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringNotContainsString('hms.unauthenticated', (string) $response->getContent());
    }

    public function test_the_sync_endpoints_sit_behind_the_branch_key_not_a_session(): void
    {
        // SYNC-10: machine to machine. A session token is the wrong credential
        // here, and a sync endpoint behind a session could never be called.
        $response = $this->app->send('POST', '/api/hms/sync/push', ['rows' => []]);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('hms.sync_unauthorised', $this->app->json($response)['error']['code']);
    }

    public function test_sign_in_then_reach_a_permitted_route_and_be_refused_a_forbidden_one(): void
    {
        $this->seedCashier();

        $login = $this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nakato',
            'password' => 'secret pass',
        ]);

        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());

        $body  = $this->app->json($login);
        $token = (string) $body['token'];

        self::assertSame(64, \strlen($token));
        self::assertSame(['cashier'], $body['user']['roles']);

        // 3.2 gives a cashier `C` on patients, which reads the register.
        $allowed = $this->app->send('GET', '/api/hms/patients', [], $token);

        self::assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());
        self::assertArrayHasKey('data', $this->app->json($allowed));

        // And nothing at all on administration.
        $refused = $this->app->send('GET', '/api/hms/admin/users', [], $token);

        self::assertSame(403, $refused->getStatusCode());

        $error = $this->app->json($refused)['error'];
        self::assertSame('hms.forbidden', $error['code']);
        self::assertSame('admin', $error['module']);

        // Signing out ends it.
        self::assertSame(204, $this->app->send('POST', '/api/hms/auth/logout', [], $token)->getStatusCode());
        self::assertSame(401, $this->app->send('GET', '/api/hms/patients', [], $token)->getStatusCode());
    }

    public function test_a_write_route_runs_end_to_end_over_http(): void
    {
        $this->seedCashier();

        $token = (string) $this->app->json($this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nakato',
            'password' => 'secret pass',
        ]))['token'];

        $created = $this->app->send('POST', '/api/hms/patients', [
            'full_name' => 'Amina Nakato',
            'phone'     => '0772123456',
        ], $token);

        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());

        $patient = $this->app->json($created)['patient'];

        self::assertSame('RS-000001', $patient['patient_no']);

        // And it is readable back through a typed route parameter — which is
        // where a `{id:uuid}` that does not match its own values would show up.
        $read = $this->app->send('GET', '/api/hms/patients/' . $patient['id'], [], $token);

        self::assertSame(200, $read->getStatusCode());
        self::assertSame('Amina Nakato', $this->app->json($read)['full_name']);
    }

    public function test_an_invalid_body_comes_back_as_422_with_the_field_named(): void
    {
        $this->seedCashier();

        $token = (string) $this->app->json($this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nakato',
            'password' => 'secret pass',
        ]))['token'];

        $response = $this->app->send('POST', '/api/hms/patients', ['full_name' => ''], $token);

        self::assertSame(422, $response->getStatusCode());

        // The client puts the message under the box it belongs to.
        $error = $this->app->json($response)['error'];
        self::assertArrayHasKey('fields', $error);
        self::assertArrayHasKey('full_name', $error['fields']);
    }

    public function test_a_temporary_password_blocks_every_route_but_changing_it(): void
    {
        $this->seedCashier();

        // 3.4: "Admin can reset a password; the user must change it at next
        // login." Flipping the flag is what an admin's reset does.
        $this->app->db->execute("UPDATE hms_users SET must_change_password = 1 WHERE username = 'nakato'");

        $login = $this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nakato',
            'password' => 'secret pass',
        ]);

        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());

        $body  = $this->app->json($login);
        $token = (string) $body['token'];

        // The client is TOLD, so it can show the dialog rather than meeting a
        // 403 on whatever screen it opened first.
        self::assertTrue($body['user']['mustChangePassword']);

        // And the server does not rely on it having listened.
        $blocked = $this->app->send('GET', '/api/hms/patients', [], $token);

        self::assertSame(403, $blocked->getStatusCode());
        self::assertSame('hms.password_change_required', $this->app->json($blocked)['error']['code']);

        // Reading who you are and signing out stay open — a client needs the
        // first to render anything and the second to give up.
        self::assertSame(200, $this->app->send('GET', '/api/hms/auth/me', [], $token)->getStatusCode());

        // Changing it clears the flag and, because every session ends with a
        // password change, requires signing in again.
        $changed = $this->app->send('POST', '/api/hms/auth/password', [
            'current_password' => 'secret pass',
            'new_password'     => 'a longer one',
        ], $token);

        self::assertSame(204, $changed->getStatusCode(), (string) $changed->getContent());
        self::assertSame(401, $this->app->send('GET', '/api/hms/patients', [], $token)->getStatusCode());

        $again = $this->app->send('POST', '/api/hms/auth/login', [
            'username' => 'nakato',
            'password' => 'a longer one',
        ]);

        self::assertSame(200, $again->getStatusCode(), (string) $again->getContent());
        self::assertFalse($this->app->json($again)['user']['mustChangePassword']);

        $fresh = (string) $this->app->json($again)['token'];

        self::assertSame(200, $this->app->send('GET', '/api/hms/patients', [], $fresh)->getStatusCode());
    }

    private function seedCashier(): void
    {
        $branchId = Uuid::v4()->value;
        $userId   = Uuid::v4()->value;
        $now      = date('Y-m-d H:i:s');

        $this->app->db->execute(
            'INSERT INTO hms_branches (id, code, name, is_active, branch_id, rev, is_voided, created_at, updated_at)'
            . ' VALUES (:id, :code, :name, 1, :branch, 1, 0, :c, :u)',
            ['id' => $branchId, 'code' => 'RS', 'name' => 'Main', 'branch' => $branchId, 'c' => $now, 'u' => $now],
        );

        $this->app->db->execute(
            'INSERT INTO hms_users (id, username, password_hash, full_name, is_active, failed_attempts,'
            . ' must_change_password, branch_id, rev, is_voided, created_at, updated_at)'
            . ' VALUES (:id, :u, :h, :n, 1, 0, 0, :branch, 1, 0, :c, :up)',
            [
                'id'     => $userId,
                'u'      => 'nakato',
                'h'      => password_hash('secret pass', PASSWORD_BCRYPT, ['cost' => 4]),
                'n'      => 'Nakato Test',
                'branch' => $branchId,
                'c'      => $now,
                'up'     => $now,
            ],
        );

        $this->app->db->execute(
            'INSERT INTO hms_user_roles (id, user_id, role, branch_id, rev, is_voided, created_at, updated_at)'
            . ' VALUES (:id, :user, :role, :branch, 1, 0, :c, :u)',
            [
                'id'     => Uuid::v4()->value,
                'user'   => $userId,
                'role'   => 'cashier',
                'branch' => $branchId,
                'c'      => $now,
                'u'      => $now,
            ],
        );
    }
}
