<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * An address to reach a member of staff at, and the one-time tokens that let
 * them set their own password without anybody handing them one.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY `hms_users` HAD NO EMAIL
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Because until now nothing sent any. An account was created with a password
 * the administrator typed, `must_change_password` was set, and the password
 * was read down a phone line or across a desk. That still works and is still
 * the right answer for a clinic with no reliable connection — this migration
 * ADDS a second route, it does not close the first.
 *
 * The column is NULLABLE for exactly that reason: a hospital that never sends
 * mail has no reason to collect addresses, and a NOT NULL column would have
 * forced one into every existing row.
 *
 * UNIQUE, because an address is a way IN once a reset can be requested with
 * it. Two accounts sharing one mailbox means whoever holds that mailbox can
 * take either. MySQL, PostgreSQL and SQLite all permit many NULLs under a
 * unique index, so the constraint costs the address-less rows nothing.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * `hms_password_resets` DOES NOT SYNC — AND THAT IS THE POINT
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It is absent from {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue},
 * which is what keeps it in the cloud. A live password-setup token is a
 * credential in flight: copying it to every branch server multiplies the places
 * it can be read out of a database by the number of branches, for a flow that
 * only ever completes against the cloud anyway (the branch node signs in
 * online — it has no local password store to set).
 *
 * It therefore carries the shared column tail (so the ordinary repository base
 * class works) but deliberately NO `(branch_id, rev)` index. That index is what
 * a sync cursor scans, and its absence is how `hms_sessions`,
 * `hms_number_sequences` and `hms_pos_carts` already mark themselves as local.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ONLY THE DIGEST IS STORED
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `token_hash` is the SHA-256 of the token that was emailed, never the token.
 * A stolen database is then not a set of live password-setup links. The column
 * is CHAR(64) because that is the hex width of SHA-256 and a fixed width keeps
 * the unique index small.
 *
 * `used_at` is what makes a token single-use, and it is a timestamp rather than
 * a boolean so the audit question "when was this link redeemed" has an answer.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE ONLY — SAFE FOR `hospital:schema --apply`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every statement is guarded by hasTable/hasColumn, so applying it to the
 * hospitals that already exist adds what is missing and touches nothing else.
 * It drops no column and rewrites no row.
 */
return new class implements MigrationInterface {

    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('hms_users') && !$schema->hasColumn('hms_users', 'email')) {
            $schema->table('hms_users', static function (Blueprint $table): void {
                $table->string('email', 190)->nullable();
                $table->unique(['email'], 'uq_hms_user_email');
            });
        }

        if ($schema->hasTable('hms_password_resets')) {
            return;
        }

        $schema->create('hms_password_resets', static function (Blueprint $table): void {
            $table->uuid('id');
            $table->char('user_id', 36);

            // SHA-256 of the emailed token, hex. Never the token.
            $table->char('token_hash', 64);

            // 'setup' — the account has never had a password its owner chose.
            // 'reset' — it has, and the holder asked to replace it.
            // They differ only in how long they live and what the mail says,
            // but telling them apart is what lets a setup link be generous
            // (an owner may not read mail for a day) without making every
            // forgotten-password link equally long-lived.
            $table->string('purpose', 16)->default('reset');

            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();

            // Who asked. Not used for any decision — a reset must not depend on
            // the requester's address, or somebody behind a different NAT than
            // their morning session could not complete one — but an unexplained
            // burst of requests is a question somebody will want to answer.
            $table->string('requested_ip', 45)->nullable();

            // The shared tail every table in this schema carries.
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

            $table->unique(['token_hash'], 'uq_hms_reset_token');

            // The two reads this table serves: redeem one token, and retire a
            // user's outstanding tokens when a newer one is issued.
            $table->index(['user_id', 'used_at'], 'idx_hms_reset_user');

            // NO (branch_id, rev) index. See the note above — that omission is
            // how a table says it stays where it was written.
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('hms_password_resets')) {
            $schema->dropIfExists('hms_password_resets');
        }

        if ($schema->hasTable('hms_users') && $schema->hasColumn('hms_users', 'email')) {
            $schema->table('hms_users', static function (Blueprint $table): void {
                $table->dropIndex('uq_hms_user_email');
                $table->dropColumn('email');
            });
        }
    }
};
