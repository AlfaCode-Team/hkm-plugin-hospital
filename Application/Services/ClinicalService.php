<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\AllergyCheck;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\ClinicalRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * Allergies, the national screenings, and referrals.
 *
 * The allergy half of this is the only part of the whole module whose failure
 * mode is a dead patient rather than a wrong number, which is why the matching
 * rule lives in a pure, separately tested class and this one only fetches and
 * records.
 */
final readonly class ClinicalService implements ClinicalServiceContract
{
    public function __construct(
        private ClinicalRepository $clinical,
        private PatientRepository $patients,
        private VisitRepository $visits,
        private CatalogRepository $catalog,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Allergies ────────────────────────────────────────────────────────────

    public function allergiesOf(HospitalContext $context, string $patientId): array
    {
        $context->assertCan('patients', AccessLevel::View);

        return $this->clinical->allergiesOf($patientId);
    }

    public function recordAllergy(HospitalContext $context, string $patientId, array $input): array
    {
        // Recorded at the level a NURSE has on vitals, not the level an admin
        // has on patients: the person who finds out about an allergy is
        // whoever the patient tells, and a form they cannot submit is an
        // allergy that goes unrecorded.
        $context->assertCan('vitals', AccessLevel::Create);

        $branch = $context->branchFilterFor('patients');

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $medicineId = Input::optionalUuid($input, 'medicine_id');
        $substance  = Input::optionalString($input, 'substance', 160);

        // One or the other. An allergy with neither names nothing and can
        // match nothing, so it would sit on the record looking like a warning
        // while warning about nothing at all.
        if ($medicineId !== null && $substance === null) {
            $medicine  = $this->catalog->find(CatalogKind::Medicine, $medicineId, $branch);
            $substance = $medicine === null ? null : (string) $medicine['name'];
        }

        if ($substance === null || trim($substance) === '') {
            throw Input::refuse('substance', 'Name the drug or the substance they react to.');
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'            => $id,
            'patient_id'    => $patientId,
            'allergy_type'  => Input::oneOf($input, 'allergy_type',
                ['drug', 'composition', 'food', 'environmental', 'other'], default: 'drug'),
            'medicine_id'   => $medicineId,
            'substance'     => $substance,
            // Stored, so the check is an indexed read rather than a scan with
            // a function applied to every row.
            'substance_key' => AllergyCheck::key($substance),
            'reaction'      => Input::optionalString($input, 'reaction', 255),
            'severity'      => Input::oneOf($input, 'severity',
                ['mild', 'moderate', 'severe', 'anaphylaxis'], default: 'moderate'),
            'noted_at'      => $this->work->stampedNow(),
            'noted_by'      => $context->userId === '' ? null : $context->userId,
            'notes'         => Input::optionalString($input, 'notes', 2000),
        ];

        $this->work->write($context, 'Recording an allergy', function (WriteStamp $stamp) use ($columns): void {
            $this->clinical->insertAllergy(['noted_at' => $stamp->at] + $columns, $stamp);
        });

        $this->log($context, 'allergy.recorded', 'patient', $patientId, [
            'substance' => $substance, 'severity' => $columns['severity'],
        ]);

        return $this->clinical->allergy($id, $branch) ?? [];
    }

    public function removeAllergy(HospitalContext $context, string $allergyId, array $input): void
    {
        // ALL, not Create. Taking an allergy off a record removes a warning
        // that may be the only thing standing between a patient and a drug
        // that harmed them.
        $context->assertCan('patients', AccessLevel::All);

        $branch  = $context->branchFilterFor('patients');
        $allergy = $this->clinical->allergy($allergyId, $branch);

        if ($allergy === null) {
            throw Input::refuse('allergy_id', 'That allergy was not found.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Removing an allergy', function (WriteStamp $stamp) use ($allergyId, $reason): void {
            $this->clinical->voidAllergy($allergyId, $reason, $stamp);
        });

        $this->log($context, 'allergy.removed', 'patient', (string) $allergy['patient_id'], [
            'substance' => (string) $allergy['substance'], 'reason' => $reason,
        ]);
    }

    public function allergyWarningsFor(HospitalContext $context, string $patientId, array $medicineIds): array
    {
        $ids = array_values(array_filter(array_unique(array_map('strval', $medicineIds))));

        if ($ids === []) {
            return [];
        }

        $allergies = $this->clinical->allergiesOf($patientId);

        // Nothing recorded, nothing to say — and no catalogue read either.
        // This runs on every prescription in the hospital.
        if ($allergies === []) {
            return [];
        }

        $medicines = $this->catalog->findMany(CatalogKind::Medicine, $ids, $context->branchFilterFor('patients'));
        $warnings  = [];

        foreach ($ids as $medicineId) {
            $medicine = $medicines[$medicineId] ?? null;

            if ($medicine === null) {
                continue;
            }

            $hits = AllergyCheck::against($allergies, $medicine);

            if ($hits === []) {
                continue;
            }

            $warnings[$medicineId] = [
                'warning'  => (string) AllergyCheck::warning($hits, (string) $medicine['name']),
                'critical' => AllergyCheck::isCritical($hits),
                'hits'     => $hits,
            ];
        }

        return $warnings;
    }

    // ── Screenings ───────────────────────────────────────────────────────────

    public function screeningsFor(HospitalContext $context, string $visitId): array
    {
        $context->assertCan('vitals', AccessLevel::View);

        return $this->clinical->screeningsFor($visitId);
    }

    public function recordScreening(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('vitals', AccessLevel::Create);

        $visit = $this->visits->find($visitId, $context->branchFilterFor('vitals'));

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'             => $id,
            'visit_id'       => $visitId,
            'patient_id'     => (string) $visit['patient_id'],
            'screening_type' => Input::oneOf($input, 'screening_type',
                ['tb', 'nutrition', 'hiv', 'anc', 'other'], default: 'tb'),
            'answers'        => $this->encodeAnswers($input['answers'] ?? null),
            'outcome'        => Input::oneOf($input, 'outcome',
                ['negative', 'presumptive', 'positive', 'referred', 'not_done'], default: 'negative'),
            'notes'          => Input::optionalString($input, 'notes', 2000),
            'screened_by'    => $context->userId === '' ? null : $context->userId,
        ];

        $this->work->write($context, 'Recording a screening', function (WriteStamp $stamp) use ($columns): void {
            $this->clinical->insertScreening($columns + ['screened_at' => $stamp->at], $stamp);
        });

        $this->log($context, 'screening.recorded', 'visit', $visitId, [
            'type' => $columns['screening_type'], 'outcome' => $columns['outcome'],
        ]);

        return $this->clinical->screeningsFor($visitId)[0] ?? [];
    }

    public function screeningSummary(HospitalContext $context, array $filters): array
    {
        $context->assertCan('reports', AccessLevel::View);

        $type = Input::oneOf($filters, 'screening_type', ['tb', 'nutrition', 'hiv', 'anc', 'other'], default: 'tb');
        $from = Input::date($filters, 'from', required: false) ?? $this->work->now()->modify('-1 month')->format('Y-m-d');
        $to   = Input::date($filters, 'to', required: false) ?? $this->work->today();

        $rows = $this->clinical->screeningSummary(
            $context->branchFilterFor('reports'),
            $type,
            $from . ' 00:00:00',
            (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'),
        );

        return [
            'screeningType' => $type,
            'from'          => $from,
            'to'            => $to,
            'outcomes'      => $rows,
            'total'         => array_sum(array_column($rows, 'count')),
        ];
    }

    // ── Referrals ────────────────────────────────────────────────────────────

    public function referrals(HospitalContext $context, array $filters): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $paging = Input::paging($filters);
        $where  = [
            'direction'  => Input::optionalString($filters, 'direction', 8),
            'status'     => Input::optionalString($filters, 'status', 16),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
            'visit_id'   => Input::optionalUuid($filters, 'visit_id'),
        ];

        $from = Input::date($filters, 'from', required: false);
        $to   = Input::date($filters, 'to', required: false);

        if ($from !== null) {
            $where['from'] = $from . ' 00:00:00';
        }

        if ($to !== null) {
            $where['to'] = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
        }

        $page = $this->clinical->referrals(
            $context->branchFilterFor('visits'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showReferral(HospitalContext $context, string $referralId): array
    {
        $context->assertCan('visits', AccessLevel::View);

        return $this->requireReferral($context, $referralId);
    }

    public function refer(HospitalContext $context, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::Create);

        $branch    = $context->branchFilterFor('visits');
        $patientId = Input::uuid($input, 'patient_id');

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $direction = Input::oneOf($input, 'direction', ['out', 'in'], default: 'out');
        $id        = Uuid::v4()->value;

        $this->work->write($context, 'Recording a referral', function (WriteStamp $stamp) use (
            $context, $id, $patientId, $direction, $input
        ): void {
            $this->clinical->insertReferral([
                'id'               => $id,
                'referral_no'      => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'referral', $stamp->at,
                ),
                'direction'        => $direction,
                'patient_id'       => $patientId,
                'visit_id'         => Input::optionalUuid($input, 'visit_id'),
                'facility_name'    => Input::string($input, 'facility_name', 200),
                'facility_contact' => Input::optionalString($input, 'facility_contact', 160),
                'speciality'       => Input::optionalString($input, 'speciality', 120),
                'referred_by'      => $direction === 'out' && $context->userId !== '' ? $context->userId : null,
                // For an INBOUND referral this is the other facility's doctor,
                // who has no account here — so it is free text, not an id.
                'referred_by_name' => $direction === 'out'
                    ? $context->fullName
                    : Input::optionalString($input, 'referred_by_name', 160),
                'referred_at'      => $stamp->at,
                'reason'           => Input::reason($input, 'reason'),
                'urgency'          => Input::oneOf($input, 'urgency',
                    ['routine', 'urgent', 'emergency'], default: 'routine'),
                'clinical_summary' => Input::optionalString($input, 'clinical_summary', 4000),
                'status'           => 'pending',
                'outcome'          => null,
                'closed_at'        => null,
            ], $stamp);
        });

        $this->log($context, 'referral.recorded', 'patient', $patientId, [
            'direction' => $direction,
            'facility'  => Input::string($input, 'facility_name', 200),
        ]);

        return $this->requireReferral($context, $id);
    }

    public function closeReferral(HospitalContext $context, string $referralId, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::Create);

        $referral = $this->requireReferral($context, $referralId);

        if ((string) $referral['status'] !== 'pending') {
            throw Input::refuse('referral', 'That referral is already closed.');
        }

        $status = Input::oneOf($input, 'status', ['accepted', 'completed', 'declined', 'returned']);

        $this->work->write($context, 'Closing a referral', function (WriteStamp $stamp) use (
            $referralId, $status, $input
        ): void {
            $this->clinical->updateReferral($referralId, [
                'status'    => $status,
                'outcome'   => Input::optionalString($input, 'outcome', 4000),
                'closed_at' => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'referral.closed', 'referral', $referralId, ['status' => $status]);

        return $this->requireReferral($context, $referralId);
    }

    public function referralPartners(HospitalContext $context, array $filters): array
    {
        $context->assertCan('reports', AccessLevel::View);

        $from = Input::date($filters, 'from', required: false)
            ?? $this->work->now()->modify('-1 year')->format('Y-m-d');
        $to   = Input::date($filters, 'to', required: false) ?? $this->work->today();

        return $this->clinical->referralPartners(
            $context->branchFilterFor('reports'),
            $from . ' 00:00:00',
            (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'),
        );
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function encodeAnswers(mixed $answers): ?string
    {
        if ($answers === null || $answers === '' || $answers === []) {
            return null;
        }

        if (\is_string($answers)) {
            return mb_substr($answers, 0, 8000);
        }

        try {
            return mb_substr(json_encode($answers, JSON_THROW_ON_ERROR), 0, 8000);
        } catch (\Throwable) {
            throw Input::refuse('answers', 'Those answers could not be stored. Check the form.');
        }
    }

    /** @return array<string, mixed> */
    private function requireReferral(HospitalContext $context, string $referralId): array
    {
        $referral = $this->clinical->referral($referralId, $context->branchFilterFor('visits'));

        if ($referral === null) {
            throw Input::refuse('referral_id', 'That referral was not found.');
        }

        return $referral;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
