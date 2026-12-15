<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Services\MobileMoneyService;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Gateways\MobileMoneyGateway;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\MobileMoneyRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Tests\Unit\Plugins\Hospital\Support\FakeEncryption;
use Tests\Unit\Plugins\Hospital\Support\FakeHttpClient;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Mobile money against a real (throwaway) hospital database, with the provider
 * replaced by {@see FakeHttpClient}. NO LIVE CALL IS MADE: the fake records every
 * request and answers from a script the test writes.
 *
 * What this proves: the money rules — credit only on confirmation, once, out of
 * the drawer; idempotency; refusal without a client; the callback's token; the
 * unmatched list. What it does NOT prove: that MTN or Airtel accept the request
 * shapes in MobileMoneyGateway. Those are unverified and are marked as such there.
 */
final class MobileMoneyTest extends TestCase
{
    private const string SECRET = 'api-key-7f3c9e2d1b0a';

    private HospitalHarness $hms;
    private string $consultation;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private FakeHttpClient $http;
    private MobileMoneyService $service;
    private string $providerId;
    private string $token;
    private string $billId;
    private int $owed;

    /** What the fake provider reports when asked about a request. */
    private string $providerStatus = 'PENDING';
    private ?string $providerAmount = null;

    /** The HTTP status the fake gives when asked to take a payment. */
    private int $dialStatus = 202;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('momo_suite');
        $this->admin = $this->hms->user('batte', [Role::Admin]);

