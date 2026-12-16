<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_users`, `hms_user_roles` and `hms_sessions` — the three tables behind
 * SRS 3.1, 3.4 and 5.11.
 *
 * NOTHING HERE EVER RETURNS A PASSWORD HASH except {@see findForLogin()}, which
 * is the one caller that needs to verify one. Every other read lists the
 * columns it wants, so a hash cannot reach a JSON response by somebody adding
 * `SELECT *` to a listing.
 *
 * The lockout counter (3.4) lives on the row rather than in memory, so it
 * survives the branch server restarting — which 2.3 requires it to do
 * automatically after a power cut.
 */
final class UserRepository extends HospitalRepository
{
    /**
     * The columns safe to hand to a client.
     *
     * `email` is in here and `password_hash` is not, which is the whole
     * distinction: an address is how a hospital reaches its own staff and is
     * shown on the staff screen, while a hash is a credential and leaves this
     * class through {@see findForLogin()} alone.
     */
    private const string SAFE = 'id, username, full_name, phone, email, branch_id, is_active, failed_attempts,'
        . ' locked_until, last_login_at, must_change_password, created_at, updated_at, rev, is_voided';

    private const array BOOLEANS = ['is_active', 'must_change_password'];
    private const array INTEGERS = ['failed_attempts'];

    protected function table(): string
    {
        return 'hms_users';
    }

    /**
     * The row a login attempt is checked against — the ONE read that returns
     * the hash.
     *
     * Not scoped to a branch: a user signs in before anything knows which
     * branch they belong to, and their branch comes off their own row.
     *
     * @return array<string, mixed>|null
     */
    public function findForLogin(string $username): ?array
    {
        return $this->guard('read a user for sign-in', function () use ($username): ?array {
            $row = $this->db->queryOne(
                'SELECT id, username, password_hash, full_name, branch_id, is_active, failed_attempts,'
                . ' locked_until, must_change_password'
                . ' FROM hms_users WHERE username = :username AND is_voided = :live',
                ['username' => strtolower(trim($username)), 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, self::BOOLEANS, self::INTEGERS);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return $this->guard('read a user', function () use ($id): ?array {
            $row = $this->db->queryOne(
                'SELECT ' . self::SAFE . ' FROM hms_users WHERE id = :id AND is_voided = :live',
                ['id' => $id, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, self::BOOLEANS, self::INTEGERS);
        });
    }

    /** @return list<array<string, mixed>> */
    public function listFor(?string $branchId): array
    {
        return $this->guard('list users', function () use ($branchId): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll(
                $this->db->query(
                    'SELECT ' . self::SAFE . ' FROM hms_users WHERE ' . $where . ' ORDER BY full_name ASC',
                    $params,
                ),
                self::BOOLEANS,
                self::INTEGERS,
            );
        });
    }

    /**
     * The people at this branch who hold one role, for choosing between.
     *
     * Narrower than {@see listFor()} on purpose, and not a filter on it: this
     * answers a PICKER on a form that reception fills in, so it returns only
     * what a picker draws — an id and a name — and only accounts that can
     * actually be chosen. Suspended accounts are left out because assigning a
     * visit to somebody who cannot sign in produces a visit nobody is coming
     * for.
     *
     * `$role` is never interpolated; it is bound. The roles come from a PHP
     * enum, but this method is one `::` away from a request parameter and a
     * repository should not depend on who remembered that.
     *
     * @return list<array{id: string, full_name: string, username: string}>
     */
    public function listByRole(?string $branchId, string $role): array
    {
        return $this->guard('list users holding a role', function () use ($branchId, $role): array {
            [$where, $params] = $this->liveIn($branchId, 'u');

            $params['role']      = $role;
            $params['role_live'] = 0;
            $params['active']    = 1;

            $rows = $this->db->query(
                'SELECT u.id, u.full_name, u.username'
                . ' FROM hms_users u'
                . ' INNER JOIN hms_user_roles r ON r.user_id = u.id'
                . ' WHERE ' . $where
                . ' AND r.role = :role AND r.is_voided = :role_live AND u.is_active = :active'
                . ' ORDER BY u.full_name ASC',
                $params,
            );

            return array_map(static fn(array $row): array => [
                'id'        => (string) $row['id'],
                'full_name' => (string) $row['full_name'],
                'username'  => (string) $row['username'],
            ], $rows);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a user', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a user', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function void(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('deactivate a user', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    /**
     * 3.4: "Lock after 5 wrong attempts for 10 minutes."
     *
     * Written OUTSIDE the caller's transaction and with no revision: a failed
     * sign-in must be recorded even though the request it belongs to is about
     * to be refused, and the lockout is a local safety measure that has no
     * meaning at another branch.
     */
    public function recordFailedLogin(string $id, int $attempts, ?string $lockedUntil, string $now): void
    {
        $this->guard('record a failed sign-in', function () use ($id, $attempts, $lockedUntil, $now): void {
            $this->db->execute(
                'UPDATE hms_users SET failed_attempts = :attempts, locked_until = :locked, updated_at = :now'
                . ' WHERE id = :id',
                ['attempts' => $attempts, 'locked' => $lockedUntil, 'now' => $now, 'id' => $id],
            );
        });
    }

    public function recordSuccessfulLogin(string $id, string $now): void
    {
        $this->guard('record a sign-in', function () use ($id, $now): void {
            $this->db->execute(
                'UPDATE hms_users SET failed_attempts = :zero, locked_until = :cleared, last_login_at = :now,'
                . ' updated_at = :now2 WHERE id = :id',
                ['zero' => 0, 'cleared' => null, 'now' => $now, 'now2' => $now, 'id' => $id],
            );
        });
    }

    // ── Roles ────────────────────────────────────────────────────────────────

    /** @return list<string> */
    public function rolesOf(string $userId): array
    {
        return $this->guard('read a user\'s roles', function () use ($userId): array {
            $rows = $this->db->query(
                'SELECT role FROM hms_user_roles WHERE user_id = :user AND is_voided = :live ORDER BY role ASC',
                ['user' => $userId, 'live' => 0],
            );

            return array_map(static fn(array $r): string => (string) $r['role'], $rows);
        });
    }

    /**
     * Replace a user's roles wholesale.
     *
     * The old rows are VOIDED rather than deleted (6.1) and the new ones
     * inserted, so the change travels to the cloud: a DELETE would simply stop
     * appearing in pull pages and the cloud would keep granting the role for
     * ever.
     *
     * ── WHY THIS IS A DIFF AND NOT "VOID EVERYTHING, INSERT EVERYTHING" ────
     * That is what it used to be, and the two halves of this module's own
     * design contradict each other on it. `hms_user_roles` carries
     * `UNIQUE (user_id, role)` — `uq_hms_user_role`, see the tenant template —
     * and a void does NOT remove the row. So the insert that followed the void
     * collided with the row it had just voided, and the whole write rolled
     * back with "Updating a user could not be completed."
     *
     * That made every one of these fail, permanently:
     *
     *   nurse → nurse        saving any OTHER field, because a form posts the
     *                        role box on every save
     *   nurse → cashier → nurse   re-granting a role somebody once held
     *   cashier → cashier    reactivating a suspended account in one step
     *
     * `createUser` never hit it (a new user has no rows yet), which is why it
     * survived to be found from the console's staff screen.
     *
     * So: roles no longer wanted are voided, roles newly wanted are inserted,
     * and a role whose row EXISTS but is voided is REVIVED — restamped, so the
     * un-void takes a fresh revision and travels. SYNC-4 pulls by revision, so
     * a row un-voided without moving `rev` would stay voided at the branch and
     * live only here. A role already held is left alone rather than
     * re-stamped: nothing about it changed, and bumping its revision would
     * push a no-op to every branch on every save of the name field.
     *
     * @param list<array{id: string, role: string}> $roles
     */
    public function replaceRoles(string $userId, array $roles, WriteStamp $stamp): void
    {
        $this->guard('set a user\'s roles', function () use ($userId, $roles, $stamp): void {
            // VOIDED ROWS INCLUDED — they are the ones the unique index is
            // about. Reading only the live rows is what the broken version
            // effectively did.
            $existing = [];

            foreach ($this->db->query(
                'SELECT id, role, is_voided FROM hms_user_roles WHERE user_id = :user',
                ['user' => $userId],
            ) as $row) {
                $existing[(string) $row['role']] = $row;
            }

            $wanted = [];

            foreach ($roles as $role) {
                $wanted[(string) $role['role']] = $role;
            }

            foreach ($existing as $role => $row) {
                if (!isset($wanted[$role]) && (int) $row['is_voided'] === 0) {
                    $this->voidRow((string) $row['id'], 'Roles reassigned', $stamp, 'hms_user_roles');
                }
            }

            foreach ($wanted as $role => $spec) {
                $row = $existing[$role] ?? null;

                if ($row === null) {
                    $this->insertRow(
                        ['id' => $spec['id'], 'user_id' => $userId, 'role' => $role],
                        $stamp,
                        'hms_user_roles',
                    );

                    continue;
                }

                if ((int) $row['is_voided'] === 0) {
                    continue;
                }

                // Revived on the ROW THAT EXISTS, keeping its id. The caller
                // minted a fresh uuid for this role; using it would be a
                // second row for the same pair, which is the collision this
                // method exists to avoid.
                $this->updateRow(
                    (string) $row['id'],
                    ['is_voided' => 0, 'void_reason' => null, 'voided_by' => null, 'voided_at' => null],
                    $stamp,
                    'hms_user_roles',
                );
            }
        });
    }

    // ── Sessions ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function openSession(array $columns, WriteStamp $stamp): void
    {
        $this->guard('open a session', fn() => $this->insertRow($columns, $stamp, 'hms_sessions'));
    }

    /**
     * The live session behind a token, with its user and roles.
     *
     * Looked up by the token's SHA-256 digest, never the token: a stolen
     * database must not be a stolen set of live logins. The digest is a
     * constant-length hex string and is bound, so there is nothing to compare
     * in PHP and no timing signal to leak.
     *
     * @return array<string, mixed>|null
     */
    public function findSession(string $tokenHash, string $now): ?array
    {
        return $this->guard('read a session', function () use ($tokenHash, $now): ?array {
            $row = $this->db->queryOne(
                'SELECT s.id AS session_id, s.user_id, s.expires_at, s.last_seen_at,'
                . ' u.username, u.full_name, u.branch_id, u.is_active, u.must_change_password'
                . ' FROM hms_sessions s'
                . ' INNER JOIN hms_users u ON u.id = s.user_id'
                . ' WHERE s.token_hash = :hash AND s.ended_at IS NULL AND s.expires_at > :now'
                . '   AND s.is_voided = :live AND u.is_voided = :live2',
                ['hash' => $tokenHash, 'now' => $now, 'live' => 0, 'live2' => 0],
            );

            return $row === null ? null : self::normalise($row, ['is_active', 'must_change_password']);
        });
    }

    /**
     * 3.4: "Auto-logout after a configurable idle time (default 15 minutes)."
     *
     * Touched on every authenticated request, outside any transaction and with
     * no revision — it is local bookkeeping, and it must not make a read-only
     * request into a write that can fail.
     */
    public function touchSession(string $sessionId, string $now, string $expiresAt): void
    {
        $this->guard('extend a session', function () use ($sessionId, $now, $expiresAt): void {
            $this->db->execute(
                'UPDATE hms_sessions SET last_seen_at = :now, expires_at = :expires, updated_at = :now2'
                . ' WHERE id = :id',
                ['now' => $now, 'expires' => $expiresAt, 'now2' => $now, 'id' => $sessionId],
            );
        });
    }

    public function endSession(string $sessionId, string $now): void
    {
        $this->guard('end a session', function () use ($sessionId, $now): void {
            $this->db->execute(
                'UPDATE hms_sessions SET ended_at = :now, updated_at = :now2 WHERE id = :id AND ended_at IS NULL',
                ['now' => $now, 'now2' => $now, 'id' => $sessionId],
            );
        });
    }

    /** Sign a user out everywhere — on a password change, or when an admin disables them. */
    public function endAllSessions(string $userId, string $now): void
    {
        $this->guard('end a user\'s sessions', function () use ($userId, $now): void {
            $this->db->execute(
                'UPDATE hms_sessions SET ended_at = :now, updated_at = :now2'
                . ' WHERE user_id = :user AND ended_at IS NULL',
                ['now' => $now, 'now2' => $now, 'user' => $userId],
            );
        });
    }

    /** 8.3: "staff on shift" — who is signed in at this branch right now. */
    public function activeSessionCount(?string $branchId, string $now): int
    {
        return $this->guard('count active sessions', function () use ($branchId, $now): int {
            $sql = 'SELECT COUNT(DISTINCT s.user_id) AS total FROM hms_sessions s'
                 . ' INNER JOIN hms_users u ON u.id = s.user_id'
                 . ' WHERE s.ended_at IS NULL AND s.expires_at > :now AND s.is_voided = :live';

            $params = ['now' => $now, 'live' => 0];

            if ($branchId !== null) {
                $sql .= ' AND u.branch_id = :branch';
                $params['branch'] = $branchId;
            }

            return (int) ($this->db->queryOne($sql, $params)['total'] ?? 0);
        });
    }

    // ───────────────────────────────── password setup and reset tokens ──
    //
    // `hms_password_resets` is the fourth table this repository owns, and like
    // `hms_sessions` it DOES NOT SYNC — it is absent from SyncCatalogue, so a
    // live setup link exists in exactly one database. The migration
    // 2026_12_14_000001 says why.
    //
    // Every read below is BY DIGEST. The raw token is never stored, never
    // logged, and never compared in PHP against a stored value — so there is
    // no timing signal, and a stolen database is not a set of live links.

    /**
     * The account an address belongs to — the "I forgot my password" lookup.
     *
     * Lower-cased on the way in because that is how addresses are stored: one
     * typed `Owner@Clinic.test` into a reset form must find the row written as
     * `owner@clinic.test`, or the feature silently does nothing for half the
     * people who use it.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return $this->guard('read a user by email', function () use ($email): ?array {
            $email = strtolower(trim($email));

            if ($email === '') {
                return null;
            }

            $row = $this->db->queryOne(
                'SELECT ' . self::SAFE . ' FROM hms_users'
                . ' WHERE email = :email AND is_voided = :live',
                ['email' => $email, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, self::BOOLEANS, self::INTEGERS);
        });
    }

    /** @param array<string, mixed> $columns */
    public function openReset(array $columns, WriteStamp $stamp): void
    {
        $this->guard(
            'issue a password link',
            fn() => $this->insertRow($columns, $stamp, 'hms_password_resets'),
        );
    }

    /**
     * The LIVE token behind a digest, with the account it belongs to.
     *
     * "Live" is three conditions and all three are in the WHERE rather than in
     * PHP afterwards: not yet redeemed, not yet expired, not voided. A check
     * made after the read is a check somebody can forget to make.
     *
     * The ACCOUNT must be live too. An owner deactivated between the mail going
     * out and the link being opened must not be able to set a password and walk
     * back in.
     *
     * @return array<string, mixed>|null
     */
    public function findReset(string $tokenHash, string $now): ?array
    {
        return $this->guard('read a password link', function () use ($tokenHash, $now): ?array {
            $row = $this->db->queryOne(
                'SELECT r.id AS reset_id, r.user_id, r.purpose, r.expires_at,'
                . ' u.username, u.full_name, u.email, u.branch_id, u.is_active'
                . ' FROM hms_password_resets r'
                . ' INNER JOIN hms_users u ON u.id = r.user_id'
                . ' WHERE r.token_hash = :hash AND r.used_at IS NULL AND r.expires_at > :now'
                . '   AND r.is_voided = :live AND u.is_voided = :live2 AND u.is_active = :active',
                ['hash' => $tokenHash, 'now' => $now, 'live' => 0, 'live2' => 0, 'active' => 1],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /**
     * Mark one token redeemed.
     *
     * Single use is enforced HERE, in the UPDATE's own WHERE clause, and not by
     * the caller having read `used_at` a moment earlier: two browsers opening
     * the same link at the same instant must not both succeed, and the affected
     * row count is what tells the caller which one did.
     *
     * Returns 1 when this call redeemed it, 0 when it was already spent.
     */
    public function redeemReset(string $resetId, string $now): int
    {
        return $this->guard(
            'redeem a password link',
            fn(): int => $this->db->execute(
                'UPDATE hms_password_resets SET used_at = :now, updated_at = :now2'
                . ' WHERE id = :id AND used_at IS NULL',
                ['now' => $now, 'now2' => $now, 'id' => $resetId],
            ),
        );
    }

    /**
     * Retire every outstanding link for one account.
     *
     * Called when a new link is issued, and again once a password is set — so
     * an older mail (forwarded, left open in an inbox, or sent to an address
     * that turned out to be wrong) stops working the moment a newer one exists.
     */
    public function retireResets(string $userId, string $now): void
    {
        $this->guard('retire password links', function () use ($userId, $now): void {
            $this->db->execute(
                'UPDATE hms_password_resets SET used_at = :now, updated_at = :now2'
                . ' WHERE user_id = :user AND used_at IS NULL',
                ['now' => $now, 'now2' => $now, 'user' => $userId],
            );
        });
    }

    /**
     * How many links this account has asked for since a moment.
     *
     * The per-ACCOUNT half of the rate guard. The per-IP half is the `throttle`
     * route filter, and neither replaces the other: throttling alone lets one
     * caller spread requests across a hospital's whole staff list from a single
     * address, and this alone lets a botnet ask once per address per account.
     */
    public function resetsSince(string $userId, string $since): int
    {
        return $this->guard('count password links', function () use ($userId, $since): int {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_password_resets'
                . ' WHERE user_id = :user AND created_at > :since',
                ['user' => $userId, 'since' => $since],
            );

            return (int) ($row['total'] ?? 0);
        });
    }
}
