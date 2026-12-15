<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_momo_providers` and `hms_momo_transactions` — mobile money.
 *
 * TWO READS OF A PROVIDER, ON PURPOSE. {@see providerFind()} selects the public
 * columns only: no secret, no digest. {@see providerSecrets()} selects everything,
 * and exists for exactly three callers — the dial-out, the status check and the
 * credential check. A screen cannot reach the secret by accident, because the
 * default read does not contain it.
 *
 * NOTHING HERE ISSUES DELETE. Voids are `is_voided`, through HospitalRepository.
 */
final class MobileMoneyRepository extends HospitalRepository
{
    /**
     * Every column a read may return for a provider. Written out rather than
     * `p.*`, so a column added later does not leak into a screen by default.
     */
    private const string PROVIDER_PUBLIC = 'p.id, p.branch_id, p.provider, p.display_name, p.environment,'
        . ' p.shortcode, p.api_base_url, p.client_id, p.secret_hint, p.callback_base_url,'
        . ' p.callback_token_hint, p.is_active, p.last_verified_at, p.is_voided, p.rev,'
        . ' p.created_at, p.updated_at,'
        . ' CASE WHEN p.subscription_key_enc IS NULL THEN 0 ELSE 1 END AS subscription_key_set';

    protected function table(): string
    {
        return 'hms_momo_transactions';
    }

    // ── Providers ────────────────────────────────────────────────────────────

    /**
     * The ids of the live, switched-on accounts for one network at this branch.
     * A cashier names a NETWORK; the account is resolved here. Listing accounts
     * to a cashier would mean opening an admin-only screen to pick one.
     *
     * @return list<string>
     */
    public function activeProviderIds(string $provider, ?string $branchId): array
    {
        return $this->guard('find the active mobile money accounts', function () use ($provider, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $rows = $this->db->query(
                'SELECT p.id FROM hms_momo_providers p WHERE ' . $where
                . ' AND p.provider = :network AND p.is_active = :active',
                $params + ['network' => $provider, 'active' => 1],
            );

            return array_map(static fn(array $r): string => (string) $r['id'], $rows);
        });
    }

    public function providerFind(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a mobile money provider', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT ' . self::PROVIDER_PUBLIC . ' FROM hms_momo_providers p WHERE ' . $where . ' AND p.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::providerRow($row);
        });
    }

    /**
     * THE ONLY READ THAT RETURNS SECRETS. Callers: the dial-out, the status check,
     * the credential check. Never a screen.
     *
     * @return array<string, mixed>|null
     */
    public function providerSecrets(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a mobile money provider\'s credentials', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT p.* FROM hms_momo_providers p WHERE ' . $where . ' AND p.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active', 'is_voided'], ['rev']);
        });
    }

    /**
     * The callback digests of every live, active provider. No branch scope: a
     * callback arrives without a session and identifies its provider by token.
     *
     * @return list<array{id: string, digest: string}>
     */
    public function activeCallbackDigests(): array
    {
        return $this->guard('list the callback tokens', function (): array {
            $rows = $this->db->query(
                'SELECT id, callback_token_hash FROM hms_momo_providers WHERE is_voided = :v AND is_active = :a',
                ['v' => 0, 'a' => 1],
            );

            return array_map(static fn(array $r): array => [
                'id'     => (string) $r['id'],
                'digest' => (string) $r['callback_token_hash'],
            ], $rows);
        });
    }

    /**
     * @param  array<string, mixed> $filters  provider, state (active|inactive|all)
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function providersSearch(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the mobile money providers', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            if (($filters['provider'] ?? null) !== null && $filters['provider'] !== '') {
                $where          .= ' AND p.provider = :provider';
                $params['provider'] = (string) $filters['provider'];
            }

            if (($filters['state'] ?? '') === 'active') {
                $where .= ' AND p.is_active = :active';
                $params['active'] = 1;
            } elseif (($filters['state'] ?? '') === 'inactive') {
                $where .= ' AND p.is_active = :active';
                $params['active'] = 0;
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_momo_providers p WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT ' . self::PROVIDER_PUBLIC . ' FROM hms_momo_providers p WHERE ' . $where
                . ' ORDER BY p.display_name ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(static fn(array $r): array => self::providerRow($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertProvider(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a mobile money provider', fn() => $this->insertRow($columns, $stamp, 'hms_momo_providers'));
    }

    /** @param array<string, mixed> $columns */
    public function updateProvider(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a mobile money provider', fn() => $this->updateRow($id, $columns, $stamp, 'hms_momo_providers'));
    }

    // ── Collections ──────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function transactionFind(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a mobile money collection', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 't');

            $row = $this->db->queryOne(
                'SELECT t.*, pr.display_name AS provider_name, pr.environment AS provider_environment'
                . ' FROM hms_momo_transactions t'
                . ' LEFT JOIN hms_momo_providers pr ON pr.id = t.provider_id'
                . ' WHERE ' . $where . ' AND t.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::transactionRow($row);
        });
    }

    /**
     * The row a callback names. Not branch-scoped: the callback's token has
     * already identified the branch, and the reference is unique in the schema.
     *
     * @return array<string, mixed>|null
     */
    public function transactionByReference(string $reference): ?array
    {
        return $this->guard('read a mobile money collection by reference', function () use ($reference): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_momo_transactions WHERE our_reference = :ref AND is_voided = :v',
                ['ref' => $reference, 'v' => 0],
            );

            return $row === null ? null : self::transactionRow($row);
        });
    }

    /** @return array<string, mixed>|null */
    public function transactionByClientKey(string $clientKey, ?string $branchId): ?array
    {
        return $this->guard('find a repeated mobile money request', function () use ($clientKey, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 't');

            $row = $this->db->queryOne(
                'SELECT t.* FROM hms_momo_transactions t WHERE ' . $where . ' AND t.client_key = :key',
                $params + ['key' => $clientKey],
            );

            return $row === null ? null : self::transactionRow($row);
        });
    }

    /**
     * Requests for this bill still waiting on the provider. Read inside the
     * branch's write transaction, so no second request can slip in behind it.
     *
     * @return list<array<string, mixed>>
     */
    public function liveForBill(string $billId, ?string $branchId): array
    {
        return $this->guard('find the waiting requests for a bill', function () use ($billId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            return self::normaliseAll($this->db->query(
                'SELECT t.* FROM hms_momo_transactions t WHERE ' . $where
                . ' AND t.bill_id = :bill AND t.status IN (:s1, :s2)',
                $params + ['bill' => $billId, 's1' => 'pending', 's2' => 'sent'],
            ), [], ['amount']);
        });
    }

    /**
     * @param  array<string, mixed> $filters  provider, status, from, to, payer_phone, amount
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function transactionsSearch(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the mobile money collections', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            if (($filters['provider'] ?? '') !== '') {
                $where .= ' AND t.provider = :provider';
                $params['provider'] = (string) $filters['provider'];
            }

            if (($filters['status'] ?? '') !== '') {
                $where .= ' AND t.status = :status';
                $params['status'] = (string) $filters['status'];
            }

            if (($filters['from'] ?? null) !== null) {
                $where .= ' AND t.initiated_at >= :from';
                $params['from'] = (string) $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null) {
                // Inclusive of the whole last day: the upper bound is the next midnight.
                $where .= ' AND t.initiated_at < :to';
                $params['to'] = (new \DateTimeImmutable((string) $filters['to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
            }

            if (($filters['payer_phone'] ?? null) !== null) {
                $where .= ' AND t.payer_phone = :phone';
                $params['phone'] = (string) $filters['payer_phone'];
            }

            if (($filters['amount'] ?? null) !== null) {
                $where .= ' AND t.amount = :amount';
                $params['amount'] = (int) $filters['amount'];
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_momo_transactions t WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT t.*, pr.display_name AS provider_name, pr.environment AS provider_environment'
                . ' FROM hms_momo_transactions t'
                . ' LEFT JOIN hms_momo_providers pr ON pr.id = t.provider_id'
                . ' WHERE ' . $where . ' ORDER BY t.initiated_at DESC, t.rev DESC, t.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(static fn(array $r): array => self::transactionRow($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertTransaction(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a mobile money collection', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateTransaction(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a mobile money collection', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function voidTransaction(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a mobile money collection', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    // ── Reconciliation ───────────────────────────────────────────────────────

    /**
     * Collections in the window, grouped by provider and status — the totals an
     * accountant reconciles against the provider's own statement.
     *
     * @return list<array<string, mixed>>
     */
    public function reconciliationTotals(?string $branchId, string $from, string $to, ?string $provider): array
    {
        return $this->guard('total the mobile money collections', function () use ($branchId, $from, $to, $provider): array {
            [$where, $params] = $this->windowIn($branchId, $from, $to, $provider);

            $rows = $this->db->query(
                'SELECT t.provider, t.status, COUNT(*) AS n, COALESCE(SUM(t.amount), 0) AS amount'
                . ' FROM hms_momo_transactions t WHERE ' . $where
                . ' GROUP BY t.provider, t.status ORDER BY t.provider, t.status',
                $params,
            );

            return self::normaliseAll($rows, [], ['n', 'amount']);
        });
    }

    /**
     * Confirmed by the provider and NOT matched to a live bill payment: the
     * list an accountant chases. Matched means a payment row exists and is live.
     *
     * @return array{data: list<array<string, mixed>>, total: int, amount: int}
     */
    public function unmatched(?string $branchId, string $from, string $to, ?string $provider, int $limit, int $offset): array
    {
        return $this->guard('list the unmatched mobile money collections', function () use ($branchId, $from, $to, $provider, $limit, $offset): array {
            [$where, $params] = $this->windowIn($branchId, $from, $to, $provider);

            $fromJoin = ' FROM hms_momo_transactions t'
                . ' LEFT JOIN hms_payments pay ON pay.id = t.payment_id AND pay.is_voided = :pay_live'
                . ' WHERE ' . $where . ' AND t.status = :confirmed AND pay.id IS NULL';

            $params += ['pay_live' => 0, 'confirmed' => 'successful'];

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(t.amount), 0) AS amount' . $fromJoin,
                $params,
            );

            $rows = $this->db->query(
                'SELECT t.*' . $fromJoin . ' ORDER BY t.settled_at ASC, t.initiated_at ASC, t.rev ASC, t.id ASC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'   => array_map(static fn(array $r): array => self::transactionRow($r), $rows),
                'total'  => (int) ($totals['n'] ?? 0),
                'amount' => (int) ($totals['amount'] ?? 0),
            ];
        });
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function windowIn(?string $branchId, string $from, string $to, ?string $provider): array
    {
        [$where, $params] = $this->liveIn($branchId, 't');

        $where .= ' AND t.initiated_at >= :win_from AND t.initiated_at < :win_to';
        $params['win_from'] = $from . ' 00:00:00';
        $params['win_to']   = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

        if ($provider !== null && $provider !== '') {
            $where .= ' AND t.provider = :win_provider';
            $params['win_provider'] = $provider;
        }

        return [$where, $params];
    }

    // ── Row shaping ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function providerRow(array $row): array
    {
        return self::normalise($row, ['is_active', 'is_voided', 'subscription_key_set'], []);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function transactionRow(array $row): array
    {
        return self::normalise($row, ['is_voided'], ['rev', 'amount']);
    }
}
