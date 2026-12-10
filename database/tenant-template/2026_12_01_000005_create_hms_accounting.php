<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The accounts office: a chart of accounts, supplier bills, and the bank.
 *
 * WHAT THIS IS NOT
 * ----------------
 * It is not a replacement for the hospital's books, and it does not try to be
 * a general ledger that the clinical side posts into automatically. 5.10 gave
 * v1 a single `hms_expenses` table and was right to: a clinic needs to know
 * what it spent, not to produce a trial balance.
 *
 * What it IS: the three things the old system did that one table cannot.
 *
 *   • A SUPPLIER BILL is not an expense. An expense is money gone; a bill is
 *     money OWED, with a due date, which is the figure that tells a manager
 *     whether the hospital can pay its staff this month. `hms_expenses`
 *     records the payment when it happens and knows nothing before that.
 *
 *   • A BANK ACCOUNT holds a balance that has to be reconciled against a
 *     statement. Cash in a drawer is counted at the end of a shift (3.3);
 *     money in a bank is agreed with somebody else's record of it, and the
 *     differences are the point.
 *
 *   • An ACCOUNT CODE is what makes "what did we spend on fuel this year"
 *     answerable. A free-text category cannot be totalled reliably, because
 *     "Fuel", "fuel" and "Fuel & transport" are three categories.
 *
 * DOUBLE ENTRY IS AVAILABLE, NOT COMPULSORY.
 * ------------------------------------------
 * `hms_journal_entries` exists so a bookkeeper CAN post a proper entry, and so
 * that a bill, a payment and a bank transfer each leave a traceable pair of
 * lines. Nothing in the clinical path depends on it: a hospital that never
 * opens the accounts screen behaves exactly as it did, and `hms_expenses`
 * remains the one record FR-10 asks for.
 */
