<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Asking somebody else first.
 *
 * SRS 3.2 gives a role a LEVEL — view, create, all — and that answers "may
 * this person do it". It cannot answer the other question a hospital asks all
 * day: "may this person do it ON THEIR OWN?"
 *
 * Reopening a closed visit, writing off a debt, changing a price, merging two
 * patients and reversing a clinical note are each things a branch admin is
 * perfectly entitled to do and should not do unwitnessed. The system this
 * replaces put fifteen of them behind one menu called Authorizations, which is
 * the whole idea in one word.
 *
 * WHY A REQUEST IS NOT A STORED PROCEDURE
 * ---------------------------------------
 * An approval here records INTENT and a DECISION. It does not replay the
 * operation later from a serialised payload, and that is deliberate: a payload
 * approved on Tuesday and applied on Friday is applied against Friday's data,
 * which is not what anybody looked at. So the approved request becomes a
 * one-time TOKEN that the operation consumes while the approver is still
 * standing there — `consumed_at` is what makes it one-time.
 *
 * `hms_access_grants` is the same idea for the other half of that menu:
 * Temporary Access and Access Cash Services. A grant WIDENS somebody's matrix
 * for a few hours — a nurse covering a cashier's lunch — and expires by
 * itself, which is the only way a temporary permission stays temporary.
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

        $schema->create('hms_approval_requests', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('request_no', 32);
            // One of ApprovalAction. Stored as its value so a request survives
            // the enum gaining or losing a case — an old request stays
            // readable even if the action is retired.
            $table->string('action', 48);
            $table->string('entity', 48)->nullable();
            $table->char('entity_id', 36)->nullable();
            // What was being asked for, in words, for the person deciding.
            $table->string('summary', 500);
            $table->text('reason');
            // The numbers that matter to the decision — an amount, an old and
            // new price. Context for the approver, never replayed as input.
            $table->text('details')->nullable();
            $table->char('requested_by', 36)->nullable();
            $table->string('requested_by_name', 160)->nullable();
            $table->dateTime('requested_at');
            // pending | approved | declined | expired | consumed
            $table->string('status', 16)->default('pending');
            $table->char('decided_by', 36)->nullable();
            $table->string('decided_by_name', 160)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            // An approval that is never used must not sit there for ever.
            $table->dateTime('expires_at')->nullable();
            // THE ONE-TIME BIT. Set the moment the operation uses it.
            $table->dateTime('consumed_at')->nullable();
            $table->char('consumed_by', 36)->nullable();
            $common($table);

            $table->unique(['branch_id', 'request_no'], 'uq_hms_approval_no');
            // The approvals desk: what is waiting, oldest first.
            $table->index(['branch_id', 'status', 'requested_at'], 'idx_hms_approval_queue');
            $table->index(['action', 'entity_id'], 'idx_hms_approval_target');
            $table->index(['requested_by'], 'idx_hms_approval_requester');
            $table->index(['branch_id', 'rev'], 'idx_hms_approval_rev');
        });

        $schema->create('hms_access_grants', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            // A module of the SRS 3.2 matrix — 'billing', 'stock', 'pos'.
            $table->string('module', 48);
            // view | create | all. Never 'none': a grant only ever WIDENS.
            // Taking access away is done by changing somebody's roles, where
            // it is permanent and visible, not by a grant that quietly expires
            // and gives it back.
            $table->string('level', 16);
            $table->char('granted_by', 36)->nullable();
            $table->dateTime('granted_at');
            // REQUIRED, not nullable. A temporary permission with no end is a
            // permanent one that nobody remembers granting.
            $table->dateTime('expires_at');
            $table->text('reason');
            $table->dateTime('revoked_at')->nullable();
            $table->char('revoked_by', 36)->nullable();
            $table->string('revoke_reason', 255)->nullable();
            $common($table);

            // The lookup on every authenticated request: this user's live
            // grants. Narrow, because it runs before anything else does.
            $table->index(['user_id', 'expires_at'], 'idx_hms_grant_live');
            $table->index(['branch_id', 'granted_at'], 'idx_hms_grant_branch');
            $table->index(['branch_id', 'rev'], 'idx_hms_grant_rev');
        });
    }

    public function down($schema): void
    {
        foreach (['hms_access_grants', 'hms_approval_requests'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
