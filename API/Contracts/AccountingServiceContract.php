<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The accounts office: the chart of accounts, supplier bills and the bank.
 *
 * Nothing clinical depends on any of it. A hospital that never opens these
 * screens behaves exactly as it did, and `hms_expenses` remains the one record
 * FR-10 asks for.
 */
interface AccountingServiceContract
{
    // ── Chart of accounts ────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function accounts(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createAccount(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateAccount(HospitalContext $context, string $accountId, array $input): array;

    /**
     * Create the accounts a hospital cannot work without, once.
     *
     * @return list<array<string, mixed>>
     */
    public function seedChartOfAccounts(HospitalContext $context, array $input): array;

    // ── Journal ──────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function journal(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the entry and its lines */
    public function showEntry(HospitalContext $context, string $entryId): array;

    /**
     * Post an entry. Refused unless the debits equal the credits exactly.
     *
     * @param  array<string, mixed> $input  entry_date, memo, lines[]{account_id, debit, credit}
     * @return array<string, mixed>
     */
    public function postEntry(HospitalContext $context, array $input): array;

    /** @return list<array<string, mixed>> one account's movements */
    public function ledger(HospitalContext $context, string $accountId, array $filters): array;

    /** @return array<string, mixed> every account, its balance, and whether the books balance */
    public function trialBalance(HospitalContext $context, array $filters): array;

    // ── Supplier bills ───────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int, owed: int} */
    public function vendorBills(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showVendorBill(HospitalContext $context, string $billId): array;

    /**
     * Record what a supplier has billed. Money OWED, not money gone — which is
     * the figure that says whether the hospital can pay its staff this month.
     *
     * @param  array<string, mixed> $input  vendor_id, bill_date, due_on, items[]
     * @return array<string, mixed>
     */
    public function recordVendorBill(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  amount, account_id, reference @return array<string, mixed> */
    public function payVendorBill(HospitalContext $context, string $billId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function cancelVendorBill(HospitalContext $context, string $billId, array $input): array;

    // ── Bank ─────────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function bankTransactions(HospitalContext $context, array $filters): array;

    /**
     * A deposit, a withdrawal or a cheque.
     *
     * @param  array<string, mixed> $input  account_id, txn_type, amount, txn_date, payee, reference
     * @return array<string, mixed>
     */
    public function recordBankTransaction(HospitalContext $context, array $input): array;

    /**
     * Move money between two of the hospital's own accounts: TWO rows that add
     * to zero, so the bank total stays right.
     *
     * @param  array<string, mixed> $input  from_account_id, to_account_id, amount
     * @return array<string, mixed>
     */
    public function transferBetweenAccounts(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  ids[], statement_ref @return array<string, mixed> */
    public function reconcile(HospitalContext $context, array $input): array;

    /** @return array<string, mixed> one account against the bank's own figure */
    public function reconciliation(HospitalContext $context, string $accountId, array $filters): array;
}
