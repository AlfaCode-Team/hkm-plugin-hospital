<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\PasswordSetupContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;

/**
 * {@see PasswordSetupContract} — one-time links, and the password set with one.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS NOT A METHOD ON AuthService
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Everything AuthService does happens to somebody who has already proved who
 * they are, or is in the act of proving it. Every method here runs for a caller
 * who has proved nothing at all — the token IS the proof, and it arrived in a
 * query string. That is a different trust posture, and keeping it in its own
 * class is what stops `$context->userId` being reached for out of habit in a
 * method where there is no context to reach for.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE CONTEXT HERE IS A WRITE STAMP, NOT AN AUTHORISATION
 * ────────────────────────────────────────────────────────────────────────────
 *
 * {@see HospitalContext::machine()} reports `roles: [Owner]`, which would be an
 * alarming thing to hand an unauthenticated request. It is used here for ONE
 * purpose: carrying `branch_id` and a device label into `WriteStamp`, so the
 * rows written carry an honest "no signed-in person did this" marker. No method
 * in this class calls `assertCan()`, and none may start to — the authorisation
 * is holding an unspent, unexpired token for a live account, which the database
 * checks in {@see UserRepository::findReset()}.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * TIMING
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The lookup is an indexed equality on the SHA-256 of the secret, so a caller
 * learns nothing from how long it takes: every token, valid or not, is one
 * index probe on a fixed-width digest. The raw token is never compared against
 * a stored string in PHP, which is where a `===` on a secret would leak it.
 */