        $this->consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'  => 'Consultation',
            'price' => 30_000,
        ])['id'];

        $cashier       = $this->hms->user('nakato', [Role::Cashier]);
        $this->cashier = $cashier->withShift(
            (string) $this->hms->shifts()->open($cashier, ['opening_float' => 0])['id'],
        );

        $this->http    = new FakeHttpClient();
        $this->http->respond = $this->provider(...);
        $this->service = $this->serviceWith($this->http);

        $created = $this->service->createProvider($this->admin, [
            'provider'            => 'mtn',
            'display_name'        => 'MTN main till',
            'environment'         => 'sandbox',
            'api_base_url'        => 'https://sandbox.example-provider.test',
            'client_id'           => 'api-user-1',
            'client_secret'       => self::SECRET,
            'subscription_key'    => 'sub-key-0042',
            'callback_base_url'   => 'https://hms.example.org',
        ]);

        $this->providerId = (string) $created['provider']['id'];
        $this->token      = basename((string) $created['callback_url']);

        $this->billId = $this->billFor('Sarah Nambi');
        $this->owed   = (int) $this->hms->billing()->show($this->cashier, $this->billId)['bill']['balance'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── Credentials ──────────────────────────────────────────────────────────

    public function test_the_api_secret_is_stored_encrypted_and_no_read_returns_it(): void
    {
        $row = $this->hms->rows(
            'SELECT client_secret_enc, secret_hint, callback_token_hash FROM hms_momo_providers WHERE id = :id',
            ['id' => $this->providerId],
        )[0];

        self::assertStringStartsWith('enc1:', (string) $row['client_secret_enc'], 'stored through the encryption port');
        self::assertStringNotContainsString(self::SECRET, (string) $row['client_secret_enc']);
        self::assertSame(substr(self::SECRET, -4), (string) $row['secret_hint'], 'the hint is the last four');
        self::assertSame(hash('sha256', $this->token), (string) $row['callback_token_hash'], 'only the digest of the token is kept');

        $shown = $this->service->showProvider($this->admin, $this->providerId);
        $json  = (string) json_encode($shown);

        self::assertStringNotContainsString(self::SECRET, $json);
        self::assertStringNotContainsString('sub-key-0042', $json);
        self::assertStringNotContainsString($this->token, $json, 'the callback token is shown once and never read back');
        self::assertArrayNotHasKey('client_secret_enc', $shown['provider']);
        self::assertArrayNotHasKey('callback_token_hash', $shown['provider']);
        self::assertTrue($shown['provider']['subscription_key_set']);
    }

    public function test_a_cashier_cannot_register_list_or_read_a_provider(): void
    {
        $this->expectException(SecurityException::class);

        $this->service->providers($this->cashier, []);
    }

    public function test_a_failed_credential_check_refuses_and_records_nothing(): void
    {
        $this->http->respond = static fn(): HttpClientResponse => new HttpClientResponse(401, '');

        try {
            $this->service->verifyProvider($this->admin, $this->providerId);
            self::fail('a provider that refuses the credentials must not be recorded as verified');
        } catch (ServiceException $e) {
            self::assertSame(422, $e->getCode());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        self::assertNull($this->service->showProvider($this->admin, $this->providerId)['provider']['last_verified_at']);
    }

    public function test_a_passing_credential_check_is_recorded(): void
    {
        $this->http->respond = static fn(): HttpClientResponse => new HttpClientResponse(200, '{"access_token":"t"}');

        $verified = $this->service->verifyProvider($this->admin, $this->providerId)['provider'];

        self::assertNotNull($verified['last_verified_at']);
    }

    public function test_changing_the_secret_clears_the_last_check(): void
    {
        $this->http->respond = static fn(): HttpClientResponse => new HttpClientResponse(200, '{"access_token":"t"}');
        $this->service->verifyProvider($this->admin, $this->providerId);

        $after = $this->service->updateProvider($this->admin, $this->providerId, ['client_secret' => 'rotated-secret-9921'])['provider'];

        self::assertNull($after['last_verified_at'], 'the check described the old secret');
        self::assertSame('9921', $after['secret_hint']);
    }

    public function test_a_callback_token_is_rotated_and_the_old_one_stops_working(): void
    {
        $rotated  = $this->service->rotateCallbackToken($this->admin, $this->providerId);
        $newToken = basename((string) $rotated['callback_url']);

        self::assertNotSame($this->token, $newToken);
        self::assertNull($this->service->providerIdForCallbackToken($this->token), 'the old URL is dead at once');
        self::assertSame($this->providerId, $this->service->providerIdForCallbackToken($newToken));
    }

    // ── Refusals before any money moves ──────────────────────────────────────

    public function test_without_an_http_client_a_request_is_refused_in_words_and_no_row_is_left(): void
    {
        $service = $this->serviceWith(null);

        try {
            $service->initiate($this->cashier, $this->request());
            self::fail('no client, no dial, and no pretence that a dial happened');
        } catch (ServiceException $e) {
            self::assertSame(503, $e->getCode());
            self::assertStringContainsString('not connected', $e->getMessage());
        }

        self::assertSame(0, $this->collectionCount(), 'nothing recorded for a dial that cannot happen');
    }

    public function test_a_collection_needs_an_open_shift_as_every_other_payment_does(): void
    {
        $noShift = $this->hms->user('kato', [Role::Cashier]);

        try {
            $this->service->initiate($noShift, $this->request());
            self::fail('money with no till cannot be counted');
        } catch (ServiceException $e) {
            self::assertSame(409, $e->getCode());
        }

        self::assertSame(0, $this->collectionCount());
    }

    public function test_an_amount_above_what_the_bill_owes_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->service->initiate($this->cashier, $this->request(null, $this->owed + 1));
    }

    public function test_a_cashier_names_the_network_and_the_live_account_for_it_is_used(): void
    {
        $request = $this->request();
        unset($request['provider_id']);
        $request['network'] = 'mtn';

        $result = $this->service->initiate($this->cashier, $request);

        self::assertSame($this->providerId, $result['transaction']['provider_id']);
        self::assertSame('sent', $result['transaction']['status']);
    }

    public function test_a_network_with_no_live_account_at_this_branch_is_refused_by_name(): void
    {
        $request = $this->request();
        unset($request['provider_id']);
        $request['network'] = 'airtel';

        $this->expectException(ValidationException::class);

        try {
            $this->service->initiate($this->cashier, $request);
        } finally {
            self::assertSame(0, $this->collectionCount());
        }
    }

    public function test_two_live_accounts_on_one_network_are_refused_rather_than_guessed(): void
    {
        $this->service->createProvider($this->admin, [
            'provider'          => 'mtn',
            'display_name'      => 'MTN second till',
            'environment'       => 'sandbox',
            'api_base_url'      => 'https://sandbox.example-provider.test',
            'client_id'         => 'api-user-2',
            'client_secret'     => self::SECRET,
            'subscription_key'  => 'sub-key-0043',
            'callback_base_url' => 'https://hms.example.org',
        ]);

        $request = $this->request();
        unset($request['provider_id']);
        $request['network'] = 'mtn';

        $this->expectException(ValidationException::class);

        try {
            $this->service->initiate($this->cashier, $request);
        } finally {
            self::assertSame(0, $this->collectionCount());
        }
    }

    public function test_an_unknown_network_is_refused_before_anything_is_dialled(): void
    {
        $request = $this->request();
        unset($request['provider_id']);
        $request['network'] = 'vodafone';

        $this->expectException(ValidationException::class);

        try {
            $this->service->initiate($this->cashier, $request);
        } finally {
            self::assertSame(0, $this->http->count('POST', '/requesttopay'));
        }
    }

    // ── Idempotency ──────────────────────────────────────────────────────────

    public function test_an_accepted_request_is_sent_and_no_money_is_credited_before_the_provider_confirms(): void
    {
        $result = $this->initiate();

        self::assertFalse($result['duplicate']);
        self::assertSame('sent', $result['transaction']['status']);
        self::assertSame(1, $this->http->count('POST', '/requesttopay'));

        $request = $this->http->sent[array_key_last($this->http->sent)];
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $request['headers']['X-Reference-Id'], 'our reference is a UUID, as MTN requires');
        self::assertSame($this->reference($result['transaction']['id']), $request['headers']['X-Reference-Id'], 'the reference is ours, made before the dial');

        self::assertSame(0, $this->paymentCount(), 'a pending collection is not money');
        self::assertSame($this->owed, (int) $this->hms->billing()->show($this->cashier, $this->billId)['bill']['balance']);
    }

    public function test_the_same_client_key_returns_the_same_collection_and_dials_once(): void
    {
        $key   = Uuid::v4()->value;
        $first = $this->initiate($key);
        $again = $this->initiate($key);

        self::assertFalse($first['duplicate']);
        self::assertTrue($again['duplicate']);
        self::assertSame($first['transaction']['id'], $again['transaction']['id']);
        self::assertSame(1, $this->http->count('POST', '/requesttopay'), 'a double tap is one dial, not two');
    }

    public function test_a_second_request_for_a_bill_still_waiting_on_the_provider_is_refused(): void
    {
        $this->initiate();

        try {
            $this->initiate();
            self::fail('a second request while the first is waiting would charge the patient twice');
        } catch (\DomainException $e) {
            self::assertStringContainsString('already waiting', $e->getMessage());
        }

        self::assertSame(1, $this->http->count('POST', '/requesttopay'));
    }

    // ── Confirmation and the credit ──────────────────────────────────────────

    public function test_a_provider_confirmation_credits_the_bill_once_as_a_payment_outside_the_drawer(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];

        $this->providerStatus = 'SUCCESSFUL';
        $checked = $this->service->checkStatus($this->cashier, $id)['transaction'];

        self::assertSame('successful', $checked['status']);
        self::assertNotNull($checked['payment_id']);

        $payments = $this->hms->rows(
            'SELECT method, amount, shift_id FROM hms_payments WHERE bill_id = :b AND is_voided = :v',
            ['b' => $this->billId, 'v' => 0],
        );

        self::assertCount(1, $payments);
        self::assertSame('mtn_momo', $payments[0]['method']);
        self::assertSame($this->owed, (int) $payments[0]['amount']);
        self::assertNull($payments[0]['shift_id'], 'not stamped with a till: the drawer count must not see it');

        $bill = $this->hms->billing()->show($this->cashier, $this->billId)['bill'];
        self::assertSame(0, (int) $bill['balance']);
        self::assertSame('cleared', $bill['status']);

        $drawer = $this->hms->makeInScope(ShiftRepository::class)->cashReceived((string) $this->cashier->shiftId);
        self::assertSame(0, $drawer, 'the till expects no cash for a mobile money payment');

        // The same confirmation again, by a check and by a callback, credits nothing more.
        $this->service->checkStatus($this->cashier, $id);
        $this->service->acceptCallback($this->providerId, (string) json_encode(['externalId' => $this->reference($id)]));

        self::assertSame(1, $this->paymentCount(), 'credited once, however many times it is confirmed');
    }

    public function test_a_confirmation_for_a_different_amount_is_recorded_as_unmatched_and_not_credited(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];

        $this->providerStatus = 'SUCCESSFUL';
        $this->providerAmount = (string) ($this->owed - 1_000);

        $checked = $this->service->checkStatus($this->cashier, $id)['transaction'];

        self::assertSame('successful', $checked['status'], 'the provider did confirm money');
        self::assertNull($checked['payment_id'], 'but the bill does not take a different figure');
        self::assertStringContainsString('Not credited', (string) $checked['status_message']);
        self::assertSame($this->owed, (int) $this->hms->billing()->show($this->cashier, $this->billId)['bill']['balance']);

        $day = $this->today();
        $unmatched = $this->service->reconciliation($this->admin, ['from' => $day, 'to' => $day])['unmatched'];

        self::assertSame(1, $unmatched['total']);
        self::assertSame($this->owed, $unmatched['amount']);
    }

    public function test_a_confirmation_for_a_bill_that_has_since_been_voided_is_listed_not_credited(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];
        $this->hms->billing()->voidBill($this->admin, $this->billId, ['reason' => 'Entered against the wrong patient']);

        $this->providerStatus = 'SUCCESSFUL';
        $checked = $this->service->checkStatus($this->cashier, $id)['transaction'];

        self::assertNull($checked['payment_id']);
        self::assertStringContainsString('voided', (string) $checked['status_message']);
        self::assertSame(0, $this->paymentCount());
    }

    public function test_a_callback_on_its_own_credits_nothing(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];

        // The provider still says pending. The callback says something happened.
        $this->providerStatus = 'PENDING';
        $this->service->acceptCallback($this->providerId, (string) json_encode([
            'externalId' => $this->reference($id),
            'status'     => 'SUCCESSFUL',
        ]));

        $row = $this->hms->rows('SELECT status, callback_payload FROM hms_momo_transactions WHERE id = :id', ['id' => $id])[0];

        self::assertSame('sent', $row['status'], 'the body of a callback is never believed for a status');
        self::assertNotNull($row['callback_payload'], 'what the provider said is kept as the record');
        self::assertSame(0, $this->paymentCount());
    }

    public function test_a_callback_is_only_recognised_with_its_token_and_only_while_the_provider_is_active(): void
    {
        self::assertNull($this->service->providerIdForCallbackToken('not-the-token'));
        self::assertNull($this->service->providerIdForCallbackToken(''));
        self::assertSame($this->providerId, $this->service->providerIdForCallbackToken($this->token));

        $this->service->updateProvider($this->admin, $this->providerId, ['is_active' => false]);

        self::assertNull($this->service->providerIdForCallbackToken($this->token), 'a switched-off account takes no callbacks');
    }

    public function test_a_callback_naming_nothing_known_is_ignored_quietly(): void
    {
        // Nothing to act on, and no error that would tell the caller so.
        $this->service->acceptCallback($this->providerId, (string) json_encode(['externalId' => Uuid::v4()->value]));
        $this->service->acceptCallback($this->providerId, 'not json at all');

        self::assertSame(0, $this->paymentCount());
    }

    // ── Refusal and unclear answers from the provider ────────────────────────

    public function test_a_definite_refusal_by_the_provider_fails_the_request_and_an_unclear_one_is_left_for_checking(): void
    {
        $this->dialStatus = 400;
        $refused = $this->initiate()['transaction'];

        self::assertSame('failed', $refused['status'], 'nothing reached the phone, so the cashier may try again');

        $this->dialStatus = 503;
        $unclear = $this->initiate()['transaction'];

        self::assertSame('sent', $unclear['status'], 'it may have reached the phone: never treated as refused');
        self::assertStringContainsString('Check the status', (string) $unclear['status_message']);
    }

    public function test_a_finished_request_cannot_be_cancelled_again(): void
    {
        $this->dialStatus = 202;
        $id = (string) $this->initiate()['transaction']['id'];

        $this->providerStatus = 'PENDING';
        $cancelled = $this->service->cancel($this->cashier, $id, ['reason' => 'Patient walked away'])['transaction'];

        self::assertSame('cancelled', $cancelled['status']);

        try {
            $this->service->cancel($this->cashier, $id, ['reason' => 'Again']);
            self::fail('a finished request is not cancelled a second time');
        } catch (\DomainException $e) {
            self::assertStringContainsString('finished', $e->getMessage());
        }
    }

    public function test_a_request_the_customer_has_already_paid_cannot_be_cancelled_on_the_till(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];

        // The customer paid on their phone before the cashier pressed cancel.
        $this->providerStatus = 'SUCCESSFUL';

        try {
            $this->service->cancel($this->cashier, $id, ['reason' => 'Patient left']);
            self::fail('the money has gone through: cancelling would hide it');
        } catch (\DomainException $e) {
            self::assertStringContainsString('already paid', $e->getMessage());
        }

        self::assertSame(1, $this->paymentCount(), 'and it was credited, not lost');
    }

    // ── Reconciliation ───────────────────────────────────────────────────────

    public function test_a_credited_collection_reconciles_once_and_cannot_be_voided(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];
        $this->providerStatus = 'SUCCESSFUL';
        $this->service->checkStatus($this->cashier, $id);

        try {
            $this->service->voidCollection($this->admin, $id, ['reason' => 'Changed my mind']);
            self::fail('a paid collection is reversed through its payment, not voided');
        } catch (\DomainException $e) {
            self::assertStringContainsString('reversed by voiding that payment', $e->getMessage());
        }

        $reconciled = $this->service->reconcile($this->admin, $id)['transaction'];
        self::assertSame('reconciled', $reconciled['status']);

        try {
            $this->service->reconcile($this->admin, $id);
            self::fail('reconciled twice');
        } catch (\DomainException) {
            // expected: only a confirmed, credited collection can be reconciled
        }

        $day = $this->today();
        self::assertSame([], $this->service->reconciliation($this->admin, ['from' => $day, 'to' => $day])['unmatched']['data']);
    }

    public function test_a_cashier_cannot_reconcile_or_void(): void
    {
        $id = (string) $this->initiate()['transaction']['id'];

        $this->expectException(SecurityException::class);

        $this->service->voidCollection($this->cashier, $id, ['reason' => 'Mine to void']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The fake provider: token, request-to-pay and status, scripted by the test.
     */
    private function provider(string $method, string $url, array $headers, mixed $body): HttpClientResponse
    {
        if (str_contains($url, '/collection/token/')) {
            return new HttpClientResponse(200, '{"access_token":"t0k3n"}');
        }

        if ($method === 'POST' && str_contains($url, '/requesttopay')) {
            return new HttpClientResponse($this->dialStatus, '');
        }

        if ($method === 'GET' && str_contains($url, '/requesttopay/')) {
            return new HttpClientResponse(200, (string) json_encode([
                'status'   => $this->providerStatus,
                'amount'   => $this->providerAmount ?? (string) $this->owed,
                'currency' => 'UGX',
            ]));
        }

        return new HttpClientResponse(404, '');
    }

    private function serviceWith(?FakeHttpClient $http): MobileMoneyService
    {
        return new MobileMoneyService(
            # Built on the module's shared Connection, as Provider binds it. A fresh DatabasePort here
            # would open a second SQLite handle, and the write transaction would lock against it.
            momo:       new MobileMoneyRepository($this->hms->makeInScope(Connection::class)->db),
            bills:      $this->hms->makeInScope(BillingRepository::class),
            sequences:  $this->hms->makeInScope(SequenceRepository::class),
            branches:   $this->hms->makeInScope(BranchRepository::class),
            gateway:    new MobileMoneyGateway($http),
            encryption: new FakeEncryption(),
            audit:      $this->hms->makeInScope(AuditTrail::class),
            work:       $this->hms->makeInScope(UnitOfWork::class),
        );
    }

    /** @return array<string, mixed> */
    private function request(?string $clientKey = null, ?int $amount = null): array
    {
        return [
            'client_key'  => $clientKey ?? Uuid::v4()->value,
            'bill_id'     => $this->billId,
            'provider_id' => $this->providerId,
            'payer_phone' => '0772 123 456',
            'amount'      => $amount ?? $this->owed,
        ];
    }

    /** @return array{transaction: array<string, mixed>, duplicate: bool} */
    private function initiate(?string $clientKey = null): array
    {
        return $this->service->initiate($this->cashier, $this->request($clientKey));
    }

    private function reference(string $collectionId): string
    {
        return (string) $this->hms->rows(
            'SELECT our_reference FROM hms_momo_transactions WHERE id = :id',
            ['id' => $collectionId],
        )[0]['our_reference'];
    }

    private function collectionCount(): int
    {
        return (int) $this->hms->rows('SELECT COUNT(*) AS n FROM hms_momo_transactions')[0]['n'];
    }

    private function paymentCount(): int
    {
        return (int) $this->hms->rows(
            'SELECT COUNT(*) AS n FROM hms_payments WHERE method IN (:a, :b) AND is_voided = :v',
            ['a' => 'mtn_momo', 'b' => 'airtel_money', 'v' => 0],
        )[0]['n'];
    }

    private function today(): string
    {
        return $this->hms->clock->now()->format('Y-m-d');
    }

    private function billFor(string $name): string
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => [$this->consultation],
        ]);

        return (string) $visit['bill']['id'];
    }
}
