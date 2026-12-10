<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Signing in to the branch server — SRS 2.2, 3.4.
 *
 * The hospital authenticates its OWN staff, against its own table, because the
 * product must work with no internet (SYNC-1) and therefore with no identity
 * provider. The kernel's security gateway never sees these credentials.
 */
interface AuthServiceContract
{
    /**
     * Verify a username and password, and open a session.
     *
     * Enforces 3.4's lockout: five wrong attempts locks the account for ten
     * minutes, both numbers configurable. The refusal NEVER says which half was
     * wrong — "no such user" and "wrong password" would turn the login box into
     * a way of discovering who works here.
     *
     * @param  array<string, mixed> $input  username, password, client_name
     * @return array{token: string, expiresAt: string, user: array<string, mixed>, settings: array<string, mixed>, shift: ?array<string, mixed>}
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException on a bad credential or a locked account
     */
    public function login(array $input, ?string $ip = null): array;

    /**
     * The context behind a bearer token, or null when there is none that is
     * live and unexpired.
     *
     * Also slides the idle window forward (3.4), so a user working steadily is
     * never logged out mid-sale.
     */
    public function resolve(string $token, ?string $ip = null): ?HospitalContext;

    /** End one session. Idempotent: signing out twice is not an error. */
    public function logout(HospitalContext $context): void;

    /**
     * Who am I, what may I see, and what is my hospital configured like —
     * everything the client needs to draw itself (UI-2).
     *
     * @return array{user: array<string, mixed>, settings: array<string, mixed>, shift: ?array<string, mixed>, queues: array<string, int>}
     */
    public function me(HospitalContext $context): array;

    /**
     * Change one's own password, which ends every other session for that user.
     *
     * @param array<string, mixed> $input  current_password, new_password
     */
    public function changePassword(HospitalContext $context, array $input): void;
}
