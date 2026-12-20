<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\API\Contracts\PatientServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\DuplicateMatch;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\ApprovalAction;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * SRS 5.1 — patient registration.
 *
 * The registration desk is the busiest screen in the building and the one with
 * the least time per person, so two things here are shaped by that rather than
 * by tidiness: the duplicate check WARNS and never blocks (FR-1.3), and a
 * walk-in needs only a name (4.3: "name, phone, age, sex are enough").
 *
 * Everything else about a patient can be filled in later, and a desk that
 * demands a next of kin before it will print a number is a desk that gets
 * "Unknown" typed into every field.
 */
final readonly class PatientService implements PatientServiceContract
{
    public function __construct(
        private PatientRepository $patients,
        private VisitRepository $visits,
        private OrderRepository $orders,
        private BillingRepository $billing,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
        /**
         * Opening a private record and merging two of them each need somebody
         * else's signature. NULLABLE for the reason every other optional
         * collaborator here is: registration must keep working on a
         * deployment whose approvals tables are not migrated. Absent, both
         * operations refuse — which is the safe direction.
         */
        private ?ApprovalServiceContract $approvals = null,
    ) {
    }

    public function search(HospitalContext $context, array $filters): array
    {
        $context->assertCan('patients', AccessLevel::View);

        $paging = Input::paging($filters);
        $result = $this->patients->search(
            $context->branchFilterFor('patients'),
            (string) ($filters['q'] ?? ''),
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function find(HospitalContext $context, string $id): array
    {
        $context->assertCan('patients', AccessLevel::View);

        return $this->require($context, $id);
    }

    public function possibleDuplicates(HospitalContext $context, array $input): array
    {
        $context->assertCan('patients', AccessLevel::View);

        $name  = trim((string) ($input['full_name'] ?? ''));
        $phone = trim((string) ($input['phone'] ?? ''));

        if ($name === '' && $phone === '') {
            return [];
        }

        return DuplicateMatch::among(
            ['full_name' => $name, 'phone' => $phone],
            $this->patients->similarTo($context->branchFilterFor('patients'), $name, $phone),
        );
    }

    /**
     * THE SAME SEARCH, AS ROWS SOMEBODY CAN LOOK AT.
     *
     * {@see possibleDuplicates()} answers `{score, patient}` per hit, which is
     * the right shape for the DESK: the registration form reads the score to
     * decide whether to warn, and `register()` returns the same nested pairs
     * inside its own reply. Both depend on it, so it does not change.
     *
     * A SCREEN cannot render it. A console list draws one row per record from
     * that record's own scalar columns, so a nested `patient` is dropped and a
     * screen built on it would print a column of bare scores with no names
     * beside them. That is why `/patients/duplicates` had no row in the
     * sidebar: the endpoint existed and there was nothing worth showing.
     *
     * So this flattens the pair — the patient's own columns, plus the two
     * things only the comparison knows:
     *
     *   match_score  how close it is, 0 to 1
     *   matched_on   WHICH of the two things matched, in words. A desk
     *                deciding whether these are one person needs to know
     *                whether it is the phone that matched or the name, and
     *                the score alone cannot say: 0.75 is "same phone, same
     *                surname" and so is nothing else.
     *
     * @param  array<string, mixed> $filters  full_name, phone
     * @return list<array<string, mixed>>
     */
    public function duplicateSearch(HospitalContext $context, array $filters): array
    {
        $name  = trim((string) ($filters['full_name'] ?? ''));
        $phone = trim((string) ($filters['phone'] ?? ''));

        $out = [];

        foreach ($this->possibleDuplicates($context, $filters) as $hit) {
            $patient = (array) ($hit['patient'] ?? []);

            if ($patient === []) {
                continue;
            }

            $score = (float) ($hit['score'] ?? 0.0);

            // Recomputed from the KEYS rather than inferred from the score,
            // because a score is a total and cannot be taken apart again.
            $samePhone = $phone !== ''
                && DuplicateMatch::phoneKey($phone) !== ''
                && DuplicateMatch::phoneKey((string) ($patient['phone'] ?? '')) === DuplicateMatch::phoneKey($phone);

            $sameName = $name !== ''
                && DuplicateMatch::nameKey((string) ($patient['full_name'] ?? '')) === DuplicateMatch::nameKey($name);

            $out[] = $patient + [
                'match_score' => round($score, 2),
                'matched_on'  => match (true) {
                    $samePhone && $sameName => 'Name and phone',
                    $samePhone              => 'Phone',
                    $sameName               => 'Name',
                    default                 => 'Similar name',
                },
            ];
        }

        return $out;
    }

    public function register(HospitalContext $context, array $input): array
    {
        // CREATE, not All. Registering somebody is the "Add" of the matrix —
        // it brings a record into being and takes nothing away, so it sits at
        // the level the matrix names for creating. Merging, privacy and
        // removing an allergy warning stay at All, below.
        $context->assertCan('patients', AccessLevel::Create);

        if ($context->branchId === null) {
            // 6.3 cannot mint a number without a branch, and 2.3 says every
            // record carries one. Refused here, with the cause named, rather
            // than written as a patient nobody can find later.
            throw new ServiceException(
                'This account is not attached to a branch, so a patient number cannot be issued.',
                layer: 'service.hospital.patients',
            );
        }

        $columns = $this->columnsFrom($input, required: true);
        $matches = $this->possibleDuplicates($context, $input);

        $patient = $this->work->write($context, 'Registering a patient', function ($stamp) use ($context, $columns): array {
            $id     = Uuid::v4()->value;
            $number = $this->sequences->nextNumber(
                (string) $context->branchId,
                $context->branchCode,
                'patient',
                $stamp->at,
            );

            $this->patients->insert(['id' => $id, 'patient_no' => $number] + $columns, $stamp);

            return ['id' => $id, 'patient_no' => $number];
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'patient.registered',
            'patient', $patient['id'], ['patient_no' => $patient['patient_no']],
            $context->ip, $this->work->stampedNow(),
        );

        return [
            'patient'            => $this->require($context, $patient['id']),
            // Returned AFTER the write, not instead of it: FR-1.3 says warn.
            // The desk sees "this may be the same person as RS-000081" and can
            // merge it later; nobody is turned away.
            'possibleDuplicates' => $matches,
        ];
    }

    public function update(HospitalContext $context, string $id, array $changes): array
    {
        // CREATE, which the matrix spells "create/edit". Correcting a phone
        // number or a spelling is the other half of the desk's job, and every
        // change is stamped with who made it and kept in the record's history,
        // so nothing here is an undo.
        $context->assertCan('patients', AccessLevel::Create);

        $before  = $this->require($context, $id);
        $columns = $this->columnsFrom($changes, required: false);

        if ($columns === []) {
            return $before;
        }

        $this->work->write($context, 'Updating a patient', function ($stamp) use ($id, $columns): void {
            $this->patients->update($id, $columns, $stamp);
        });

        // FR-1.6: "with an audit trail". The BEFORE values are recorded, not
        // just the after: knowing a phone number changed is of no use without
        // knowing what it changed from.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'patient.updated',
            'patient', $id,
            ['changed' => array_keys($columns), 'before' => array_intersect_key($before, $columns)],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->require($context, $id);
    }

    public function history(HospitalContext $context, string $id): array
    {
        $context->assertCan('patients', AccessLevel::View);

        $patient = $this->require($context, $id);
        $branch  = $context->branchFilterFor('patients');
        $visits  = $this->visits->historyFor($id, $branch);

        $detailed = [];

        foreach ($visits as $visit) {
            $visitId = (string) $visit['id'];

            $detailed[] = $visit + [
                'vitals'        => $this->visits->vitalsFor($visitId),
                'consultations' => $this->visits->consultationsFor($visitId),
                'labOrders'     => $this->orders->labOrdersFor($visitId),
                'procedures'    => $this->orders->procedureOrdersFor($visitId),
                'prescriptions' => $this->orders->prescriptionsFor($visitId),
                'bill'          => $this->billing->findForVisit($visitId, $branch),
            ];
        }

        // FR-1.4's "and debts" — every unpaid bill this patient has, across
        // visits, which is what the cashier actually asks about at the counter.
        $bills = $this->billing->search($branch, ['patient_id' => $id], 100, 0);
        $debts = array_values(array_filter(
            $bills['data'],
            static fn(array $bill): bool => (int) $bill['balance'] > 0 && $bill['status'] !== 'voided',
        ));

        return [
            'patient' => $patient,
            'visits'  => $detailed,
            'debts'   => $debts,
            'owed'    => array_sum(array_map(static fn(array $b): int => (int) $b['balance'], $debts)),
        ];
    }

    /** @return array<string, mixed> */
    private function require(HospitalContext $context, string $id): array
    {
        $patient = $this->patients->find($id, $context->branchFilterFor('patients'));

        if ($patient === null) {
            throw new ServiceException(
                'That patient was not found.',
                layer:   'service.hospital.patients',
                context: ['id' => $id],
                code:    404,
            );
        }

        return $patient;
    }

    /**
     * The writable columns, from a request.
     *
     * On a REGISTRATION only the name is required (4.3's walk-in: "name,
     * phone, age, sex are enough" — and in practice the name is what the desk
     * has). On an UPDATE nothing is required and only the keys actually present
     * are returned, so a client sending one field does not blank the rest.
     *
     * ── THIS LIST IS AN ALLOWLIST, AND A SILENT ONE ───────────────────────
     * A key that is not named here is not refused — it is DROPPED, and the
     * write answers 201. So a column added to `hms_patients` by a migration
     * and not added here is a field the form collects, the operator watches
     * being typed, and the database never receives. That happened: the whole
     * second half of the old system's client form (occupation, marital status,
     * blood group, patient category, next-of-kin relation, card number, SMS
     * consent) was added to the table by
     * `2026_12_01_000007_create_hms_clinical_extras` and never added here.
     *
     * Refusing an unknown key instead would be worse, not better: the branch
     * node and the sync endpoint post whole rows, and a cloud running one
     * migration ahead of a branch would start rejecting that branch's patients
     * outright rather than storing what it understands. Hence the allowlist —
     * and hence this note, which is the only thing standing between the next
     * migration and the same bug.
     *
     * ── FOUR COLUMNS ARE DELIBERATELY NOT HERE ────────────────────────────
     *   photo_path, fingerprint_template  a path into the StoragePort and a
     *       reader's template. Both are written by whatever ACCEPTS the upload,
     *       never from request input: a client that may set `photo_path` may
     *       point a patient's photograph at any file the storage adapter can
     *       read. There is no upload endpoint yet, so these stay unwritable.
     *   is_private, merged_into_id       each has its own endpoint
     *       (`POST /patients/{id}/private`, `.../merge`) because each records a
     *       REASON into the audit trail. Reachable through this list they would
     *       be settable as a side effect of an ordinary edit, unaudited.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function columnsFrom(array $input, bool $required): array
    {
        $columns = [];

        if ($required || \array_key_exists('full_name', $input)) {
            $columns['full_name'] = Input::string($input, 'full_name', 200);
        }

        // Every nullable text column of `hms_patients` a person fills in, with
        // the column's OWN width as the ceiling. Keeping the list here in the
        // table's order is what makes a missing entry visible: a column added
        // by a migration and not added here is accepted, dropped, and answered
        // with a 201 — see the note above `columnsFrom()`.
        foreach ([
            'sex'                  => 12,
            'phone'                => 40,
            'address'              => 255,
            'next_of_kin_name'     => 160,
            'next_of_kin_relation' => 64,
            'next_of_kin_phone'    => 40,
            'national_id'          => 48,
            'occupation'           => 120,
            'marital_status'       => 24,
            'blood_group'          => 8,
            'patient_category'     => 32,
            'card_no'              => 64,
            'notes'                => 2000,
        ] as $field => $max) {
            if (\array_key_exists($field, $input)) {
                $columns[$field] = Input::optionalString($input, $field, $max);
            }
        }

        // Only when the key is PRESENT. `Input::bool()` defaults a missing key
        // to false, so reading it unconditionally would turn every update that
        // does not mention consent into a withdrawal of it.
        if (\array_key_exists('sms_opt_in', $input)) {
            $columns['sms_opt_in'] = Input::bool($input, 'sms_opt_in') ? 1 : 0;
        }

        if (\array_key_exists('dob', $input) && trim((string) $input['dob']) !== '') {
            $columns['dob'] = Input::date($input, 'dob');
        }

        if (\array_key_exists('age_years', $input) && trim((string) $input['age_years']) !== '') {
            $columns['age_years'] = Input::int($input, 'age_years', min: 0, max: 130);
        }

        // FR-1.1 accepts a date of birth OR an age. Both are kept when both are
        // given: a date is exact and ages by itself, an age is what the patient
        // actually said. Deriving one from the other and storing only that
        // loses which of the two the hospital was told.
        if ($required
            && ($columns['dob'] ?? null) === null
            && ($columns['age_years'] ?? null) === null
            && ($input['require_age'] ?? false) === true) {
            throw Input::refuse('dob', 'Give a date of birth or an age.');
        }

        return $columns;
    }

    public function setPrivate(HospitalContext $context, string $id, array $input): array
    {
        // ALL, not Create. Marking somebody private takes their record out of
        // every colleague's search, and unmarking puts it back — both are
        // decisions about who may see a person, not about their care.
        $context->assertCan('patients', AccessLevel::All);

        $patient = $this->require($context, $id);
        $private = Input::bool($input, 'private', true);
        $reason  = Input::reason($input);

        $this->work->write($context, 'Changing a record\'s privacy', function ($stamp) use ($id, $private): void {
            $this->patients->update($id, ['is_private' => $private ? 1 : 0], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username,
            $private ? 'patient.made_private' : 'patient.made_public',
            'patient', $id,
            ['patient_no' => (string) $patient['patient_no'], 'reason' => $reason],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->find($context, $id);
    }

    public function privatePatients(HospitalContext $context, array $filters): array
    {
        $context->assertCan('patients', AccessLevel::View);

        if ($this->approvals === null) {
            throw new \DomainException(
                'Opening the private list needs an approval, and the approvals desk is not available.',
            );
        }

        // CONSUMED, not merely checked. Opening the list is an event somebody
        // can be asked about afterwards, and a one-time token is what makes
        // "who looked at the staff records last Tuesday" answerable.
        $this->approvals->consume($context, ApprovalAction::ViewPrivatePatient, null);

        $paging = Input::paging($filters);
        $page   = $this->patients->privateOnly(
            $context->branchFilterFor('patients'),
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function merge(HospitalContext $context, string $keepId, array $input): array
    {
        $context->assertCan('patients', AccessLevel::All);

        $mergeId = Input::uuid($input, 'merge_id');

        if ($mergeId === $keepId) {
            throw Input::refuse('merge_id', 'A record cannot be merged into itself.');
        }

        $keep = $this->require($context, $keepId);

        // Looked up so it is still visible AFTER a merge, which is the only
        // way a second attempt can be told what happened the first time —
        // see PatientRepository::findEvenIfMerged().
        $merged = $this->patients->findEvenIfMerged($mergeId, $context->branchFilterFor('patients'));

        if ($merged === null) {
            throw Input::refuse('merge_id', 'That patient was not found.');
        }

        if (($merged['merged_into_id'] ?? null) !== null) {
            throw Input::refuse('merge_id', sprintf(
                'That record was already merged into %s.',
                (string) ($this->patients->findEvenIfMerged(
                    (string) $merged['merged_into_id'],
                    $context->branchFilterFor('patients'),
                )['patient_no'] ?? 'another record'),
            ));
        }

        $reason = Input::reason($input);

        if ($this->approvals === null) {
            throw new \DomainException(
                'Merging records needs an approval, and the approvals desk is not available.',
            );
        }

        // The owner's, and never their own request — see ApprovalAction. A
        // merge loses a history, which is the kind of irreversible that
        // matters.
        $approval = $this->approvals->consume($context, ApprovalAction::MergePatients, $mergeId);

        $moved = $this->work->write($context, 'Merging two records', function ($stamp) use (
            $keepId, $mergeId, $reason
        ): array {
            $moved = $this->patients->repointPatient($mergeId, $keepId, $stamp);

            // VOIDED, not deleted (6.1), and it keeps a pointer to where its
            // history went — so a receipt printed last year under the old
            // number still leads somewhere.
            $this->patients->update($mergeId, [
                'merged_into_id' => $keepId,
                'is_voided'      => 1,
                'void_reason'    => 'Merged into ' . (string) $keepId . ': ' . $reason,
                'voided_by'      => $stamp->userId,
                'voided_at'      => $stamp->at,
            ], $stamp);

            return $moved;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'patient.merged',
            'patient', $keepId,
            [
                'merged_patient_no' => (string) $merged['patient_no'],
                'kept_patient_no'   => (string) $keep['patient_no'],
                'rows_moved'        => array_sum($moved),
                'reason'            => $reason,
                'approval_no'       => (string) ($approval['request_no'] ?? ''),
                'approved_by'       => (string) ($approval['decided_by_name'] ?? ''),
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->find($context, $keepId) + ['merged' => $moved];
    }
}
