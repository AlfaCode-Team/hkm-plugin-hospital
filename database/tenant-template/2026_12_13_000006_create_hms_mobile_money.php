<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Mobile money — the provider configuration and the collections taken through it.
 *
 * A mobile money payment is an ORDINARY PAYMENT against a bill (hms_payments,
 * method `mtn_momo` or `airtel_money`). This migration adds the two tables that
 * sit in front of that payment: where the money is asked for, and the state of
 * each request until the provider confirms it.
 *
 * THREE DECISIONS RUN THROUGH IT
 * ------------------------------
 * 1. Every amount is an INTEGER of whole shillings (6.1), like every other money
 *    column in this module. MTN and Airtel quote UGX without minor units.
 *
 * 2. THE PROVIDER TABLE IS NOT SYNCED. The row holds the API secret, and a
 *    branch replica must never hold the credential that decides where every
 *    collection the hospital takes is paid. The callback token is stored as a
 *    SHA-256 digest only; the URL that carries the token is shown once, when it
 *    is created or rotated. The API secret is stored ENCRYPTED through
 *    EncryptionPort (client_secret_enc, subscription_key_enc) and is never
 *    returned by any read.
 *
 * 3. EVERY COLLECTION HAS OUR OWN REFERENCE, a UUID generated before anything
 *    is dialled out. It is unique in the schema (our_reference) and the client
 *    also sends a per-attempt key (client_key) that is unique too, so a double
 *    tap on "request payment" is refused by the database as well as by the
 *    service.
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

        /**
         * One row per MTN or Airtel account this branch collects through.
         *
         * NOT SYNCED — see the class note. Deliberately absent from
         * SyncCatalogue, so a branch never writes it and the cloud never
         * receives it.
         */
        $schema->create('hms_momo_providers', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('provider', 8);                         // mtn | airtel
            $table->string('display_name', 80);
            $table->string('environment', 8);                      // sandbox | live
            $table->string('shortcode', 32)->nullable();           // merchant number / shortcode the provider issued
            $table->string('api_base_url', 255);                   // https:// only, from the provider's documentation
            $table->string('client_id', 160)->nullable();          // the API user / client id — an identifier, not a secret
            // The API secret, ENCRYPTED through EncryptionPort. The _enc suffix
            // is the reminder: this column is never read back in plaintext
            // outside the gateway call that needs it.
            $table->text('client_secret_enc');
            $table->text('subscription_key_enc')->nullable();      // MTN's subscription key, encrypted the same way
            // The last four characters of the client secret, kept for display
            // so a screen can say "…a1b2" without decrypting anything.
            $table->char('secret_hint', 4);
            // The public base address of this server (https://…). The callback
            // URL is this base plus the token path; only the digest of the token
            // is kept.
            $table->string('callback_base_url', 255);
            $table->char('callback_token_hash', 64);               // SHA-256 hex of the callback token
            $table->char('callback_token_hint', 4);
            $table->boolean('is_active')->default(true);
            // Set only when the provider accepted these credentials on a live
            // check. Cleared whenever the environment, the address or the secret
            // changes, because the check no longer describes what is configured.
            $table->dateTime('last_verified_at')->nullable();
            $common($table);

            $table->unique(['callback_token_hash'], 'uq_hms_momo_callback');
            $table->index(['branch_id', 'provider', 'is_active'], 'idx_hms_momo_prov_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_momo_prov_rev');
        });

        /**
         * One row per collection request.
         *
         * `status` moves pending → sent → successful (credited to the bill) →
         * reconciled, and sideways to failed, cancelled or timed_out. A row is
         * never deleted; a request that should not have been made is voided.
         *
         * `successful` WITHOUT a payment_id is the case an accountant chases:
         * the provider confirmed the money, and the bill could not take it
         * (it was voided, or no longer owes that much). It is listed, not
         * silently dropped.
         */
        $schema->create('hms_momo_transactions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('our_reference', 36);                     // generated by us, before dialling out; sent to the provider
            $table->char('client_key', 36);                        // the screen's key for this attempt — a double tap repeats it
            $table->char('provider_id', 36);
            $table->string('provider', 8);                         // denormalised from hms_momo_providers for reports
            $table->string('direction', 16)->default('collection'); // collection | disbursement (only collection is taken in v1)
            $table->string('external_reference', 64)->nullable();  // the provider's own id for this request, when it gives one
            $table->string('payer_phone', 16);                     // normalised to 256XXXXXXXXX
            $table->unsignedBigInteger('amount');                  // WHOLE SHILLINGS
            $table->char('currency', 3)->default('UGX');
            $table->char('bill_id', 36);
            $table->char('visit_id', 36)->nullable();              // from the bill; null for a counter sale
            $table->char('shift_id', 36)->nullable();              // the till the request was taken at
            $table->string('status', 16);                          // pending | sent | successful | failed | cancelled | timed_out | reconciled
            $table->string('status_message', 255)->nullable();
            // The receipt row this confirmation credited. Set only when the bill
            // actually took the money.
            $table->char('payment_id', 36)->nullable();
            $table->char('initiated_by', 36)->nullable();
            $table->dateTime('initiated_at');
            $table->dateTime('settled_at')->nullable();            // when the provider confirmed it
            // The raw body of the provider's callback, kept as the record of
            // what the provider said. Never trusted on its own.
            $table->longText('callback_payload')->nullable();
            $table->char('reconciled_by', 36)->nullable();
            $table->dateTime('reconciled_at')->nullable();
            $common($table);

            $table->unique(['our_reference'], 'uq_hms_momo_ref');
            $table->unique(['client_key'], 'uq_hms_momo_client_key');
            // The live-request check for a bill: "is one already waiting?".
            $table->index(['bill_id', 'status'], 'idx_hms_momo_bill');
            // The collections list and the unmatched list.
            $table->index(['branch_id', 'status', 'initiated_at'], 'idx_hms_momo_status_when');
            $table->index(['branch_id', 'provider', 'initiated_at'], 'idx_hms_momo_provider_when');
            $table->index(['external_reference'], 'idx_hms_momo_external');
            $table->index(['branch_id', 'rev'], 'idx_hms_momo_tx_rev');
        });
    }

    public function down($schema): void
    {
        foreach (['hms_momo_transactions', 'hms_momo_providers'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
