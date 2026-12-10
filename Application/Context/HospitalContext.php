<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Context;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use Plugins\Hospital\Domain\Services\PermissionMatrix;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Grant;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;

/**
 * Who is acting, at which branch, on which shift.
 *
 * SRS 3: "Every action is tied to a logged-in user and a shift, so the owner
 * can see who sold or recorded what and when." This is that tie, made explicit:
 * every service method takes one, so there is no path through this module where
 * a write happens and nobody can say who did it.
 *
 * WHY THIS AND NOT THE KERNEL'S Identity
 * --------------------------------------
 * The kernel's Identity describes whoever the platform authenticated. This
 * module authenticates its OWN users (3.4, 2.2: "username and password hashed
 * with bcrypt or Argon2"), against its own `hms_users` table, because the
 * product is a desktop client talking to a branch server that must work with no
 * internet and no identity provider. The roles that matter here are the SRS 3.1
 * roles, and they live in `hms_user_roles`.
 *
 * WHY IT IS PASSED, NOT RESOLVED FROM THE CONTAINER
 * -------------------------------------------------
 * The context is attached by a route filter, which runs at `after.load` —
 * AFTER the module's bindings were registered. A container binding that read it
 * would capture the request as it was BEFORE the filter ran, and `Request` is
 * immutable, so it would silently resolve a context that is always null. The
 * controller reads it off the request it was handed and passes it down; that is
 * translation, which is a controller's whole job.
 */
