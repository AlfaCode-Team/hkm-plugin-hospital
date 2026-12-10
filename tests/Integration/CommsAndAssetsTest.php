<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/** The messenger, the notice board, the SMS queue and the asset register. */
final class CommsAndAssetsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $nurseOne;
    private HospitalContext $nurseTwo;
    private HospitalContext $cashier;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_comms', '2026-12-01 09:00:00');

        $this->admin    = $this->hms->user('batte', [Role::Admin]);
        $this->nurseOne = $this->hms->user('achieng', [Role::Nurse]);
        $this->nurseTwo = $this->hms->user('apio', [Role::Nurse]);
        $this->cashier  = $this->hms->user('nakato', [Role::Cashier]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
        unset($_ENV['HMS_SMS_ENABLED'], $_SERVER['HMS_SMS_ENABLED']);
    }

    // ── Messaging ────────────────────────────────────────────────────────────

    public function test_a_message_to_one_person_reaches_only_them(): void
    {
        $this->hms->comms()->send($this->cashier, [
            'to_user_id' => $this->nurseOne->userId,
            'subject'    => 'Bed 4',
            'body'       => 'The family for bed 4 are at reception.',
        ]);

        self::assertSame(1, $this->hms->comms()->inbox($this->nurseOne, [])['total']);
        self::assertSame(0, $this->hms->comms()->inbox($this->nurseTwo, [])['total']);
        self::assertSame(1, $this->hms->comms()->outbox($this->cashier, [])['total']);
    }

    public function test_one_broadcast_row_reaches_every_holder_of_the_role(): void
    {
        $this->hms->comms()->send($this->admin, [
            'to_role' => 'nurse',
            'subject' => 'Handover',
            'body'    => 'Handover moves to 19:00 from Monday.',
        ]);

        // ONE row, two independent inboxes.
        self::assertSame(1, (int) $this->hms->rows('SELECT COUNT(*) AS n FROM hms_messages')[0]['n']);
        self::assertSame(1, $this->hms->comms()->inbox($this->nurseOne, [])['total']);
        self::assertSame(1, $this->hms->comms()->inbox($this->nurseTwo, [])['total']);
        self::assertSame(0, $this->hms->comms()->inbox($this->cashier, [])['total']);
    }

    public function test_reading_a_broadcast_is_tracked_per_person(): void
    {
        $this->hms->comms()->send($this->admin, ['to_role' => 'nurse', 'body' => 'Please read.']);

        $messageId = (string) $this->hms->comms()->inbox($this->nurseOne, [])['data'][0]['id'];
        $this->hms->comms()->markRead($this->nurseOne, $messageId);

        // Eight nurses are eight independent answers to "have you read it".
        self::assertSame(0, $this->hms->comms()->inbox($this->nurseOne, ['unread_only' => true])['total']);
        self::assertSame(1, $this->hms->comms()->inbox($this->nurseTwo, ['unread_only' => true])['total']);
    }

    public function test_reading_the_same_message_twice_is_harmless(): void
    {
        $this->hms->comms()->send($this->admin, ['to_role' => 'nurse', 'body' => 'Twice.']);
        $messageId = (string) $this->hms->comms()->inbox($this->nurseOne, [])['data'][0]['id'];

        // Two tabs, a refresh. It must not be a duplicate-key failure in front
        // of somebody reading a message.
        $this->hms->comms()->markRead($this->nurseOne, $messageId);
        $this->hms->comms()->markRead($this->nurseOne, $messageId);

        self::assertSame(0, $this->hms->comms()->inbox($this->nurseOne, ['unread_only' => true])['total']);
    }

    public function test_a_message_goes_to_a_person_or_a_role_and_not_both(): void
    {
        $this->expectExceptionMessage('not both and not neither');

        $this->hms->comms()->send($this->admin, [
            'to_user_id' => $this->nurseOne->userId, 'to_role' => 'nurse', 'body' => 'Both.',
        ]);
    }

    public function test_only_an_administrator_broadcasts(): void
    {
        $this->expectException(SecurityException::class);

        $this->hms->comms()->send($this->cashier, ['to_role' => 'nurse', 'body' => 'Everyone!']);
    }

    // ── The notice board ─────────────────────────────────────────────────────

    public function test_an_expired_notice_drops_off_the_board_by_itself(): void
    {
        $this->hms->comms()->postNotice($this->admin, [
            'title' => 'Fire drill', 'body' => 'Friday at 10:00.', 'expires_on' => '2026-12-05',
        ]);

        self::assertCount(1, $this->hms->comms()->notices($this->nurseOne, []));

        $this->hms->clock->setTo('2026-12-06 09:00:00');

        // A board nobody prunes is a board nobody reads.
        self::assertCount(0, $this->hms->comms()->notices($this->nurseOne, []));
    }

    public function test_a_notice_for_one_role_is_invisible_to_the_others(): void
    {
        $this->hms->comms()->postNotice($this->admin, [
            'title' => 'Nursing audit', 'body' => 'Charts by Friday.', 'audience_role' => 'nurse',
        ]);
        $this->hms->comms()->postNotice($this->admin, [
            'title' => 'Everyone', 'body' => 'Water will be off on Sunday.',
        ]);

        self::assertCount(2, $this->hms->comms()->notices($this->nurseOne, []));
        self::assertCount(1, $this->hms->comms()->notices($this->cashier, []));
    }

    public function test_pinned_notices_come_first(): void
    {
        $this->hms->comms()->postNotice($this->admin, ['title' => 'Ordinary', 'body' => 'x']);
        $this->hms->comms()->postNotice($this->admin, ['title' => 'Important', 'body' => 'y', 'is_pinned' => true]);

        self::assertSame('Important', (string) $this->hms->comms()->notices($this->nurseOne, [])[0]['title']);
    }

    // ── Reminders ────────────────────────────────────────────────────────────

    public function test_a_reminder_is_personal_and_appears_when_it_is_due(): void
    {
        $this->hms->comms()->setReminder($this->nurseOne, [
            'title' => 'Chase the lab for bed 3', 'remind_at' => '2026-12-01 14:00:00',
        ]);

        self::assertCount(0, $this->hms->comms()->reminders($this->nurseOne, []));
        self::assertCount(0, $this->hms->comms()->reminders($this->nurseTwo, []));

        $this->hms->clock->setTo('2026-12-01 14:30:00');

        self::assertCount(1, $this->hms->comms()->reminders($this->nurseOne, []));
        // Personal: setting one for somebody else is a message, and there is
        // a messenger for that.
        self::assertCount(0, $this->hms->comms()->reminders($this->nurseTwo, []));
    }

    public function test_a_completed_reminder_never_comes_back_however_the_list_is_filtered(): void
    {
        // `due_only` is a filter on TIME, and it used to carry "not done" with
        // it: the `done_at IS NULL` clause lived inside the same branch. So
        // clearing the box — which the console labels "clear it to see
        // reminders set for later too" — brought back every reminder the user
        // had ever completed, permanently, and the row's "Done" button looked
        // like it had done nothing.
        $this->hms->clock->setTo('2026-12-01 09:00:00');

        $due = $this->hms->comms()->setReminder($this->nurseOne, [
            'title' => 'Chase the lab', 'remind_at' => '2026-12-01 08:00:00',
        ]);
        $this->hms->comms()->setReminder($this->nurseOne, [
            'title' => 'Order more gloves', 'remind_at' => '2026-12-05 08:00:00',
        ]);

        // Ticked: due now only. Cleared: due now AND set for later.
        self::assertCount(1, $this->hms->comms()->reminders($this->nurseOne, []));
        self::assertCount(2, $this->hms->comms()->reminders($this->nurseOne, ['due_only' => '0']));

        $this->hms->comms()->completeReminder($this->nurseOne, (string) $due['id']);

        // Gone from BOTH, because done is not outstanding.
        self::assertCount(0, $this->hms->comms()->reminders($this->nurseOne, []));
        $left = $this->hms->comms()->reminders($this->nurseOne, ['due_only' => '0']);
        self::assertCount(1, $left);
        self::assertSame('Order more gloves', (string) $left[0]['title']);
    }

    public function test_completing_somebody_elses_reminder_is_refused(): void
    {
        $reminder = $this->hms->comms()->setReminder($this->nurseOne, [
            'title' => 'Mine', 'remind_at' => '2026-12-01 14:00:00',
        ]);

        $this->expectExceptionMessage('That reminder was not found.');

        $this->hms->comms()->completeReminder($this->nurseTwo, (string) $reminder['id']);
    }

    // ── SMS ──────────────────────────────────────────────────────────────────

    public function test_sms_is_refused_outright_when_it_is_not_switched_on(): void
    {
        // 5.12's default: in-app only, no running cost. A queue filling with
        // messages that will never leave is discovered weeks later by a
        // patient who says nobody told them.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SMS is not switched on');

        $this->hms->comms()->queueSms($this->cashier, [
            'to_phone' => '0772123456', 'body' => 'Your results are ready.',
        ]);
    }

    public function test_a_queued_message_waits_for_a_sender(): void
    {
        $_ENV['HMS_SMS_ENABLED'] = '1';
        $_SERVER['HMS_SMS_ENABLED'] = '1';

        $sms = $this->hms->comms()->queueSms($this->cashier, [
            'to_phone' => '0772123456',
            'body'     => 'Your results are ready for collection.',
            'kind'     => 'result_ready',
        ]);

        self::assertSame('queued', (string) $sms['status']);
        self::assertNull($sms['sent_at']);

        // Nothing here sends anything; a sender picks it up.
        self::assertCount(1, $this->hms->comms()->dueSms($this->admin, []));

        $this->hms->comms()->recordSmsResult($this->admin, (string) $sms['id'], [
            'status' => 'sent', 'provider_ref' => 'MSG-8841',
        ]);

        self::assertCount(0, $this->hms->comms()->dueSms($this->admin, []));
        self::assertSame('sent', (string) $this->hms->comms()->smsLog($this->admin, [])['data'][0]['status']);
    }

    public function test_a_patient_who_said_no_is_not_messaged(): void
    {
        $_ENV['HMS_SMS_ENABLED'] = '1';
        $_SERVER['HMS_SMS_ENABLED'] = '1';

        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Private Person', 'phone' => '0772999888',
        ])['patient'];

        // FR-1.1's "Receive SMS Reminders" is a consent flag, and sending
        // anyway is the thing that gets a hospital reported.
        $this->expectExceptionMessage('has not agreed to receive messages');

        $this->hms->comms()->queueSms($this->cashier, [
            'to_phone' => '0772999888', 'patient_id' => $patient['id'], 'body' => 'Hello.',
        ]);
    }

    public function test_a_message_scheduled_for_tomorrow_is_not_due_today(): void
    {
        $_ENV['HMS_SMS_ENABLED'] = '1';
        $_SERVER['HMS_SMS_ENABLED'] = '1';

        $this->hms->comms()->queueSms($this->cashier, [
            'to_phone'   => '0772123456',
            'body'       => 'You have an appointment tomorrow at 10:00.',
            'kind'       => 'appointment_reminder',
            'send_after' => '2026-12-02 08:00:00',
        ]);

        self::assertCount(0, $this->hms->comms()->dueSms($this->admin, []));

        $this->hms->clock->setTo('2026-12-02 08:30:00');
        self::assertCount(1, $this->hms->comms()->dueSms($this->admin, []));
    }

    public function test_a_number_that_is_not_a_number_is_refused(): void
    {
        $_ENV['HMS_SMS_ENABLED'] = '1';
        $_SERVER['HMS_SMS_ENABLED'] = '1';

        $this->expectExceptionMessage('does not look like a telephone number');

        $this->hms->comms()->queueSms($this->cashier, ['to_phone' => 'ring them', 'body' => 'Hello.']);
    }

    // ── Assets ───────────────────────────────────────────────────────────────

    public function test_a_new_machine_appears_on_the_service_list_without_being_serviced_first(): void
    {
        $asset = $this->hms->assetsOf()->register($this->admin, [
            'name'                  => 'Autoclave',
            'category'              => 'Sterilisation',
            'serial_no'             => 'AC-99812',
            'purchased_on'          => '2026-11-01',
            'purchase_cost'         => 4_500_000,
            'service_interval_days' => 90,
        ]);

        self::assertStringStartsWith('RS-AS', (string) $asset['asset']['asset_no']);
        // 90 days from purchase, not from "whenever somebody first services it".
        self::assertSame('2027-01-30', (string) $asset['asset']['next_service_on']);
    }

    public function test_recording_a_service_moves_the_due_date_in_the_same_breath(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Generator', 'purchased_on' => '2026-01-01', 'service_interval_days' => 180,
        ])['asset']['id'];

        $after = $this->hms->assetsOf()->recordService($this->admin, $assetId, [
            'service_type' => 'routine',
            'performed_on' => '2026-12-01',
            'provider'     => 'Kampala Power Services',
            'cost'         => 350_000,
        ]);

        self::assertSame('2027-05-30', (string) $after['asset']['next_service_on']);
        self::assertCount(1, $after['services']);
    }

    public function test_the_engineers_own_date_wins_over_the_interval(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Ultrasound', 'purchased_on' => '2026-01-01', 'service_interval_days' => 365,
        ])['asset']['id'];

        // They have just looked at the machine; the interval is a default
        // somebody typed when it was bought.
        $after = $this->hms->assetsOf()->recordService($this->admin, $assetId, [
            'performed_on' => '2026-12-01',
            'next_due_on'  => '2027-03-01',
            'notes'        => 'Probe wearing; look again in three months.',
        ]);

        self::assertSame('2027-03-01', (string) $after['asset']['next_service_on']);
    }

    public function test_a_service_puts_a_machine_under_repair_back_in_service(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Centrifuge', 'service_interval_days' => 180,
        ])['asset']['id'];

        $this->hms->assetsOf()->update($this->admin, $assetId, ['status' => 'under_repair']);

        $after = $this->hms->assetsOf()->recordService($this->admin, $assetId, [
            'service_type' => 'repair', 'performed_on' => '2026-12-01',
        ]);

        self::assertSame('in_service', (string) $after['asset']['status']);
    }

    public function test_a_retired_machine_is_not_resurrected_by_an_engineers_visit(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, ['name' => 'Old X-ray'])['asset']['id'];
        $this->hms->assetsOf()->update($this->admin, $assetId, ['status' => 'retired']);

        $after = $this->hms->assetsOf()->recordService($this->admin, $assetId, ['performed_on' => '2026-12-01']);

        self::assertSame('retired', (string) $after['asset']['status']);
    }

    public function test_the_due_list_looks_a_fortnight_ahead(): void
    {
        $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Due soon', 'purchased_on' => '2026-09-05', 'service_interval_days' => 90,
        ]);
        $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Due much later', 'purchased_on' => '2026-11-01', 'service_interval_days' => 365,
        ]);

        // A service is arranged before the machine stops, not after.
        $due = $this->hms->assetsOf()->dueForService($this->admin, []);

        self::assertSame(1, $due['total']);
        self::assertSame('Due soon', (string) $due['data'][0]['name']);
    }

    public function test_turning_a_schedule_off_takes_the_due_date_with_it(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, [
            'name' => 'Scheduled', 'purchased_on' => '2026-11-01', 'service_interval_days' => 30,
        ])['asset']['id'];

        $after = $this->hms->assetsOf()->update($this->admin, $assetId, ['service_interval_days' => 0]);

        // Otherwise it sits on the due list for ever with nothing to service
        // it on.
        self::assertNull($after['asset']['next_service_on']);
    }

    public function test_a_nurse_may_record_a_service_but_not_retire_a_machine(): void
    {
        $assetId = (string) $this->hms->assetsOf()->register($this->admin, ['name' => 'Suction pump'])['asset']['id'];

        $this->hms->assetsOf()->recordService($this->nurseOne, $assetId, ['service_type' => 'inspection']);

        $this->expectException(SecurityException::class);

        $this->hms->assetsOf()->update($this->nurseOne, $assetId, ['status' => 'retired']);
    }

    public function test_the_register_totals_what_the_hospital_owns(): void
    {
        $this->hms->assetsOf()->register($this->admin, ['name' => 'A', 'purchase_cost' => 1_000_000]);
        $this->hms->assetsOf()->register($this->admin, ['name' => 'B', 'purchase_cost' => 2_500_000]);

        self::assertSame(3_500_000, $this->hms->assetsOf()->assets($this->admin, [])['value']);
    }
}
