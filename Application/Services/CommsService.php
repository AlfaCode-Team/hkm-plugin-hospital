<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\CommsServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CommsRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;

/**
 * Talking: to colleagues, to the whole hospital, to yourself, and to patients.
 *
 * SMS IS OFF UNTIL SOMEBODY TURNS IT ON.
 * --------------------------------------
 * 5.12 chose in-app notices precisely so a rural clinic pays nothing to run
 * the system. `HMS_SMS_ENABLED` is the switch, and with it off
 * {@see queueSms()} REFUSES rather than queueing — a queue filling with
 * messages that will never leave is worse than a clear "SMS is not
 * configured", because the first is discovered weeks later by a patient who
 * says nobody told them.
 *
 * Nothing here sends anything. Sending needs a gateway, credit and a
 * long-running process, all of which belong outside a request.
 */
final readonly class CommsService implements CommsServiceContract
{
    public function __construct(
        private CommsRepository $comms,
        private UserRepository $users,
        private PatientRepository $patients,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Messages ─────────────────────────────────────────────────────────────

    public function inbox(HospitalContext $context, array $filters): array
    {
        $paging = Input::paging($filters, default: 50);
        $roles  = $this->roleValues($context);

        $page = $this->comms->inboxFor(
            $context->userId,
            $roles,
            $context->branchFilterFor('patients'),
            Input::bool($filters, 'unread_only'),
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $page['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
            'unread'  => $this->comms->unreadCountFor($context->userId, $roles, $context->branchFilterFor('patients')),
        ];
    }

    public function outbox(HospitalContext $context, array $filters): array
    {
        $paging = Input::paging($filters, default: 50);
        $page   = $this->comms->outboxFor(
            $context->userId,
            $context->branchFilterFor('patients'),
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function send(HospitalContext $context, array $input): array
    {
        $toUserId = Input::optionalUuid($input, 'to_user_id');
        $toRole   = Input::optionalString($input, 'to_role', 24);

        // Exactly one. Both set would be two different audiences on one row,
        // and the inbox query would return it twice to anybody in both.
        if (($toUserId === null) === ($toRole === null)) {
            throw Input::refuse('to_user_id', 'Send to one person or to one role, not both and not neither.');
        }

        if ($toUserId !== null && $this->users->find($toUserId) === null) {
            throw Input::refuse('to_user_id', 'That member of staff was not found.');
        }

        if ($toRole !== null) {
            // Validated against the role list, so a typo does not create a
            // message addressed to an audience that cannot exist.
            Role::parse($toRole);

            // Broadcasting to the whole hospital is an administrator's act.
            $context->assertCan('admin', AccessLevel::Create);
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'           => $id,
            'from_user_id' => $context->userId === '' ? null : $context->userId,
            'from_name'    => $context->fullName,
            'to_user_id'   => $toUserId,
            'to_role'      => $toRole === null ? null : strtolower($toRole),
            'subject'      => Input::optionalString($input, 'subject', 200),
            'body'         => Input::string($input, 'body', 4000),
            'is_broadcast' => $toRole !== null ? 1 : 0,
        ];

        $this->work->write($context, 'Sending a message', function (WriteStamp $stamp) use ($columns): void {
            $this->comms->insertMessage($columns + ['sent_at' => $stamp->at], $stamp);
        });

        return $this->comms->message($id, $context->branchFilterFor('patients')) ?? [];
    }

    public function markRead(HospitalContext $context, string $messageId): void
    {
        $this->work->write($context, 'Marking a message read', function (WriteStamp $stamp) use (
            $context, $messageId
        ): void {
            $this->comms->markRead([
                'id'         => Uuid::v4()->value,
                'message_id' => $messageId,
                'user_id'    => $context->userId,
                'read_at'    => $stamp->at,
            ], $stamp);
        });
    }

    // ── The notice board ─────────────────────────────────────────────────────

    public function notices(HospitalContext $context, array $filters): array
    {
        return $this->comms->noticesFor(
            $this->roleValues($context),
            $context->branchFilterFor('patients'),
            $this->work->today(),
            (int) (Input::int($filters, 'limit', min: 1, max: 100, required: false) ?? 25),
        );
    }

    public function postNotice(HospitalContext $context, array $input): array
    {
        $context->assertCan('admin', AccessLevel::Create);

        $audience = Input::optionalString($input, 'audience_role', 24);

        if ($audience !== null) {
            Role::parse($audience);
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'             => $id,
            'title'          => Input::string($input, 'title', 200),
            'body'           => Input::string($input, 'body', 8000),
            'posted_by'      => $context->userId === '' ? null : $context->userId,
            'posted_by_name' => $context->fullName,
            'expires_on'     => Input::date($input, 'expires_on', required: false),
            'audience_role'  => $audience === null ? null : strtolower($audience),
            'is_pinned'      => Input::bool($input, 'is_pinned') ? 1 : 0,
        ];

        $this->work->write($context, 'Posting a notice', function (WriteStamp $stamp) use ($columns): void {
            $this->comms->insertNotice($columns + ['posted_at' => $stamp->at], $stamp);
        });

        $this->log($context, 'notice.posted', 'notice', $id, ['title' => $columns['title']]);

        return $columns;
    }

    public function removeNotice(HospitalContext $context, string $noticeId, array $input): void
    {
        $context->assertCan('admin', AccessLevel::All);

        $reason = Input::reason($input);

        $this->work->write($context, 'Taking a notice down', function (WriteStamp $stamp) use ($noticeId, $reason): void {
            $this->comms->voidNotice($noticeId, $reason, $stamp);
        });

        $this->log($context, 'notice.removed', 'notice', $noticeId, ['reason' => $reason]);
    }

    // ── Reminders ────────────────────────────────────────────────────────────

    public function reminders(HospitalContext $context, array $filters): array
    {
        return $this->comms->remindersFor(
            $context->userId,
            $context->branchFilterFor('patients'),
            Input::bool($filters, 'due_only', true),
            $this->work->stampedNow(),
            (int) (Input::int($filters, 'limit', min: 1, max: 200, required: false) ?? 50),
        );
    }

    public function setReminder(HospitalContext $context, array $input): array
    {
        $id = Uuid::v4()->value;

        $remindAt = trim((string) ($input['remind_at'] ?? ''));

        try {
            $when = $remindAt === ''
                ? $this->work->now()->modify('+1 day')
                : new \DateTimeImmutable($remindAt);
        } catch (\Throwable) {
            throw Input::refuse('remind_at', 'Write the time as YYYY-MM-DD HH:MM.');
        }

        $columns = [
            'id'        => $id,
            // A reminder is PERSONAL — always your own. Setting one for
            // somebody else is a message, and there is a messenger for that.
            'user_id'   => $context->userId,
            'title'     => Input::string($input, 'title', 200),
            'body'      => Input::optionalString($input, 'body', 2000),
            'remind_at' => $when->format('Y-m-d H:i:s'),
            'done_at'   => null,
            'entity'    => Input::optionalString($input, 'entity', 48),
            'entity_id' => Input::optionalUuid($input, 'entity_id'),
        ];

        $this->work->write($context, 'Setting a reminder', function (WriteStamp $stamp) use ($columns): void {
            $this->comms->insertReminder($columns, $stamp);
        });

        return $this->comms->reminder($id, $context->branchFilterFor('patients')) ?? [];
    }

    public function completeReminder(HospitalContext $context, string $reminderId): array
    {
        $branch   = $context->branchFilterFor('patients');
        $reminder = $this->comms->reminder($reminderId, $branch);

        if ($reminder === null || (string) $reminder['user_id'] !== $context->userId) {
            // One message for "not found" and "somebody else's". Telling them
            // apart would say which reminders exist.
            throw Input::refuse('reminder_id', 'That reminder was not found.');
        }

        $this->work->write($context, 'Completing a reminder', function (WriteStamp $stamp) use ($reminderId): void {
            $this->comms->updateReminder($reminderId, ['done_at' => $stamp->at], $stamp);
        });

        return $this->comms->reminder($reminderId, $branch) ?? [];
    }

    // ── SMS ──────────────────────────────────────────────────────────────────

    public function queueSms(HospitalContext $context, array $input): array
    {
        $context->assertCan('patients', AccessLevel::Create);

        if (!self::smsEnabled()) {
            // REFUSED, not queued. A queue filling with messages that will
            // never leave is discovered weeks later by a patient who says
            // nobody told them.
            throw new \DomainException(
                'SMS is not switched on for this hospital. Set HMS_SMS_ENABLED to use it.',
            );
        }

        $phone = Input::string($input, 'to_phone', 40);

        if (preg_match('/^\+?[0-9][0-9 \-]{6,}$/', $phone) !== 1) {
            throw Input::refuse('to_phone', 'That does not look like a telephone number.');
        }

        $patientId = Input::optionalUuid($input, 'patient_id');

        if ($patientId !== null) {
            $patient = $this->patients->find($patientId, $context->branchFilterFor('patients'));

            if ($patient === null) {
                throw Input::refuse('patient_id', 'That patient was not found.');
            }

            // The patient said no. FR-1.1's "Receive SMS Reminders" is a
            // consent flag, and sending anyway is the thing that gets a
            // hospital reported.
            if (($patient['sms_opt_in'] ?? false) !== true) {
                throw new \DomainException('That patient has not agreed to receive messages.');
            }
        }

        $sendAfter = Input::optionalString($input, 'send_after', 19);
        $id        = Uuid::v4()->value;

        $columns = [
            'id'           => $id,
            'to_phone'     => $phone,
            'patient_id'   => $patientId,
            'body'         => Input::string($input, 'body', 1000),
            'kind'         => Input::oneOf($input, 'kind',
                ['appointment_reminder', 'followup', 'result_ready', 'balance', 'manual'], default: 'manual'),
            'status'       => 'queued',
            'send_after'   => $sendAfter,
            'sent_at'      => null,
            'attempts'     => 0,
            'provider_ref' => null,
            'error'        => null,
            'entity_id'    => Input::optionalUuid($input, 'entity_id'),
        ];

        $this->work->write($context, 'Queueing an SMS', function (WriteStamp $stamp) use ($columns): void {
            $this->comms->queueSms($columns + ['queued_at' => $stamp->at], $stamp);
        });

        return $this->comms->sms($id, $context->branchFilterFor('patients')) ?? [];
    }

    public function smsLog(HospitalContext $context, array $filters): array
    {
        $context->assertCan('patients', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $page   = $this->comms->smsMessages($context->branchFilterFor('patients'), [
            'status'     => Input::optionalString($filters, 'status', 16),
            'kind'       => Input::optionalString($filters, 'kind', 32),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function dueSms(HospitalContext $context, array $filters): array
    {
        $context->assertCan('admin', AccessLevel::View);

        return $this->comms->dueSms(
            $context->branchFilterFor('admin'),
            $this->work->stampedNow(),
            (int) (Input::int($filters, 'limit', min: 1, max: 200, required: false) ?? 50),
        );
    }

    public function recordSmsResult(HospitalContext $context, string $smsId, array $input): array
    {
        $context->assertCan('admin', AccessLevel::Create);

        $branch = $context->branchFilterFor('admin');
        $sms    = $this->comms->sms($smsId, $branch);

        if ($sms === null) {
            throw Input::refuse('sms_id', 'That message was not found.');
        }

        $status = Input::oneOf($input, 'status', ['sent', 'failed', 'cancelled']);

        $this->work->write($context, 'Recording an SMS result', function (WriteStamp $stamp) use (
            $smsId, $sms, $status, $input
        ): void {
            $this->comms->updateSms($smsId, [
                'status'       => $status,
                'sent_at'      => $status === 'sent' ? $stamp->at : null,
                // Counted on EVERY attempt, successful or not, so a message
                // that keeps failing can be given up on.
                'attempts'     => (int) $sms['attempts'] + 1,
                'provider_ref' => Input::optionalString($input, 'provider_ref', 120),
                'error'        => $status === 'failed' ? Input::optionalString($input, 'error', 500) : null,
            ], $stamp);
        });

        return $this->comms->sms($smsId, $branch) ?? [];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** 5.12's default: off, and no running cost. */
    private static function smsEnabled(): bool
    {
        $value = env('HMS_SMS_ENABLED');

        return \in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return list<string> */
    private function roleValues(HospitalContext $context): array
    {
        return array_map(static fn(Role $r): string => $r->value, $context->roles);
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
