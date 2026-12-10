<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Somebody other than the patient paying the bill.
 *
 * FR-9.9 put insurance out of scope for v1, and v1 was right to: a clinic that
 * takes cash needs a till, not a claims department. This is the other half,
 * and it is the single largest thing the system this replaces does that v1
 * does not — in a private hospital most of the money arrives from companies
 * and insurers, and a system that cannot invoice them cannot be used.
 *
 * THE PAYER'S SHARE IS RECORDED AS A PAYMENT ON THE BILL.
 * ------------------------------------------------------
 * Not as a column the balance arithmetic has to learn about. `hms_bills`
 * computes `balance = total - paid` in one UPDATE with sub-selects, and that
 * expression is the definition of "what is owed at the till". Teaching it
 * about insurance would mean rewriting the one piece of SQL that every
 * receipt, every debtors row and every shift reconciliation depends on.
 *
 * So the claim writes an `hms_payments` row with `method = 'insurance'`, and
 * every existing behaviour comes out right for free:
 *
 *   • the balance becomes the CO-PAY — exactly what the cashier collects;
 *   • `cashReceived()` filters `method = 'cash'`, so the till is untouched;
 *   • the debtors list shows the patient's share and not the insurer's;
 *   • a REJECTED claim voids that payment, and the balance returns to the
 *     patient automatically, through machinery that already exists and is
 *     already tested.
 *
 * The receivable from the insurer is the claim's own `status`, which is where
 * a receivable belongs — on the claim, not inside the patient's balance.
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

        // The company, insurer or scheme that pays.
        $schema->create('hms_payers', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 24);
            $table->string('name', 200);
            // company | insurance | community | ngo. There is deliberately no
            // 'cash' payer: cash is the ABSENCE of one, and a row representing
            // it would be a second way to say the same thing, which something
            // would eventually get wrong in only one of the two places.
            $table->string('payer_type', 16)->default('company');
            $table->string('contact_person', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('tin', 40)->nullable();
            // Zero means no ceiling. Checked when a visit is attached, so the
            // refusal happens at reception rather than at the claim stage.
            $table->unsignedBigInteger('credit_limit')->default(0);
            $table->boolean('requires_preauth')->default(false);
            // The scheme's defaults, copied onto a member who sets none.
            $table->unsignedInteger('copay_percent')->default(0);
            $table->unsignedBigInteger('copay_fixed')->default(0);
            $table->unsignedInteger('payment_terms_days')->default(30);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_payer_code');
            $table->index(['branch_id', 'is_active'], 'idx_hms_payer_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_payer_rev');
        });

        // One payer, several products: "Gold", "Staff", "Out-patient only".
        $schema->create('hms_payer_schemes', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('payer_id', 36);
            $table->string('code', 24);
            $table->string('name', 160);
            // Nullable, NOT zero-defaulted: null means "inherit the payer's",
            // zero means "this scheme has no co-pay". Collapsing the two would
            // make a free scheme impossible to express.
            $table->unsignedInteger('copay_percent')->nullable();
            $table->unsignedBigInteger('copay_fixed')->nullable();
            $table->unsignedBigInteger('cover_limit')->default(0);   // 0 = unlimited
            $table->boolean('requires_preauth')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'payer_id', 'code'], 'uq_hms_scheme_code');
            $table->index(['payer_id', 'is_active'], 'idx_hms_scheme_payer');
            $table->index(['branch_id', 'rev'], 'idx_hms_scheme_rev');
        });

        // A patient's membership of a scheme — the card at the desk.
        $schema->create('hms_payer_members', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('payer_id', 36);
            $table->char('scheme_id', 36)->nullable();
            $table->char('patient_id', 36);
            $table->string('member_no', 64);
            $table->string('card_no', 64)->nullable();
            // The dependants of a principal — the "Family Members" of the
            // system this replaces. Null on the principal themselves.
            $table->char('principal_member_id', 36)->nullable();
            $table->string('relation', 24)->default('principal'); // principal|spouse|child|other
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->string('status', 16)->default('active');      // active|suspended|expired
            // Per MEMBER, overriding the scheme. A family's annual ceiling is
            // the usual shape of a cover limit, and it is the member's.
            $table->unsignedBigInteger('cover_limit')->default(0);
            // What this member has already consumed against it, kept as a
            // running figure rather than summed over every claim ever: the
            // check runs at reception, in front of a queue.
            $table->unsignedBigInteger('used_amount')->default(0);
            $table->unsignedInteger('copay_percent')->nullable();
            $table->unsignedBigInteger('copay_fixed')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'payer_id', 'member_no'], 'uq_hms_member_no');
            $table->index(['patient_id', 'status'], 'idx_hms_member_patient');
            $table->index(['principal_member_id'], 'idx_hms_member_principal');
            $table->index(['branch_id', 'rev'], 'idx_hms_member_rev');
        });

        // "May we do this, and will you pay for it?" — asked before the work.
        $schema->create('hms_preauthorizations', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('preauth_no', 32);
            $table->char('payer_id', 36);
            $table->char('scheme_id', 36)->nullable();
            $table->char('member_id', 36)->nullable();
            $table->char('patient_id', 36);
            $table->char('visit_id', 36)->nullable();
            $table->string('description', 500);
            $table->unsignedBigInteger('requested_amount')->default(0);
            $table->unsignedBigInteger('approved_amount')->default(0);
            $table->string('status', 16)->default('pending');     // pending|approved|declined|expired
            // THEIR reference, not ours. It is what the insurer asks for on the
            // phone three weeks later, and the only thing that finds the case
            // in their system.
            $table->string('reference', 64)->nullable();
            $table->dateTime('requested_at');
            $table->char('requested_by', 36)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->char('decided_by', 36)->nullable();
            $table->date('valid_until')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'preauth_no'], 'uq_hms_preauth_no');
            $table->index(['branch_id', 'status', 'requested_at'], 'idx_hms_preauth_queue');
            $table->index(['visit_id'], 'idx_hms_preauth_visit');
            $table->index(['patient_id'], 'idx_hms_preauth_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_preauth_rev');
        });

        // The bill, sent to the payer.
        $schema->create('hms_claims', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('claim_no', 32);
            $table->char('payer_id', 36);
            $table->char('scheme_id', 36)->nullable();
            $table->char('member_id', 36)->nullable();
            $table->char('patient_id', 36);
            $table->char('visit_id', 36)->nullable();
            $table->char('bill_id', 36);
            // The payment row this claim wrote onto the bill. Holding it here
            // is what lets a rejection void exactly that row and nothing else.
            $table->char('payment_id', 36)->nullable();
            $table->char('preauth_id', 36)->nullable();
            $table->unsignedBigInteger('claimed_amount')->default(0);
            $table->unsignedBigInteger('approved_amount')->default(0);
            $table->unsignedBigInteger('copay_amount')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            // draft|submitted|approved|partially_approved|rejected|paid
            $table->string('status', 24)->default('draft');
            $table->string('reference', 64)->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->char('submitted_by', 36)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->char('decided_by', 36)->nullable();
            $table->text('decision_notes')->nullable();
            // Set when the claim is put on a monthly invoice to the payer.
            $table->char('payer_invoice_id', 36)->nullable();
            $table->dateTime('paid_at')->nullable();
            $common($table);

            $table->unique(['branch_id', 'claim_no'], 'uq_hms_claim_no');
            // The claims desk: this branch's claims in one state, oldest first.
            $table->index(['branch_id', 'status', 'created_at'], 'idx_hms_claim_queue');
            $table->index(['payer_id', 'status'], 'idx_hms_claim_payer');
            $table->index(['bill_id'], 'idx_hms_claim_bill');
            $table->index(['payer_invoice_id'], 'idx_hms_claim_invoice');
            $table->index(['branch_id', 'rev'], 'idx_hms_claim_rev');
        });

        // The month's claims, totalled and sent.
        $schema->create('hms_payer_invoices', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('invoice_no', 32);
            $table->char('payer_id', 36);
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->unsignedInteger('claim_count')->default(0);
            // draft|sent|part_paid|paid|cancelled
            $table->string('status', 16)->default('draft');
            $table->dateTime('issued_at')->nullable();
            $table->char('issued_by', 36)->nullable();
            $table->date('due_on')->nullable();
            $table->dateTime('settled_at')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'invoice_no'], 'uq_hms_payer_invoice_no');
            $table->index(['payer_id', 'status'], 'idx_hms_payer_invoice_payer');
            $table->index(['branch_id', 'rev'], 'idx_hms_payer_invoice_rev');
        });

        // The bill learns who is paying. Nullable throughout, so every bill
        // already in the database stays exactly what it is: a cash bill.
        $schema->table('hms_bills', function (Blueprint $table) {
            $table->char('payer_id', 36)->nullable();
            $table->char('scheme_id', 36)->nullable();
            $table->char('member_id', 36)->nullable();
            // Denormalised from the claim so the debtors list and the daily
            // takings can split patient money from payer money without
            // joining claims on every row.
            $table->unsignedBigInteger('payer_amount')->default(0);
            $table->unsignedBigInteger('copay_amount')->default(0);
        });
    }

    public function down($schema): void
    {
        $schema->table('hms_bills', function (Blueprint $table) {
            foreach (['payer_id', 'scheme_id', 'member_id', 'payer_amount', 'copay_amount'] as $column) {
                $table->dropColumn($column);
            }
        });

        foreach ([
            'hms_payer_invoices', 'hms_claims', 'hms_preauthorizations',
            'hms_payer_members', 'hms_payer_schemes', 'hms_payers',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
