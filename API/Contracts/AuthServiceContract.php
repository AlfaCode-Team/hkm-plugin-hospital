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
     *
     * ── $slide: WHETHER THIS REQUEST COUNTS AS SOMEBODY BEING THERE ────────
     * Pass FALSE for a request the software made on its own. 3.4's auto-logout
     * is measured from the last sign of a person, and a console that polls its
     * queues every thirty seconds is a sign of a BROWSER being open: with every
     * request sliding the window, a tab left open on a ward desk held its
     * session for as long as the machine stayed on, which is the opposite of
     * what an idle timeout is for.
     *
     * It is the CALLER that knows which it is, and no server-side rule can: the
     * same endpoint is a poll when the timer fires and a real question when
     * somebody presses refresh. Trusting the client with that costs nothing it
     * does not already have — anybody holding the token can make a real request
     * whenever they like, so claiming to be active proves nothing a keystroke
     * would not.
     */
    public function resolve(string $token, ?string $ip = null, bool $slide = true): ?HospitalContext;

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
