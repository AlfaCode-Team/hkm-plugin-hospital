<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The chart of accounts, the journal, supplier bills and the bank.
 *
 * Every balance here is an AGGREGATE over the journal lines or the bank
 * transactions — never a stored running total. The reasoning is the same one
 * 6.2 gives for stock: a cached balance has to be kept in step by every write
 * that touches it, and the first time it slips there is no way to tell which
 * number was right.
 */
final class AccountingRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_accounts';
    }

    // ── Chart of accounts ────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function accounts(?string $branchId, array $filters = []): array
    {
        return $this->guard('read the chart of accounts', function () use ($branchId, $filters): array {
            [$where, $params] = $this->liveIn($branchId);

            if (($filters['active_only'] ?? false) === true) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['account_type'] ?? null) !== null && $filters['account_type'] !== '') {
                $where .= ' AND account_type = :atype';
                $params['atype'] = (string) $filters['account_type'];
            }

            if (($filters['bank_only'] ?? false) === true) {
                $where .= ' AND is_bank = :bank';
                $params['bank'] = 1;
            }

            return self::normaliseAll(
                $this->db->query('SELECT * FROM hms_accounts WHERE ' . $where . ' ORDER BY code ASC', $params),
                ['is_bank', 'is_active'],
                ['opening_balance'],
            );
        });
    }

    /** @return array<string, mixed>|null */
    public function account(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an account', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_accounts WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_bank', 'is_active'], ['opening_balance']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertAccount(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create an account', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateAccount(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an account', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /**
     * Every account with its debit and credit totals over a window — the trial
     * balance, in one query.
     *
     * @return list<array<string, mixed>>
     */
    public function accountTotals(?string $branchId, ?string $from, ?string $to): array
    {
        return $this->guard('read the account totals', function () use ($branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $lineOn = 'jl.account_id = a.id AND jl.is_voided = :linelive';
            $params['linelive'] = 0;

            $entryOn = 'je.id = jl.journal_entry_id AND je.is_voided = :entrylive AND je.posted_at IS NOT NULL';
            $params['entrylive'] = 0;

            if ($from !== null) {
                $entryOn .= ' AND je.entry_date >= :from';
                $params['from'] = $from;
            }

            if ($to !== null) {
                $entryOn .= ' AND je.entry_date <= :to';
                $params['to'] = $to;
            }

            $rows = $this->db->query(
                'SELECT a.id, a.code, a.name, a.account_type, a.opening_balance, a.is_bank,'
                . ' COALESCE(SUM(jl.debit), 0) AS debit, COALESCE(SUM(jl.credit), 0) AS credit'
                . ' FROM hms_accounts a'
                . ' LEFT JOIN hms_journal_lines jl ON ' . $lineOn
                . ' LEFT JOIN hms_journal_entries je ON ' . $entryOn
                . ' WHERE ' . $where
                . ' GROUP BY a.id, a.code, a.name, a.account_type, a.opening_balance, a.is_bank'
                . ' ORDER BY a.code ASC',
                $params,
            );

            return array_map(static fn(array $r): array => [
                'id'             => (string) $r['id'],
                'code'           => (string) $r['code'],
                'name'           => (string) $r['name'],
                'account_type'   => (string) $r['account_type'],
                'openingBalance' => (int) $r['opening_balance'],
                'isBank'         => SqlDialect::bool($r['is_bank']),
                'debit'          => (int) $r['debit'],
                'credit'         => (int) $r['credit'],
            ], $rows);
        });
    }

    // ── Journal ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertEntry(array $columns, WriteStamp $stamp): void
    {
        $this->guard('post a journal entry', fn() => $this->insertRow($columns, $stamp, 'hms_journal_entries'));
    }

    /** @param array<string, mixed> $columns */
    public function insertLine(array $columns, WriteStamp $stamp): void
    {
        $this->guard('post a journal line', fn() => $this->insertRow($columns, $stamp, 'hms_journal_lines'));
    }

    /** @return array<string, mixed>|null */
    public function entry(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a journal entry', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_journal_entries WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, [], ['total_debit', 'total_credit']);
        });
    }

    /** @return list<array<string, mixed>> */
    public function linesOf(string $entryId): array
    {
        return $this->guard('read a journal entry\'s lines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT jl.*, a.name AS account_name, a.account_type FROM hms_journal_lines jl'
                . ' INNER JOIN hms_accounts a ON a.id = jl.account_id'
                . ' WHERE jl.journal_entry_id = :e AND jl.is_voided = :live'
                . ' ORDER BY jl.debit DESC, jl.created_at ASC, jl.rev ASC, jl.id ASC',
                ['e' => $entryId, 'live' => 0],
            ),
            [],
            ['debit', 'credit'],
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function entries(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the journal', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'e');

            if (($filters['source_type'] ?? null) !== null && $filters['source_type'] !== '') {
                $where .= ' AND e.source_type = :stype';
                $params['stype'] = (string) $filters['source_type'];
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND e.entry_date >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND e.entry_date <= :to';
                $params['to'] = (string) $filters['to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_journal_entries e WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_journal_entries e WHERE ' . $where
                . ' ORDER BY e.entry_date DESC, e.entry_no DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['total_debit', 'total_credit']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /**
     * One account's movements — the general ledger page a bookkeeper reads.
     *
     * @return list<array<string, mixed>>
     */
    public function ledgerFor(string $accountId, ?string $branchId, ?string $from, ?string $to, int $limit, int $offset): array
    {
        return $this->guard('read an account ledger', function () use ($accountId, $branchId, $from, $to, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'jl');
            $where .= ' AND jl.account_id = :account AND je.is_voided = :entrylive AND je.posted_at IS NOT NULL';
            $params += ['account' => $accountId, 'entrylive' => 0];

            if ($from !== null) {
                $where .= ' AND je.entry_date >= :from';
                $params['from'] = $from;
            }

            if ($to !== null) {
                $where .= ' AND je.entry_date <= :to';
                $params['to'] = $to;
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT jl.*, je.entry_no, je.entry_date, je.memo AS entry_memo, je.source_type'
                    . ' FROM hms_journal_lines jl'
                    . ' INNER JOIN hms_journal_entries je ON je.id = jl.journal_entry_id'
                    . ' WHERE ' . $where
                    . ' ORDER BY je.entry_date ASC, je.entry_no ASC' . $this->dialect()->page($limit, $offset),
                    $params,
                ),
                [],
                ['debit', 'credit'],
            );
        });
    }

    // ── Supplier bills ───────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertVendorBill(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a supplier bill', fn() => $this->insertRow($columns, $stamp, 'hms_vendor_bills'));
    }

    /** @param array<string, mixed> $columns */
    public function updateVendorBill(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a supplier bill', fn() => $this->updateRow($id, $columns, $stamp, 'hms_vendor_bills'));
    }

    /** @param array<string, mixed> $columns */
    public function insertVendorBillItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_vendor_bill_items', 'vendor_bill_id');

        $this->guard('add a line to a supplier bill',
            fn() => $this->insertRow($columns, $stamp, 'hms_vendor_bill_items'));
    }

    /** @return array<string, mixed>|null */
    public function vendorBill(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a supplier bill', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $row = $this->db->queryOne(
                'SELECT b.*, v.name AS vendor_name, v.code AS vendor_code'
                . ' FROM hms_vendor_bills b INNER JOIN hms_vendors v ON v.id = b.vendor_id'
                . ' WHERE ' . $where . ' AND b.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['total_amount', 'paid_amount']);
        });
    }

    /** @return list<array<string, mixed>> */
    public function vendorBillItems(string $billId): array
    {
        return $this->guard('read a supplier bill\'s lines', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_vendor_bill_items WHERE vendor_bill_id = :b AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['b' => $billId, 'live' => 0],
            ),
            [],
            ['amount'],
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int, owed: int} */
    public function vendorBills(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the payables', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            foreach (['status' => 'status', 'vendor_id' => 'vendor_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND b.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['unpaid_only'] ?? false) === true) {
                $where .= " AND b.status IN ('open', 'part_paid')";
            }

            if (($filters['due_by'] ?? null) !== null && $filters['due_by'] !== '') {
                $where .= ' AND b.due_on <= :due_by';
                $params['due_by'] = (string) $filters['due_by'];
            }

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(b.total_amount - b.paid_amount), 0) AS owed'
                . ' FROM hms_vendor_bills b WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT b.*, v.name AS vendor_name, v.code AS vendor_code'
                . ' FROM hms_vendor_bills b INNER JOIN hms_vendors v ON v.id = b.vendor_id'
                . ' WHERE ' . $where . ' ORDER BY b.due_on ASC, b.rev ASC, b.id ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['total_amount', 'paid_amount']),
                'total' => (int) ($totals['n'] ?? 0),
                'owed'  => (int) ($totals['owed'] ?? 0),
            ];
        });
    }

    // ── Bank ─────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertBankTransaction(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a bank transaction',
            fn() => $this->insertRow($columns, $stamp, 'hms_bank_transactions'));
    }

    /** @param array<string, mixed> $columns */
    public function updateBankTransaction(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a bank transaction',
            fn() => $this->updateRow($id, $columns, $stamp, 'hms_bank_transactions'));
    }

    /** @return array<string, mixed>|null */
    public function bankTransaction(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a bank transaction', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_bank_transactions WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, [], ['amount']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function bankTransactions(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the bank statement', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            if (($filters['account_id'] ?? null) !== null && $filters['account_id'] !== '') {
                $where .= ' AND t.account_id = :account';
                $params['account'] = (string) $filters['account_id'];
            }

            if (($filters['txn_type'] ?? null) !== null && $filters['txn_type'] !== '') {
                $where .= ' AND t.txn_type = :ttype';
                $params['ttype'] = (string) $filters['txn_type'];
            }

            if (($filters['unreconciled_only'] ?? false) === true) {
                $where .= ' AND t.reconciled_at IS NULL';
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND t.txn_date >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND t.txn_date <= :to';
                $params['to'] = (string) $filters['to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_bank_transactions t WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT t.*, a.name AS account_name, a.code AS account_code'
                . ' FROM hms_bank_transactions t INNER JOIN hms_accounts a ON a.id = t.account_id'
                . ' WHERE ' . $where . ' ORDER BY t.txn_date DESC, t.created_at DESC, t.rev DESC, t.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['amount']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /**
     * One bank account's totals, split by whether they have been agreed with
     * the bank.
     *
     * @return array{reconciled: int, unreconciled: int}
     */
    public function bankTotals(string $accountId, ?string $branchId, ?string $to = null): array
    {
        return $this->guard('read a bank balance', function () use ($accountId, $branchId, $to): array {
            [$where, $params] = $this->liveIn($branchId);
            $where .= ' AND account_id = :account';
            $params['account'] = $accountId;

            if ($to !== null) {
                $where .= ' AND txn_date <= :to';
                $params['to'] = $to;
            }

            $row = $this->db->queryOne(
                'SELECT'
                . ' COALESCE(SUM(CASE WHEN reconciled_at IS NOT NULL THEN amount ELSE 0 END), 0) AS reconciled,'
                . ' COALESCE(SUM(CASE WHEN reconciled_at IS NULL THEN amount ELSE 0 END), 0) AS unreconciled'
                . ' FROM hms_bank_transactions WHERE ' . $where,
                $params,
            );

            return [
                'reconciled'   => (int) ($row['reconciled'] ?? 0),
                'unreconciled' => (int) ($row['unreconciled'] ?? 0),
            ];
        });
    }
}