final readonly class PasswordSetupService implements PasswordSetupContract
{
    /**
     * How long a link lives, in seconds, per purpose.
     *
     * Setup is generous and reset is not, and the asymmetry is the point. A
     * setup link is mailed to an owner who may be commissioning a hospital on a
     * Friday and reading mail on a Monday; losing it costs a support call and a
     * re-issue. A reset link is requested by somebody sitting at a keyboard, so
     * an hour is already longer than the task needs — and it is the link an
     * attacker would try to intercept, because the account it opens is in use.
     */
    private const int TTL_SETUP_DEFAULT = 172800; // 48 hours
    private const int TTL_RESET_DEFAULT = 3600;   // 1 hour

    /** Links one account may ask for in an hour, before it stops answering. */
    private const int MAX_PER_HOUR_DEFAULT = 5;

    /** The floor AuthService::changePassword() enforces. Kept in step by hand. */
    private const int MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private UserRepository $users,
        private UnitOfWork $work,
        private AuditTrail $audit,
    ) {
    }

    public function issue(string $userId, string $purpose = self::PURPOSE_SETUP, ?string $ip = null): array
    {
        $user = $this->users->find($userId);

        if ($user === null) {
            throw new \DomainException('No such account.');
        }

        if (($user['is_active'] ?? false) !== true) {
            // Issuing for a deactivated account would let somebody who was
            // removed set a password and find the door open again.
            throw new \DomainException('That account is not active.');
        }

        return $this->mint($user, $purpose, $ip);
    }

    public function request(string $identifier, ?string $ip = null): ?array
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        if (str_contains($identifier, '@')) {
            $user = $this->users->findByEmail($identifier);
        } else {
            // findForLogin() is the only read that returns a password hash, and
            // it returns no address. So it is used here for one thing — turning
            // a username into an id — and the row actually worked with comes
            // from find(), which returns neither the hash nor anything else a
            // credential could hide in.
            $found = $this->users->findForLogin($identifier);
            $user  = $found === null ? null : $this->users->find((string) $found['id']);
        }

        // Three different misses, one answer. See the contract for why.
        if ($user === null || ($user['is_active'] ?? false) !== true) {
            return null;
        }

        $email = trim((string) ($user['email'] ?? ''));

        if ($email === '') {
            return null;
        }

        if ($this->tooManyRecently((string) $user['id'])) {
            return null;
        }

        $minted = $this->mint($user, self::PURPOSE_RESET, $ip);

        return [
            'token'      => $minted['token'],
            'expires_at' => $minted['expires_at'],
            'user_id'    => $minted['user_id'],
            'email'      => $email,
            'full_name'  => (string) ($user['full_name'] ?? ''),
        ];
    }

    public function inspect(string $token): ?array
    {
        $row = $this->users->findReset(self::digest($token), $this->work->stampedNow());

        if ($row === null) {
            return null;
        }

        return [
            'user_id'    => (string) $row['user_id'],
            'username'   => (string) $row['username'],
            'full_name'  => (string) ($row['full_name'] ?? ''),
            'purpose'    => (string) $row['purpose'],
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    public function complete(string $token, string $newPassword): array
    {
        // Length is checked BEFORE the token is looked up, so a person who
        // typed four characters is told so and still holds a live link. Spending
        // the token first would mean every typo cost them a new email.
        if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw Input::refuse('new_password', 'Use at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');
        }

        $now = $this->work->stampedNow();
        $row = $this->users->findReset(self::digest($token), $now);

        if ($row === null) {
            throw new \DomainException('That link is no longer valid. Ask for a new one.');
        }

        $userId  = (string) $row['user_id'];
        $resetId = (string) $row['reset_id'];
        $context = $this->contextFor($row['branch_id'] ?? null);

        $this->work->write($context, 'Setting a password from a link', function ($stamp) use ($resetId, $userId, $newPassword, $now): void {
            // Spend the token INSIDE the transaction and before the write, and
            // let the affected-row count decide. Two requests arriving together
            // both pass findReset(); only one of them updates a row here, and
            // the loser must not go on to set a password.
            if ($this->users->redeemReset($resetId, $now) !== 1) {
                throw new \DomainException('That link has already been used.');
            }

            $this->users->update($userId, [
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                // They chose this one themselves, so there is nobody to replace
                // it for. Leaving the flag set would send them straight from
                // this screen to the change-password screen.
                'must_change_password' => 0,
                'failed_attempts'      => 0,
                'locked_until'         => null,
            ], $stamp);

            // Any OTHER link for this account dies with it.
            $this->users->retireResets($userId, $now);
        });

        // Outside the transaction, like every other session write in this
        // module: a password that may have been chosen because the old one was
        // seen must not leave the sessions it opened alive.
        $this->users->endAllSessions($userId, $now);

        $branchId = is_string($row['branch_id'] ?? null) && $row['branch_id'] !== ''
            ? (string) $row['branch_id']
            : null;

        $this->audit->record(
            $branchId,
            $userId,
            (string) $row['username'],
            'password.set_from_link',
            'user',
            $userId,
            ['purpose' => (string) $row['purpose']],
            null,
            $now,
        );

        return ['user_id' => $userId, 'username' => (string) $row['username']];
    }

    // ─────────────────────────────────────────────────────────── internals ──

    /**
     * @param  array<string, mixed> $user
     * @return array{token: string, expires_at: string, user_id: string}
     */
    private function mint(array $user, string $purpose, ?string $ip): array
    {
        $purpose = $purpose === self::PURPOSE_SETUP ? self::PURPOSE_SETUP : self::PURPOSE_RESET;
        $userId  = (string) $user['id'];

        // 32 bytes from the CSPRNG, hex-encoded: 64 characters, 256 bits. Long
        // enough that guessing is not a strategy, and URL-safe without encoding
        // so the link survives being copied out of a mail client by hand.
        $token = bin2hex(random_bytes(32));

        $now     = $this->work->now();
        $nowText = $now->format('Y-m-d H:i:s');
        $expires = $now->modify('+' . $this->ttlFor($purpose) . ' seconds')->format('Y-m-d H:i:s');
        $context = $this->contextFor($user['branch_id'] ?? null);

        $this->work->write($context, 'Issuing a password link', function ($stamp) use ($userId, $token, $purpose, $expires, $ip, $nowText): void {
            // Older links die first. If this insert then fails, the account is
            // left with no live link rather than an old one the new mail does
            // not match — a state somebody can fix by asking again, which is
            // not true of a link nobody can identify.
            $this->users->retireResets($userId, $nowText);

            $this->users->openReset([
                'id'           => Uuid::v4()->value,
                'user_id'      => $userId,
                'token_hash'   => self::digest($token),
                'purpose'      => $purpose,
                'expires_at'   => $expires,
                'used_at'      => null,
                'requested_ip' => $ip,
            ], $stamp);
        });

        return ['token' => $token, 'expires_at' => $expires, 'user_id' => $userId];
    }

    private function ttlFor(string $purpose): int
    {
        $key = $purpose === self::PURPOSE_SETUP
            ? 'HMS_PASSWORD_SETUP_TTL'
            : 'HMS_PASSWORD_RESET_TTL';

        $default = $purpose === self::PURPOSE_SETUP
            ? self::TTL_SETUP_DEFAULT
            : self::TTL_RESET_DEFAULT;

        $configured = (int) env($key, $default);

        // A zero or negative TTL would mint links that are already expired, and
        // the symptom — "the link never works" — points at everything except a
        // number in a .env file.
        return $configured > 0 ? $configured : $default;
    }

    private function tooManyRecently(string $userId): bool
    {
        $max = (int) env('HMS_PASSWORD_LINK_MAX_PER_HOUR', self::MAX_PER_HOUR_DEFAULT);
        $max = $max > 0 ? $max : self::MAX_PER_HOUR_DEFAULT;

        $since = $this->work->now()->modify('-1 hour')->format('Y-m-d H:i:s');

        return $this->users->resetsSince($userId, $since) >= $max;
    }

    /** See the class note: this carries a branch and a device label, nothing else. */
    private function contextFor(mixed $branchId): HospitalContext
    {
        return HospitalContext::machine(
            branchId:   is_string($branchId) && $branchId !== '' ? $branchId : null,
            branchCode: '',
            deviceId:   'password-link',
        );
    }

    /** SHA-256, hex — the only form of a token that is ever written down. */
    private static function digest(string $token): string
    {
        return hash('sha256', trim($token));
    }
}
