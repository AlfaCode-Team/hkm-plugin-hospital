<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\ApprovalRules;
use Plugins\Hospital\Domain\Services\PermissionMatrix;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\ApprovalRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;

/**
 * The approvals desk, and temporary access.
 *
 * WHY `consume()` THROWS RATHER THAN RETURNING FALSE
 * --------------------------------------------------
 * It is called as the first act of an operation that is about to do something
 * irreversible. A boolean would have to be checked, and the one call site that
 * forgot would be an unauthorised write that nothing reports — the exact
 * failure the feature exists to prevent. An exception cannot be forgotten.
 *
 * The three refusals it raises are the three ways an unauthorised act gets
 * this far: nobody approved it, the approval expired, or it was already spent.
 * Each says which, because the clerk's next move differs: ask, ask again, or
 * explain why they are doing it twice.
 */
final readonly class ApprovalService implements ApprovalServiceContract
{
    public function __construct(
        private ApprovalRepository $approvals,
        private UserRepository $users,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function requests(HospitalContext $context, array $filters): array
    {
        $context->assertCan('approvals', AccessLevel::View);

        $paging = Input::paging($filters);
        $where  = [
            'status'       => Input::optionalString($filters, 'status', 16),
            'action'       => Input::optionalString($filters, 'action', 48),
            'entity_id'    => Input::optionalUuid($filters, 'entity_id'),
            'requested_by' => Input::optionalUuid($filters, 'requested_by'),
        ];

        // Somebody who cannot DECIDE sees only what they themselves asked for.
        // The approvals desk lists why colleagues wanted a debt written off,
        // which is not everybody's business.
        if (!$context->can('approvals', AccessLevel::All)) {
            $where['requested_by'] = $context->userId;
        }

        $page = $this->approvals->search(
            $context->branchFilterFor('approvals'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function show(HospitalContext $context, string $requestId): array
    {
        $context->assertCan('approvals', AccessLevel::View);

        $request = $this->require($context, $requestId);

        if (!$context->can('approvals', AccessLevel::All)
            && (string) $request['requested_by'] !== $context->userId) {
            throw Input::refuse('request_id', 'That request was not found.');
        }

        return $request;
    }

    public function request(HospitalContext $context, array $input): array
    {
        $context->assertCan('approvals', AccessLevel::View);

        $action  = ApprovalAction::parse(Input::string($input, 'action', 48));
        $summary = Input::optionalString($input, 'summary', 500) ?? $action->label();
        // Mandatory. A request with no reason is a request the approver cannot
        // decide, so they will approve it to clear the screen.
        $reason  = Input::reason($input);
        $id      = Uuid::v4()->value;

        $this->work->write($context, 'Raising an approval request', function (WriteStamp $stamp) use (
            $context, $id, $action, $summary, $reason, $input
        ): void {
            $this->approvals->insert([
                'id'                => $id,
                'request_no'        => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'approval', $stamp->at,
                ),
                'action'            => $action->value,
                'entity'            => Input::optionalString($input, 'entity', 48),
                'entity_id'         => Input::optionalUuid($input, 'entity_id'),
                'summary'           => $summary,
                'reason'            => $reason,
                'details'           => $this->encodeDetails($input['details'] ?? null),
                'requested_by'      => $context->userId === '' ? null : $context->userId,
                'requested_by_name' => $context->fullName,
                'requested_at'      => $stamp->at,
                'status'            => 'pending',
                'decided_by'        => null,
                'decided_by_name'   => null,
                'decided_at'        => null,
                'decision_notes'    => null,
                'expires_at'        => null,
                'consumed_at'       => null,
                'consumed_by'       => null,
            ], $stamp);
        });

        $this->log($context, 'approval.requested', $id, [
            'action' => $action->value, 'reason' => $reason,
        ]);

        return $this->require($context, $id);
    }

    public function decide(HospitalContext $context, string $requestId, array $input): array
    {
        $context->assertCan('approvals', AccessLevel::All);

        $request = $this->require($context, $requestId);

        if ((string) $request['status'] !== 'pending') {
            throw Input::refuse('request', 'That request has already been decided.');
        }

        $action  = ApprovalAction::parse((string) $request['action']);
        $refusal = ApprovalRules::refuseDecision(
            $action,
            $context->roles,
            (string) ($request['requested_by'] ?? ''),
            $context->userId,
        );

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }

        $status = Input::oneOf($input, 'status', ['approved', 'declined']);

        // A refusal must say why: the clerk has to know whether to ask again
        // with better information or stop.
        $notes = $status === 'approved'
            ? Input::optionalString($input, 'notes', 2000)
            : Input::reason($input, 'notes');

        $this->work->write($context, 'Deciding an approval request', function (WriteStamp $stamp) use (
            $context, $requestId, $action, $status, $notes
        ): void {
            $this->approvals->update($requestId, [
                'status'          => $status,
                'decided_by'      => $context->userId === '' ? null : $context->userId,
                'decided_by_name' => $context->fullName,
                'decided_at'      => $stamp->at,
                'decision_notes'  => $notes,
                // Short, and only on an approval — see ApprovalAction. An
                // approval is permission to do something NOW, in front of the
                // person who gave it.
                'expires_at'      => $status === 'approved'
                    ? $stamp->instant()->modify('+' . $action->validMinutes() . ' minutes')->format('Y-m-d H:i:s')
                    : null,
            ], $stamp);
        });

        $this->log($context, 'approval.decided', $requestId, [
            'action' => $action->value, 'status' => $status,
        ]);

        return $this->require($context, $requestId);
    }

    public function consume(HospitalContext $context, ApprovalAction $action, ?string $entityId): array
    {
        $branch  = $context->branchFilterFor('approvals');
        $now     = $this->work->stampedNow();
        $request = $this->approvals->usableFor($action->value, $entityId, $context->userId, $branch);

        if ($request === null) {
            throw new \DomainException(sprintf(
                '%s needs an approval. Ask %s first.',
                $action->label(),
                $action->minimumApprover()->label(),
            ));
        }

        $refusal = ApprovalRules::refuseUse($request, $now);

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }

        $this->work->write($context, 'Using an approval', function (WriteStamp $stamp) use ($context, $request): void {
            $this->approvals->update((string) $request['id'], [
                'status'      => 'consumed',
                'consumed_at' => $stamp->at,
                'consumed_by' => $context->userId === '' ? null : $context->userId,
            ], $stamp);
        });

        $this->log($context, 'approval.used', (string) $request['id'], [
            'action'    => $action->value,
            'entity_id' => $entityId,
            // WHO authorised it, recorded on the act rather than only on the
            // request — so the audit line for the write-off names the person
            // who allowed it.
            'approved_by' => (string) ($request['decided_by_name'] ?? ''),
        ]);

        return $request;
    }

    public function holds(HospitalContext $context, ApprovalAction $action, ?string $entityId): bool
    {
        $request = $this->approvals->usableFor(
            $action->value,
            $entityId,
            $context->userId,
            $context->branchFilterFor('approvals'),
        );

        return $request !== null
            && ApprovalRules::refuseUse($request, $this->work->stampedNow()) === null;
    }

    // ── Temporary access ─────────────────────────────────────────────────────

    public function grants(HospitalContext $context, array $filters): array
    {
        $context->assertCan('approvals', AccessLevel::View);

        $paging = Input::paging($filters);
        $where  = [
            'user_id'   => Input::optionalUuid($filters, 'user_id'),
            'live_only' => Input::bool($filters, 'live_only'),
            'now'       => $this->work->stampedNow(),
        ];

        if (!$context->can('approvals', AccessLevel::All)) {
            $where['user_id'] = $context->userId;
        }

        $page = $this->approvals->grants(
            $context->branchFilterFor('approvals'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function grantAccess(HospitalContext $context, array $input): array
    {
        $context->assertCan('approvals', AccessLevel::All);

        $userId = Input::uuid($input, 'user_id');

        if ($this->users->find($userId) === null) {
            throw Input::refuse('user_id', 'That member of staff was not found.');
        }

        // Nobody lends themselves a till. The whole point is that somebody
        // else decided they should have it.
        if ($userId === $context->userId) {
            throw Input::refuse('user_id', 'Somebody else has to grant you access.');
        }

        $module = strtolower(Input::string($input, 'module', 48));

        if (!\in_array($module, PermissionMatrix::modules(), true)) {
            throw Input::refuse('module', sprintf(
                'Unknown module. Expected one of: %s.',
                implode(', ', PermissionMatrix::modules()),
            ));
        }

        $level = AccessLevel::parse(Input::oneOf($input, 'level', ['view', 'create', 'all'], default: 'create'));

        // Bounded. A "temporary" grant measured in days is a permanent one
        // nobody remembers issuing, and 3.2 is where permanent access is
        // decided.
        $hours  = Input::int($input, 'hours', min: 1, max: 24, required: false) ?? 8;
        $reason = Input::reason($input);
        $id     = Uuid::v4()->value;

        $this->work->write($context, 'Granting temporary access', function (WriteStamp $stamp) use (
            $context, $id, $userId, $module, $level, $hours, $reason
        ): void {
            $this->approvals->insertGrant([
                'id'            => $id,
                'user_id'       => $userId,
                'module'        => $module,
                'level'         => $level->value,
                'granted_by'    => $context->userId === '' ? null : $context->userId,
                'granted_at'    => $stamp->at,
                'expires_at'    => $stamp->instant()->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s'),
                'reason'        => $reason,
                'revoked_at'    => null,
                'revoked_by'    => null,
                'revoke_reason' => null,
            ], $stamp);
        });

        $this->log($context, 'access.granted', $id, [
            'user_id' => $userId, 'module' => $module, 'level' => $level->value, 'hours' => $hours,
        ]);

        return $this->approvals->grant($id, $context->branchFilterFor('approvals')) ?? [];
    }

    public function revokeAccess(HospitalContext $context, string $grantId, array $input): array
    {
        $context->assertCan('approvals', AccessLevel::All);

        $branch = $context->branchFilterFor('approvals');
        $grant  = $this->approvals->grant($grantId, $branch);

        if ($grant === null) {
            throw Input::refuse('grant_id', 'That grant was not found.');
        }

        if ($grant['revoked_at'] !== null) {
            throw Input::refuse('grant_id', 'That grant has already been withdrawn.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Withdrawing temporary access', function (WriteStamp $stamp) use (
            $context, $grantId, $reason
        ): void {
            $this->approvals->updateGrant($grantId, [
                'revoked_at'    => $stamp->at,
                'revoked_by'    => $context->userId === '' ? null : $context->userId,
                'revoke_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'access.revoked', $grantId, ['reason' => $reason]);

        return $this->approvals->grant($grantId, $branch) ?? [];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function encodeDetails(mixed $details): ?string
    {
        if ($details === null || $details === '' || $details === []) {
            return null;
        }

        if (\is_string($details)) {
            return mb_substr($details, 0, 4000);
        }

        try {
            return mb_substr(json_encode($details, JSON_THROW_ON_ERROR), 0, 4000);
        } catch (\Throwable) {
            // Context for a person to read. Unencodable context is worth
            // losing; it is not worth refusing the request over.
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function require(HospitalContext $context, string $requestId): array
    {
        $request = $this->approvals->find($requestId, $context->branchFilterFor('approvals'));

        if ($request === null) {
            throw Input::refuse('request_id', 'That request was not found.');
        }

        return $request;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            'approval', $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
