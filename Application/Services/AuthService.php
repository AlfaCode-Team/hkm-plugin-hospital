<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Domain\Services\ApprovalRules;
use Plugins\Hospital\Infrastructure\Persistence\ApprovalRepository;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * Sign-in, sessions and the lockout — SRS 3.4.
 *
 * THREE THINGS HERE ARE SECURITY DECISIONS, NOT STYLE
 * ---------------------------------------------------
 * 1. The refusal is the same whatever went wrong. "No such user" and "wrong
 *    password" as separate messages turn the login box into a staff directory.
 *
 * 2. A password is verified even when the username does not exist, against a
 *    dummy hash. Otherwise the request for a real username takes ~80ms of
 *    bcrypt and the request for an invented one returns instantly — which is a
 *    staff directory again, measured with a stopwatch instead of read off the
 *    screen.
 *
 * 3. The session TOKEN is never stored. Only its SHA-256 digest is, so a copy
 *    of the database is not a set of live logins. The digest is looked up
 *    directly, so there is no secret compared in PHP and nothing to leak by
 *    timing.
 *
 * The lockout counter lives on the user row (3.4), not in memory, so it
 * survives the branch server restarting — which 2.3 requires it to do
 * automatically after a power cut.
 */
final readonly class AuthService implements AuthServiceContract
{
    /**
     * A valid bcrypt hash of a value nobody can supply, used to spend the same
     * time on an unknown username as on a real one. Written as a constant
     * rather than hashed per call: hashing a random string on every failed
     * attempt would be SLOWER than the real path and swing the timing the
     * other way.
     *
     * Its cost (12) is PHP's current PASSWORD_DEFAULT, so the two paths take
     * the same ~0.35s on this hardware — measured, not assumed. If stored
     * hashes ever move to a different algorithm or cost, this constant must
     * move with them, or the gap it exists to close reopens.
     */
    private const string DUMMY_HASH = '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function __construct(
        private UserRepository $users,
        private BranchRepository $branches,
        private ShiftRepository $shifts,
        private VisitRepository $visits,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private UnitOfWork $work,
        /**
         * Temporary access (3.2, widened). NULLABLE on purpose: this service
         * authenticates every request in the hospital, and it must keep doing
         * that on a deployment where the approvals tables have not been
         * migrated yet. A missing collaborator means nobody holds a temporary
         * grant, which is the correct answer and not an error.
         */
        private ?ApprovalRepository $approvals = null,
        /**
         * The Lab orders badge. NULLABLE for the same reason `approvals` is:
         * this service authenticates every request in the hospital, and a
         * badge is not worth failing a sign-in over. Missing, the count is
         * simply absent and the menu row carries no number.
         */
        private ?OrderRepository $orders = null,
    ) {
    }

    public function login(array $input, ?string $ip = null): array
    {
        $username = strtolower(Input::string($input, 'username', 64));
        $password = (string) ($input['password'] ?? '');
        $now      = $this->work->now();
        $stamped  = $now->format('Y-m-d H:i:s');

        $user     = $this->users->findForLogin($username);
        $settings = HospitalSettings::load($this->settingsRepository, $user['branch_id'] ?? null);

        // 3.4's lockout, checked BEFORE the password: a locked account must not
        // be a way to keep testing passwords at leisure.
        if ($user !== null && $this->isLocked($user, $now)) {
            $this->audit->record(
                $user['branch_id'] ?? null, (string) $user['id'], $username, 'login.locked',
                'user', (string) $user['id'], [], $ip, $stamped,
            );

            throw new SecurityException(
                sprintf(
                    'This account is locked until %s. Ask an administrator to unlock it.',
                    (string) $user['locked_until'],
                ),
                layer: 'security.hospital.login',
                code:  423,
            );
        }

        // Always spend the hashing time — see the class note.
        $verified = password_verify($password, (string) ($user['password_hash'] ?? self::DUMMY_HASH));

        if ($user === null || !$verified || $user['is_active'] !== true) {
            if ($user !== null && $user['is_active'] === true) {
                $this->countFailure($user, $settings, $now, $username, $ip);
            }

            $this->audit->record(
                $user['branch_id'] ?? null, $user === null ? null : (string) $user['id'], $username,
                'login.failed', 'user', $user === null ? null : (string) $user['id'], [], $ip, $stamped,
            );

            throw new SecurityException(
                'That username and password do not match.',
                layer: 'security.hospital.login',
                code:  401,
            );
        }

        $branch     = $user['branch_id'] === null ? null : $this->branches->find((string) $user['branch_id']);
        $roles      = $this->users->rolesOf((string) $user['id']);
        $openShift  = $this->shifts->openFor((string) $user['id'], $user['branch_id'] === null ? null : (string) $user['branch_id']);

        // A real 256-bit token, kept only by the client. The database holds its
        // digest; see the class note.
        $token   = bin2hex(random_bytes(32));
        $expires = $now->modify(sprintf('+%d minutes', $settings->idleTimeoutMinutes()))->format('Y-m-d H:i:s');

        $context = HospitalContext::of(
            userId:     (string) $user['id'],
            username:   (string) $user['username'],
            fullName:   (string) $user['full_name'],
            branchId:   $user['branch_id'] === null ? null : (string) $user['branch_id'],
            branchCode: (string) ($branch['code'] ?? env('HMS_BRANCH_CODE') ?: 'RS'),
            roles:      $roles,
            shiftId:    $openShift === null ? null : (string) $openShift['id'],
            deviceId:   Input::optionalString($input, 'client_name', 64) ?? 'client',
            ip:         $ip,
            // 3.4: the administrator typed this password. Until it is replaced
            // the only thing this session may do is replace it.
            mustChangePassword: ($user['must_change_password'] ?? false) === true,
        );

        $this->work->write($context, 'Signing in', function ($stamp) use ($context, $token, $expires, $input, $ip): void {
            $this->users->openSession([
                'id'           => Uuid::v4()->value,
                'user_id'      => $context->userId,
                'token_hash'   => hash('sha256', $token),
                'client_name'  => Input::optionalString($input, 'client_name', 120),
                'ip'           => $ip,
                'last_seen_at' => $stamp->at,
                'expires_at'   => $expires,
                'ended_at'     => null,
            ], $stamp);
        });

        $this->users->recordSuccessfulLogin($context->userId, $stamped);

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'login.success',
            'user', $context->userId, ['client' => $context->deviceId], $ip, $stamped,
        );

        return [
            'token'     => $token,
            'expiresAt' => $expires,
            'user'      => $context->toArray(),
            'settings'  => $settings->toArray(),
            'shift'     => $openShift,
            // FR-11.2's branch details, so the client can print a receipt
            // header without a second round trip.
            'branch'    => $branch,
        ];
    }

    public function resolve(string $token, ?string $ip = null, bool $slide = true): ?HospitalContext
    {
        $token = trim($token);

        // Checked before touching the database: a token of the wrong shape is
        // a malformed client, not a lookup.
        if ($token === '' || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        $now     = $this->work->now();
        $stamped = $now->format('Y-m-d H:i:s');
        $session = $this->users->findSession(hash('sha256', $token), $stamped);

        if ($session === null || $session['is_active'] !== true) {
            return null;
        }

        $branchId = $session['branch_id'] === null ? null : (string) $session['branch_id'];
        $settings = HospitalSettings::load($this->settingsRepository, $branchId);
        $branch   = $branchId === null ? null : $this->branches->find($branchId);

        // 3.4's idle timeout SLIDES: a user working steadily is never logged
        // out mid-sale, and a user who walked away is, fifteen minutes later.
        //
        // Written at most once a minute per session, not once per request. The
        // desktop client polls queues and dashboards, so every screen it shows
        // is several authenticated requests; touching the row on each one turns
        // every read in the hospital into a write, and on MySQL each of those
        // takes a row lock and an fsync. Throttling cannot shorten anybody's
        // session: a touch happens whenever a minute has passed, so `expires_at`
        // is never less than (timeout - 1 minute) ahead of now.
        //
        // A request the software made on its own does not slide it at all — see
        // the contract. The session still EXPIRES on time in that case, because
        // `findSession()` filters on `expires_at`, so a tab polling an abandoned
        // desk gets a 401 fifteen minutes after the last keystroke rather than
        // never.
        if ($slide && self::shouldTouch($session['last_seen_at'] ?? null, $now)) {
            $this->users->touchSession(
                (string) $session['session_id'],
                $stamped,
                $now->modify(sprintf('+%d minutes', $settings->idleTimeoutMinutes()))->format('Y-m-d H:i:s'),
            );
        }

        $openShift = $this->shifts->openFor((string) $session['user_id'], $branchId);

        return HospitalContext::of(
            userId:     (string) $session['user_id'],
            username:   (string) $session['username'],
            fullName:   (string) $session['full_name'],
            branchId:   $branchId,
            branchCode: (string) ($branch['code'] ?? env('HMS_BRANCH_CODE') ?: 'RS'),
            roles:      $this->users->rolesOf((string) $session['user_id']),
            shiftId:    $openShift === null ? null : (string) $openShift['id'],
            deviceId:   'client',
            ip:         $ip,
            // Re-read on EVERY request, not carried from sign-in: an admin may
            // reset a password while that user is working, and the next thing
            // they do should be to change it.
            mustChangePassword: ($session['must_change_password'] ?? false) === true,
            sessionId:          (string) $session['session_id'],
            // Read ONCE here, at the door, and carried on the context — a
            // permission check runs several times per request and must not be
            // several queries. Live grants only: expiry is a WHERE clause, so
            // a grant that ran out a minute ago is simply not returned.
            grants:             $this->grantsFor((string) $session['user_id'], $stamped),
        );
    }

    /**
     * One user's temporary grants, as the matrix understands them.
     *
     * Never throws. A hospital whose approvals table is missing, or whose
     * grant row carries a level this version does not know, must still be
     * able to sign its staff in — losing a temporary permission is an
     * inconvenience, and a door that will not open is not.
     *
     * @return array<string, \Plugins\Hospital\Domain\ValueObjects\AccessLevel>
     */
    private function grantsFor(string $userId, string $now): array
    {
        if ($this->approvals === null || $userId === '') {
            return [];
        }

        try {
            return ApprovalRules::liveGrants($this->approvals->liveGrantsFor($userId, $now), $now);
        } catch (\Throwable) {
            return [];
        }
    }

    public function logout(HospitalContext $context): void
    {
        $now = $this->work->stampedNow();

        // THE SESSION IN FRONT OF YOU, not every session you hold.
        //
        // This used to end all of them, justified by the context not carrying
        // the token — which was a limitation, not a reason. It is a real
        // problem in a hospital: one account is often signed in at the
        // reception desk and at a till, and signing out at the end of a shift
        // at one of them would log the other out mid-sale.
        //
        // Ending every session remains right for the two cases where the
        // CREDENTIAL is in question rather than the sitting: a password change
        // (see changePassword) and an administrator deactivating the user.
        if ($context->sessionId !== null) {
            $this->users->endSession($context->sessionId, $now);
        } else {
            // No session on the context — a CLI sign-out, or a caller that
            // built a context by hand. Ending everything is the only honest
            // answer to "log this user out" with nothing identifying which.
            $this->users->endAllSessions($context->userId, $now);
        }

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'logout',
            'user', $context->userId, [], $context->ip, $now,
        );
    }

    public function me(HospitalContext $context): array
    {
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        return [
            'user'     => $context->toArray(),
            'settings' => $settings->toArray(),
            'shift'    => $context->shiftId === null
                ? null
                : $this->shifts->find($context->shiftId, $context->branchId),
            'branch'   => $context->branchId === null ? null : $this->branches->find($context->branchId),
            // The queue badges every screen shows, so opening the app is one
            // request rather than six.
            //
            // `queueCounts()` answers per VISIT status, which is the right
            // answer for every queue that IS a queue of patients. The lab is
            // not one of them: a visit sent to the lab carries however many
            // tests the doctor ordered, so "1 waiting" beside a screen listing
            // 3 tests was both numbers being right about different questions.
            // `lab_open` counts the orders themselves — see
            // OrderRepository::LAB_OPEN_STATUSES.
            'queues'   => $this->visits->queueCounts($context->branchId) + [
                'lab_open' => $this->orders?->labOpenCount($context->branchId) ?? 0,
            ],
        ];
    }

    public function changePassword(HospitalContext $context, array $input): void
    {
        $current = (string) ($input['current_password'] ?? '');
        $new     = (string) ($input['new_password'] ?? '');

        if (mb_strlen($new) < 8) {
            throw Input::refuse('new_password', 'Use at least 8 characters.');
        }

        if ($new === $current) {
            throw Input::refuse('new_password', 'Choose a password you have not used here before.');
        }

        $user = $this->users->findForLogin($context->username);

        if ($user === null || !password_verify($current, (string) $user['password_hash'])) {
            throw new SecurityException(
                'Your current password is not correct.',
                layer: 'security.hospital.password',
                code:  401,
            );
        }

        $this->work->write($context, 'Changing a password', function ($stamp) use ($context, $new): void {
            $this->users->update($context->userId, [
                'password_hash'        => password_hash($new, PASSWORD_DEFAULT),
                'must_change_password' => 0,
            ], $stamp);
        });

        // Every session, including this one. A password changed because it may
        // have been seen must not leave the sessions it was used to open alive.
        $this->users->endAllSessions($context->userId, $this->work->stampedNow());

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'password.changed',
            'user', $context->userId, [], $context->ip, $this->work->stampedNow(),
        );
    }

    /**
     * How stale the session row has to be before the sliding window is written
     * again. See {@see resolve()} for why this is not every request.
     */
    private const int TOUCH_AFTER_SECONDS = 60;

    /** Whether the sliding idle window is due to be written. */
    private static function shouldTouch(mixed $lastSeenAt, \DateTimeImmutable $now): bool
    {
        if (!\is_string($lastSeenAt) || $lastSeenAt === '') {
            // Never recorded, or a shape this code did not write. Touching is
            // the safe answer: a session whose window is never written expires
            // while its user is still working.
            return true;
        }

        $last = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $lastSeenAt, $now->getTimezone());

        return $last === false
            || ($now->getTimestamp() - $last->getTimestamp()) >= self::TOUCH_AFTER_SECONDS;
    }

    /** @param array<string, mixed> $user */
    private function isLocked(array $user, \DateTimeImmutable $now): bool
    {
        $until = $user['locked_until'] ?? null;

        return \is_string($until) && $until !== '' && $until > $now->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $user */
    private function countFailure(
        array $user,
        HospitalSettings $settings,
        \DateTimeImmutable $now,
        string $username,
        ?string $ip,
    ): void {
        $attempts = ((int) ($user['failed_attempts'] ?? 0)) + 1;
        $locked   = null;

        if ($attempts >= $settings->maxLoginAttempts()) {
            $locked = $now->modify(sprintf('+%d minutes', $settings->lockoutMinutes()))->format('Y-m-d H:i:s');

            $this->audit->record(
                $user['branch_id'] ?? null, (string) $user['id'], $username, 'login.locked_out',
                'user', (string) $user['id'], ['attempts' => $attempts], $ip, $now->format('Y-m-d H:i:s'),
            );
        }

        $this->users->recordFailedLogin((string) $user['id'], $attempts, $locked, $now->format('Y-m-d H:i:s'));
    }
}
