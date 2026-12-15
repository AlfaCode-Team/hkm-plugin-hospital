<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

/**
 * One-time links that let a member of staff set their own password.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT THIS CHANGES, AND WHAT IT DELIBERATELY DOES NOT
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Until now an account was created with a password somebody else typed, flagged
 * `must_change_password`, and that password travelled by whatever means the two
 * people had — read down a phone line, written on paper, said across a desk.
 * That route STILL WORKS and is still right for a clinic with no reliable
 * connection, which is most of them for part of the year.
 *
 * This is a second route, not a replacement: issue a link, mail it, and the
 * password is chosen by the only person who should ever know it. Nothing here
 * removes `must_change_password` or the handover flow that sets it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE SECURITY PROPERTIES A CALLER MAY RELY ON
 * ────────────────────────────────────────────────────────────────────────────
 *
 *  1. Only the SHA-256 digest of a token is stored. A stolen database is not a
 *     set of live links, and nothing in a log or a backup contains one.
 *  2. A token is single-use, enforced in the UPDATE's own WHERE clause — two
 *     browsers opening one link cannot both succeed.
 *  3. A token expires, and `setup` links live longer than `reset` links
 *     because an owner commissioning a hospital may not read mail for a day,
 *     while somebody who has just clicked "I forgot" is at their keyboard now.
 *  4. Issuing a link RETIRES every older one for that account, so a forwarded
 *     mail or a wrong address stops working the moment a newer link exists.
 *  5. Completing one ends every session that account had open.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT THE CALLER STILL OWES
 * ────────────────────────────────────────────────────────────────────────────
 *
 * DELIVERY. This mints tokens; it does not send mail, and it holds no MailPort.
 * The caller decides what the message says, which address it goes to, and
 * whether it goes at all — because the copy, the branding and the link's host
 * are a project's business and not a clinical module's.
 *
 * NOT REVEALING WHETHER AN ACCOUNT EXISTS. {@see request()} returns null for an
 * unknown address, and a caller that renders "no such user" has handed an
 * attacker a way to enumerate a hospital's staff from the sign-in page. Answer
 * the same way either way.
 */
interface PasswordSetupContract
{
    /** A link for an account that has never had a password its owner chose. */
    public const string PURPOSE_SETUP = 'setup';

    /** A link for an account whose holder asked to replace a password. */
    public const string PURPOSE_RESET = 'reset';

    /**
     * Mint a link for a KNOWN account — the commissioning path.
     *
     * The caller has already established who this is (it has just created the
     * account, or an administrator picked it off a staff list), so there is no
     * identifier to resolve and no reason to be coy about a miss.
     *
     * @return array{token: string, expires_at: string, user_id: string}
     *         `token` is the RAW token, returned exactly once and never
     *         recoverable afterwards. Put it in the link and then forget it.
     *
     * @throws \DomainException  no such account, or it is not live
     */
    public function issue(string $userId, string $purpose = self::PURPOSE_SETUP, ?string $ip = null): array;

    /**
     * Mint a link from something a PERSON typed — the "I forgot" path.
     *
     * Accepts an email address or a username, because a member of staff knows
     * one of the two and rarely both.
     *
     * Returns null when nothing matches, when the account has no address to
     * send to, or when it has asked too often in the last hour. All three are
     * one answer ON PURPOSE: told apart, they say whether a username exists,
     * whether it has an address, and how often it is being probed.
     *
     * @return array{token: string, expires_at: string, user_id: string, email: string, full_name: string}|null
     */
    public function request(string $identifier, ?string $ip = null): ?array;

    /**
     * What a link is for, without spending it — for rendering the form.
     *
     * Returns null for a token that is unknown, expired, already used, or whose
     * account is no longer live. The caller shows one "this link is no longer
     * valid" page for all of those, for the same reason as {@see request()}.
     *
     * @return array{user_id: string, username: string, full_name: string, purpose: string, expires_at: string}|null
     */
    public function inspect(string $token): ?array;

    /**
     * Spend a link and set the password on it.
     *
     * Clears `must_change_password` — the person has just chosen this one, so
     * there is nobody to replace it for — retires the account's other links,
     * and ends every session it had open.
     *
     * @return array{user_id: string, username: string}
     *
     * @throws \DomainException  the link is no longer valid, or was spent by
     *                           another request a moment earlier
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException
     *                           the password is too short
     */
    public function complete(string $token, string $newPassword): array;
}
