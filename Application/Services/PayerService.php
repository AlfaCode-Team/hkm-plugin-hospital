<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\PayerServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\CoverSplit;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ClaimStatus;
use Plugins\Hospital\Domain\ValueObjects\PayerType;
use Plugins\Hospital\Domain\ValueObjects\PreauthStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\PayerRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * Companies, insurers, schemes and their claims.
 *
 * THE ONE MECHANISM EVERYTHING ELSE RESTS ON
 * ------------------------------------------
 * {@see restatePayerShare()}. Attaching a payer, approving a claim for less
 * than was asked, and rejecting one outright are all THE SAME OPERATION with a
 * different number: void whatever the payer was credited with, credit them the
 * new figure, and let `recalculate()` move the difference back onto the
 * patient's balance.
 *
 * Writing those three as three code paths is how a rejected claim ends up
 * leaving the credit on the bill — the patient goes home owing nothing, the
 * insurer pays nothing, and nobody finds out until a reconciliation months
 * later. One function, called three times, cannot do that.
 *
 * `method = 'insurance'` keeps the money out of the till: `cashReceived()`
 * filters on `method = 'cash'`, so a shift reconciles against cash actually in
 * the drawer, as it did before any of this existed.
 */
final readonly class PayerService implements PayerServiceContract
{
    private const string METHOD = 'insurance';

    public function __construct(
        private PayerRepository $payers,
        private BillingRepository $bills,
        private PatientRepository $patients,
        private SequenceRepository $sequences,
        private SettingsRepository $settingsRepository,
        private DocumentBuilder $documents,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Payers ───────────────────────────────────────────────────────────────

    public function payers(HospitalContext $context, array $filters): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->payers->payers($context->branchFilterFor('payers'), [
            'active_only' => Input::bool($filters, 'active_only'),
            'payer_type'  => Input::optionalString($filters, 'payer_type', 16),
            'q'           => Input::optionalString($filters, 'q', 120),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function createPayer(HospitalContext $context, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $id = Uuid::v4()->value;

        $columns = [
            'id'                 => $id,
            'code'               => strtoupper(Input::string($input, 'code', 24)),
            'name'               => Input::string($input, 'name', 200),
            'payer_type'         => PayerType::parse(Input::oneOf(
                $input, 'payer_type', array_column(PayerType::cases(), 'value'), default: 'company',
            ))->value,
            'contact_person'     => Input::optionalString($input, 'contact_person', 160),
            'phone'              => Input::optionalString($input, 'phone', 40),
            'email'              => Input::optionalString($input, 'email', 160),
            'address'            => Input::optionalString($input, 'address', 255),
            'tin'                => Input::optionalString($input, 'tin', 40),
            'credit_limit'       => Input::money($input, 'credit_limit', required: false) ?? 0,
            'requires_preauth'   => Input::bool($input, 'requires_preauth') ? 1 : 0,
            'copay_percent'      => Input::int($input, 'copay_percent', min: 0, max: 100, required: false) ?? 0,
            'copay_fixed'        => Input::money($input, 'copay_fixed', required: false) ?? 0,
            'payment_terms_days' => Input::int($input, 'payment_terms_days', min: 0, max: 365, required: false) ?? 30,
            'is_active'          => 1,
            'notes'              => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Creating a payer', function (WriteStamp $stamp) use ($columns): void {
            $this->payers->insertPayer($columns, $stamp);
        });

        $this->log($context, 'payer.created', 'payer', $id, ['name' => $columns['name']]);

        return $this->requirePayer($context, $id);
    }

    public function updatePayer(HospitalContext $context, string $payerId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);
        $this->requirePayer($context, $payerId);

        $columns = [];

        foreach ([
            'name'           => fn(): string  => Input::string($input, 'name', 200),
            'contact_person' => fn(): ?string => Input::optionalString($input, 'contact_person', 160),
            'phone'          => fn(): ?string => Input::optionalString($input, 'phone', 40),
            'email'          => fn(): ?string => Input::optionalString($input, 'email', 160),
            'address'        => fn(): ?string => Input::optionalString($input, 'address', 255),
            'tin'            => fn(): ?string => Input::optionalString($input, 'tin', 40),
            'notes'          => fn(): ?string => Input::optionalString($input, 'notes', 2000),
        ] as $column => $read) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $read();
            }
        }

        foreach ([
            'credit_limit' => fn(): int => Input::money($input, 'credit_limit', required: false) ?? 0,
            'copay_fixed'  => fn(): int => Input::money($input, 'copay_fixed', required: false) ?? 0,
        ] as $column => $read) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $read();
            }
        }

        if (\array_key_exists('copay_percent', $input)) {
            $columns['copay_percent'] = Input::int($input, 'copay_percent', min: 0, max: 100, required: false) ?? 0;
        }

        if (\array_key_exists('payment_terms_days', $input)) {
            $columns['payment_terms_days'] = Input::int($input, 'payment_terms_days', min: 0, max: 365, required: false) ?? 30;
        }

        foreach (['requires_preauth', 'is_active'] as $flag) {
            if (\array_key_exists($flag, $input)) {
                $columns[$flag] = Input::bool($input, $flag, true) ? 1 : 0;
            }
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a payer', function (WriteStamp $stamp) use ($payerId, $columns): void {
                $this->payers->updatePayer($payerId, $columns, $stamp);
            });

            $this->log($context, 'payer.updated', 'payer', $payerId, array_keys($columns));
        }

        return $this->requirePayer($context, $payerId);
    }

    public function showPayer(HospitalContext $context, string $payerId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $branch = $context->branchFilterFor('payers');
        $payer  = $this->requirePayer($context, $payerId);

        return [
            'payer'       => $payer,
            'schemes'     => $this->payers->schemes($payerId, $branch),
            'outstanding' => $this->payers->outstandingFor($payerId, $branch),
        ];
    }

    public function createScheme(HospitalContext $context, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $payerId = Input::uuid($input, 'payer_id');
        $this->requirePayer($context, $payerId);

        $id = Uuid::v4()->value;

        $columns = [
            'id'               => $id,
            'payer_id'         => $payerId,
            'code'             => strtoupper(Input::string($input, 'code', 24)),
            'name'             => Input::string($input, 'name', 160),
            // Absent means INHERIT (null); a typed 0 means "no co-pay".
            'copay_percent'    => $this->optionalTerm($input, 'copay_percent', percent: true),
            'copay_fixed'      => $this->optionalTerm($input, 'copay_fixed', percent: false),
            'cover_limit'      => Input::money($input, 'cover_limit', required: false) ?? 0,
            'requires_preauth' => Input::bool($input, 'requires_preauth') ? 1 : 0,
            'is_active'        => 1,
            'notes'            => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Creating a scheme', function (WriteStamp $stamp) use ($columns): void {
            $this->payers->insertScheme($columns, $stamp);
        });

        $this->log($context, 'scheme.created', 'scheme', $id, ['name' => $columns['name']]);

        return $this->requireScheme($context, $id);
    }

    public function updateScheme(HospitalContext $context, string $schemeId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);
        $this->requireScheme($context, $schemeId);

        $columns = [];

        if (\array_key_exists('name', $input)) {
            $columns['name'] = Input::string($input, 'name', 160);
        }

        foreach (['copay_percent' => true, 'copay_fixed' => false] as $column => $isPercent) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $this->optionalTerm($input, $column, $isPercent);
            }
        }

        if (\array_key_exists('cover_limit', $input)) {
            $columns['cover_limit'] = Input::money($input, 'cover_limit', required: false) ?? 0;
        }

        foreach (['requires_preauth', 'is_active'] as $flag) {
            if (\array_key_exists($flag, $input)) {
                $columns[$flag] = Input::bool($input, $flag, true) ? 1 : 0;
            }
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a scheme', function (WriteStamp $stamp) use ($schemeId, $columns): void {
                $this->payers->updateScheme($schemeId, $columns, $stamp);
            });

            $this->log($context, 'scheme.updated', 'scheme', $schemeId, array_keys($columns));
        }

        return $this->requireScheme($context, $schemeId);
    }

    // ── Members ──────────────────────────────────────────────────────────────

    public function members(HospitalContext $context, array $filters): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->payers->members($context->branchFilterFor('payers'), [
            'payer_id'            => Input::optionalUuid($filters, 'payer_id'),
            'scheme_id'           => Input::optionalUuid($filters, 'scheme_id'),
            'principal_member_id' => Input::optionalUuid($filters, 'principal_member_id'),
            'status'              => Input::optionalString($filters, 'status', 16),
            'q'                   => Input::optionalString($filters, 'q', 120),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function registerMember(HospitalContext $context, array $input): array
    {
        $context->assertCan('payers', AccessLevel::Create);

        $branch    = $context->branchFilterFor('payers');
        $payerId   = Input::uuid($input, 'payer_id');
        $patientId = Input::uuid($input, 'patient_id');

        $this->requirePayer($context, $payerId);

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $schemeId = Input::optionalUuid($input, 'scheme_id');

        if ($schemeId !== null) {
            $scheme = $this->requireScheme($context, $schemeId);

            if ((string) $scheme['payer_id'] !== $payerId) {
                throw Input::refuse('scheme_id', 'That scheme belongs to a different payer.');
            }
        }

        // A dependant hangs off a principal, and the principal must be one of
        // this payer's own members — otherwise a family could be assembled
        // across two insurers and nobody could say who covers the child.
        $principalId = Input::optionalUuid($input, 'principal_member_id');

        if ($principalId !== null) {
            $principal = $this->payers->member($principalId, $branch);

            if ($principal === null || (string) $principal['payer_id'] !== $payerId) {
                throw Input::refuse('principal_member_id', 'That principal member is not on this payer.');
            }
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'                  => $id,
            'payer_id'            => $payerId,
            'scheme_id'           => $schemeId,
            'patient_id'          => $patientId,
            'member_no'           => Input::string($input, 'member_no', 64),
            'card_no'             => Input::optionalString($input, 'card_no', 64),
            'principal_member_id' => $principalId,
            'relation'            => Input::oneOf($input, 'relation',
                ['principal', 'spouse', 'child', 'other'], default: $principalId === null ? 'principal' : 'child'),
            'valid_from'          => Input::date($input, 'valid_from', required: false),
            'valid_to'            => Input::date($input, 'valid_to', required: false),
            'status'              => 'active',
            'cover_limit'         => Input::money($input, 'cover_limit', required: false) ?? 0,
            'used_amount'         => 0,
            'copay_percent'       => $this->optionalTerm($input, 'copay_percent', percent: true),
            'copay_fixed'         => $this->optionalTerm($input, 'copay_fixed', percent: false),
            'notes'               => Input::optionalString($input, 'notes', 1000),
        ];

        $this->work->write($context, 'Registering a member', function (WriteStamp $stamp) use ($columns): void {
            $this->payers->insertMember($columns, $stamp);
        });

        $this->log($context, 'member.registered', 'member', $id, [
            'payer_id'  => $payerId,
            'member_no' => $columns['member_no'],
        ]);

        return $this->requireMember($context, $id);
    }

    public function updateMember(HospitalContext $context, string $memberId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::Create);
        $this->requireMember($context, $memberId);

        $columns = [];

        foreach ([
            'member_no' => fn(): string  => Input::string($input, 'member_no', 64),
            'card_no'   => fn(): ?string => Input::optionalString($input, 'card_no', 64),
            'notes'     => fn(): ?string => Input::optionalString($input, 'notes', 1000),
        ] as $column => $read) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $read();
            }
        }

        foreach (['valid_from', 'valid_to'] as $column) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::date($input, $column, required: false);
            }
        }

        if (\array_key_exists('status', $input)) {
            $columns['status'] = Input::oneOf($input, 'status', ['active', 'suspended', 'expired']);
        }

        if (\array_key_exists('relation', $input)) {
            $columns['relation'] = Input::oneOf($input, 'relation', ['principal', 'spouse', 'child', 'other']);
        }

        if (\array_key_exists('cover_limit', $input)) {
            $columns['cover_limit'] = Input::money($input, 'cover_limit', required: false) ?? 0;
        }

        foreach (['copay_percent' => true, 'copay_fixed' => false] as $column => $isPercent) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = $this->optionalTerm($input, $column, $isPercent);
            }
        }

        // `used_amount` is deliberately NOT settable here. It is moved only by
        // a claim, in SQL, by a delta — see PayerRepository::addToUsedAmount().
        // A screen that could type it would be a screen that could silently
        // give a family back cover they had already spent.

        if ($columns !== []) {
            $this->work->write($context, 'Updating a membership', function (WriteStamp $stamp) use ($memberId, $columns): void {
                $this->payers->updateMember($memberId, $columns, $stamp);
            });

            $this->log($context, 'member.updated', 'member', $memberId, array_keys($columns));
        }

        return $this->requireMember($context, $memberId);
    }

    public function coverFor(HospitalContext $context, string $patientId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $today   = $this->work->today();
        $members = $this->payers->membersForPatient($patientId, $context->branchFilterFor('payers'));

        return array_map(function (array $member) use ($today): array {
            $refusal = CoverSplit::refuse($member, $today);

            return $member + [
                'usable'        => $refusal === null && ($member['payer_active'] ?? true) === true,
                'refusal'       => $refusal,
                'copayPercent'  => $this->percentFor($member),
                'copayFixed'    => $this->fixedFor($member),
                'coverRemaining' => $this->remainingFor($member),
            ];
        }, $members);
    }

    // ── Pre-authorisation ────────────────────────────────────────────────────

    public function preauthorizations(HospitalContext $context, array $filters): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->payers->preauths($context->branchFilterFor('payers'), [
            'status'     => Input::optionalString($filters, 'status', 16),
            'payer_id'   => Input::optionalUuid($filters, 'payer_id'),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
            'visit_id'   => Input::optionalUuid($filters, 'visit_id'),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function requestPreauth(HospitalContext $context, array $input): array
    {
        $context->assertCan('payers', AccessLevel::Create);

        $memberId = Input::uuid($input, 'member_id');
        $member   = $this->requireMember($context, $memberId);
        $id       = Uuid::v4()->value;

        $this->work->write($context, 'Requesting a pre-authorisation', function (WriteStamp $stamp) use (
            $context, $id, $member, $memberId, $input
        ): void {
            $this->payers->insertPreauth([
                'id'               => $id,
                'preauth_no'       => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'preauth', $stamp->at,
                ),
                'payer_id'         => (string) $member['payer_id'],
                'scheme_id'        => $member['scheme_id'] === null ? null : (string) $member['scheme_id'],
                'member_id'        => $memberId,
                'patient_id'       => (string) $member['patient_id'],
                'visit_id'         => Input::optionalUuid($input, 'visit_id'),
                'description'      => Input::string($input, 'description', 500),
                'requested_amount' => Input::money($input, 'requested_amount', required: false) ?? 0,
                'approved_amount'  => 0,
                'status'           => PreauthStatus::Pending->value,
                'reference'        => null,
                'requested_at'     => $stamp->at,
                'requested_by'     => $context->userId === '' ? null : $context->userId,
                'decided_at'       => null,
                'decided_by'       => null,
                'valid_until'      => null,
                'notes'            => Input::optionalString($input, 'notes', 2000),
            ], $stamp);
        });

        $this->log($context, 'preauth.requested', 'preauth', $id, ['member_id' => $memberId]);

        return $this->payers->preauth($id, $context->branchFilterFor('payers')) ?? [];
    }

    public function decidePreauth(HospitalContext $context, string $preauthId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $branch  = $context->branchFilterFor('payers');
        $preauth = $this->payers->preauth($preauthId, $branch);

        if ($preauth === null) {
            throw Input::refuse('preauth_id', 'That pre-authorisation was not found.');
        }

        if (PreauthStatus::parse((string) $preauth['status']) !== PreauthStatus::Pending) {
            throw Input::refuse('status', 'That pre-authorisation has already been decided.');
        }

        $status = PreauthStatus::parse(
            Input::oneOf($input, 'status', ['approved', 'declined', 'expired']),
        );

        // An approval that names no reference cannot be quoted back to the
        // insurer, which is the only thing it is for.
        $reference = $status === PreauthStatus::Approved
            ? Input::string($input, 'reference', 64)
            : Input::optionalString($input, 'reference', 64);

        $this->work->write($context, 'Recording a pre-authorisation decision', function (WriteStamp $stamp) use (
            $context, $preauthId, $preauth, $status, $reference, $input
        ): void {
            $this->payers->updatePreauth($preauthId, [
                'status'          => $status->value,
                'approved_amount' => $status === PreauthStatus::Approved
                    ? (Input::money($input, 'approved_amount', required: false) ?? (int) $preauth['requested_amount'])
                    : 0,
                'reference'       => $reference,
                'decided_at'      => $stamp->at,
                'decided_by'      => $context->userId === '' ? null : $context->userId,
                'valid_until'     => Input::date($input, 'valid_until', required: false),
                'notes'           => Input::optionalString($input, 'notes', 2000) ?? $preauth['notes'],
            ], $stamp);
        });

        $this->log($context, 'preauth.decided', 'preauth', $preauthId, ['status' => $status->value]);

        return $this->payers->preauth($preauthId, $branch) ?? [];
    }

    // ── Claims ───────────────────────────────────────────────────────────────

    public function quote(HospitalContext $context, string $billId, string $memberId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $bill   = $this->requireBill($context, $billId);
        $member = $this->requireMember($context, $memberId);

        return $this->splitFor($bill, $member) + [
            'billId'   => $billId,
            'memberId' => $memberId,
            'total'    => (int) $bill['total'],
        ];
    }

    public function attachToBill(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::Create);

        $branch = $context->branchFilterFor('payers');
        $bill   = $this->requireBill($context, $billId);

        if ($this->payers->claimForBill($billId, $branch) !== null) {
            throw Input::refuse('bill_id', 'That bill is already on a payer. Take it off first.');
        }

        $memberId = Input::uuid($input, 'member_id');
        $member   = $this->requireMember($context, $memberId);

        $refusal = CoverSplit::refuse($member, $this->work->today());

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }

        if (($member['payer_active'] ?? true) !== true) {
            throw new \DomainException('That payer is no longer active.');
        }

        // The credit limit is checked HERE, at reception, and not when the
        // claim is submitted weeks later — the only moment anybody can still
        // ask the patient to pay cash instead.
        $limit = (int) ($member['credit_limit'] ?? 0);

        if ($limit === 0) {
            $payer = $this->payers->payer((string) $member['payer_id'], $branch);
            $limit = (int) ($payer['credit_limit'] ?? 0);
        }

        if ($limit > 0) {
            $owed = $this->payers->outstandingFor((string) $member['payer_id'], $branch);

            if ($owed >= $limit) {
                throw new \DomainException(sprintf(
                    '%s is at its credit limit (%s outstanding of %s).',
                    (string) $member['payer_name'],
                    number_format($owed),
                    number_format($limit),
                ));
            }
        }

        $split     = $this->splitFor($bill, $member);
        $preauthId = Input::optionalUuid($input, 'preauth_id');
        $claimId   = Uuid::v4()->value;

        $this->work->write($context, 'Putting a bill on a payer', function (WriteStamp $stamp) use (
            $context, $billId, $bill, $member, $memberId, $split, $claimId, $preauthId
        ): void {
            $paymentId = $this->creditPayer($context, $stamp, $billId, $split['payer'], 'Claim raised');

            $this->payers->insertClaim([
                'id'               => $claimId,
                'claim_no'         => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'claim', $stamp->at,
                ),
                'payer_id'         => (string) $member['payer_id'],
                'scheme_id'        => $member['scheme_id'] === null ? null : (string) $member['scheme_id'],
                'member_id'        => $memberId,
                'patient_id'       => (string) $member['patient_id'],
                'visit_id'         => $bill['visit_id'] === null ? null : (string) $bill['visit_id'],
                'bill_id'          => $billId,
                'payment_id'       => $paymentId,
                'preauth_id'       => $preauthId,
                'claimed_amount'   => $split['payer'],
                'approved_amount'  => 0,
                'copay_amount'     => $split['patient'],
                'paid_amount'      => 0,
                'status'           => ClaimStatus::Draft->value,
                'reference'        => null,
                'submitted_at'     => null,
                'submitted_by'     => null,
                'decided_at'       => null,
                'decided_by'       => null,
                'decision_notes'   => null,
                'payer_invoice_id' => null,
                'paid_at'          => null,
            ], $stamp);

            $this->bills->update($billId, [
                'payer_id'     => (string) $member['payer_id'],
                'scheme_id'    => $member['scheme_id'] === null ? null : (string) $member['scheme_id'],
                'member_id'    => $memberId,
                'payer_amount' => $split['payer'],
                'copay_amount' => $split['patient'],
            ], $stamp);

            $this->payers->addToUsedAmount($memberId, $split['payer'], $stamp);
            $this->bills->recalculate($billId);
        });

        $this->log($context, 'claim.raised', 'claim', $claimId, [
            'bill_id' => $billId,
            'payer'   => $split['payer'],
            'patient' => $split['patient'],
        ]);

        return $this->showClaim($context, $claimId);
    }

    public function detachFromBill(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $branch = $context->branchFilterFor('payers');
        $claim  = $this->payers->claimForBill($billId, $branch);

        if ($claim === null) {
            throw Input::refuse('bill_id', 'That bill is not on a payer.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Taking a bill off a payer', function (WriteStamp $stamp) use (
            $context, $billId, $claim, $reason
        ): void {
            $this->restatePayerShare($context, $claim, 0, $reason, $stamp);

            $this->payers->updateClaim((string) $claim['id'], [
                'status'         => ClaimStatus::Rejected->value,
                'decision_notes' => $reason,
            ], $stamp);

            $this->bills->update($billId, [
                'payer_id'     => null,
                'scheme_id'    => null,
                'member_id'    => null,
                'payer_amount' => 0,
                'copay_amount' => 0,
            ], $stamp);

            $this->bills->recalculate($billId);
        });

        $this->log($context, 'claim.detached', 'claim', (string) $claim['id'], ['reason' => $reason]);

        return $this->bills->find($billId, $branch) ?? [];
    }

    public function claims(HospitalContext $context, array $filters): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $paging = Input::paging($filters);
        $where  = [
            'status'     => Input::optionalString($filters, 'status', 24),
            'payer_id'   => Input::optionalUuid($filters, 'payer_id'),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
            'uninvoiced' => Input::bool($filters, 'uninvoiced'),
        ];

        $from = Input::date($filters, 'from', required: false);
        $to   = Input::date($filters, 'to', required: false);

        if ($from !== null) {
            $where['from'] = $from . ' 00:00:00';
        }

        if ($to !== null) {
            $where['to'] = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
        }

        $page = $this->payers->claims($context->branchFilterFor('payers'), $where,
            $paging['perPage'], $paging['offset']);

        return [
            'data'     => $page['data'],
            'page'     => $paging['page'],
            'perPage'  => $paging['perPage'],
            'total'    => $page['total'],
            'claimed'  => $page['claimed'],
            'approved' => $page['approved'],
        ];
    }

    public function showClaim(HospitalContext $context, string $claimId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $branch = $context->branchFilterFor('payers');
        $claim  = $this->requireClaim($context, $claimId);

        return [
            'claim' => $claim,
            'bill'  => $this->bills->find((string) $claim['bill_id'], $branch),
            'items' => $this->bills->itemsOf((string) $claim['bill_id']),
        ];
    }

    public function submitClaim(HospitalContext $context, string $claimId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::Create);

        $claim = $this->requireClaim($context, $claimId);

        if (!ClaimStatus::parse((string) $claim['status'])->isEditable()) {
            throw Input::refuse('claim', 'That claim has already been sent.');
        }

        $this->work->write($context, 'Submitting a claim', function (WriteStamp $stamp) use (
            $context, $claimId, $input
        ): void {
            $this->payers->updateClaim($claimId, [
                'status'       => ClaimStatus::Submitted->value,
                'reference'    => Input::optionalString($input, 'reference', 64),
                'submitted_at' => $stamp->at,
                'submitted_by' => $context->userId === '' ? null : $context->userId,
            ], $stamp);
        });

        $this->log($context, 'claim.submitted', 'claim', $claimId, []);

        return $this->showClaim($context, $claimId);
    }

    public function decideClaim(HospitalContext $context, string $claimId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $claim = $this->requireClaim($context, $claimId);

        if (!ClaimStatus::parse((string) $claim['status'])->isOutstanding()) {
            throw Input::refuse('claim', 'That claim has already been decided.');
        }

        $decision = Input::oneOf($input, 'status', ['approved', 'partially_approved', 'rejected']);
        $claimed  = (int) $claim['claimed_amount'];

        $approved = match ($decision) {
            'rejected'           => 0,
            'approved'           => $claimed,
            'partially_approved' => (int) Input::money($input, 'approved_amount'),
        };

        if ($approved > $claimed) {
            throw Input::refuse('approved_amount', 'A payer cannot approve more than was claimed.');
        }

        // A short payment or a rejection must say why: it is the sentence the
        // claims clerk quotes when they appeal it.
        $notes = $decision === 'approved'
            ? Input::optionalString($input, 'notes', 2000)
            : Input::reason($input, 'notes');

        $status = ClaimStatus::parse($decision);

        $this->work->write($context, 'Recording a claim decision', function (WriteStamp $stamp) use (
            $context, $claimId, $claim, $status, $approved, $notes, $input
        ): void {
            // THE ONE MECHANISM. Whatever the payer will not pay goes straight
            // back onto the patient's balance, here, not at a reconciliation.
            $this->restatePayerShare($context, $claim, $approved, $notes ?? 'Claim decision', $stamp);

            $this->payers->updateClaim($claimId, [
                'status'          => $status->value,
                'approved_amount' => $approved,
                'reference'       => Input::optionalString($input, 'reference', 64) ?? $claim['reference'],
                'decided_at'      => $stamp->at,
                'decided_by'      => $context->userId === '' ? null : $context->userId,
                'decision_notes'  => $notes,
            ], $stamp);

            $this->bills->update((string) $claim['bill_id'], [
                'payer_amount' => $approved,
                'copay_amount' => max(0, (int) $claim['claimed_amount'] + (int) $claim['copay_amount'] - $approved),
            ], $stamp);

            $this->bills->recalculate((string) $claim['bill_id']);
        });

        $this->log($context, 'claim.decided', 'claim', $claimId, [
            'status'   => $status->value,
            'approved' => $approved,
            'claimed'  => $claimed,
        ]);

        return $this->showClaim($context, $claimId);
    }

    public function claimForm(HospitalContext $context, string $claimId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $claim = $this->requireClaim($context, $claimId);

        return $this->documents->claimForm(
            HospitalSettings::load($this->settingsRepository, $context->branchId),
            $claim,
            $this->bills->itemsOf((string) $claim['bill_id']),
            $context->fullName,
        );
    }

    // ── Invoicing the payer ──────────────────────────────────────────────────

    public function generateInvoice(HospitalContext $context, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $branch  = $context->branchFilterFor('payers');
        $payerId = Input::uuid($input, 'payer_id');
        $payer   = $this->requirePayer($context, $payerId);

        $from = Input::date($input, 'from');
        $to   = Input::date($input, 'to');

        if ($to < $from) {
            throw Input::refuse('to', 'The period ends before it starts.');
        }

        $claims = $this->payers->claims($branch, [
            'payer_id'   => $payerId,
            'uninvoiced' => true,
            'from'       => $from . ' 00:00:00',
            'to'         => (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'),
        ], 1000, 0)['data'];

        // Only decided claims are invoiceable. Billing a company for a claim
        // the insurer has not approved is how a dispute starts.
        $invoiceable = array_values(array_filter(
            $claims,
            static fn(array $c): bool => ClaimStatus::parse((string) $c['status'])->isInvoiceable(),
        ));

        if ($invoiceable === []) {
            throw Input::refuse('payer_id', 'There are no approved, uninvoiced claims in that period.');
        }

        $total = array_sum(array_map(static fn(array $c): int => (int) $c['approved_amount'], $invoiceable));
        $id    = Uuid::v4()->value;

        $this->work->write($context, 'Raising a payer invoice', function (WriteStamp $stamp) use (
            $context, $id, $payerId, $payer, $from, $to, $invoiceable, $total, $input
        ): void {
            $this->payers->insertInvoice([
                'id'           => $id,
                'invoice_no'   => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'payer_invoice', $stamp->at,
                ),
                'payer_id'     => $payerId,
                'period_from'  => $from,
                'period_to'    => $to,
                'total_amount' => $total,
                'paid_amount'  => 0,
                'claim_count'  => \count($invoiceable),
                'status'       => 'draft',
                'issued_at'    => $stamp->at,
                'issued_by'    => $context->userId === '' ? null : $context->userId,
                'due_on'       => Input::date($input, 'due_on', required: false)
                    ?? $stamp->instant()->modify('+' . (int) $payer['payment_terms_days'] . ' days')->format('Y-m-d'),
                'settled_at'   => null,
                'notes'        => Input::optionalString($input, 'notes', 2000),
            ], $stamp);

            $this->payers->attachClaimsToInvoice(
                array_map(static fn(array $c): string => (string) $c['id'], $invoiceable),
                $id,
                $stamp,
            );
        });

        $this->log($context, 'payer_invoice.raised', 'payer_invoice', $id, [
            'payer_id' => $payerId, 'total' => $total, 'claims' => \count($invoiceable),
        ]);

        return $this->showInvoice($context, $id);
    }

    public function invoices(HospitalContext $context, array $filters): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->payers->invoices($context->branchFilterFor('payers'), [
            'payer_id' => Input::optionalUuid($filters, 'payer_id'),
            'status'   => Input::optionalString($filters, 'status', 16),
        ], $paging['perPage'], $paging['offset']);

        return [
            'data'        => $page['data'],
            'page'        => $paging['page'],
            'perPage'     => $paging['perPage'],
            'total'       => $page['total'],
            'outstanding' => $page['outstanding'],
        ];
    }

    public function showInvoice(HospitalContext $context, string $invoiceId): array
    {
        $context->assertCan('payers', AccessLevel::View);

        $branch  = $context->branchFilterFor('payers');
        $invoice = $this->payers->invoice($invoiceId, $branch);

        if ($invoice === null) {
            throw Input::refuse('invoice_id', 'That invoice was not found.');
        }

        return [
            'invoice' => $invoice,
            'claims'  => $this->payers->claims($branch, ['payer_invoice_id' => $invoiceId], 1000, 0)['data'],
        ];
    }

    public function recordInvoicePayment(HospitalContext $context, string $invoiceId, array $input): array
    {
        $context->assertCan('payers', AccessLevel::All);

        $branch  = $context->branchFilterFor('payers');
        $invoice = $this->payers->invoice($invoiceId, $branch);

        if ($invoice === null) {
            throw Input::refuse('invoice_id', 'That invoice was not found.');
        }

        $amount    = (int) Input::money($input, 'amount');
        $alreadyIn = (int) $invoice['paid_amount'];
        $total     = (int) $invoice['total_amount'];

        if ($amount <= 0) {
            throw Input::refuse('amount', 'A payment must be more than nothing.');
        }

        if ($alreadyIn + $amount > $total) {
            throw Input::refuse('amount', sprintf(
                'That is more than the invoice outstanding (%s).',
                number_format($total - $alreadyIn),
            ));
        }

        $paid   = $alreadyIn + $amount;
        $status = $paid >= $total ? 'paid' : 'part_paid';

        $claims = $this->payers->claims($branch, ['payer_invoice_id' => $invoiceId], 1000, 0)['data'];

        $this->work->write($context, 'Recording a payer payment', function (WriteStamp $stamp) use (
            $invoiceId, $paid, $status, $total, $claims, $input
        ): void {
            $this->payers->updateInvoice($invoiceId, [
                'paid_amount' => $paid,
                'status'      => $status,
                'settled_at'  => $status === 'paid' ? $stamp->at : null,
                'notes'       => Input::optionalString($input, 'reference', 2000),
            ], $stamp);

            // Settling the invoice settles its claims. Only when it is paid in
            // FULL: a part payment against a month of claims cannot say which
            // of them it was for, and guessing would mark the wrong ones paid.
            if ($status !== 'paid') {
                return;
            }

            foreach ($claims as $claim) {
                $this->payers->updateClaim((string) $claim['id'], [
                    'status'      => ClaimStatus::Paid->value,
                    'paid_amount' => (int) $claim['approved_amount'],
                    'paid_at'     => $stamp->at,
                ], $stamp);
            }
        });

        $this->log($context, 'payer_invoice.paid', 'payer_invoice', $invoiceId, [
            'amount' => $amount, 'status' => $status,
        ]);

        return $this->showInvoice($context, $invoiceId);
    }

    public function balances(HospitalContext $context): array
    {
        $context->assertCan('payers', AccessLevel::View);

        return $this->payers->payerBalances($context->branchFilterFor('payers'));
    }

    // ── The one mechanism ────────────────────────────────────────────────────

    /**
     * Make the payer's credit on a bill equal $amount, whatever it is now.
     *
     * Void what they were credited, credit the new figure, and let
     * `recalculate()` move the difference. Used by attach, by a short
     * approval and by a rejection — see the class note on why it is one
     * function and not three.
     *
     * @param array<string, mixed> $claim
     */
    private function restatePayerShare(
        HospitalContext $context,
        array $claim,
        int $amount,
        string $reason,
        WriteStamp $stamp,
    ): void
    {
        $memberId = $claim['member_id'] === null ? null : (string) $claim['member_id'];
        $before   = 0;

        if ($claim['payment_id'] !== null) {
            $payment = $this->bills->findPayment((string) $claim['payment_id'], null);

            if ($payment !== null && ($payment['is_voided'] ?? false) !== true) {
                $before = (int) $payment['amount'];
                $this->bills->voidPayment((string) $claim['payment_id'], $reason, $stamp);
            }
        }

        $paymentId = null;

        if ($amount > 0) {
            $paymentId = $this->creditPayer($context, $stamp, (string) $claim['bill_id'], $amount, $reason);
        }

        $this->payers->updateClaim((string) $claim['id'], ['payment_id' => $paymentId], $stamp);

        // The member's consumed cover follows the credit, by a DELTA. A member
        // whose claim was rejected gets their cover back; one approved short
        // gets the difference back. Computed from the two figures rather than
        // recounted, so two concurrent claims cannot lose one another.
        if ($memberId !== null && $amount !== $before) {
            $this->payers->addToUsedAmount($memberId, $amount - $before, $stamp);
        }
    }

    /**
     * Credit the payer's share onto the bill as a payment.
     *
     * `method = 'insurance'`, which is what keeps it out of the till: the
     * shift reconciliation filters on `method = 'cash'`.
     */
    private function creditPayer(
        HospitalContext $context,
        WriteStamp $stamp,
        string $billId,
        int $amount,
        string $note,
    ): ?string {
        if ($amount <= 0) {
            return null;
        }

        $id = Uuid::v4()->value;

        $this->bills->insertPayment([
            'id'           => $id,
            'receipt_no'   => $this->sequences->nextNumber(
                (string) $stamp->branchId, $context->branchCode, 'receipt', $stamp->at,
            ),
            'bill_id'      => $billId,
            'amount'       => $amount,
            'method'       => self::METHOD,
            // No cash changed hands, so there is nothing tendered and no
            // change. Writing the amount into `tendered` would put insurance
            // money into the drawer's expected figure.
            'tendered'     => null,
            'change_given' => null,
            // Deliberately NOT stamped with a shift: the money did not arrive
            // on anybody's till, and a shift that had to account for it could
            // never balance.
            'shift_id'     => null,
            'received_by'  => $context->userId === '' ? null : $context->userId,
            'paid_at'      => $stamp->at,
            'note'         => mb_substr($note, 0, 255),
        ], $stamp);

        return $id;
    }

    /**
     * The split for one bill under one membership.
     *
     * @param  array<string, mixed> $bill
     * @param  array<string, mixed> $member
     * @return array<string, mixed>
     */
    private function splitFor(array $bill, array $member): array
    {
        return CoverSplit::split(
            (int) $bill['total'],
            $this->percentFor($member),
            $this->fixedFor($member),
            $this->limitFor($member),
            (int) ($member['used_amount'] ?? 0),
        );
    }

    /** @param array<string, mixed> $member */
    private function percentFor(array $member): int
    {
        return CoverSplit::term(
            $this->nullableInt($member['copay_percent'] ?? null),
            $this->nullableInt($member['scheme_copay_percent'] ?? null),
            $this->nullableInt($member['payer_copay_percent'] ?? null),
        );
    }

    /** @param array<string, mixed> $member */
    private function fixedFor(array $member): int
    {
        return CoverSplit::term(
            $this->nullableInt($member['copay_fixed'] ?? null),
            $this->nullableInt($member['scheme_copay_fixed'] ?? null),
            $this->nullableInt($member['payer_copay_fixed'] ?? null),
        );
    }

    /** The member's own ceiling, else the scheme's. @param array<string, mixed> $member */
    private function limitFor(array $member): int
    {
        $own = (int) ($member['cover_limit'] ?? 0);

        return $own > 0 ? $own : (int) ($member['scheme_cover_limit'] ?? 0);
    }

    /** @param array<string, mixed> $member */
    private function remainingFor(array $member): ?int
    {
        $limit = $this->limitFor($member);

        return $limit === 0 ? null : max(0, $limit - (int) ($member['used_amount'] ?? 0));
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Absent means INHERIT (null); a typed zero means NONE.
     *
     * @param array<string, mixed> $input
     */
    private function optionalTerm(array $input, string $field, bool $percent): ?int
    {
        if (!\array_key_exists($field, $input) || trim((string) $input[$field]) === '') {
            return null;
        }

        return $percent
            ? Input::int($input, $field, min: 0, max: 100)
            : Input::money($input, $field);
    }

    /** @return array<string, mixed> */
    private function requirePayer(HospitalContext $context, string $payerId): array
    {
        $payer = $this->payers->payer($payerId, $context->branchFilterFor('payers'));

        if ($payer === null) {
            throw Input::refuse('payer_id', 'That payer was not found.');
        }

        return $payer;
    }

    /** @return array<string, mixed> */
    private function requireScheme(HospitalContext $context, string $schemeId): array
    {
        $scheme = $this->payers->scheme($schemeId, $context->branchFilterFor('payers'));

        if ($scheme === null) {
            throw Input::refuse('scheme_id', 'That scheme was not found.');
        }

        return $scheme;
    }

    /** @return array<string, mixed> */
    private function requireMember(HospitalContext $context, string $memberId): array
    {
        $member = $this->payers->member($memberId, $context->branchFilterFor('payers'));

        if ($member === null) {
            throw Input::refuse('member_id', 'That membership was not found.');
        }

        return $member;
    }

    /** @return array<string, mixed> */
    private function requireClaim(HospitalContext $context, string $claimId): array
    {
        $claim = $this->payers->claim($claimId, $context->branchFilterFor('payers'));

        if ($claim === null) {
            throw Input::refuse('claim_id', 'That claim was not found.');
        }

        return $claim;
    }

    /** @return array<string, mixed> */
    private function requireBill(HospitalContext $context, string $billId): array
    {
        $bill = $this->bills->find($billId, $context->branchFilterFor('payers'));

        if ($bill === null) {
            throw Input::refuse('bill_id', 'That bill was not found.');
        }

        return $bill;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