return new class implements MigrationInterface {

    public function up($schema): void
    {
        $common = static function (Blueprint $table): void {
            $table->char('branch_id', 36)->nullable();
            $table->unsignedBigInteger('rev')->default(0);
            $table->string('device_id', 64)->nullable();
            $table->boolean('is_voided')->default(false);
            $table->string('void_reason', 255)->nullable();
            $table->char('voided_by', 36)->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->dateTime('created_at');
            $table->char('created_by', 36)->nullable();
            $table->dateTime('updated_at');
            $table->char('updated_by', 36)->nullable();
        };

        $schema->create('hms_accounts', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // '12000'. Numeric-ish and sortable, the way a chart of accounts
            // is printed. Stored as a string because leading zeros are
            // meaningful and '1200.1' is a real sub-account.
            $table->string('code', 24);
            $table->string('name', 160);
            // asset | liability | equity | income | expense
            $table->string('account_type', 16);
            $table->char('parent_id', 36)->nullable();
            // A bank or cash account can be reconciled; nothing else can.
            $table->boolean('is_bank')->default(false);
            $table->boolean('is_active')->default(true);
            // The balance as at go-live. Kept separately from the movements so
            // that "what did this account do this year" and "what is in it"
            // are different questions with different answers.
            $table->bigInteger('opening_balance')->default(0);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_account_code');
            $table->index(['branch_id', 'account_type'], 'idx_hms_account_type');
            $table->index(['branch_id', 'is_bank'], 'idx_hms_account_bank');
            $table->index(['branch_id', 'rev'], 'idx_hms_account_rev');
        });

        $schema->create('hms_journal_entries', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('entry_no', 32);
            $table->date('entry_date');
            $table->string('memo', 500)->nullable();
            // What caused it: vendor_bill | bank_transaction | expense |
            // manual. So a posted entry can always be traced back to the thing
            // it describes, and a correction can find both.
            $table->string('source_type', 32)->nullable();
            $table->char('source_id', 36)->nullable();
            $table->unsignedBigInteger('total_debit')->default(0);
            $table->unsignedBigInteger('total_credit')->default(0);
            $table->dateTime('posted_at')->nullable();
            $table->char('posted_by', 36)->nullable();
            $common($table);

            $table->unique(['branch_id', 'entry_no'], 'uq_hms_journal_no');
            $table->index(['branch_id', 'entry_date'], 'idx_hms_journal_date');
            $table->index(['source_type', 'source_id'], 'idx_hms_journal_source');
            $table->index(['branch_id', 'rev'], 'idx_hms_journal_rev');
        });

        $schema->create('hms_journal_lines', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('journal_entry_id', 36);
            $table->char('account_id', 36);
            $table->string('account_code', 24);     // snapshot, for the printed ledger
            // TWO COLUMNS, not one signed amount. A trial balance is "do the
            // debits equal the credits", and a single signed column makes that
            // question a sum of absolute values with a sign convention nobody
            // can see — which is exactly where a posting error hides.
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->string('memo', 255)->nullable();
            $common($table);

            $table->index(['journal_entry_id'], 'idx_hms_jline_entry');
            $table->index(['account_id'], 'idx_hms_jline_account');
            $table->index(['branch_id', 'rev'], 'idx_hms_jline_rev');
        });

        $schema->create('hms_vendor_bills', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('bill_no', 32);              // ours
            $table->string('vendor_ref', 64)->nullable(); // theirs, off the invoice
            $table->char('vendor_id', 36);
            $table->char('purchase_order_id', 36)->nullable();
            $table->date('bill_date');
            $table->date('due_on');
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            // open | part_paid | paid | cancelled
            $table->string('status', 16)->default('open');
            $table->string('memo', 500)->nullable();
            $table->dateTime('settled_at')->nullable();
            $common($table);

            $table->unique(['branch_id', 'bill_no'], 'uq_hms_vendor_bill_no');
            // The payables run: what is owed, oldest due first.
            $table->index(['branch_id', 'status', 'due_on'], 'idx_hms_vbill_due');
            $table->index(['vendor_id'], 'idx_hms_vbill_vendor');
            $table->index(['branch_id', 'rev'], 'idx_hms_vbill_rev');
        });

        $schema->create('hms_vendor_bill_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('vendor_bill_id', 36);
            $table->char('account_id', 36);
            $table->string('account_code', 24);
            $table->string('description', 255);
            $table->unsignedBigInteger('amount')->default(0);
            $common($table);

            $table->index(['vendor_bill_id'], 'idx_hms_vbillitem_bill');
            $table->index(['account_id'], 'idx_hms_vbillitem_account');
            $table->index(['branch_id', 'rev'], 'idx_hms_vbillitem_rev');
        });

        $schema->create('hms_bank_transactions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('account_id', 36);
            // deposit | withdrawal | cheque | transfer | bill_payment | charge
            $table->string('txn_type', 16);
            $table->date('txn_date');
            $table->string('reference', 64)->nullable();   // cheque number, slip number
            $table->string('payee', 200)->nullable();
            // SIGNED. A deposit is positive and a withdrawal negative, so the
            // account's balance is one SUM — and a transfer is two rows that
            // add to zero across the pair, which is the only way the bank
            // total stays right when money moves between two of its accounts.
            $table->bigInteger('amount');
            // The other side of a transfer, when there is one.
            $table->char('counter_account_id', 36)->nullable();
            $table->char('counter_transaction_id', 36)->nullable();
            $table->char('vendor_bill_id', 36)->nullable();
            $table->char('shift_id', 36)->nullable();      // a banking of the day's takings
            $table->string('memo', 500)->nullable();
            // Reconciliation: agreed against the bank's own statement, with
            // who agreed it and when. Unreconciled is the default and the
            // interesting state.
            $table->dateTime('reconciled_at')->nullable();
            $table->char('reconciled_by', 36)->nullable();
            $table->string('statement_ref', 64)->nullable();
            $common($table);

            $table->index(['branch_id', 'account_id', 'txn_date'], 'idx_hms_bank_account_date');
            $table->index(['branch_id', 'reconciled_at'], 'idx_hms_bank_reconciled');
            $table->index(['vendor_bill_id'], 'idx_hms_bank_bill');
            $table->index(['branch_id', 'rev'], 'idx_hms_bank_rev');
        });

        // An expense may now name an account code, so FR-10.3's "filter, and
        // include in profit" can also answer "on what". Nullable, so every
        // expense already recorded stays exactly what it was.
        $schema->table('hms_expenses', function (Blueprint $table) {
            $table->char('account_id', 36)->nullable();
            $table->char('vendor_id', 36)->nullable();
        });
    }

    public function down($schema): void
    {
        $schema->table('hms_expenses', function (Blueprint $table) {
            $table->dropColumn('account_id');
            $table->dropColumn('vendor_id');
        });

        foreach ([
            'hms_bank_transactions', 'hms_vendor_bill_items', 'hms_vendor_bills',
            'hms_journal_lines', 'hms_journal_entries', 'hms_accounts',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
