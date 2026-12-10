<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Red Sea HMS — branches, people, settings and the machinery every other table
 * depends on: the per-branch number counters, the sync cursor and the audit log.
 *
 * THE SIX COLUMNS EVERY TABLE CARRIES (SRS 6.1)
 * ---------------------------------------------
 *   branch_id   every record carries one "from day one, even though only one
 *               branch exists at launch" (2.3). Retrofitting it later means
 *               guessing which branch a year of history belonged to.
 *   created_at / created_by / updated_at / updated_by
 *   is_voided   "Records are voided, not deleted."
 *   rev         the sync version field. A monotonic per-branch counter; a pull
 *               is "every row with rev greater than the cursor you hold", which
 *               is what makes SYNC-4 (incremental, resumable) one index scan.
 *
 * Every table's cursor index is therefore `(branch_id, rev)` and not `(rev)`.
 * On a branch server the two are the same shape — one branch owns every row —
 * but the CLOUD holds every branch at once, and each branch counts its own
 * revisions from 1. Indexed on `rev` alone, serving one branch a page means
 * walking every other branch's revisions in the same range and discarding
 * them. Branch first makes it the range scan the column exists for.
 *
 * WHY CHAR(36) KEYS
 * -----------------
 * 6.1: "Primary key is a UUID generated on the client or server, never an
 * auto-increment number, so offline branches never collide." A branch that has
 * been off the internet for three days cannot ask anyone for the next number.
 *
 * WHY NO FOREIGN KEYS
 * -------------------
 * Rows arrive from a sync push in whatever order the batches resolved, so a
 * visit can land before the patient it points at — a constraint would reject it
 * and SYNC-4's "resume after a dropped connection" would deadlock on the retry.
 * The relationships are enforced in the services, where a missing parent can be
 * reported to a person instead of killing a batch.
 *
 * MONEY IS AN INTEGER OF UGX (6.1). No decimals anywhere, ever.
 */
