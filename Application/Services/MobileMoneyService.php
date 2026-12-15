<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use Plugins\Hospital\API\Contracts\MobileMoneyServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\MobileMoneyRules;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\MomoEnvironment;
use Plugins\Hospital\Domain\ValueObjects\MomoProvider;
use Plugins\Hospital\Domain\ValueObjects\MomoStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Gateways\MobileMoneyGateway;
use Plugins\Hospital\Infrastructure\Gateways\MomoConnection;
use Plugins\Hospital\Infrastructure\Gateways\MomoReport;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\MobileMoneyRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;

/**
 * Mobile money — MTN and Airtel collections, and what they do to a bill.
 *
 * THE RULE THIS CLASS EXISTS TO HOLD
 * ----------------------------------
 * A collection is money only after the provider has confirmed it, and it is
 * credited to a bill only then, by one ordinary `hms_payments` row. The
 * confirmation that is believed is the provider's answer to OUR status question
 * — never a callback's word, never the cashier's.
 *
 * ONE REQUEST PER BILL, ONE REQUEST PER KEY
 * -----------------------------------------
 * A cashier who taps "request payment" twice must not debit a patient twice.
 * That is held in three places, and any one of them is enough on its own:
 *   1. the screen's `client_key` is UNIQUE in the schema, so a repeat is the same
 *      request and is returned, not dialled again;
 *   2. inside the branch's write transaction, a bill with a request still
 *      waiting on the provider refuses a second one;
 *   3. our own reference is generated BEFORE anything is dialled, and it is
 *      UNIQUE in the schema, so a dial can only ever be recorded once.
 *
 * NOTHING IS DIALLED INSIDE A TRANSACTION. A network call holds a branch's write
 * lock for as long as the provider is slow, and every till on the LAN waits. The
 * request is recorded, the transaction commits, THEN the provider is asked, and
 * the answer is written in a second transaction.
 *
 * THE CREDENTIALS
 * ---------------
 * Secrets are decrypted here, for one call, into a {@see MomoConnection}, and are
 * never returned, logged or put in an exception. A read returns the masked hint.
 *
 * THE HTTP CLIENT IS OPTIONAL. Without one, nothing is dialled, and a request is
 * refused with a sentence saying so. Nothing else in the hospital depends on it.
 */
