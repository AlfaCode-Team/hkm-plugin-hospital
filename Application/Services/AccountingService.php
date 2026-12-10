<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\AccountingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\Ledger;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\AccountType;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\AccountingRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;

/**
 * The accounts office.
 *
 * EVERY POSTING GOES THROUGH {@see post()}, WHICH REFUSES AN UNBALANCED ENTRY.
 * A supplier bill, a payment and a bank transfer each build their lines and
 * hand them to the same function, so there is no path in this module that can
 * write a half-entry. The alternative — each operation writing its own two
 * rows — is how a ledger ends up out by one transaction that nobody can find,
 * because the error is in the one place that did not use the shared rule.
 *
 * THE SEEDED CHART IS DELIBERATELY SMALL. Ten accounts, each of which a
 * hospital actually uses on its first day. A full chart of accounts is the
 * accountant's job and their decision; shipping a hundred codes nobody chose
 * would mean every report is organised around somebody else's idea of the
 * business.
 */
final readonly class AccountingService implements AccountingServiceContract
{
    /**
     * The minimum a hospital needs to record money on day one.
     *
     * The codes follow the convention the system this replaces used — assets
     * in the 1xxxx range, liabilities 2xxxx, income 4xxxx, expenses 5xxxx —
     * because the people reading the reports already know it.
     *
     * @var list<array{code: string, name: string, type: string, bank: bool}>
     */
    private const array SEED = [
        ['code' => '10000', 'name' => 'Cash on hand',          'type' => 'asset',     'bank' => true],
        ['code' => '10100', 'name' => 'Bank current account',  'type' => 'asset',     'bank' => true],
        ['code' => '12000', 'name' => 'Accounts receivable',   'type' => 'asset',     'bank' => false],
        ['code' => '13000', 'name' => 'Medicine stock',        'type' => 'asset',     'bank' => false],
        ['code' => '20000', 'name' => 'Accounts payable',      'type' => 'liability', 'bank' => false],
        ['code' => '30000', 'name' => 'Owner capital',         'type' => 'equity',    'bank' => false],
        ['code' => '40000', 'name' => 'Consultation income',   'type' => 'income',    'bank' => false],
        ['code' => '40100', 'name' => 'Medicine sales',        'type' => 'income',    'bank' => false],
        ['code' => '50000', 'name' => 'Salaries and wages',    'type' => 'expense',   'bank' => false],
        ['code' => '50100', 'name' => 'General expenses',      'type' => 'expense',   'bank' => false],
    ];

    public function __construct(
        private AccountingRepository $accounting,
        private ProcurementRepository $procurement,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Chart of accounts ────────────────────────────────────────────────────

    public function accounts(HospitalContext $context, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        return $this->accounting->accounts($context->branchFilterFor('accounting'), [
            'active_only'  => Input::bool($filters, 'active_only'),
            'account_type' => Input::optionalString($filters, 'account_type', 16),
            'bank_only'    => Input::bool($filters, 'bank_only'),
        ]);
    }

    public function createAccount(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $id   = Uuid::v4()->value;
        $type = AccountType::parse(Input::oneOf($input, 'account_type',
            array_column(AccountType::cases(), 'value')));

        $columns = [
            'id'              => $id,
            'code'            => Input::string($input, 'code', 24),
            'name'            => Input::string($input, 'name', 160),
            'account_type'    => $type->value,
            'parent_id'       => Input::optionalUuid($input, 'parent_id'),
            // Only a real cash or bank account can be reconciled. Marking a
            // receivables account as a bank would put it on a reconciliation
            // screen that has no statement to agree it against.
            'is_bank'         => Input::bool($input, 'is_bank') && $type === AccountType::Asset ? 1 : 0,
            'is_active'       => 1,
            'opening_balance' => Input::money($input, 'opening_balance', required: false) ?? 0,
            'notes'           => Input::optionalString($input, 'notes', 255),
        ];

        $this->work->write($context, 'Creating an account', function (WriteStamp $stamp) use ($columns): void {
            $this->accounting->insertAccount($columns, $stamp);
        });

        $this->log($context, 'account.created', 'account', $id, ['code' => $columns['code']]);

        return $this->requireAccount($context, $id);
    }

    public function updateAccount(HospitalContext $context, string $accountId, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);
        $this->requireAccount($context, $accountId);

        $columns = [];

        foreach (['name' => 160, 'notes' => 255] as $column => $max) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::optionalString($input, $column, $max);
            }
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        if (\array_key_exists('opening_balance', $input)) {
            $columns['opening_balance'] = Input::money($input, 'opening_balance', required: false) ?? 0;
        }

        // The CODE and the TYPE are deliberately not changeable. Both are
        // snapshotted onto every journal line already posted, and changing
        // either would make the printed ledger disagree with the account it
        // came from. A miscoded account is replaced, not renumbered.

        if ($columns !== []) {
            $this->work->write($context, 'Updating an account', function (WriteStamp $stamp) use ($accountId, $columns): void {
                $this->accounting->updateAccount($accountId, $columns, $stamp);
            });

            $this->log($context, 'account.updated', 'account', $accountId, array_keys($columns));
        }

        return $this->requireAccount($context, $accountId);
    }

    public function seedChartOfAccounts(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $branch   = $context->branchFilterFor('accounting');
        $existing = array_column($this->accounting->accounts($branch), null, 'code');

        $missing = array_values(array_filter(
            self::SEED,
            static fn(array $a): bool => !isset($existing[$a['code']]),
        ));

        if ($missing === []) {
            return $this->accounting->accounts($branch);
        }

        $this->work->write($context, 'Seeding the chart of accounts', function (WriteStamp $stamp) use ($missing): void {
            foreach ($missing as $account) {
                $this->accounting->insertAccount([
                    'id'              => Uuid::v4()->value,
                    'code'            => $account['code'],
                    'name'            => $account['name'],
                    'account_type'    => $account['type'],
                    'parent_id'       => null,
                    'is_bank'         => $account['bank'] ? 1 : 0,
                    'is_active'       => 1,
                    'opening_balance' => 0,
                    'notes'           => null,
                ], $stamp);
            }
        });

        $this->log($context, 'accounts.seeded', 'account', '', ['created' => \count($missing)]);

        return $this->accounting->accounts($branch);
    }

    // ── Journal ──────────────────────────────────────────────────────────────

    public function journal(HospitalContext $context, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->accounting->entries($context->branchFilterFor('accounting'), [
            'source_type' => Input::optionalString($filters, 'source_type', 32),
            'from'        => Input::date($filters, 'from', required: false),
            'to'          => Input::date($filters, 'to', required: false),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showEntry(HospitalContext $context, string $entryId): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $entry = $this->accounting->entry($entryId, $context->branchFilterFor('accounting'));

        if ($entry === null) {
            throw Input::refuse('entry_id', 'That journal entry was not found.');
        }

        return ['entry' => $entry, 'lines' => $this->accounting->linesOf($entryId)];
    }

    public function postEntry(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $lines = $this->journalLines($context, Input::rows($input, 'lines', min: 2, max: 200));
        $date  = Input::date($input, 'entry_date', required: false) ?? $this->work->today();
        $memo  = Input::optionalString($input, 'memo', 500);

        $entryId = $this->work->write($context, 'Posting a journal entry', fn(WriteStamp $stamp): string
            => $this->post($context, $stamp, $date, $memo, $lines, 'manual', null));

        $this->log($context, 'journal.posted', 'journal_entry', $entryId, ['lines' => \count($lines)]);

        return $this->showEntry($context, $entryId);
    }

    public function ledger(HospitalContext $context, string $accountId, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $account = $this->requireAccount($context, $accountId);
        $paging  = Input::paging($filters, default: 100);

        $lines = $this->accounting->ledgerFor(
            $accountId,
            $context->branchFilterFor('accounting'),
            Input::date($filters, 'from', required: false),
            Input::date($filters, 'to', required: false),
            $paging['perPage'],
            $paging['offset'],
        );

        // A running balance, computed here rather than in SQL: window
        // functions are the one place the four supported drivers diverge most,
        // and a ledger page is a hundred rows.
        $type    = AccountType::parse((string) $account['account_type']);
        $running = (int) $account['opening_balance'];

        foreach ($lines as $i => $line) {
            $running = Ledger::balanceOf($type, (int) $line['debit'], (int) $line['credit'], $running);
            $lines[$i]['balance'] = $running;
        }

        return $lines;
    }

    public function trialBalance(HospitalContext $context, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $totals = $this->accounting->accountTotals(
            $context->branchFilterFor('accounting'),
            Input::date($filters, 'from', required: false),
            Input::date($filters, 'to', required: false),
        );

        $rows = array_map(static function (array $row): array {
            $type = AccountType::parse($row['account_type']);

            return $row + [
                'balance'      => Ledger::balanceOf($type, $row['debit'], $row['credit'], $row['openingBalance']),
                'typeLabel'    => $type->label(),
                'balanceSheet' => $type->isBalanceSheet(),
            ];
        }, $totals);

        return ['accounts' => $rows, 'summary' => Ledger::trialBalance($totals)];
    }

    // ── Supplier bills ───────────────────────────────────────────────────────

    public function vendorBills(HospitalContext $context, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->accounting->vendorBills($context->branchFilterFor('accounting'), [
            'status'      => Input::optionalString($filters, 'status', 16),
            'vendor_id'   => Input::optionalUuid($filters, 'vendor_id'),
            'unpaid_only' => Input::bool($filters, 'unpaid_only'),
            'due_by'      => Input::date($filters, 'due_by', required: false),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total'], 'owed' => $page['owed']];
    }

    public function showVendorBill(HospitalContext $context, string $billId): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        return [
            'bill'  => $this->requireVendorBill($context, $billId),
            'items' => $this->accounting->vendorBillItems($billId),
        ];
    }

    public function recordVendorBill(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::Create);

        $branch   = $context->branchFilterFor('accounting');
        $vendorId = Input::uuid($input, 'vendor_id');
        $vendor   = $this->procurement->vendor($vendorId, $branch);

        if ($vendor === null) {
            throw Input::refuse('vendor_id', 'That vendor was not found.');
        }

        $lines = [];

        foreach (Input::rows($input, 'items', min: 1, max: 100) as $row) {
            $accountId = Input::uuid($row, 'account_id');
            $account   = $this->requireAccount($context, $accountId);

            $lines[] = [
                'account_id'   => $accountId,
                'account_code' => (string) $account['code'],
                'account_type' => AccountType::parse((string) $account['account_type']),
                'description'  => Input::string($row, 'description', 255),
                'amount'       => (int) Input::money($row, 'amount'),
            ];
        }

        $total = array_sum(array_column($lines, 'amount'));

        if ($total <= 0) {
            throw Input::refuse('items', 'A bill has to be for something.');
        }

        $payable  = $this->requirePayableAccount($context);
        $billDate = Input::date($input, 'bill_date', required: false) ?? $this->work->today();

        $dueOn = Input::date($input, 'due_on', required: false)
            ?? (new \DateTimeImmutable($billDate))
                ->modify('+' . (int) $vendor['payment_terms_days'] . ' days')->format('Y-m-d');

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a supplier bill', function (WriteStamp $stamp) use (
            $context, $id, $vendorId, $vendor, $lines, $total, $billDate, $dueOn, $payable, $input
        ): void {
            $billNo = $this->sequences->nextNumber(
                (string) $context->branchId, $context->branchCode, 'vendor_bill', $stamp->at,
            );

            $this->accounting->insertVendorBill([
                'id'                => $id,
                'bill_no'           => $billNo,
                'vendor_ref'        => Input::optionalString($input, 'vendor_ref', 64),
                'vendor_id'         => $vendorId,
                'purchase_order_id' => Input::optionalUuid($input, 'purchase_order_id'),
                'bill_date'         => $billDate,
                'due_on'            => $dueOn,
                'total_amount'      => $total,
                'paid_amount'       => 0,
                'status'            => 'open',
                'memo'              => Input::optionalString($input, 'memo', 500),
                'settled_at'        => null,
            ], $stamp);

            foreach ($lines as $line) {
                $this->accounting->insertVendorBillItem([
                    'id'             => Uuid::v4()->value,
                    'vendor_bill_id' => $id,
                    'account_id'     => $line['account_id'],
                    'account_code'   => $line['account_code'],
                    'description'    => $line['description'],
                    'amount'         => $line['amount'],
                ], $stamp);
            }

            // The entry: each expense or asset line DEBITED, payables
            // CREDITED for the total. The hospital now owes the money.
            $journal = array_map(static fn(array $l): array => [
                'account_id'   => $l['account_id'],
                'account_code' => $l['account_code'],
                'debit'        => $l['amount'],
                'credit'       => 0,
                'memo'         => $l['description'],
            ], $lines);

            $journal[] = [
                'account_id'   => (string) $payable['id'],
                'account_code' => (string) $payable['code'],
                'debit'        => 0,
                'credit'       => $total,
                'memo'         => (string) $vendor['name'],
            ];

            $this->post($context, $stamp, $billDate,
                'Bill ' . $billNo . ' — ' . (string) $vendor['name'],
                $journal, 'vendor_bill', $id);
        });

        $this->log($context, 'vendor_bill.recorded', 'vendor_bill', $id, [
            'vendor_id' => $vendorId, 'total' => $total,
        ]);

        return $this->showVendorBill($context, $id);
    }

    public function payVendorBill(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $bill = $this->requireVendorBill($context, $billId);

        if (\in_array((string) $bill['status'], ['paid', 'cancelled'], true)) {
            throw Input::refuse('bill', 'That bill is already closed.');
        }

        $amount      = (int) Input::money($input, 'amount');
        $outstanding = (int) $bill['total_amount'] - (int) $bill['paid_amount'];

        if ($amount <= 0) {
            throw Input::refuse('amount', 'A payment has to be more than nothing.');
        }

        if ($amount > $outstanding) {
            throw Input::refuse('amount', sprintf(
                'That is more than is outstanding (%s).',
                number_format($outstanding),
            ));
        }

        $bank    = $this->requireBankAccount($context, Input::uuid($input, 'account_id'));
        $payable = $this->requirePayableAccount($context);
        $paid    = (int) $bill['paid_amount'] + $amount;
        $status  = $paid >= (int) $bill['total_amount'] ? 'paid' : 'part_paid';

        $this->work->write($context, 'Paying a supplier', function (WriteStamp $stamp) use (
            $context, $billId, $bill, $amount, $paid, $status, $bank, $payable, $input
        ): void {
            $this->accounting->updateVendorBill($billId, [
                'paid_amount' => $paid,
                'status'      => $status,
                'settled_at'  => $status === 'paid' ? $stamp->at : null,
            ], $stamp);

            // The bank row: NEGATIVE, because money left.
            $this->accounting->insertBankTransaction([
                'id'                     => Uuid::v4()->value,
                'account_id'             => (string) $bank['id'],
                'txn_type'               => 'bill_payment',
                'txn_date'               => Input::date($input, 'paid_on', required: false) ?? $stamp->date(),
                'reference'              => Input::optionalString($input, 'reference', 64),
                'payee'                  => (string) $bill['vendor_name'],
                'amount'                 => -$amount,
                'counter_account_id'     => null,
                'counter_transaction_id' => null,
                'vendor_bill_id'         => $billId,
                'shift_id'               => null,
                'memo'                   => 'Bill ' . (string) $bill['bill_no'],
                'reconciled_at'          => null,
                'reconciled_by'          => null,
                'statement_ref'          => null,
            ], $stamp);

            // Payables DEBITED (the hospital owes less), bank CREDITED (it
            // holds less).
            $this->post($context, $stamp, $stamp->date(),
                'Payment of bill ' . (string) $bill['bill_no'],
                [
                    ['account_id' => (string) $payable['id'], 'account_code' => (string) $payable['code'],
                     'debit' => $amount, 'credit' => 0, 'memo' => (string) $bill['vendor_name']],
                    ['account_id' => (string) $bank['id'], 'account_code' => (string) $bank['code'],
                     'debit' => 0, 'credit' => $amount, 'memo' => 'Bill ' . (string) $bill['bill_no']],
                ],
                'vendor_bill', $billId);
        });

        $this->log($context, 'vendor_bill.paid', 'vendor_bill', $billId, [
            'amount' => $amount, 'status' => $status,
        ]);

        return $this->showVendorBill($context, $billId);
    }

    public function cancelVendorBill(HospitalContext $context, string $billId, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $bill = $this->requireVendorBill($context, $billId);

        if ((int) $bill['paid_amount'] > 0) {
            throw Input::refuse('bill', 'Money has already been paid against that bill. Raise a credit note instead.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Cancelling a supplier bill', function (WriteStamp $stamp) use ($billId, $reason): void {
            $this->accounting->updateVendorBill($billId, [
                'status' => 'cancelled',
                'memo'   => $reason,
            ], $stamp);
        });

        $this->log($context, 'vendor_bill.cancelled', 'vendor_bill', $billId, ['reason' => $reason]);

        return $this->showVendorBill($context, $billId);
    }

    // ── Bank ─────────────────────────────────────────────────────────────────

    public function bankTransactions(HospitalContext $context, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $paging = Input::paging($filters, default: 100);
        $page   = $this->accounting->bankTransactions($context->branchFilterFor('accounting'), [
            'account_id'        => Input::optionalUuid($filters, 'account_id'),
            'txn_type'          => Input::optionalString($filters, 'txn_type', 16),
            'unreconciled_only' => Input::bool($filters, 'unreconciled_only'),
            'from'              => Input::date($filters, 'from', required: false),
            'to'                => Input::date($filters, 'to', required: false),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function recordBankTransaction(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::Create);

        $bank = $this->requireBankAccount($context, Input::uuid($input, 'account_id'));
        $type = Input::oneOf($input, 'txn_type', ['deposit', 'withdrawal', 'cheque', 'charge']);
        $raw  = (int) Input::money($input, 'amount');

        if ($raw <= 0) {
            throw Input::refuse('amount', 'Enter the amount as a positive figure; the kind decides the direction.');
        }

        // SIGNED BY KIND, not by what the caller typed. A client that sent a
        // negative deposit would otherwise take money out of the bank.
        $amount  = $type === 'deposit' ? $raw : -$raw;
        $counter = $this->requireAccount($context, Input::uuid($input, 'counter_account_id'));
        $id      = Uuid::v4()->value;

        $this->work->write($context, 'Recording a bank transaction', function (WriteStamp $stamp) use (
            $context, $id, $bank, $counter, $type, $amount, $raw, $input
        ): void {
            $date = Input::date($input, 'txn_date', required: false) ?? $stamp->date();

            $this->accounting->insertBankTransaction([
                'id'                     => $id,
                'account_id'             => (string) $bank['id'],
                'txn_type'               => $type,
                'txn_date'               => $date,
                'reference'              => Input::optionalString($input, 'reference', 64),
                'payee'                  => Input::optionalString($input, 'payee', 200),
                'amount'                 => $amount,
                'counter_account_id'     => (string) $counter['id'],
                'counter_transaction_id' => null,
                'vendor_bill_id'         => null,
                'shift_id'               => $context->shiftId,
                'memo'                   => Input::optionalString($input, 'memo', 500),
                'reconciled_at'          => null,
                'reconciled_by'          => null,
                'statement_ref'          => null,
            ], $stamp);

            // Money in: bank debited, the other account credited. Money out:
            // the reverse.
            $lines = $amount > 0
                ? [
                    ['account_id' => (string) $bank['id'], 'account_code' => (string) $bank['code'],
                     'debit' => $raw, 'credit' => 0, 'memo' => $type],
                    ['account_id' => (string) $counter['id'], 'account_code' => (string) $counter['code'],
                     'debit' => 0, 'credit' => $raw, 'memo' => $type],
                ]
                : [
                    ['account_id' => (string) $counter['id'], 'account_code' => (string) $counter['code'],
                     'debit' => $raw, 'credit' => 0, 'memo' => $type],
                    ['account_id' => (string) $bank['id'], 'account_code' => (string) $bank['code'],
                     'debit' => 0, 'credit' => $raw, 'memo' => $type],
                ];

            $this->post($context, $stamp, $date, ucfirst($type), $lines, 'bank_transaction', $id);
        });

        $this->log($context, 'bank.recorded', 'bank_transaction', $id, ['type' => $type, 'amount' => $amount]);

        return $this->accounting->bankTransaction($id, $context->branchFilterFor('accounting')) ?? [];
    }

    public function transferBetweenAccounts(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $from = $this->requireBankAccount($context, Input::uuid($input, 'from_account_id'));
        $to   = $this->requireBankAccount($context, Input::uuid($input, 'to_account_id'));

        if ((string) $from['id'] === (string) $to['id']) {
            throw Input::refuse('to_account_id', 'A transfer has to go to a different account.');
        }

        $amount = (int) Input::money($input, 'amount');

        if ($amount <= 0) {
            throw Input::refuse('amount', 'A transfer has to be for something.');
        }

        $outId = Uuid::v4()->value;
        $inId  = Uuid::v4()->value;

        $this->work->write($context, 'Transferring between accounts', function (WriteStamp $stamp) use (
            $context, $from, $to, $amount, $outId, $inId, $input
        ): void {
            $date      = Input::date($input, 'txn_date', required: false) ?? $stamp->date();
            $reference = Input::optionalString($input, 'reference', 64);

            // TWO ROWS THAT ADD TO ZERO. One signed row on one account would
            // make the bank total wrong the moment money moved between two of
            // the hospital's own accounts, because the other side never
            // appeared anywhere.
            $this->accounting->insertBankTransaction([
                'id'                     => $outId,
                'account_id'             => (string) $from['id'],
                'txn_type'               => 'transfer',
                'txn_date'               => $date,
                'reference'              => $reference,
                'payee'                  => (string) $to['name'],
                'amount'                 => -$amount,
                'counter_account_id'     => (string) $to['id'],
                'counter_transaction_id' => $inId,
                'vendor_bill_id'         => null,
                'shift_id'               => null,
                'memo'                   => 'Transfer to ' . (string) $to['name'],
                'reconciled_at'          => null,
                'reconciled_by'          => null,
                'statement_ref'          => null,
            ], $stamp);

            $this->accounting->insertBankTransaction([
                'id'                     => $inId,
                'account_id'             => (string) $to['id'],
                'txn_type'               => 'transfer',
                'txn_date'               => $date,
                'reference'              => $reference,
                'payee'                  => (string) $from['name'],
                'amount'                 => $amount,
                'counter_account_id'     => (string) $from['id'],
                'counter_transaction_id' => $outId,
                'vendor_bill_id'         => null,
                'shift_id'               => null,
                'memo'                   => 'Transfer from ' . (string) $from['name'],
                'reconciled_at'          => null,
                'reconciled_by'          => null,
                'statement_ref'          => null,
            ], $stamp);

            $this->post($context, $stamp, $date,
                'Transfer ' . (string) $from['name'] . ' → ' . (string) $to['name'],
                [
                    ['account_id' => (string) $to['id'], 'account_code' => (string) $to['code'],
                     'debit' => $amount, 'credit' => 0, 'memo' => 'Transfer in'],
                    ['account_id' => (string) $from['id'], 'account_code' => (string) $from['code'],
                     'debit' => 0, 'credit' => $amount, 'memo' => 'Transfer out'],
                ],
                'bank_transaction', $outId);
        });

        $this->log($context, 'bank.transferred', 'bank_transaction', $outId, [
            'from' => (string) $from['code'], 'to' => (string) $to['code'], 'amount' => $amount,
        ]);

        return $this->reconciliation($context, (string) $from['id'], []);
    }

    public function reconcile(HospitalContext $context, array $input): array
    {
        $context->assertCan('accounting', AccessLevel::All);

        $branch = $context->branchFilterFor('accounting');
        $ids    = $input['ids'] ?? [];

        if (!\is_array($ids) || $ids === []) {
            throw Input::refuse('ids', 'Choose the transactions the statement shows.');
        }

        $reference = Input::optionalString($input, 'statement_ref', 64);
        $agreed    = [];

        foreach (array_slice($ids, 0, 500) as $raw) {
            $transaction = $this->accounting->bankTransaction((string) $raw, $branch);

            if ($transaction === null) {
                throw Input::refuse('ids', 'One of those transactions was not found.');
            }

            if ($transaction['reconciled_at'] !== null) {
                continue;   // already agreed; re-ticking it is harmless
            }

            $agreed[] = (string) $transaction['id'];
        }

        if ($agreed !== []) {
            $this->work->write($context, 'Reconciling the bank', function (WriteStamp $stamp) use (
                $context, $agreed, $reference
            ): void {
                foreach ($agreed as $id) {
                    $this->accounting->updateBankTransaction($id, [
                        'reconciled_at' => $stamp->at,
                        'reconciled_by' => $context->userId === '' ? null : $context->userId,
                        'statement_ref' => $reference,
                    ], $stamp);
                }
            });

            $this->log($context, 'bank.reconciled', 'bank_transaction', '', ['count' => \count($agreed)]);
        }

        return ['reconciled' => \count($agreed)];
    }

    public function reconciliation(HospitalContext $context, string $accountId, array $filters): array
    {
        $context->assertCan('accounting', AccessLevel::View);

        $branch  = $context->branchFilterFor('accounting');
        $account = $this->requireBankAccount($context, $accountId);
        $to      = Input::date($filters, 'to', required: false);
        $totals  = $this->accounting->bankTotals($accountId, $branch, $to);

        $statement = Input::money($filters, 'statement_balance', required: false);

        return [
            'account'      => $account,
            'summary'      => Ledger::reconcile(
                (int) $account['opening_balance'],
                $totals['reconciled'],
                $totals['unreconciled'],
                // With no statement figure to compare against, the hospital's
                // own agreed balance is the answer and the difference is zero.
                $statement ?? ((int) $account['opening_balance'] + $totals['reconciled']),
            ),
            'outstanding'  => $this->accounting->bankTransactions($branch, [
                'account_id'        => $accountId,
                'unreconciled_only' => true,
                'to'                => $to,
            ], 200, 0)['data'],
        ];
    }

    // ── The one posting path ─────────────────────────────────────────────────

    /**
     * Write one balanced journal entry. The ONLY way an entry is created.
     *
     * @param  list<array<string, mixed>> $lines
     * @return string the entry id
     */
    private function post(
        HospitalContext $context,
        WriteStamp $stamp,
        string $date,
        ?string $memo,
        array $lines,
        string $sourceType,
        ?string $sourceId,
    ): string {
        $refusal = Ledger::refuse($lines);

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }

        $totals  = Ledger::totals($lines);
        $entryId = Uuid::v4()->value;

        $this->accounting->insertEntry([
            'id'           => $entryId,
            'entry_no'     => $this->sequences->nextNumber(
                (string) $context->branchId, $context->branchCode, 'journal', $stamp->at,
            ),
            'entry_date'   => $date,
            'memo'         => $memo,
            'source_type'  => $sourceType,
            'source_id'    => $sourceId,
            'total_debit'  => $totals['debit'],
            'total_credit' => $totals['credit'],
            'posted_at'    => $stamp->at,
            'posted_by'    => $context->userId === '' ? null : $context->userId,
        ], $stamp);

        foreach ($lines as $line) {
            $this->accounting->insertLine([
                'id'               => Uuid::v4()->value,
                'journal_entry_id' => $entryId,
                'account_id'       => (string) $line['account_id'],
                'account_code'     => (string) $line['account_code'],
                'debit'            => max(0, (int) ($line['debit'] ?? 0)),
                'credit'           => max(0, (int) ($line['credit'] ?? 0)),
                'memo'             => $line['memo'] === null ? null : mb_substr((string) $line['memo'], 0, 255),
            ], $stamp);
        }

        return $entryId;
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function journalLines(HospitalContext $context, array $rows): array
    {
        $lines = [];

        foreach ($rows as $row) {
            $account = $this->requireAccount($context, Input::uuid($row, 'account_id'));

            $lines[] = [
                'account_id'   => (string) $account['id'],
                'account_code' => (string) $account['code'],
                'debit'        => Input::money($row, 'debit', required: false) ?? 0,
                'credit'       => Input::money($row, 'credit', required: false) ?? 0,
                'memo'         => Input::optionalString($row, 'memo', 255),
            ];
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private function requireAccount(HospitalContext $context, string $accountId): array
    {
        $account = $this->accounting->account($accountId, $context->branchFilterFor('accounting'));

        if ($account === null) {
            throw Input::refuse('account_id', 'That account was not found.');
        }

        return $account;
    }

    /** @return array<string, mixed> */
    private function requireBankAccount(HospitalContext $context, string $accountId): array
    {
        $account = $this->requireAccount($context, $accountId);

        if (($account['is_bank'] ?? false) !== true) {
            throw Input::refuse('account_id', sprintf(
                '%s is not a bank or cash account.',
                (string) $account['name'],
            ));
        }

        return $account;
    }

    /**
     * Where what the hospital owes is held.
     *
     * Found by TYPE rather than by a hard-coded code, so a hospital whose
     * accountant numbered payables differently still works. If there are
     * several, the lowest code wins — which is the one a chart of accounts
     * puts the control account at.
     *
     * @return array<string, mixed>
     */
    private function requirePayableAccount(HospitalContext $context): array
    {
        $liabilities = $this->accounting->accounts($context->branchFilterFor('accounting'), [
            'account_type' => AccountType::Liability->value,
            'active_only'  => true,
        ]);

        if ($liabilities === []) {
            throw Input::refuse('account_id',
                'There is no liability account to post what the hospital owes. Create one first.');
        }

        return $liabilities[0];
    }

    /** @return array<string, mixed> */
    private function requireVendorBill(HospitalContext $context, string $billId): array
    {
        $bill = $this->accounting->vendorBill($billId, $context->branchFilterFor('accounting'));

        if ($bill === null) {
            throw Input::refuse('bill_id', 'That supplier bill was not found.');
        }

        return $bill;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id === '' ? null : $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