return new class implements MigrationInterface {

    public function up($schema): void
    {
        /** The shared tail of every table. Written once here, repeated by hand
         *  in the other migrations because a migration file must stand alone. */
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

        $schema->create('hms_branches', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // The prefix on every printed number at this branch (6.3). Short,
            // upper-case, unique — RS, KB. Changing it would make yesterday's
            // receipts and today's unsortable, so it is set once at install.
            $table->string('code', 8);
            $table->string('name', 160);
            $table->string('address', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->boolean('is_active')->default(true);
            // SYNC-10: "Each branch server authenticates to the cloud with its
            // own key." The DIGEST, never the key — a copy of this database is
            // not a set of credentials, exactly as for `hms_sessions`. NULL
            // until an administrator issues one.
            $table->char('sync_key_hash', 64)->nullable();
            $common($table);

            $table->unique(['code'], 'uq_hms_branch_code');
            // The key IDENTIFIES the branch, so this lookup is the hot path of
            // every sync request. Unique, because one key naming two branches
            // is the ambiguity the column exists to remove.
            $table->unique(['sync_key_hash'], 'uq_hms_branch_sync_key');
            $table->index(['branch_id', 'rev'], 'idx_hms_branch_rev');
        });

        $schema->create('hms_users', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('username', 64);
            // 2.2: "username and password hashed with bcrypt or Argon2".
            // Never the password, never a reversible form of it.
            $table->string('password_hash', 255);
            $table->string('full_name', 160);
            $table->string('phone', 40)->nullable();
            $table->boolean('is_active')->default(true);

            // 3.4: "Lock after 5 wrong attempts for 10 minutes (admin can
            // unlock)." Counted on the row so the lock survives a server
            // restart — a lockout held in memory is one reboot from useless.
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->boolean('must_change_password')->default(false);
            $common($table);

            $table->unique(['username'], 'uq_hms_user_username');
            $table->index(['branch_id', 'rev'], 'idx_hms_user_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_user_branch');
        });

        // 6.2 `user_role`: "A user may hold several roles."
        $schema->create('hms_user_roles', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            $table->string('role', 24);
            $common($table);

            $table->unique(['user_id', 'role'], 'uq_hms_user_role');
            $table->index(['branch_id', 'rev'], 'idx_hms_user_role_rev');
        });

        /**
         * A logged-in client.
         *
         * Not in the 6.2 table list, and required by 3.4: "Auto-logout after a
         * configurable idle time (default 15 minutes)." An idle timeout needs
         * somewhere to record when the session was last used, and the desktop
         * client (2.1) talks to the branch server over HTTP, so it needs a
         * token to carry.
         *
         * The token is stored as a SHA-256 digest, never the token itself: a
         * stolen database must not be a stolen set of live logins. Comparison
         * is by digest with hash_equals.
         *
         * Sessions do NOT sync. A login on the branch server means nothing on
         * the cloud, and shipping live credentials between sites is a way to
         * lose them. Hence no rev index, and the sync catalogue excludes it.
         */
        $schema->create('hms_sessions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            $table->char('token_hash', 64);
            $table->string('client_name', 120)->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('last_seen_at');
            $table->dateTime('expires_at');
            $table->dateTime('ended_at')->nullable();
            $common($table);

            $table->unique(['token_hash'], 'uq_hms_session_token');
            $table->index(['user_id', 'ended_at'], 'idx_hms_session_user');
        });

        // FR-11.2 + FR-2.4 + FR-4.6 + FR-7.6: hospital name, receipt footer,
        // vitals thresholds, "block result release until paid", negative stock.
        // Values are stored as text and decoded by the reader, because a
        // settings table with a column per setting needs a migration per
        // setting.
        $schema->create('hms_settings', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('setting_key', 120);
            $table->longText('setting_value')->nullable();
            $common($table);

            $table->unique(['branch_id', 'setting_key'], 'uq_hms_setting_key');
            $table->index(['branch_id', 'rev'], 'idx_hms_setting_rev');
        });

        /**
         * The per-branch counters behind every printed number (6.3).
         *
         * One row per branch per kind, holding the last number issued. It is
         * read and incremented under a row lock inside the caller's
         * transaction, which is what makes "Offline numbering must never reuse
         * a number" true with four cashiers on one LAN.
         *
         * This table does NOT sync. Each branch owns its own counters, and a
         * cloud copy overwriting one would hand out a receipt number twice.
         */
        $schema->create('hms_number_sequences', function (Blueprint $table) {
            $table->uuid('id');
            $table->char('branch_id', 36);
            $table->string('kind', 24);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['branch_id', 'kind'], 'uq_hms_sequence');
        });

        /**
         * The revision counter and the sync cursors (SRS 7).
         *
         * `current_rev` is this branch's monotonic write counter: every write
         * stamps the next value, and the cloud pulls "everything above the rev
         * I last saw". `pulled_through` is the other direction.
         *
         * One row per branch. Locked for update when a revision is taken, which
         * also serialises concurrent writers — the same lock that makes the
         * number sequences safe.
         */
        $schema->create('hms_sync_state', function (Blueprint $table) {
            $table->uuid('id');
            $table->char('branch_id', 36);
            $table->unsignedBigInteger('current_rev')->default(0);
            // Two cursors, one per direction. `pushed_through` is the highest
            // own revision the peer has acknowledged; `pulled_through` is the
            // highest PEER revision this node has applied. They count different
            // things and must never share a column — a single cursor would make
            // one direction's progress silently skip the other's backlog.
            $table->unsignedBigInteger('pushed_through')->default(0);
            $table->unsignedBigInteger('pulled_through')->default(0);
            $table->dateTime('last_push_at')->nullable();
            $table->dateTime('last_pull_at')->nullable();
            $table->dateTime('last_success_at')->nullable();
            // SYNC-9: "Sync problems must show in plain words to the Admin
            // (last successful sync, number of records waiting, last error),
            // never silently fail."
            $table->text('last_error')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['branch_id'], 'uq_hms_sync_branch');
        });

        // 3.4: "Audit log of logins, edits, voids, price changes and stock
        // adjustments." Append-only. Nothing in this module ever updates a row
        // here, and nothing ever deletes one.
        $schema->create('hms_audit_log', function (Blueprint $table) {
            $table->uuid('id');
            $table->char('branch_id', 36)->nullable();
            $table->char('user_id', 36)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('action', 64);
            $table->string('entity', 64)->nullable();
            $table->char('entity_id', 36)->nullable();
            $table->longText('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedBigInteger('rev')->default(0);
            $table->dateTime('created_at');

            $table->index(['branch_id', 'rev'], 'idx_hms_audit_rev');
            $table->index(['branch_id', 'created_at'], 'idx_hms_audit_when');
            $table->index(['entity', 'entity_id'], 'idx_hms_audit_entity');
            $table->index(['user_id'], 'idx_hms_audit_user');
        });

        // 5.12: in-app only. "No SMS or email, so there is no running cost."
        $schema->create('hms_notifications', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // Who should see it: a role name, so a message for "the doctor"
            // reaches whichever doctor is on. A user id narrows it to one.
            $table->string('audience_role', 24)->nullable();
            $table->char('audience_user_id', 36)->nullable();
            $table->string('kind', 48);
            $table->string('title', 160);
            $table->string('body', 500)->nullable();
            $table->string('entity', 64)->nullable();
            $table->char('entity_id', 36)->nullable();
            $table->dateTime('read_at')->nullable();
            $table->char('read_by', 36)->nullable();
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_notif_rev');
            $table->index(['branch_id', 'read_at'], 'idx_hms_notif_unread');
            $table->index(['audience_role'], 'idx_hms_notif_role');
        });

        // PRN-4: "Every print is logged. Reprints are labelled DUPLICATE."
        // The count of prior prints for a document IS what decides the label,
        // so this table is not merely a record — it is read on every print.
        $schema->create('hms_print_log', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('document', 32);              // receipt | invoice | lab_result | prescription | shift_summary
            $table->char('document_id', 36);
            $table->string('printer', 120)->nullable();
            $table->boolean('is_duplicate')->default(false);
            $table->char('printed_by', 36)->nullable();
            $table->dateTime('printed_at');
            $common($table);

            $table->index(['document', 'document_id'], 'idx_hms_print_doc');
            $table->index(['branch_id', 'rev'], 'idx_hms_print_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_print_log', 'hms_notifications', 'hms_audit_log', 'hms_sync_state',
            'hms_number_sequences', 'hms_settings', 'hms_sessions',
            'hms_user_roles', 'hms_users', 'hms_branches',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
