<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\AdminServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\BranchDetails;
use Plugins\Hospital\Domain\Services\ShiftWindow;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;

/**
 * SRS 5.11 — administration.
 *
 * TWO RULES ARE ENFORCED HERE AND NOWHERE ELSE
 * --------------------------------------------
 * 1. "branch only" (3.2). A Branch Admin manages their own branch's users and
 *    settings; only the Owner crosses branches and only the Owner creates one
 *    (FR-11.3). {@see assertReachable()} is where that is decided, so there is
 *    one place to read and one place to get it right.
 *
 * 2. Only the Owner may grant the Owner role. An admin who could promote
 *    themselves has, in effect, the Owner role already — which would make the
 *    whole 3.2 matrix a formality.
 */
final readonly class AdminService implements AdminServiceContract
{
    public function __construct(
        private UserRepository $users,
        private BranchRepository $branches,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function users(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::View);

        $list = $this->users->listFor($context->branchFilterFor('admin'));

        return array_map(function (array $user): array {
            $user['roles'] = $this->users->rolesOf((string) $user['id']);

            return $user;
        }, $list);
    }

    public function createUser(HospitalContext $context, array $input): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $username = strtolower(Input::string($input, 'username', 64));

        if (preg_match('/^[a-z0-9._-]{3,64}$/', $username) !== 1) {
            throw Input::refuse('username', 'Use 3 to 64 letters, digits, dots, dashes or underscores.');
        }

        if ($this->users->findForLogin($username) !== null) {
            throw Input::refuse('username', 'That username is already taken.');
        }

        $password = (string) ($input['password'] ?? '');

        if (mb_strlen($password) < 8) {
            throw Input::refuse('password', 'Use at least 8 characters.');
        }

        $roles    = $this->rolesFrom($context, $input);
        $branchId = $this->resolveBranch($context, $input);
        $email    = $this->emailFrom($input);

        // Checked BEFORE the insert so the refusal names the field. Left to
        // the unique index, a taken address surfaces as a driver error that
        // says "uq_hms_user_email" to a receptionist.
        if ($email !== null && $this->users->findByEmail($email) !== null) {
            throw Input::refuse('email', 'Another account already uses that address.');
        }

        $userId = $this->work->write($context, 'Creating a user', function (WriteStamp $stamp) use ($username, $password, $input, $roles, $branchId, $email): string {
            $id = Uuid::v4()->value;

            // The stamp carries the ACTING admin's branch. A user created for
            // another branch needs their own, so `branch_id` is named in the
            // columns — those win over the stamp's defaults, because
            // WriteStamp::insertColumns() is merged UNDER them.
            $this->users->insert([
                'id'                   => $id,
                'branch_id'            => $branchId,
                'username'             => $username,
                'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
                'full_name'            => Input::string($input, 'full_name', 160),
                'phone'                => Input::optionalString($input, 'phone', 40),
                // Nullable on purpose. A hospital that sends no mail has no
                // reason to collect addresses, and the handover-password flow
                // below works exactly as it always has without one.
                'email'                => $email,
                'is_active'            => 1,
                'failed_attempts'      => 0,
                'locked_until'         => null,
                'last_login_at'        => null,
                // The administrator typed this password, so the user must
                // replace it with one only they know.
                'must_change_password' => 1,
            ], $stamp);

            $this->users->replaceRoles(
                $id,
                array_map(static fn(Role $r): array => ['id' => Uuid::v4()->value, 'role' => $r->value], $roles),
                $stamp,
            );

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'user.created',
            'user', $userId,
            ['username' => $username, 'roles' => array_map(static fn(Role $r): string => $r->value, $roles)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->userWithRoles($userId);
    }

    /**
     * A usable address, or null when none was given.
     *
     * Lower-cased, because the lookup is a plain equality on an indexed
     * column: stored as typed, an address entered `Owner@Clinic.test` on
     * Tuesday and `owner@clinic.test` on Friday would be two accounts on
     * MySQL's default collation and one on another — and a reset request
     * would find neither reliably.
     *
     * 190 characters because that is the column, which is itself the largest
     * width a utf8mb4 unique index takes on MySQL's older default row format.
     *
     * @param array<string, mixed> $input
     */
    private function emailFrom(array $input): ?string
    {
        $email = Input::optionalString($input, 'email', 190);

        if ($email === null) {
            return null;
        }

        $email = strtolower($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw Input::refuse('email', 'That does not look like an email address.');
        }

        return $email;
    }

    public function updateUser(HospitalContext $context, string $id, array $changes): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $user = $this->requireUser($context, $id);

        $columns = [];

        foreach (['full_name' => 160, 'phone' => 40] as $field => $max) {
            if (\array_key_exists($field, $changes)) {
                $columns[$field] = $field === 'full_name'
                    ? Input::string($changes, $field, $max)
                    : Input::optionalString($changes, $field, $max);
            }
        }

        if (\array_key_exists('email', $changes)) {
            $email = $this->emailFrom($changes);

            // An address moving between accounts is ordinary — somebody
            // leaves, their replacement inherits the clinic mailbox — so the
            // check has to allow the row that already holds it to keep it.
            if ($email !== null) {
                $holder = $this->users->findByEmail($email);

                if ($holder !== null && (string) $holder['id'] !== (string) $user['id']) {
                    throw Input::refuse('email', 'Another account already uses that address.');
                }
            }

            // An explicit null CLEARS it, which is the only way to take an
            // address off an account — and taking it off is what stops a
            // mailbox somebody no longer controls being able to reset it.
            $columns['email'] = $email;
        }

        $deactivating = false;

        if (\array_key_exists('is_active', $changes)) {
            $active = Input::bool($changes, 'is_active', default: true);

            if (!$active && (string) $user['id'] === $context->userId) {
                // Locking yourself out of the only administrator account on a
                // branch server with no internet is not recoverable from the
                // screen you did it on.
                throw new \DomainException('You cannot deactivate your own account.');
            }

            $columns['is_active'] = $active ? 1 : 0;
            $deactivating         = !$active;
        }

        $roles = \array_key_exists('roles', $changes) ? $this->rolesFrom($context, $changes) : null;

        if ($columns === [] && $roles === null) {
            return $this->userWithRoles($id);
        }

        $this->work->write($context, 'Updating a user', function (WriteStamp $stamp) use ($id, $columns, $roles): void {
            if ($columns !== []) {
                $this->users->update($id, $columns, $stamp);
            }

            if ($roles !== null) {
                $this->users->replaceRoles(
                    $id,
                    array_map(static fn(Role $r): array => ['id' => Uuid::v4()->value, 'role' => $r->value], $roles),
                    $stamp,
                );
            }
        });

        // A user who has just lost their roles, or been switched off, must not
        // keep working on the session they already hold.
        if ($deactivating || $roles !== null) {
            $this->users->endAllSessions($id, $this->work->stampedNow());
        }

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'user.updated',
            'user', $id, ['changed' => array_keys($columns), 'roles_changed' => $roles !== null],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->userWithRoles($id);
    }

    public function resetPassword(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $this->requireUser($context, $id);

        $password = (string) ($input['password'] ?? '');

        if (mb_strlen($password) < 8) {
            throw Input::refuse('password', 'Use at least 8 characters.');
        }

        $this->work->write($context, 'Resetting a password', function (WriteStamp $stamp) use ($id, $password): void {
            $this->users->update($id, [
                'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => 1,
                'failed_attempts'      => 0,
                'locked_until'         => null,
            ], $stamp);
        });

        $this->users->endAllSessions($id, $this->work->stampedNow());

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'user.password_reset',
            'user', $id, [], $context->ip, $this->work->stampedNow(),
        );

        return $this->userWithRoles($id);
    }

    public function unlockUser(HospitalContext $context, string $id): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $this->requireUser($context, $id);

        $this->work->write($context, 'Unlocking a user', function (WriteStamp $stamp) use ($id): void {
            $this->users->update($id, ['failed_attempts' => 0, 'locked_until' => null], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'user.unlocked',
            'user', $id, [], $context->ip, $this->work->stampedNow(),
        );

        return $this->userWithRoles($id);
    }

    public function settings(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::View);

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        return [
            // The RESOLVED values, which is what a screen must show: a blank
            // field would read as "no receipt footer" when the environment is
            // supplying one.
            'resolved' => $settings->toArray(),
            // And the raw overrides, so the screen can tell "set here" from
            // "inherited" and offer a reset.
            'stored'   => $settings->all(),
        ];
    }

    public function saveSettings(HospitalContext $context, array $input): array
    {
        $context->assertCan('admin', AccessLevel::All);

        $pairs   = \is_array($input['settings'] ?? null) ? $input['settings'] : $input;
        $saved   = [];
        $unknown = [];

        foreach ($pairs as $key => $value) {
            $key = trim((string) $key);

            // A key the module does not READ is not a setting. This used to
            // accept anything shaped like `a.b`, so `recipt.footer` was
            // validated, stored, audited and answered 200 — and then read by
            // nobody, for ever. The administrator saw the save succeed and had
            // no way to learn the receipt footer was still the default.
            //
            // The envelope carries the whole form, so a key that is simply not
            // a setting (a CSRF field, the submit button) must not fail the
            // save; only something that LOOKS like a setting and is not gets
            // named back, because that is the typo worth hearing about.
            if (!HospitalSettings::knows($key)) {
                if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $key) === 1) {
                    $unknown[] = $key;
                }

                continue;
            }

            $this->validateSetting($key, $value);
            $saved[$key] = $value;
        }

        if ($unknown !== []) {
            throw Input::refuse(
                'settings',
                \count($unknown) === 1
                    ? sprintf('There is no setting called "%s".', $unknown[0])
                    : sprintf('There are no settings called %s.', '"' . implode('", "', $unknown) . '"'),
            );
        }

        if ($saved === []) {
            throw Input::refuse('settings', 'Nothing recognisable to save.');
        }

        $this->work->write($context, 'Saving settings', function (WriteStamp $stamp) use ($context, $saved): void {
            foreach ($saved as $key => $value) {
                $this->settingsRepository->put($context->branchId, $key, $value, $stamp);
            }
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'settings.saved',
            'settings', null, ['keys' => array_keys($saved)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->settings($context);
    }

    public function branches(HospitalContext $context): array
    {
        $context->assertCan('admin', AccessLevel::View);

        $all = $this->branches->all(activeOnly: false);

        if ($context->scopeFor('admin') === Scope::Global) {
            return $all;
        }

        // 3.2's "branch only": an admin sees their own and nothing else.
        return array_values(array_filter(
            $all,
            static fn(array $branch): bool => (string) $branch['id'] === (string) $context->branchId,
        ));
    }

    public function createBranch(HospitalContext $context, array $input): array
    {
        // FR-11.3: "Manage branches (Owner only)."
        if ($context->scopeFor('admin') !== Scope::Global) {
            throw new ServiceException(
                'Only the owner can create a branch.',
                layer: 'service.hospital.admin',
                code:  403,
            );
        }

        // ONE definition of what a branch row looks like, shared with the
        // platform operator's path — see {@see BranchDetails}. The duplicate
        // check stays here because it needs the repository, which a Domain
        // class may not hold.
        $clean = BranchDetails::clean($input);
        $code  = $clean['code'];

        if ($this->branches->findByCode($code) !== null) {
            throw Input::refuse('code', 'That branch code is already in use.');
        }

        $branchId = $this->work->write($context, 'Creating a branch', function (WriteStamp $stamp) use ($clean): string {
            $id = Uuid::v4()->value;

            $this->branches->insert([
                'id'        => $id,
                'code'      => $clean['code'],
                'name'      => $clean['name'],
                'address'   => $clean['address'],
                'phone'     => $clean['phone'],
                'is_active' => 1,
            ], $stamp);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'branch.created',
            'branch', $branchId, ['code' => $code],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->branches->find($branchId) ?? [];
    }

    public function issueBranchSyncKey(HospitalContext $context, string $id): array
    {
        $context->assertCan('admin', AccessLevel::All);
        $this->assertReachable($context, $id);

        // Global scope only. A branch administrator minting the credential its
        // own server authenticates with is a branch administrator who can
        // decide what the cloud believes about their branch.
        if ($context->scopeFor('admin') !== Scope::Global) {
            throw new ServiceException(
                'Only an owner can issue a branch synchronisation key.',
                layer: 'service.hospital.admin',
                code:  403,
            );
        }

        $branch = $this->branches->find($id);

        if ($branch === null) {
            throw new \DomainException('There is no such branch.');
        }

        // 256 bits, shown ONCE. Only the digest is stored, so this is the only
        // moment the key exists anywhere a person can read it — the same
        // arrangement as a session token, and for the same reason: a copy of
        // this database must not be a set of working credentials.
        $key = bin2hex(random_bytes(32));

        $this->work->write($context, 'Issuing a branch sync key', function (WriteStamp $stamp) use ($id, $key): void {
            $this->branches->update($id, ['sync_key_hash' => hash('sha256', $key)], $stamp);
        });

        // The KEY is never audited — only that one was issued, by whom, for
        // which branch. An audit log that records credentials is a credential
        // store that everybody can read.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'branch.sync_key_issued',
            'branch', $id, ['code' => (string) $branch['code']], $context->ip, $this->work->stampedNow(),
        );

        return [
            'branch' => $this->branches->find($id) ?? [],
            // Named so nobody mistakes it for something they can fetch again.
            'key'    => $key,
            'notice' => 'Copy this key into that branch server\'s HMS_SYNC_KEY now. '
                . 'It cannot be shown again; issuing another replaces it.',
        ];
    }

    public function updateBranch(HospitalContext $context, string $id, array $changes): array
    {
        $context->assertCan('admin', AccessLevel::All);
        $this->assertReachable($context, $id);

        $columns = [];

        foreach (['name' => 160, 'address' => 255, 'phone' => 40] as $field => $max) {
            if (\array_key_exists($field, $changes)) {
                $columns[$field] = $field === 'name'
                    ? Input::string($changes, $field, $max)
                    : Input::optionalString($changes, $field, $max);
            }
        }

        if (\array_key_exists('is_active', $changes)) {
            // OWNER ONLY, AND REFUSED RATHER THAN IGNORED.
            //
            // This used to apply the change for a Global scope and drop it
            // silently for anybody else. The branch administrator it was aimed
            // at passes `hms.can:admin,all` — the matrix gives role `admin` an
            // `A` on module `admin` — so the console drew the control for them,
            // the service quietly discarded it, and the form reported "Branch
            // updated." A branch administrator could close a branch, be told it
            // worked, and leave it open to new work.
            //
            // issueBranchSyncKey() throws in exactly this situation, and that
            // is the right shape: a rule worth enforcing is worth saying out
            // loud. An operator who is refused goes and finds the owner; an
            // operator who is ignored does not know there is anything to do.
            //
            // Only a DELIBERATE choice gets here. The console omits a field the
            // operator left untouched (TenantConsole::payload()), so the key is
            // absent unless somebody actually picked Open or Closed — editing
            // only the phone number still works for a branch administrator.
            if ($context->scopeFor('admin') !== Scope::Global) {
                throw new ServiceException(
                    'Only an owner can open or close a branch.',
                    layer: 'service.hospital.admin',
                    code:  403,
                );
            }

            $columns['is_active'] = Input::bool($changes, 'is_active', default: true) ? 1 : 0;
        }

        // The CODE is deliberately not updatable. It prefixes every printed
        // number already issued here (6.3); changing it would leave yesterday's
        // receipts and today's in two unrelated series with no way to tell
        // which branch either belonged to.
        if ($columns === []) {
            return $this->branches->find($id) ?? [];
        }

        $this->work->write($context, 'Updating a branch', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->branches->update($id, $columns, $stamp);
        });

        return $this->branches->find($id) ?? [];
    }

    public function auditLog(HospitalContext $context, array $filters): array
    {
        $context->assertCan('admin', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);

        $result = $this->audit->search(
            $context->branchFilterFor('admin'),
            [
                'user_id' => $filters['user_id'] ?? null,
                'action'  => $filters['action'] ?? null,
                'entity'  => $filters['entity'] ?? null,
                'from'    => Input::date($filters, 'from', required: false),
                'to'      => Input::date($filters, 'to', required: false),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function notifications(HospitalContext $context): array
    {
        // Deliberately ungated: 5.12's notices are addressed to a ROLE, and
        // every role gets some. The query itself only returns what is addressed
        // to this person's roles or to them by name.
        return $this->audit->unreadFor(
            $context->branchId,
            $context->userId,
            array_map(static fn(Role $r): string => $r->value, $context->roles),
        );
    }

    /**
     * How many of those are waiting, for the chip beside the menu row.
     *
     * Ungated for the same reason {@see notifications()} is, and answering the
     * same query — a count rather than the rows, because this is asked on
     * every page render and polled from every open tab, and because the rows
     * stop at fifty.
     */
    public function unreadNotificationCount(HospitalContext $context): int
    {
        return $this->audit->unreadCountFor(
            $context->branchId,
            $context->userId,
            array_map(static fn(Role $r): string => $r->value, $context->roles),
        );
    }

    public function markNotificationRead(HospitalContext $context, string $id): void
    {
        $this->audit->markRead($id, $context->userId, $this->work->stampedNow());
    }

    /**
     * @param  array<string, mixed> $input
     * @return list<Role>
     */
    private function rolesFrom(HospitalContext $context, array $input): array
    {
        $raw = $input['roles'] ?? [];

        if (\is_string($raw)) {
            $raw = array_filter(array_map('trim', explode(',', $raw)));
        }

        if (!\is_array($raw) || $raw === []) {
            throw Input::refuse('roles', 'Give the user at least one role.');
        }

        $roles = [];

        foreach ($raw as $value) {
            $role = Role::parse((string) $value);

            // See the class note: only an Owner may grant Owner.
            if ($role === Role::Owner && $context->scopeFor('admin') !== Scope::Global) {
                throw Input::refuse('roles', 'Only the owner can grant the owner role.');
            }

            $roles[] = $role;
        }

        return array_values(array_unique($roles, SORT_REGULAR));
    }

    private function resolveBranch(HospitalContext $context, array $input): ?string
    {
        $requested = Input::optionalUuid($input, 'branch_id');

        if ($requested === null) {
            return $context->branchId;
        }

        $this->assertReachable($context, $requested);

        return $requested;
    }

    private function assertReachable(HospitalContext $context, string $branchId): void
    {
        if ($context->scopeFor('admin') === Scope::Global) {
            return;
        }

        if ($branchId !== (string) $context->branchId) {
            throw new ServiceException(
                'You can only manage your own branch.',
                layer: 'service.hospital.admin',
                code:  403,
            );
        }
    }

    /** @return array<string, mixed> */
    private function requireUser(HospitalContext $context, string $id): array
    {
        $user = $this->users->find($id);

        if ($user === null) {
            throw new ServiceException('That user was not found.', layer: 'service.hospital.admin', code: 404);
        }

        if ($user['branch_id'] !== null) {
            $this->assertReachable($context, (string) $user['branch_id']);
        }

        return $user;
    }

    /** @return array<string, mixed> */
    private function userWithRoles(string $id): array
    {
        $user = $this->users->find($id) ?? [];
        $user['roles'] = $this->users->rolesOf($id);

        return $user;
    }

    /**
     * Refuse a setting whose value would break something at read time.
     *
     * The two shift boundaries are the ones that matter: a malformed one is
     * caught by {@see HospitalSettings} and silently replaced with the default,
     * so without this check an administrator would type "8am", see it saved,
     * and never learn that the hospital is still running 08:00.
     */
    private function validateSetting(string $key, mixed $value): void
    {
        if ($key === 'shift.day_start' || $key === 'shift.night_start') {
            try {
                $key === 'shift.day_start'
                    ? ShiftWindow::of((string) $value, '20:00')
                    : ShiftWindow::of('08:00', (string) $value);
            } catch (\DomainException $e) {
                throw Input::refuse($key, $e->getMessage());
            }
        }

        if ($key === 'vitals.ranges' && !\is_array($value)) {
            throw Input::refuse($key, 'Expected a set of ranges, one per measurement.');
        }
    }
}
