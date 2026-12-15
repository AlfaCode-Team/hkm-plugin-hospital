<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The operating theatre: the rooms, the list, the consent, the safety
 * checklist, the instrument and swab count, and the operation note.
 *
 * A case is booked against a room and a visit. The room is double-booked by
 * nobody: a window that clashes with a case still holding the room is refused.
 * The procedure is charged to the visit's bill when the patient goes in, not
 * when the case is booked, so a cancelled list has nothing to take back.
 *
 * Every method returns plain arrays. Nothing here hands out a repository.
 */
interface TheatreServiceContract
{
    // ── Rooms ────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $filters  is_active, theatre_type, page, per_page @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function theatres(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showTheatre(HospitalContext $context, string $theatreId): array;

    /** @param array<string, mixed> $input  code, name, theatre_type, notes @return array<string, mixed> */
    public function createTheatre(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  name, theatre_type, notes @return array<string, mixed> */
    public function updateTheatre(HospitalContext $context, string $theatreId, array $input): array;

    /** Switch a room off. Refused while cases still hold it. @return array<string, mixed> */
    public function setTheatreActive(HospitalContext $context, string $theatreId, bool $active): array;

    // ── The list ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $filters  from, to, theatre_id, status, surgeon_id, priority, page, per_page @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function cases(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> the case, with its unreconciled counts */
    public function showCase(HospitalContext $context, string $caseId): array;

    /**
     * Book a case: a visit, a room, a window, and either a procedure order or
     * a catalogue procedure.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function book(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  surgeon_id, anaesthetist_id, scrub_nurse_id, anaesthesia_type, priority, laterality (booked only), notes, blood_request_id @return array<string, mixed> */
    public function updateCase(HospitalContext $context, string $caseId, array $input): array;

    /** @param array<string, mixed> $input  scheduled_start, minutes|ends_at, theatre_id @return array<string, mixed> */
    public function reschedule(HospitalContext $context, string $caseId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function postpone(HospitalContext $context, string $caseId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function cancelCase(HospitalContext $context, string $caseId, array $input): array;

    /**
     * Move a case along the list: into theatre (needs consent; raises the
     * procedure charge), into recovery, or completed.
     *
     * @param array<string, mixed> $input  status
     * @return array<string, mixed>
     */
    public function advance(HospitalContext $context, string $caseId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidCase(HospitalContext $context, string $caseId, array $input): array;

    // ── Consent ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function consents(HospitalContext $context, string $caseId): array;

    /** @param array<string, mixed> $input  consent_by, consenter_name, relationship, procedure_explained, risks_explained, witnessed_by, consented_at @return array<string, mixed> */
    public function recordConsent(HospitalContext $context, string $caseId, array $input): array;

    /** @return array<string, mixed> */
    public function showConsent(HospitalContext $context, string $consentId): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateConsent(HospitalContext $context, string $consentId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidConsent(HospitalContext $context, string $consentId, array $input): array;

    // ── Safety checklist ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function checklists(HospitalContext $context, string $caseId): array;

    /** @param array<string, mixed> $input  phase, item_code, answer, notes @return array<string, mixed> */
    public function recordChecklistItem(HospitalContext $context, string $caseId, array $input): array;

    /** @return array<string, mixed> */
    public function showChecklistItem(HospitalContext $context, string $itemId): array;

    /** @param array<string, mixed> $input  answer, notes @return array<string, mixed> */
    public function updateChecklistItem(HospitalContext $context, string $itemId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidChecklistItem(HospitalContext $context, string $itemId, array $input): array;

    // ── Counts ───────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function counts(HospitalContext $context, string $caseId): array;

    /** The counts on a case that do NOT reconcile. @return list<array<string, mixed>> */
    public function unreconciledCounts(HospitalContext $context, string $caseId): array;

    /** @param array<string, mixed> $input  item, count_before, count_after, notes @return array<string, mixed> */
    public function recordCount(HospitalContext $context, string $caseId, array $input): array;

    /** @return array<string, mixed> */
    public function showCount(HospitalContext $context, string $countId): array;

    /** @param array<string, mixed> $input  count_before, count_after, notes @return array<string, mixed> */
    public function updateCount(HospitalContext $context, string $countId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidCount(HospitalContext $context, string $countId, array $input): array;

    // ── Operation note ───────────────────────────────────────────────────────

    /** @return array<string, mixed>|null the live note for a case, with its amendment trail */
    public function operationNoteOf(HospitalContext $context, string $caseId): ?array;

    /**
     * Write the operation note. Only once the patient has been in theatre.
     *
     * @param array<string, mixed> $input  findings, procedure_performed, implants, specimens, blood_loss_ml, complications, post_op_instructions
     * @return array<string, mixed>
     */
    public function recordOperationNote(HospitalContext $context, string $caseId, array $input): array;

    /** @param array<string, mixed> $filters  from, to, differs_only, page, per_page @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function operationNotes(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showOperationNote(HospitalContext $context, string $noteId): array;

    /** Amend a written note. Every changed field keeps its old wording. @param array<string, mixed> $input  reason and the fields to change @return array<string, mixed> */
    public function amendOperationNote(HospitalContext $context, string $noteId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function voidOperationNote(HospitalContext $context, string $noteId, array $input): array;
}