final readonly class HospitalContext
{
    public const string ATTRIBUTE = 'hms_context';

    /** @param list<Role> $roles */
    private function __construct(
        public string $userId,
        public string $username,
        public string $fullName,
        public ?string $branchId,
        public string $branchCode,
        public array $roles,
        /** The open cash session, when this user has one (3.3). */
        public ?string $shiftId,
        public string $deviceId,
        public ?string $ip,
        /**
         * 3.4: an administrator typed this user's password, so they must
         * replace it before doing anything else. Enforced at the door by
         * {@see \Plugins\Hospital\Infrastructure\Http\Stages\AuthenticateStage},
         * not left to a well-behaved client.
         */
        public bool $mustChangePassword = false,
        /**
         * WHICH session this request arrived on, when it arrived on one.
         * Null for the branch server's own work and for a CLI command, neither
         * of which signed in. Signing out needs it: without it the only thing
         * logout can do is end every session this user has anywhere.
         */
        public ?string $sessionId = null,
        /**
         * TEMPORARY ACCESS, widening the 3.2 matrix for a few hours — a nurse
         * covering a cashier's lunch. Keyed by module.
         *
         * Carried on the context rather than looked up inside
         * {@see grantFor()} because a permission check runs several times per
         * request and must not be several queries. The authentication filter
         * reads them once, at the door.
         *
         * A grant NEVER narrows. Taking access away is a change of role,
         * which is permanent and visible; a grant that could narrow would
         * silently give the access back when it expired.
         *
         * @var array<string, AccessLevel>
         */
        public array $grants = [],
        /**
         * WHICH branch an owner is looking at, or null for all of them.
         *
         * SRS 3.1: "Only the owner crosses branches", and FR-11.3 gives them
         * the branch list. Until this field existed that was all they got:
         * {@see branchFilterFor()} returned null for a Global scope, so every
         * list an owner opened was every branch's rows merged into one, with
         * no way to ask about one branch. A hospital with four branches cannot
         * read its own takings that way.
         *
         * It narrows READS only, and it can never widen one: a role whose
         * scope is not Global still gets its own branch, whatever this says.
         * Writes keep stamping `branchId`, because that is the desk the
         * session signed in at and what `hms_sessions` records — a form that
         * needs to write elsewhere names `branch_id` as a field.
         */
        public ?string $viewBranchId = null,
    ) {
    }

    /**
     * @param list<Role>|list<string> $roles
     */
    public static function of(
        string $userId,
        string $username,
        string $fullName,
        ?string $branchId,
        string $branchCode,
        array $roles,
        ?string $shiftId = null,
        string $deviceId = 'server',
        ?string $ip = null,
        bool $mustChangePassword = false,
        ?string $sessionId = null,
        array $grants = [],
    ): self {
        return new self(
            userId:     $userId,
            username:   $username,
            fullName:   $fullName,
            branchId:   $branchId,
            branchCode: $branchCode,
            roles:      array_values(array_map(
                static fn(Role|string $r): Role => $r instanceof Role ? $r : Role::parse($r),
                $roles,
            )),
            shiftId:    $shiftId,
            deviceId:   $deviceId,
            ip:         $ip,
            mustChangePassword: $mustChangePassword,
            sessionId:          $sessionId,
            grants:             $grants,
        );
    }

    /**
     * The branch server itself, for work no person asked for: the sync
     * service (SYNC-2, every five minutes) and the nightly backup.
     *
     * It holds the Owner role because cross-branch reads are exactly what sync
     * does. It is NEVER constructed from a request — only from the scheduled
     * entry points — so an HTTP caller cannot reach it.
     */
    public static function machine(?string $branchId, string $branchCode, string $deviceId = 'server'): self
    {
        return new self(
            userId:     '',
            username:   'system',
            fullName:   'Branch server',
            branchId:   $branchId,
            branchCode: $branchCode,
            roles:      [Role::Owner],
            shiftId:    null,
            deviceId:   $deviceId,
            ip:         null,
        );
    }

    /**
     * Read the context the authentication filter attached.
     *
     * @throws SecurityException when there is none — which means the route was
     *         declared without the `hms.auth` filter. A 401 is the right answer
     *         and a far better one than running the request as nobody.
     */
    public static function fromRequest(Request $request): self
    {
        $context = $request->attribute(self::ATTRIBUTE);

        if (!$context instanceof self) {
            throw new SecurityException(
                'Not signed in.',
                layer:   'security.hospital.context',
                context: ['path' => $request->path()],
                code:    401,
            );
        }

        return $context;
    }

    public function isMachine(): bool
    {
        return $this->userId === '';
    }

    public function hasRole(Role $role): bool
    {
        return \in_array($role, $this->roles, true);
    }

    public function isAdministrative(): bool
    {
        foreach ($this->roles as $role) {
            if ($role->isAdministrative()) {
                return true;
            }
        }

        return false;
    }

    public function grantFor(string $module): Grant
    {
        $grant     = PermissionMatrix::forRoles($this->roles, $module);
        $temporary = $this->grants[strtolower(trim($module))] ?? null;

        if ($temporary === null) {
            return $grant;
        }

        // Widened at the SCOPE the person already has, never wider. A
        // temporary grant lends a cashier's till to a nurse; it does not turn
        // a branch admin into somebody who can read every branch.
        return $grant->widenedBy(Grant::of($temporary, $this->scopeForRoles($module)));
    }

    /** The scope the matrix alone would give, before any temporary grant. */
    private function scopeForRoles(string $module): Scope
    {
        $matrix = PermissionMatrix::forRoles($this->roles, $module);

        return $matrix->denied() ? Scope::Branch : $matrix->scope;
    }

    public function can(string $module, AccessLevel $level): bool
    {
        return $this->grantFor($module)->allows($level);
    }

    /** @throws SecurityException */
    public function assertCan(string $module, AccessLevel $level): void
    {
        if ($this->can($module, $level)) {
            return;
        }

        throw new SecurityException(
            sprintf('Your role does not allow this (%s).', $module),
            layer:   'security.hospital.permission',
            context: [
                'module' => $module,
                'needed' => $level->value,
                'roles'  => array_map(static fn(Role $r): string => $r->value, $this->roles),
            ],
            code: 403,
        );
    }

    /**
     * How far a read may reach for one module — the 3.2 cells written in words.
     *
     * A cashier reading reports sees `own_shift`, so the report service filters
     * to this user and this shift rather than returning the hospital's takings.
     */
    public function scopeFor(string $module): Scope
    {
        return $this->grantFor($module)->scope;
    }

    /**
     * The branch a read should be limited to, or null for the Owner's
     * cross-branch view (3.1).
     */
    public function branchFilterFor(string $module): ?string
    {
        if ($this->scopeFor($module) !== Scope::Global) {
            return $this->branchId;
        }

        // Null when the owner has chosen no branch, which is the whole estate
        // — the behaviour before `viewBranchId` existed, and still the default.
        return $this->viewBranchId;
    }

    /**
     * The same person, looking at one branch.
     *
     * Refused for anybody whose admin scope is not Global, because for them it
     * would be theatre: {@see branchFilterFor()} ignores the field and returns
     * their own branch regardless, so a caller that did not check would show a
     * branch admin a picker that silently changed nothing.
     *
     * The CALLER must have established that the branch exists and that this
     * person may reach it. This records a choice; it does not authorise one.
     */
    public function viewingBranch(?string $branchId): self
    {
        if ($this->scopeFor('admin') !== Scope::Global) {
            throw new SecurityException(
                'Only the owner can look at another branch.',
                layer:   'security.hospital.branch',
                context: ['roles' => array_map(static fn(Role $r): string => $r->value, $this->roles)],
                code:    403,
            );
        }

        return $this->copyWith(['viewBranchId' => $branchId]);
    }

    public function withShift(?string $shiftId): self
    {
        return $this->copyWith(['shiftId' => $shiftId]);
    }

    /**
     * The same person, with their temporary grants attached.
     *
     * @param array<string, AccessLevel> $grants
     */
    public function withGrants(array $grants): self
    {
        return $this->copyWith(['grants' => $grants]);
    }

    /**
     * This context with some fields replaced — ONE constructor call for the
     * whole class.
     *
     * `withShift()` and `withGrants()` each used to write the call out in
     * full, and the comment they both carried ("NAMED, not positional") was
     * recording a bug that had already happened twice: a parameter added to
     * the constructor is silently handed its DEFAULT by every copy method
     * that does not know about it, so opening a shift once cleared
     * `mustChangePassword` and let the user straight past the gate. Adding
     * `viewBranchId` would have been the third time — it would have been
     * dropped on every shift change and every grant.
     *
     * Named-argument spread, so the keys below are checked against the
     * constructor's parameter names: a typo is a TypeError at the call, not a
     * field quietly left at its default.
     *
     * @param array<string, mixed> $changes  constructor parameter name => value
     */
    private function copyWith(array $changes = []): self
    {
        return new self(...[
            'userId'             => $this->userId,
            'username'           => $this->username,
            'fullName'           => $this->fullName,
            'branchId'           => $this->branchId,
            'branchCode'         => $this->branchCode,
            'roles'              => $this->roles,
            'shiftId'            => $this->shiftId,
            'deviceId'           => $this->deviceId,
            'ip'                 => $this->ip,
            'mustChangePassword' => $this->mustChangePassword,
            'sessionId'          => $this->sessionId,
            'grants'             => $this->grants,
            'viewBranchId'       => $this->viewBranchId,
            ...$changes,
        ]);
    }

    /** @return array<string, mixed>  what the client is told about itself at login */
    public function toArray(): array
    {
        return [
            'userId'      => $this->userId,
            'username'    => $this->username,
            'fullName'    => $this->fullName,
            'branchId'    => $this->branchId,
            'branchCode'  => $this->branchCode,
            'roles'       => array_map(static fn(Role $r): string => $r->value, $this->roles),
            'shiftId'     => $this->shiftId,
            // WHICH branch they are looking at, so the console can mark the
            // chosen row in the picker. Null means every branch, which only
            // an owner ever sees.
            'viewBranchId' => $this->viewBranchId,
            // So the client can put up the change-password dialog rather than
            // discovering the rule as a 403 on the next screen.
            'mustChangePassword' => $this->mustChangePassword,
            // UI-2: "Left menu showing only the modules allowed for the user's
            // role." Sent once, so the client never renders a menu item that
            // answers 403.
            'permissions' => $this->describePermissions(),
            // So a nurse standing in at the till sees the till, and sees it
            // disappear when the grant expires rather than discovering the
            // change as a 403.
            'temporaryAccess' => array_map(
                static fn(AccessLevel $l): string => $l->value,
                $this->grants,
            ),
        ];
    }

    /**
     * The matrix as this person actually experiences it — their roles, widened
     * by any temporary grant.
     *
     * UI-2 renders this as the left menu, so a module reachable only through a
     * grant has to appear here or the nurse covering the till has no way in.
     *
     * @return array<string, array{level: string, scope: string}>
     */
    private function describePermissions(): array
    {
        $described = PermissionMatrix::describe($this->roles);

        foreach (array_keys($this->grants) as $module) {
            $grant = $this->grantFor($module);

            if (!$grant->denied()) {
                $described[$module] = ['level' => $grant->level->value, 'scope' => $grant->scope->value];
            }
        }

        ksort($described);

        return $described;
    }
}
