<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The staff messenger, the notice board, personal reminders, and SMS.
 *
 * 5.12 said "in-app only, no SMS, no email, so there is no running cost", and
 * that is still the default. {@see queueSms()} writes to a QUEUE and sends
 * nothing; a hospital that configures no gateway accumulates nothing, because
 * nothing is queued unless `HMS_SMS_ENABLED` is on.
 */
interface CommsServiceContract
{
    // ── Messages ─────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, unread: int} */
    public function inbox(HospitalContext $context, array $filters): array;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function outbox(HospitalContext $context, array $filters): array;

    /**
     * Send to one person, or to a whole role.
     *
     * @param  array<string, mixed> $input  to_user_id or to_role, subject, body
     * @return array<string, mixed>
     */
    public function send(HospitalContext $context, array $input): array;

    public function markRead(HospitalContext $context, string $messageId): void;

    // ── The notice board ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> live notices for this person */
    public function notices(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input  title, body, expires_on, audience_role @return array<string, mixed> */
    public function postNotice(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function removeNotice(HospitalContext $context, string $noticeId, array $input): void;

    // ── Reminders ────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function reminders(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input  title, body, remind_at @return array<string, mixed> */
    public function setReminder(HospitalContext $context, array $input): array;

    /** @return array<string, mixed> */
    public function completeReminder(HospitalContext $context, string $reminderId): array;

    // ── SMS ──────────────────────────────────────────────────────────────────

    /**
     * Put one message on the queue. Sends nothing.
     *
     * Refuses when SMS is switched off, rather than queueing messages that
     * will never leave — a queue filling up invisibly is worse than a clear
     * refusal.
     *
     * @param  array<string, mixed> $input  to_phone, patient_id, body, kind, send_after
     * @return array<string, mixed>
     */
    public function queueSms(HospitalContext $context, array $input): array;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function smsLog(HospitalContext $context, array $filters): array;

    /**
     * What a sender should pick up now.
     *
     * @return list<array<string, mixed>>
     */
    public function dueSms(HospitalContext $context, array $filters): array;

    /**
     * Record what the gateway said.
     *
     * @param  array<string, mixed> $input  status, provider_ref, error
     * @return array<string, mixed>
     */
    public function recordSmsResult(HospitalContext $context, string $smsId, array $input): array;
}