final readonly class MobileMoneyService implements MobileMoneyServiceContract
{
    private const string LAYER = 'service.hospital.mobilemoney';

    /** A request the provider has not confirmed after this long is timed out when asked. */
    private const int STALE_AFTER_MINUTES = 10;

    /** @var list<string> */
    private const array COLLECTION_STATUSES = ['pending', 'sent', 'successful', 'failed', 'cancelled', 'timed_out', 'reconciled'];

    public function __construct(
        private MobileMoneyRepository $momo,
        private BillingRepository $bills,
        private SequenceRepository $sequences,
        private BranchRepository $branches,
        private MobileMoneyGateway $gateway,
        private EncryptionPort $encryption,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Providers ────────────────────────────────────────────────────────────

    public function providers(HospitalContext $context, array $filters): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $paging = Input::paging($filters);
        $page   = $this->momo->providersSearch($context->branchFilterFor('mobilemoney'), [
            'provider' => $this->optionalChoice($filters, 'provider', ['mtn', 'airtel']),
            'state'    => $this->optionalChoice($filters, 'state', ['active', 'inactive']),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showProvider(HospitalContext $context, string $providerId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        return ['provider' => $this->requireProvider($context, $providerId)];
    }

    public function createProvider(HospitalContext $context, array $input): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $provider    = MomoProvider::parse(Input::oneOf($input, 'provider', ['mtn', 'airtel']));
        $environment = MomoEnvironment::from(Input::oneOf($input, 'environment', ['sandbox', 'live'], 'sandbox'));
        $apiBase     = $this->httpsUrl($input, 'api_base_url');
        $callbackBase = $this->httpsUrl($input, 'callback_base_url');

        $secret       = Input::string($input, 'client_secret', 500);
        $subscription = Input::optionalString($input, 'subscription_key', 500);

        // The token is shown once, in the result below. Only its digest is kept.
        $token = MobileMoneyRules::newCallbackToken();
        $id    = Uuid::v4()->value;

        $columns = [
            'id'                  => $id,
            'provider'            => $provider->value,
            'display_name'        => Input::string($input, 'display_name', 80),
            'environment'         => $environment->value,
            'shortcode'           => Input::optionalString($input, 'shortcode', 32),
            'api_base_url'        => $apiBase,
            'client_id'           => Input::optionalString($input, 'client_id', 160),
            'client_secret_enc'   => $this->encryption->encryptString($secret),
            'subscription_key_enc' => $subscription === null ? null : $this->encryption->encryptString($subscription),
            'secret_hint'         => MobileMoneyRules::hintOf($secret),
            'callback_base_url'   => $callbackBase,
            'callback_token_hash' => MobileMoneyRules::digestOf($token),
            'callback_token_hint' => substr($token, -4),
            'is_active'           => 1,
            'last_verified_at'    => null,
        ];

        $this->work->write($context, 'Registering a mobile money account', function (WriteStamp $stamp) use ($columns): void {
            $this->momo->insertProvider($columns, $stamp);
        });

        $this->log($context, 'momo.provider_created', 'mobile_money_provider', $id, [
            'provider' => $provider->value, 'environment' => $environment->value,
        ]);

        return $this->providerWithCallback($context, $id, $callbackBase, $token);
    }

    public function updateProvider(HospitalContext $context, string $providerId, array $input): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $this->requireProvider($context, $providerId);
        $columns = [];
        // Anything that changes what the provider is asked to do makes the last
        // successful check describe a different account, so the check is cleared.
        $clearVerified = false;

        if (\array_key_exists('display_name', $input)) {
            $columns['display_name'] = Input::string($input, 'display_name', 80);
        }

        if (\array_key_exists('shortcode', $input)) {
            $columns['shortcode'] = Input::optionalString($input, 'shortcode', 32);
            $clearVerified = true;
        }

        if (\array_key_exists('client_id', $input)) {
            $columns['client_id'] = Input::optionalString($input, 'client_id', 160);
            $clearVerified = true;
        }

        if (\array_key_exists('api_base_url', $input)) {
            $columns['api_base_url'] = $this->httpsUrl($input, 'api_base_url');
            $clearVerified = true;
        }

        if (\array_key_exists('callback_base_url', $input)) {
            // Changes the address the provider posts to, not the token, so the
            // check still describes the account. The administrator must update the
            // URL in the provider's portal to match.
            $columns['callback_base_url'] = $this->httpsUrl($input, 'callback_base_url');
        }

        if (\array_key_exists('environment', $input)) {
            $columns['environment'] = MomoEnvironment::from(Input::oneOf($input, 'environment', ['sandbox', 'live']))->value;
            $clearVerified = true;
        }

        if (\array_key_exists('client_secret', $input)) {
            $secret = Input::string($input, 'client_secret', 500);
            $columns['client_secret_enc'] = $this->encryption->encryptString($secret);
            $columns['secret_hint']       = MobileMoneyRules::hintOf($secret);
            $clearVerified = true;
        }

        if (\array_key_exists('subscription_key', $input)) {
            $subscription = Input::optionalString($input, 'subscription_key', 500);
            $columns['subscription_key_enc'] = $subscription === null ? null : $this->encryption->encryptString($subscription);
            $clearVerified = true;
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if ($clearVerified) {
            $columns['last_verified_at'] = null;
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a mobile money account', function (WriteStamp $stamp) use ($providerId, $columns): void {
                $this->momo->updateProvider($providerId, $columns, $stamp);
            });

            // The NAMES of what changed, never the values. A secret is not logged.
            $this->log($context, 'momo.provider_updated', 'mobile_money_provider', $providerId, ['fields' => array_keys($columns)]);
        }

        return ['provider' => $this->requireProvider($context, $providerId)];
    }

    public function rotateCallbackToken(HospitalContext $context, string $providerId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $current = $this->requireProvider($context, $providerId);
        $token   = MobileMoneyRules::newCallbackToken();

        $this->work->write($context, 'Issuing a new callback address', function (WriteStamp $stamp) use ($providerId, $token): void {
            $this->momo->updateProvider($providerId, [
                'callback_token_hash' => MobileMoneyRules::digestOf($token),
                'callback_token_hint' => substr($token, -4),
            ], $stamp);
        });

        $this->log($context, 'momo.callback_rotated', 'mobile_money_provider', $providerId, []);

        return $this->providerWithCallback($context, $providerId, (string) $current['callback_base_url'], $token);
    }

    public function verifyProvider(HospitalContext $context, string $providerId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $this->requireProvider($context, $providerId);
        $connection = $this->connectionFor($context, $providerId);

        // Outside any transaction: this is a network call.
        try {
            $this->gateway->verifyCredentials($connection);
        } catch (GatewayException $e) {
            throw new ServiceException($e->getMessage(), layer: self::LAYER, code: 422);
        }

        $this->work->write($context, 'Recording a credential check', function (WriteStamp $stamp) use ($providerId): void {
            $this->momo->updateProvider($providerId, ['last_verified_at' => $stamp->at], $stamp);
        });

        $this->log($context, 'momo.provider_verified', 'mobile_money_provider', $providerId, []);

        return ['provider' => $this->requireProvider($context, $providerId)];
    }

    // ── Collections ──────────────────────────────────────────────────────────

    public function collections(HospitalContext $context, array $filters): array
    {
        $context->assertCan('mobilemoney', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->momo->transactionsSearch($context->branchFilterFor('mobilemoney'), [
            'provider'    => $this->optionalChoice($filters, 'provider', ['mtn', 'airtel']),
            'status'      => $this->optionalChoice($filters, 'status', self::COLLECTION_STATUSES),
            'from'        => Input::date($filters, 'from', required: false),
            'to'          => Input::date($filters, 'to', required: false),
            'payer_phone' => $this->optionalPhone($filters, 'payer_phone'),
            'amount'      => Input::int($filters, 'amount', min: 1, required: false),
        ], $paging['perPage'], $paging['offset']);

        // The raw callback body is a record for the one who needs it, not a
        // column for every row of a list.
        $rows = array_map(static function (array $row): array {
            unset($row['callback_payload']);

            return $row;
        }, $page['data']);

        return ['data' => $rows, 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showCollection(HospitalContext $context, string $collectionId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::View);

        return ['transaction' => $this->requireCollection($context, $collectionId)];
    }

    /**
     * Resolves the one live, switched-on account for a network at this branch.
     * Zero or several accounts are refused rather than guessed at: a payment is
     * never sent from an account the cashier did not choose.
     */
    private function providerForNetwork(string $network, ?string $branch): string
    {
        if (MomoProvider::tryFrom($network) === null) {
            throw Input::refuse('network', 'Choose MTN or Airtel.');
        }

        $label = $network === 'mtn' ? 'MTN' : 'Airtel';
        $ids   = $this->momo->activeProviderIds($network, $branch);

        if ($ids === []) {
            throw Input::refuse('network', "No $label mobile money account is switched on at this branch. Ask the administrator to set one up.");
        }

        if (count($ids) > 1) {
            throw Input::refuse('network', "More than one $label account is switched on at this branch. Ask the administrator to switch one off.");
        }

        return $ids[0];
    }

    public function initiate(HospitalContext $context, array $input): array
    {
        $context->assertCan('mobilemoney', AccessLevel::Create);

        // 3.3: money is stamped with the till it was taken at. A request with no
        // shift could never be counted, so it is refused before anything is recorded.
        if ($context->shiftId === null) {
            throw new ServiceException(
                'Open your shift before taking any money. Mobile money is counted per shift too.',
                layer: self::LAYER,
                code:  409,
            );
        }

        $clientKey  = Input::uuid($input, 'client_key');
        $billId     = Input::uuid($input, 'bill_id');
        // A cashier names the NETWORK; the one active account for it at this branch is
        // resolved below. provider_id is the administrator's direct route.
        $network    = strtolower(trim((string) ($input['network'] ?? '')));
        $amount     = (int) Input::money($input, 'amount');

        if ($amount < 1) {
            throw Input::refuse('amount', 'Enter an amount above zero.');
        }

        $msisdn = MobileMoneyRules::msisdn(Input::string($input, 'payer_phone', 32));

        if ($msisdn === null) {
            throw Input::refuse('payer_phone', 'Enter a Ugandan mobile number, for example 0772 123 456.');
        }

        $branch = $context->branchFilterFor('mobilemoney');

        $providerId = $network !== ''
            ? $this->providerForNetwork($network, $branch)
            : Input::uuid($input, 'provider_id');

        // The same key is the same request. It is returned, and nothing is dialled again.
        $repeat = $this->momo->transactionByClientKey($clientKey, $branch);

        if ($repeat !== null) {
            return ['transaction' => $repeat, 'duplicate' => true];
        }

        $secrets = $this->momo->providerSecrets($providerId, $branch);

        if ($secrets === null || !(bool) $secrets['is_active']) {
            throw Input::refuse('provider_id', 'That mobile money account is switched off or was not found.');
        }

        $provider = MomoProvider::from((string) $secrets['provider']);

        // Refused BEFORE anything is recorded, so a server without the HTTP client
        // leaves no pending rows behind.
        if (!$this->gateway->canDialOut()) {
            throw new ServiceException(
                'Mobile money is not connected on this server, so this payment cannot be requested. Take it in cash, or ask the administrator to connect the mobile money service.',
                layer: self::LAYER,
                code:  503,
            );
        }

        // Decrypted before the write too: a credential that cannot be read refuses
        // cleanly, with no row recorded for a dial that can never happen.
        $connection = $this->connection($secrets);

        $bill = $this->bills->find($billId, $branch);

        if ($bill === null) {
            throw Input::refuse('bill_id', 'That bill was not found.');
        }

        $this->assertOwes($bill, $amount);

        $id        = Uuid::v4()->value;
        $reference = Uuid::v4()->value;     // ours, generated before dialling; UUID because MTN requires one
        $duplicate = null;
        $visitId   = $bill['visit_id'] ?? null;
        $billNo    = (string) ($bill['bill_no'] ?? '');

        $this->work->write($context, 'Requesting a mobile money payment', function (WriteStamp $stamp) use (
            $context, $clientKey, $billId, $branch, $amount, $id, $reference, $msisdn,
            $providerId, $provider, $visitId, &$duplicate,
        ): void {
            // Re-read under the branch's write lock. Two tills racing on one key or
            // one bill are serialised here, and the second is refused.
            $again = $this->momo->transactionByClientKey($clientKey, $branch);

            if ($again !== null) {
                $duplicate = $again;

                return;
            }

            if ($this->momo->liveForBill($billId, $branch) !== []) {
                throw new \DomainException(
                    'A mobile money request for this bill is already waiting for the customer. Check its status, or cancel it, before asking again.',
                );
            }

            $fresh = $this->bills->find($billId, $branch);

            if ($fresh === null) {
                throw new \DomainException('That bill was not found.');
            }

            $this->assertOwes($fresh, $amount);

            $this->momo->insertTransaction([
                'id'                 => $id,
                'our_reference'      => $reference,
                'client_key'         => $clientKey,
                'provider_id'        => $providerId,
                'provider'           => $provider->value,
                'direction'          => 'collection',
                'external_reference' => null,
                'payer_phone'        => $msisdn,
                'amount'             => $amount,
                'currency'           => MobileMoneyGateway::CURRENCY,
                'bill_id'            => $billId,
                'visit_id'           => $visitId,
                'shift_id'           => $context->shiftId,
                'status'             => MomoStatus::Pending->value,
                'status_message'     => 'Recorded. Not yet sent to the provider.',
                'payment_id'         => null,
                'initiated_by'       => $context->userId === '' ? null : $context->userId,
                'initiated_at'       => $stamp->at,
                'settled_at'         => null,
                'callback_payload'   => null,
                'reconciled_by'      => null,
                'reconciled_at'      => null,
            ], $stamp);
        });

        if ($duplicate !== null) {
            return ['transaction' => $duplicate, 'duplicate' => true];
        }

        $this->log($context, 'momo.requested', 'mobile_money_collection', $id, [
            'provider' => $provider->value,
            'amount'   => $amount,
            'bill_id'  => $billId,
            // The last three digits only: enough to tell two requests apart on a
            // statement, not enough to ring anybody.
            'payer'    => substr($msisdn, -3),
        ]);

        // Asked of the provider, outside any transaction. The provider's answer is
        // written below. Either way the row is still there to be checked.
        $dial = $this->gateway->requestPayment(
            $connection,
            $reference,
            $msisdn,
            $amount,
            'Hospital bill ' . $billNo,
        );

        $status = $dial->isRefused() ? MomoStatus::Failed : MomoStatus::Sent;
        $message = $dial->isAccepted() || $dial->isRefused()
            ? $dial->message
            : 'The provider did not answer clearly. Check the status before asking the customer to pay again.';

        $this->work->write($context, 'Recording the provider\'s answer', function (WriteStamp $stamp) use ($id, $status, $message, $dial): void {
            $this->momo->updateTransaction($id, [
                'status'             => $status->value,
                'status_message'     => mb_substr($message, 0, 255),
                'external_reference' => $dial->providerReference,
            ], $stamp);
        });

        return ['transaction' => $this->requireCollection($context, $id), 'duplicate' => false];
    }

    public function checkStatus(HospitalContext $context, string $collectionId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::Create);

        return ['transaction' => $this->consult($context, $collectionId, fromCheck: true)];
    }

    public function cancel(HospitalContext $context, string $collectionId, array $input): array
    {
        $context->assertCan('mobilemoney', AccessLevel::Create);

        $reason = Input::reason($input);
        $tx     = $this->requireCollection($context, $collectionId);

        if (!MomoStatus::from((string) $tx['status'])->isCancellable()) {
            throw new \DomainException('This collection has already finished, so it cannot be cancelled.');
        }

        // Ask the provider FIRST. A customer who has already paid must not be
        // "cancelled" on the till while the money has gone through.
        $tx = $this->consult($context, $collectionId, fromCheck: true);

        if (!MomoStatus::from((string) $tx['status'])->isCancellable()) {
            throw new \DomainException('The customer has already paid this request, so it cannot be cancelled. It is recorded against the bill.');
        }

        $this->work->write($context, 'Cancelling a mobile money request', function (WriteStamp $stamp) use ($collectionId, $reason): void {
            $this->momo->updateTransaction($collectionId, [
                'status'         => MomoStatus::Cancelled->value,
                'status_message' => mb_substr('Cancelled at the till: ' . $reason, 0, 255),
            ], $stamp);
        });

        $this->log($context, 'momo.cancelled', 'mobile_money_collection', $collectionId, ['reason' => $reason]);

        return ['transaction' => $this->requireCollection($context, $collectionId)];
    }

    public function reconcile(HospitalContext $context, string $collectionId): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $tx = $this->requireCollection($context, $collectionId);

        if ((string) $tx['status'] !== MomoStatus::Successful->value) {
            throw new \DomainException('Only a collection the provider has confirmed and a bill has taken can be reconciled.');
        }

        $paymentId = $tx['payment_id'] ?? null;
        $payment   = $paymentId === null
            ? null
            : $this->bills->findPayment((string) $paymentId, $context->branchFilterFor('billing'));

        if ($payment === null || (bool) ($payment['is_voided'] ?? false)) {
            throw new \DomainException('This collection is not matched to a live payment on a bill, so there is nothing to reconcile. It is on the unmatched list.');
        }

        $this->work->write($context, 'Reconciling a mobile money collection', function (WriteStamp $stamp) use ($collectionId, $context): void {
            $this->momo->updateTransaction($collectionId, [
                'status'        => MomoStatus::Reconciled->value,
                'reconciled_by' => $context->userId === '' ? null : $context->userId,
                'reconciled_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'momo.reconciled', 'mobile_money_collection', $collectionId, []);

        return ['transaction' => $this->requireCollection($context, $collectionId)];
    }

    public function voidCollection(HospitalContext $context, string $collectionId, array $input): array
    {
        $context->assertCan('mobilemoney', AccessLevel::All);

        $reason = Input::reason($input);
        $tx     = $this->requireCollection($context, $collectionId);

        if (!MomoStatus::from((string) $tx['status'])->isVoidable()) {
            throw new \DomainException(
                'This collection cannot be voided. A request the provider may still confirm must be cancelled first, '
                . 'and a payment already on a bill is reversed by voiding that payment.',
            );
        }

        $this->work->write($context, 'Voiding a mobile money collection', function (WriteStamp $stamp) use ($collectionId, $reason): void {
            $this->momo->voidTransaction($collectionId, $reason, $stamp);
        });

        $this->log($context, 'momo.voided', 'mobile_money_collection', $collectionId, ['reason' => $reason]);

        return ['voided' => true, 'id' => $collectionId];
    }

    public function reconciliation(HospitalContext $context, array $filters): array
    {
        $context->assertCan('mobilemoney', AccessLevel::View);

        $from = Input::date($filters, 'from');
        $to   = Input::date($filters, 'to');

        if ($to < $from) {
            throw Input::refuse('to', 'The end date is before the start date.');
        }

        $provider = $this->optionalChoice($filters, 'provider', ['mtn', 'airtel']);
        $branch   = $context->branchFilterFor('mobilemoney');
        $paging   = Input::paging($filters);

        $unmatched = $this->momo->unmatched(
            $branch, $from, $to, $provider === '' ? null : $provider, $paging['perPage'], $paging['offset'],
        );

        return [
            'totals'    => $this->momo->reconciliationTotals($branch, $from, $to, $provider === '' ? null : $provider),
            'unmatched' => [
                'data'    => $unmatched['data'],
                'page'    => $paging['page'],
                'perPage' => $paging['perPage'],
                'total'   => $unmatched['total'],
                'amount'  => $unmatched['amount'],
            ],
        ];
    }

    // ── Inbound ──────────────────────────────────────────────────────────────

    public function providerIdForCallbackToken(string $token): ?string
    {
        $token = trim($token);

        if ($token === '') {
            return null;
        }

        $found = null;

        foreach ($this->momo->activeCallbackDigests() as $row) {
            if (MobileMoneyRules::callbackTokenMatches($token, $row['digest'])) {
                $found = $row['id'];
            }
        }

        return $found;
    }

    public function acceptCallback(string $providerId, string $rawBody): void
    {
        $secrets = $this->momo->providerSecrets($providerId, null);

        if ($secrets === null || !(bool) $secrets['is_active']) {
            return;
        }

        $provider  = MomoProvider::from((string) $secrets['provider']);
        $reference = $this->gateway->referenceFromCallback($provider, $rawBody);

        if ($reference === null) {
            return;
        }

        $tx = $this->momo->transactionByReference($reference);

        // A reference from another branch is not ours to act on.
        if ($tx === null || (string) $tx['branch_id'] !== (string) $secrets['branch_id']) {
            return;
        }

        $context = $this->machineFor((string) $secrets['branch_id']);

        if ($context === null) {
            return;
        }

        $collectionId = (string) $tx['id'];

        // Keep what the provider said, as the record. Not believed for anything.
        $this->work->write($context, 'Recording a provider callback', function (WriteStamp $stamp) use ($collectionId, $rawBody): void {
            $this->momo->updateTransaction($collectionId, [
                'callback_payload' => mb_substr($rawBody, 0, 16384),
            ], $stamp);
        });

        if (!MomoStatus::from((string) $tx['status'])->isConfirmable()) {
            return;
        }

        // The callback has said "something happened". The provider is asked what.
        $this->consult($context, $collectionId, fromCheck: false);
    }

    // ── Confirmation ─────────────────────────────────────────────────────────

    /**
     * Ask the provider about one collection and apply the answer.
     *
     * The only path to a credit. A `successful` answer goes to {@see settle()}; a
     * `failed` answer closes a request still waiting; a check on a request that has
     * waited too long times it out. Anything else changes nothing.
     *
     * @return array<string, mixed> the collection after the check
     */
    private function consult(HospitalContext $context, string $collectionId, bool $fromCheck): array
    {
        $tx = $this->requireCollection($context, $collectionId);

        if (!MomoStatus::from((string) $tx['status'])->isConfirmable()) {
            return $tx;
        }

        $secrets = $this->momo->providerSecrets((string) $tx['provider_id'], $context->branchFilterFor('mobilemoney'));

        if ($secrets === null) {
            throw new ServiceException('The mobile money account for this collection was not found.', layer: self::LAYER, code: 404);
        }

        // Outside any transaction: a network call.
        $report = $this->gateway->queryStatus($this->connection($secrets), (string) $tx['our_reference']);

        if ($report->isSuccessful()) {
            return $this->settle($context, $collectionId, $report);
        }

        $status = MomoStatus::from((string) $tx['status']);
        $waiting = $status === MomoStatus::Pending || $status === MomoStatus::Sent;

        if ($report->isFailed() && $waiting) {
            $this->recordOutcome($context, $collectionId, MomoStatus::Failed, 'The provider reports this request failed.');
        } elseif ($fromCheck && $waiting && $this->isStale((string) $tx['initiated_at'])) {
            $this->recordOutcome(
                $context,
                $collectionId,
                MomoStatus::TimedOut,
                sprintf('No confirmation from the provider after %d minutes.', self::STALE_AFTER_MINUTES),
            );
        } elseif ($fromCheck) {
            $this->recordOutcome($context, $collectionId, null, 'The provider has not confirmed this yet: ' . $report->message);
        }

        return $this->requireCollection($context, $collectionId);
    }

    /**
     * Credit the bill, or record why it could not be credited.
     *
     * The provider has confirmed the money. The bill takes it only when the amount
     * the provider states is EXACTLY the amount asked for, and the bill still owes
     * it. Otherwise the collection stays `successful` with no payment — the money
     * is real and visible, and an accountant is the one who matches it.
     *
     * @return array<string, mixed>
     */
    private function settle(HospitalContext $context, string $collectionId, MomoReport $report): array
    {
        $credited = $this->work->write($context, 'Crediting a mobile money payment', function (WriteStamp $stamp) use (
            $context, $collectionId, $report,
        ): bool {
            $branch = $context->branchFilterFor('mobilemoney');
            $tx     = $this->momo->transactionFind($collectionId, $branch);

            if ($tx === null || !MomoStatus::from((string) $tx['status'])->isConfirmable()) {
                // Another confirmation reached this row first. Nothing more to do.
                return false;
            }

            $amount = (int) $tx['amount'];
            $billId = (string) $tx['bill_id'];
            $bill   = $this->bills->find($billId, $branch);
            $reason = null;

            if ($report->amount === null) {
                $reason = 'The provider confirmed the payment but did not state an amount, so it cannot be matched to the bill. Not credited.';
            } elseif ($report->amount !== $amount) {
                $reason = sprintf(
                    'The provider confirmed %s but this request was for %s. Not credited — check the provider statement.',
                    Money::of($report->amount)->format(),
                    Money::of($amount)->format(),
                );
            } elseif ($bill === null || $bill['status'] === 'voided' || (bool) ($bill['is_voided'] ?? false)) {
                $reason = 'The bill has been voided, so it cannot take this payment. Not credited — check the provider statement.';
            } elseif ((int) $bill['balance'] < $amount) {
                $reason = sprintf(
                    'The bill now owes %s, not %s. Not credited — check the provider statement.',
                    Money::of(max(0, (int) $bill['balance']))->format(),
                    Money::of($amount)->format(),
                );
            }

            if ($reason !== null) {
                $this->momo->updateTransaction($collectionId, [
                    'status'         => MomoStatus::Successful->value,
                    'status_message' => mb_substr($reason, 0, 255),
                    'settled_at'     => $stamp->at,
                ], $stamp);

                return false;
            }

            $paymentId = Uuid::v4()->value;

            $this->bills->insertPayment([
                'id'           => $paymentId,
                'receipt_no'   => $this->sequences->nextNumber(
                    (string) $stamp->branchId, $context->branchCode, 'receipt', $stamp->at,
                ),
                'bill_id'      => $billId,
                'amount'       => $amount,
                // Not `cash`: the drawer count sums `cash` only, so a mobile money
                // receipt can never unbalance a shift.
                'method'       => MomoProvider::from((string) $tx['provider'])->paymentMethod(),
                'tendered'     => null,
                'change_given' => null,
                // Deliberately no shift, as PayerService does for insurance. The money
                // did not arrive on a till. The collection row keeps its shift.
                'shift_id'     => null,
                'received_by'  => $tx['initiated_by'] ?? null,
                'paid_at'      => $stamp->at,
                'note'         => mb_substr('Mobile money ' . (string) $tx['our_reference'], 0, 255),
            ], $stamp);

            $this->bills->recalculate($billId);

            $this->momo->updateTransaction($collectionId, [
                'status'         => MomoStatus::Successful->value,
                'status_message' => 'Confirmed by the provider and credited to the bill.',
                'payment_id'     => $paymentId,
                'settled_at'     => $stamp->at,
            ], $stamp);

            return true;
        });

        $this->log(
            $context,
            $credited ? 'momo.credited' : 'momo.confirmed_unmatched',
            'mobile_money_collection',
            $collectionId,
            ['amount' => $report->amount],
        );

        return $this->requireCollection($context, $collectionId);
    }

    private function recordOutcome(HospitalContext $context, string $collectionId, ?MomoStatus $status, string $message): void
    {
        $this->work->write($context, 'Recording the provider\'s status', function (WriteStamp $stamp) use ($collectionId, $status, $message): void {
            $columns = ['status_message' => mb_substr($message, 0, 255)];

            if ($status !== null) {
                $columns['status'] = $status->value;
            }

            $this->momo->updateTransaction($collectionId, $columns, $stamp);
        });
    }

    private function isStale(string $initiatedAt): bool
    {
        $started = new \DateTimeImmutable($initiatedAt, $this->work->zone());

        return $this->work->now()->getTimestamp() - $started->getTimestamp() > self::STALE_AFTER_MINUTES * 60;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The branch's own clock-and-code context for a callback, which arrives with no
     * session. It holds the Owner role, as the sync machine context does, and is
     * built here from the provider's branch and nowhere else.
     */
    private function machineFor(string $branchId): ?HospitalContext
    {
        $branch = $this->branches->find($branchId);

        if ($branch === null) {
            return null;
        }

        return HospitalContext::machine($branchId, (string) $branch['code'], 'mobile-money-callback');
    }

    /** @return array<string, mixed> */
    private function requireProvider(HospitalContext $context, string $providerId): array
    {
        $row = $this->momo->providerFind($providerId, $context->branchFilterFor('mobilemoney'));

        if ($row === null) {
            throw new ServiceException('That mobile money account was not found.', layer: self::LAYER, context: ['id' => $providerId], code: 404);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireCollection(HospitalContext $context, string $collectionId): array
    {
        $row = $this->momo->transactionFind($collectionId, $context->branchFilterFor('mobilemoney'));

        if ($row === null) {
            throw new ServiceException('That mobile money collection was not found.', layer: self::LAYER, context: ['id' => $collectionId], code: 404);
        }

        return $row;
    }

    /**
     * The provider with its callback URL, shown once.
     *
     * @return array<string, mixed>
     */
    private function providerWithCallback(HospitalContext $context, string $providerId, string $callbackBase, string $token): array
    {
        return [
            'provider'     => $this->requireProvider($context, $providerId),
            // The ONLY time the full URL exists outside the administrator's own
            // clipboard. It is not stored: only its digest is.
            'callback_url' => MobileMoneyRules::callbackUrl($callbackBase, $token),
        ];
    }

    /** @return array<string, mixed> */
    private function secretsOf(HospitalContext $context, string $providerId): array
    {
        $secrets = $this->momo->providerSecrets($providerId, $context->branchFilterFor('mobilemoney'));

        if ($secrets === null) {
            throw new ServiceException('That mobile money account was not found.', layer: self::LAYER, context: ['id' => $providerId], code: 404);
        }

        return $secrets;
    }

    private function connectionFor(HospitalContext $context, string $providerId): MomoConnection
    {
        return $this->connection($this->secretsOf($context, $providerId));
    }

    /**
     * Decrypt one provider's credentials into a connection for one call. A value
     * that cannot be read is said so plainly, and never shown.
     *
     * @param array<string, mixed> $secrets
     */
    private function connection(array $secrets): MomoConnection
    {
        try {
            return new MomoConnection(
                provider:        MomoProvider::from((string) $secrets['provider']),
                environment:     MomoEnvironment::from((string) $secrets['environment']),
                baseUrl:         (string) $secrets['api_base_url'],
                clientId:        $secrets['client_id'] === null ? null : (string) $secrets['client_id'],
                clientSecret:    $this->encryption->decryptString((string) $secrets['client_secret_enc']),
                subscriptionKey: $secrets['subscription_key_enc'] === null
                    ? null
                    : $this->encryption->decryptString((string) $secrets['subscription_key_enc']),
                shortcode:       $secrets['shortcode'] === null ? null : (string) $secrets['shortcode'],
            );
        } catch (\Throwable $e) {
            throw new ServiceException(
                'The stored credentials for this mobile money account cannot be read. Enter them again.',
                layer:    self::LAYER,
                context:  ['provider_id' => (string) ($secrets['id'] ?? '')],
                code:     500,
                previous: $e,
            );
        }
    }

    /** @param array<string, mixed> $bill */
    private function assertOwes(array $bill, int $amount): void
    {
        if ($bill['status'] === 'voided' || (bool) ($bill['is_voided'] ?? false)) {
            throw new \DomainException('That bill has been voided. Nothing can be paid against it.');
        }

        $balance = (int) $bill['balance'];

        if ($balance <= 0) {
            throw new \DomainException('That bill is already settled.');
        }

        if ($amount > $balance) {
            throw Input::refuse('amount', sprintf(
                'That is more than the %s still owed. Enter what is being asked for.',
                Money::of($balance)->format(),
            ));
        }
    }

    /**
     * @param  array<string, mixed> $input
     * @param  list<string>         $allowed
     */
    private function optionalChoice(array $input, string $field, array $allowed): string
    {
        $value = strtolower(trim((string) ($input[$field] ?? '')));

        if ($value === '') {
            return '';
        }

        if (!\in_array($value, $allowed, true)) {
            throw Input::refuse($field, 'Choose one of: ' . implode(', ', $allowed) . '.');
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    private function optionalPhone(array $input, string $field): ?string
    {
        $raw = trim((string) ($input[$field] ?? ''));

        if ($raw === '') {
            return null;
        }

        $msisdn = MobileMoneyRules::msisdn($raw);

        if ($msisdn === null) {
            throw Input::refuse($field, 'Enter a Ugandan mobile number.');
        }

        return $msisdn;
    }

    /** @param array<string, mixed> $input */
    private function httpsUrl(array $input, string $field): string
    {
        $url = rtrim(Input::string($input, $field, 255), '/');

        if (!str_starts_with(strtolower($url), 'https://')) {
            throw Input::refuse($field, 'Use the full address, starting https://.');
        }

        return $url;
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
