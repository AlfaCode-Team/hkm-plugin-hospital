<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\BloodBankServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\Services\BatchPicker;
use Plugins\Hospital\Domain\Services\BloodCompatibility;
use Plugins\Hospital\Domain\Services\BloodUnitRules;
use Plugins\Hospital\Domain\Services\DonorEligibility;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\BloodComponent;
use Plugins\Hospital\Domain\ValueObjects\BloodUnitStatus;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\ScreenResult;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BloodBankRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * The blood bank.
 *
 * WHAT IS THE SAME AS THE REST OF THE HOSPITAL
 * --------------------------------------------
 * Every write goes through {@see UnitOfWork}, every clinical act is audited, a
 * charge goes through {@see BillingServiceContract} inside the same write as
 * the act that caused it, and nothing is deleted. The shape follows
 * {@see RadiologyService}.
 *
 * WHAT IS DIFFERENT, AND WHY
 * --------------------------
 * 1. A UNIT IS NOT A STOCK BATCH. A batch is a quantity of one medicine. A bag
 *    of blood has a number, a group, a donor and a history, and goes to one
 *    named patient after a crossmatch against that patient. The expiry rule is
 *    shared with pharmacy ({@see BatchPicker::hasExpired()}); the state is not.
 *
 * 2. A UNIT LEAVES QUARANTINE ONLY ON A COMPLETE, NON-REACTIVE SCREEN. Checked
 *    here, inside the transaction, against the donation's decision — not
 *    against a flag that a screen form could have set on its own.
 *
 * 3. THE PATIENT'S GROUP IS THE BENCH'S. A crossmatch takes the group the
 *    technician grouped from a fresh sample. It is never read from the
 *    patient record, because regrouping the recipient is the safety step.
 *
 * 4. AN INCOMPATIBLE CROSSMATCH BINDS THE PATIENT. It blocks the unit for every
 *    request that patient has, not only the one it was run for.
 *
 * 5. THE CHARGE IS MADE AT ISSUE, NOT AT REQUEST. A request for blood costs
 *    nothing until a bag leaves the fridge, and a request cancelled before then
 *    leaves nothing to take back. A returned bag withdraws its charge through
 *    {@see BillingServiceContract::withdrawCharge()}.
 */
final readonly class BloodBankService implements BloodBankServiceContract
{
    /** A crossmatch sample is good for three days. Matches the usual bench rule. */
    private const string CROSSMATCH_VALIDITY = '+72 hours';

    /** Donors read at once for the eligibility filter. A branch's donor list is in the low thousands. */
    private const int ELIGIBILITY_FETCH_LIMIT = 100_000;

    public function __construct(
        private BloodBankRepository $bloodbank,
        private CatalogRepository $catalog,
        private VisitRepository $visits,
        private BillingServiceContract $billing,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Donors ───────────────────────────────────────────────────────────────

    public function donors(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging      = Input::paging($filters, default: 50);
        $eligibility = Input::oneOf($filters, 'eligibility', ['eligible', 'ineligible', 'all'], 'all');
        $today       = $this->work->today();

        $query = [
            'q'          => trim((string) ($filters['q'] ?? '')),
            'blood_group' => $this->optionalGroup($filters, 'blood_group'),
            'donor_type' => $this->optionalChoice($filters, 'donor_type', self::DONOR_TYPES),
            'state'      => Input::oneOf($filters, 'state', ['active', 'inactive', 'all'], 'active'),
        ];

        if ($eligibility === 'all') {
            $result = $this->bloodbank->listDonors($context->branchFilterFor('bloodbank'), $query, $paging['perPage'], $paging['offset']);

            return [
                'data'    => array_map(fn(array $d): array => $d + ['eligibility' => $this->eligibilityOf($d, $today)], $result['data']),
                'page'    => $paging['page'],
                'perPage' => $paging['perPage'],
                'total'   => $result['total'],
            ];
        }

        // Eligibility is an answer computed from the donor, not a column, so it
        // cannot be filtered in SQL without restating the rule there. The donors
        // are read whole and the answer is filtered and paged here.
        $all      = $this->bloodbank->listDonors($context->branchFilterFor('bloodbank'), $query, self::ELIGIBILITY_FETCH_LIMIT, 0)['data'];
        $annotated = array_map(fn(array $d): array => $d + ['eligibility' => $this->eligibilityOf($d, $today)], $all);
        $wanted   = array_values(array_filter(
            $annotated,
            static fn(array $d): bool => $eligibility === 'eligible' ? $d['eligibility']['eligible'] : !$d['eligibility']['eligible'],
        ));

        return [
            'data'    => \array_slice($wanted, $paging['offset'], $paging['perPage']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => \count($wanted),
        ];
    }

    public function showDonor(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $donor = $this->requireDonor($context, $id);

        return [
            'donor'       => $donor,
            'eligibility' => $this->eligibilityOf($donor, $this->work->today()),
            'donations'   => $this->bloodbank->donationsOfDonor($id, $context->branchFilterFor('bloodbank')),
        ];
    }

    public function registerDonor(HospitalContext $context, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $fullName = Input::string($input, 'full_name', 160);
        $dob      = Input::date($input, 'date_of_birth');
        $sex      = Input::oneOf($input, 'sex', ['male', 'female']);
        $type     = Input::oneOf($input, 'donor_type', self::DONOR_TYPES, 'voluntary');
        [$group, $rh] = $this->optionalGroupAndRh($input);
        $phone    = Input::optionalString($input, 'phone', 40);
        $address  = Input::optionalString($input, 'address', 255);

        $this->assertAdult($dob);

        $id = Uuid::v4()->value;

        $donorNo = $this->work->write($context, 'Registering a blood donor', function (WriteStamp $stamp) use (
            $context, $id, $fullName, $dob, $sex, $type, $group, $rh, $phone, $address
        ): string {
            $donorNo = $this->bloodbank->nextDonorNo($context->branchId);

            $this->bloodbank->insertDonor([
                'id'               => $id,
                'donor_no'         => $donorNo,
                'full_name'        => $fullName,
                'date_of_birth'    => $dob,
                'sex'              => $sex,
                'blood_group'      => $group,
                'rhesus'           => $rh,
                'phone'            => $phone,
                'address'          => $address,
                'donor_type'       => $type,
                'last_donated_on'  => null,
                'is_deferred'      => 0,
                'deferred_until'   => null,
                'deferral_reason'  => null,
                'is_active'        => 1,
                'status_reason'    => null,
            ], $stamp);

            return $donorNo;
        });

        $this->log($context, 'blood.donor_registered', 'blood_donor', $id, ['donor_no' => $donorNo]);

        return $this->showDonor($context, $id)['donor'];
    }

    public function updateDonor(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $this->requireDonor($context, $id);

        $columns = [];

        if (\array_key_exists('full_name', $input)) {
            $columns['full_name'] = Input::string($input, 'full_name', 160);
        }

        if (\array_key_exists('date_of_birth', $input)) {
            $columns['date_of_birth'] = Input::date($input, 'date_of_birth');
            $this->assertAdult($columns['date_of_birth']);
        }

        if (\array_key_exists('sex', $input)) {
            $columns['sex'] = Input::oneOf($input, 'sex', ['male', 'female']);
        }

        if (\array_key_exists('donor_type', $input)) {
            $columns['donor_type'] = Input::oneOf($input, 'donor_type', self::DONOR_TYPES);
        }

        if (\array_key_exists('blood_group', $input) || \array_key_exists('rhesus', $input)) {
            [$group, $rh] = $this->optionalGroupAndRh($input);
            $columns['blood_group'] = $group;
            $columns['rhesus']      = $rh;
        }

        if (\array_key_exists('phone', $input)) {
            $columns['phone'] = Input::optionalString($input, 'phone', 40);
        }

        if (\array_key_exists('address', $input)) {
            $columns['address'] = Input::optionalString($input, 'address', 255);
        }

        if ($columns === []) {
            return $this->showDonor($context, $id)['donor'];
        }

        $this->work->write($context, 'Updating a blood donor', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->bloodbank->updateDonor($id, $columns, $stamp);
        });

        $this->log($context, 'blood.donor_updated', 'blood_donor', $id, ['fields' => array_keys($columns)]);

        return $this->showDonor($context, $id)['donor'];
    }

    public function deferDonor(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donor  = $this->requireDonor($context, $id);
        $reason = Input::reason($input);
        $until  = Input::date($input, 'until');

        if (!$donor['is_active']) {
            throw new \DomainException('This donor record is deactivated, so it cannot be deferred.');
        }

        if ($until <= $this->work->today()) {
            throw Input::refuse('until', 'Choose a day after today. A deferral ends on its date and the donor may give that day.');
        }

        $this->work->write($context, 'Deferring a blood donor', function (WriteStamp $stamp) use ($id, $until, $reason): void {
            $this->bloodbank->updateDonor($id, [
                'is_deferred'     => 1,
                'deferred_until'  => $until,
                'deferral_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'blood.donor_deferred', 'blood_donor', $id, ['until' => $until, 'reason' => $reason]);

        return $this->showDonor($context, $id)['donor'];
    }

    public function reinstateDonor(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donor  = $this->requireDonor($context, $id);
        $reason = Input::reason($input);

        if (!$donor['is_deferred']) {
            throw new \DomainException('This donor is not deferred, so there is nothing to reinstate.');
        }

        $this->work->write($context, 'Reinstating a blood donor', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->bloodbank->updateDonor($id, [
                'is_deferred'     => 0,
                'deferred_until'  => null,
                'deferral_reason' => null,
                'status_reason'   => $reason,
            ], $stamp);
        });

        $this->log($context, 'blood.donor_reinstated', 'blood_donor', $id, ['reason' => $reason]);

        return $this->showDonor($context, $id)['donor'];
    }

    public function deactivateDonor(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donor  = $this->requireDonor($context, $id);
        $reason = Input::reason($input);

        if (!$donor['is_active']) {
            throw new \DomainException('This donor record is already deactivated.');
        }

        $this->work->write($context, 'Deactivating a blood donor', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->bloodbank->updateDonor($id, ['is_active' => 0, 'status_reason' => $reason], $stamp);
        });

        $this->log($context, 'blood.donor_deactivated', 'blood_donor', $id, ['reason' => $reason]);

        return $this->showDonor($context, $id)['donor'];
    }

    // ── Donations ────────────────────────────────────────────────────────────

    public function donations(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters);
        $from   = Input::date($filters, 'from', required: false);
        $to     = Input::date($filters, 'to', required: false);

        if ($from !== null && $to !== null && $to < $from) {
            throw Input::refuse('to', 'The end of the range is before its start.');
        }

        $result = $this->bloodbank->listDonations(
            $context->branchFilterFor('bloodbank'),
            [
                'donor_id'         => Input::optionalUuid($filters, 'donor_id'),
                'from'             => $from === null ? null : $from . ' 00:00:00',
                'until'            => $to === null ? null : $this->nextDay($to) . ' 00:00:00',
                'release_decision' => $this->optionalChoice($filters, 'release_decision', ['pending', 'released', 'discarded']),
            ],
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

    public function showDonation(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $donation = $this->requireDonation($context, $id);

        return [
            'donation' => $donation,
            'units'    => $this->bloodbank->unitsOfDonation($id, $context->branchFilterFor('bloodbank')),
        ];
    }

    public function collect(HospitalContext $context, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donorId = Input::uuid($input, 'donor_id');
        $donor   = $this->requireDonor($context, $donorId);
        $volume  = (int) Input::int($input, 'volume_ml', min: 250, max: 550);
        $group   = $this->requireGroup($input, 'blood_group');
        $rh      = $this->requireRh($input, 'rhesus');
        $notes   = Input::optionalString($input, 'notes', 1000);

        if (!$donor['is_active']) {
            throw Input::refuse('donor_id', 'This donor record is deactivated. Reinstate the donor or register them again.');
        }

        $eligibility = $this->eligibilityOf($donor, $this->work->today());

        if (!$eligibility['eligible']) {
            throw Input::refuse('donor_id', 'Not eligible today. ' . implode(' ', $eligibility['reasons']));
        }

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a blood collection', function (WriteStamp $stamp) use (
            $context, $id, $donorId, $volume, $group, $rh, $notes, $donor
        ): void {
            $this->bloodbank->insertDonation([
                'id'                => $id,
                'donor_id'          => $donorId,
                'collected_at'      => $stamp->at,
                'collected_by'      => $context->userId === '' ? null : $context->userId,
                'volume_ml'         => $volume,
                'blood_group'       => $group,
                'rhesus'            => $rh,
                'screen_hiv'        => ScreenResult::NotTested->value,
                'screen_hepatitis_b' => ScreenResult::NotTested->value,
                'screen_hepatitis_c' => ScreenResult::NotTested->value,
                'screen_syphilis'   => ScreenResult::NotTested->value,
                'screened_at'       => null,
                'screened_by'       => null,
                'release_decision'  => BloodUnitRules::DECISION_PENDING,
                'decision_reason'   => null,
                'notes'             => $notes,
            ], $stamp);

            // The donor's last gift moves to today. Eligibility is worked out
            // from it, so a gift not recorded here would let the donor give again.
            $columns = ['last_donated_on' => substr($stamp->at, 0, 10)];

            // A deferral that has run its course is cleared by the gift itself,
            // so the list does not show a donor as deferred who has given since.
            if ($donor['is_deferred'] && $donor['deferred_until'] !== null
                && substr((string) $donor['deferred_until'], 0, 10) <= substr($stamp->at, 0, 10)) {
                $columns += ['is_deferred' => 0, 'deferred_until' => null, 'deferral_reason' => null];
            }

            $this->bloodbank->recordDonorGift($donorId, $columns, $stamp);
        });

        $this->log($context, 'blood.collected', 'blood_donation', $id, ['donor_id' => $donorId, 'volume_ml' => $volume]);

        return $this->showDonation($context, $id)['donation'];
    }

    public function updateDonation(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donation = $this->requireDonation($context, $id);

        if ($donation['release_decision'] !== BloodUnitRules::DECISION_PENDING || $donation['screened_at'] !== null) {
            throw new \DomainException('This collection has been screened. Its volume and notes are fixed; void it and record it again if they are wrong.');
        }

        $columns = [];

        if (\array_key_exists('volume_ml', $input)) {
            $columns['volume_ml'] = (int) Input::int($input, 'volume_ml', min: 250, max: 550);
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 1000);
        }

        if ($columns === []) {
            return $donation;
        }

        $this->work->write($context, 'Correcting a blood collection', function (WriteStamp $stamp) use ($id, $columns): void {
            $this->bloodbank->updateDonation($id, $columns, $stamp);
        });

        $this->log($context, 'blood.collection_updated', 'blood_donation', $id, ['fields' => array_keys($columns)]);

        return $this->requireDonation($context, $id);
    }

    public function screen(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donation = $this->requireDonation($context, $id);

        if ($donation['release_decision'] !== BloodUnitRules::DECISION_PENDING) {
            throw new \DomainException(sprintf(
                'This collection has already been decided (%s). A screen is recorded once.',
                $donation['release_decision'],
            ));
        }

        $results = [];

        foreach (array_keys(BloodUnitRules::MARKERS) as $marker) {
            $results[$marker] = ScreenResult::parse(Input::oneOf(
                $input,
                $marker,
                ScreenResult::values(),
                ScreenResult::NotTested->value,
            ));
        }

        $verdict = BloodUnitRules::screenVerdict($results);
        $reason  = $verdict['reactive'] === [] ? null : 'Reactive screen: ' . implode(', ', $verdict['reactive']);
        $today   = $this->work->today();

        $this->work->write($context, 'Recording a donation screen', function (WriteStamp $stamp) use (
            $context, $id, $donation, $results, $verdict, $reason
        ): void {
            $this->bloodbank->updateDonation($id, [
                'screen_hiv'         => $results['hiv']->value,
                'screen_hepatitis_b' => $results['hepatitis_b']->value,
                'screen_hepatitis_c' => $results['hepatitis_c']->value,
                'screen_syphilis'    => $results['syphilis']->value,
                'screened_at'        => $stamp->at,
                'screened_by'        => $context->userId === '' ? null : $context->userId,
                'release_decision'   => $verdict['decision'],
                'decision_reason'    => $reason,
            ], $stamp);

            if ($verdict['decision'] === BloodUnitRules::DECISION_DISCARDED) {
                $this->discardDonationUnits($context, $stamp, $id, (string) $reason);

                // A reactive marker is a lifelong deferral, not a date. The donor
                // is not asked to come back and told to wait.
                $this->bloodbank->recordDonorGift((string) $donation['donor_id'], [
                    'is_deferred'     => 1,
                    'deferred_until'  => null,
                    'deferral_reason' => (string) $reason,
                ], $stamp);
            }

            if ($verdict['decision'] === BloodUnitRules::DECISION_RELEASED) {
                // The only path out of quarantine for this donation's units.
                $this->bloodbank->releaseQuarantineOf($id, $stamp);
            }
        });

        $this->log($context, 'blood.screened', 'blood_donation', $id, [
            'decision' => $verdict['decision'],
            'reactive' => $verdict['reactive'],
            'missing'  => $verdict['missing'],
            'date'     => $today,
        ]);

        return $this->showDonation($context, $id);
    }

    public function voidDonation(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donation = $this->requireDonation($context, $id);
        $reason   = Input::reason($input);
        $units    = $this->bloodbank->unitsOfDonation($id, $context->branchFilterFor('bloodbank'));

        foreach ($units as $unit) {
            if (\in_array($unit['status'], ['reserved', 'issued', 'transfused'], true)) {
                throw new \DomainException(sprintf(
                    'Unit %s from this collection has left the fridge (%s). A collection with units out in the hospital cannot be voided.',
                    $unit['unit_no'],
                    $unit['status'],
                ));
            }
        }

        $this->work->write($context, 'Voiding a blood collection', function (WriteStamp $stamp) use ($context, $id, $donation, $units, $reason): void {
            foreach ($units as $unit) {
                $this->bloodbank->voidUnit((string) $unit['id'], $reason, $stamp);
            }

            $this->bloodbank->voidDonation($id, $reason, $stamp);

            // The donor's last gift is now the one before this, or none. Read
            // after the void, so the voided collection is not counted.
            $previous = $this->bloodbank->lastCollectionOn((string) $donation['donor_id'], $context->branchId);
            $this->bloodbank->recordDonorGift((string) $donation['donor_id'], ['last_donated_on' => $previous], $stamp);
        });

        $this->log($context, 'blood.collection_voided', 'blood_donation', $id, ['reason' => $reason, 'units' => count($units)]);
    }

    // ── Units ────────────────────────────────────────────────────────────────

    public function units(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $by     = Input::date($filters, 'expiring_by', required: false);

        $result = $this->bloodbank->listUnits(
            $context->branchFilterFor('bloodbank'),
            [
                'blood_group' => $this->optionalGroup($filters, 'blood_group'),
                'component'   => $this->optionalChoice($filters, 'component', BloodComponent::values()),
                'status'      => $this->optionalChoice($filters, 'status', BloodUnitStatus::values()),
                'expiring_by' => $by,
                'q'           => trim((string) ($filters['q'] ?? '')),
            ],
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

    public function showUnit(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $unit  = $this->requireUnit($context, $id);
        $scope = $context->branchFilterFor('bloodbank');

        return [
            'unit'         => $unit,
            'donation'     => $this->bloodbank->findDonation((string) $unit['donation_id'], $scope),
            'crossmatches' => $this->bloodbank->listCrossmatches($scope, ['request_id' => null, 'unit_id' => $id, 'result' => null], 50, 0)['data'],
            'transfusions' => $this->bloodbank->listTransfusions($scope, ['status' => null, 'patient_id' => null, 'request_id' => null, 'unit_id' => $id], 50, 0)['data'],
        ];
    }

    public function receiveUnits(HospitalContext $context, string $donationId, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $donation = $this->requireDonation($context, $donationId);

        if ($donation['release_decision'] === BloodUnitRules::DECISION_DISCARDED) {
            throw new \DomainException('This collection was discarded on its screen. Nothing made from it goes into the fridge.');
        }

        $rows       = Input::rows($input, 'units', 1, 20);
        $collected  = substr((string) $donation['collected_at'], 0, 10);
        $seen       = [];
        $prepared   = [];

        foreach ($rows as $row) {
            $unitNo = Input::string($row, 'unit_no', 32);

            if (\in_array($unitNo, $seen, true)) {
                throw Input::refuse('units', sprintf('Unit number %s appears twice in this batch.', $unitNo));
            }

            if ($this->bloodbank->findUnitByNo($unitNo, $context->branchId) !== null) {
                throw Input::refuse('units', sprintf('Unit number %s is already in the register.', $unitNo));
            }

            $seen[]     = $unitNo;
            $component  = BloodComponent::parse(Input::oneOf($row, 'component', BloodComponent::values()));
            $prepared[] = [
                'unit_no'          => $unitNo,
                'component'        => $component,
                'volume_ml'        => (int) Input::int($row, 'volume_ml', min: 1, max: 1000),
                'storage_location' => Input::optionalString($row, 'storage_location', 120),
            ];
        }

        $ids = [];

        $this->work->write($context, 'Booking blood units in', function (WriteStamp $stamp) use (
            $context, $donation, $donationId, $collected, $prepared, &$ids
        ): void {
            foreach ($prepared as $unit) {
                /** @var BloodComponent $component */
                $component = $unit['component'];
                $id        = Uuid::v4()->value;
                $ids[]     = $id;

                // Every unit enters QUARANTINE, whatever its screen says. Leaving
                // it is a separate act, and checks the screen on the donation.
                $this->bloodbank->insertUnit([
                    'id'                       => $id,
                    'donation_id'              => $donationId,
                    'unit_no'                  => $unit['unit_no'],
                    'component'                => $component->value,
                    'blood_group'              => $donation['blood_group'],
                    'rhesus'                   => $donation['rhesus'],
                    'volume_ml'                => $unit['volume_ml'],
                    'collected_on'             => $collected,
                    'expires_on'               => BloodUnitRules::expiryFor($component, $collected),
                    'storage_location'         => $unit['storage_location'],
                    'status'                   => BloodUnitStatus::Quarantine->value,
                    'discard_reason'           => null,
                    'reserved_for_request_id'  => null,
                ], $stamp);
            }
        });

        $this->log($context, 'blood.units_received', 'blood_donation', $donationId, ['count' => count($prepared)]);

        return array_map(fn(string $id): array => $this->requireUnit($context, $id), $ids);
    }

    public function moveUnit(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $unit     = $this->requireUnit($context, $id);
        $status   = BloodUnitStatus::parse((string) $unit['status']);
        $location = Input::string($input, 'storage_location', 120);

        if (!$status->isOnShelf()) {
            throw new \DomainException(sprintf('A unit that is %s is not in the fridge, so it cannot be moved.', $status->value));
        }

        $from = (string) ($unit['storage_location'] ?? '');

        $this->work->write($context, 'Moving a blood unit', function (WriteStamp $stamp) use ($id, $location): void {
            $this->bloodbank->updateUnit($id, ['storage_location' => $location], $stamp);
        });

        $this->log($context, 'blood.unit_moved', 'blood_unit', $id, ['from' => $from, 'to' => $location]);

        return $this->requireUnit($context, $id);
    }

    public function quarantineUnit(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $unit   = $this->requireUnit($context, $id);
        $reason = Input::reason($input);
        $this->moveStatus($unit, BloodUnitStatus::Quarantine);

        $this->work->write($context, 'Quarantining a blood unit', function (WriteStamp $stamp) use ($id): void {
            $this->bloodbank->updateUnit($id, ['status' => BloodUnitStatus::Quarantine->value], $stamp);
        });

        $this->log($context, 'blood.unit_quarantined', 'blood_unit', $id, ['reason' => $reason]);

        return $this->requireUnit($context, $id);
    }

    public function releaseUnit(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $unit     = $this->requireUnit($context, $id);
        $from     = BloodUnitStatus::parse((string) $unit['status']);
        $donation = $this->requireDonation($context, (string) $unit['donation_id']);

        if ($donation['release_decision'] !== BloodUnitRules::DECISION_RELEASED) {
            throw new \DomainException(
                'The screen on this collection is not complete and non-reactive, so the unit stays in quarantine.',
            );
        }

        if (BatchPicker::hasExpired((string) $unit['expires_on'], $this->work->today())) {
            throw new \DomainException(sprintf('Unit %s expired on %s and cannot be released.', $unit['unit_no'], $unit['expires_on']));
        }

        $this->moveStatus($unit, BloodUnitStatus::Available);

        $this->work->write($context, 'Releasing a blood unit', function (WriteStamp $stamp) use ($id): void {
            $this->bloodbank->updateUnit($id, ['status' => BloodUnitStatus::Available->value], $stamp);
        });

        $this->log($context, 'blood.unit_released', 'blood_unit', $id, ['from' => $from->value]);

        return $this->requireUnit($context, $id);
    }

    public function discardUnit(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $unit   = $this->requireUnit($context, $id);
        $reason = Input::reason($input);

        if ($unit['status'] === BloodUnitStatus::Issued->value) {
            throw new \DomainException(
                'This unit has left the fridge for a patient. Void its transfusion to return it, or record the transfusion.',
            );
        }

        $this->moveStatus($unit, BloodUnitStatus::Discarded);

        $this->work->write($context, 'Discarding a blood unit', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->bloodbank->updateUnit($id, [
                'status'                  => BloodUnitStatus::Discarded->value,
                'discard_reason'          => $reason,
                'reserved_for_request_id' => null,
            ], $stamp);
        });

        $this->log($context, 'blood.unit_discarded', 'blood_unit', $id, ['reason' => $reason]);

        return $this->requireUnit($context, $id);
    }

    public function voidUnit(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $unit   = $this->requireUnit($context, $id);
        $reason = Input::reason($input);
        $scope  = $context->branchFilterFor('bloodbank');

        if ($this->bloodbank->hasAnyCrossmatchOfUnit($id, $scope)
            || $this->bloodbank->listTransfusions($scope, ['status' => null, 'patient_id' => null, 'request_id' => null, 'unit_id' => $id], 1, 0)['total'] > 0) {
            throw new \DomainException('This unit has been crossmatched or issued, so it stays in the record. Discard it instead.');
        }

        $this->work->write($context, 'Voiding a blood unit', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->bloodbank->voidUnit($id, $reason, $stamp);
        });

        $this->log($context, 'blood.unit_voided', 'blood_unit', $id, ['reason' => $reason, 'unit_no' => $unit['unit_no']]);
    }

    public function sweepExpired(HospitalContext $context): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $today = $this->work->today();

        $expired = $this->work->write($context, 'Sweeping expired blood units', function (WriteStamp $stamp) use ($context, $today): int {
            return $this->bloodbank->expireDue($context->branchId, $today, $stamp);
        });

        if ($expired > 0) {
            $this->log($context, 'blood.units_expired', 'blood_unit', null, ['count' => $expired, 'as_of' => $today]);
        }

        return ['expired' => $expired];
    }

    public function fridge(HospitalContext $context): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $today   = $this->work->today();
        $horizon = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
        $rows    = $this->bloodbank->fridgeRows($context->branchFilterFor('bloodbank'), $today, $horizon);

        $groups = [];

        foreach ($rows as $row) {
            $key = $row['component'] . '|' . $row['blood_group'] . '|' . $row['rhesus'];

            $groups[$key] ??= [
                'component'           => (string) $row['component'],
                'componentLabel'      => BloodComponent::parse((string) $row['component'])->label(),
                'bloodGroup'          => (string) $row['blood_group'],
                'rhesus'              => (string) $row['rhesus'],
                'available'           => 0,
                'reserved'            => 0,
                'quarantine'          => 0,
                'expiringWithin7Days' => 0,
            ];

            $status = (string) $row['status'];

            if (\array_key_exists($status, $groups[$key]) && \in_array($status, ['available', 'reserved', 'quarantine'], true)) {
                $groups[$key][$status] += (int) $row['units'];
            }

            $groups[$key]['expiringWithin7Days'] += (int) $row['expiring'];
        }

        $totals = ['available' => 0, 'reserved' => 0, 'quarantine' => 0, 'expiringWithin7Days' => 0];

        foreach ($groups as $group) {
            foreach ($totals as $field => $_) {
                $totals[$field] += (int) $group[$field];
            }
        }

        return ['asOf' => $today, 'groups' => array_values($groups), 'totals' => $totals];
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    public function requests(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters);
        $from   = Input::date($filters, 'from', required: false);
        $to     = Input::date($filters, 'to', required: false);

        if ($from !== null && $to !== null && $to < $from) {
            throw Input::refuse('to', 'The end of the range is before its start.');
        }

        $result = $this->bloodbank->listRequests(
            $context->branchFilterFor('bloodbank'),
            [
                'status'     => $this->optionalChoice($filters, 'status', ['requested', 'partly_issued', 'issued', 'cancelled']),
                'urgency'    => $this->optionalChoice($filters, 'urgency', self::URGENCIES),
                'patient_id' => Input::optionalUuid($filters, 'patient_id'),
                'from'       => $from === null ? null : $from . ' 00:00:00',
                'until'      => $to === null ? null : $this->nextDay($to) . ' 00:00:00',
            ],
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

    public function showRequest(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        return $this->requestView($context, $this->requireRequest($context, $id));
    }

    public function raise(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $visit = $this->requireVisit($context, $visitId);
        Visit::reconstitute($visit)->assertOpen('Requesting blood');

        $component = BloodComponent::parse(Input::oneOf($input, 'component', BloodComponent::values()));
        $units     = (int) Input::int($input, 'units_requested', min: 1, max: 20);
        $indication = Input::string($input, 'indication', 500);
        $urgency   = Input::oneOf($input, 'urgency', self::URGENCIES, 'routine');
        $requiredBy = Input::date($input, 'required_by', required: false);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Requesting blood', function (WriteStamp $stamp) use (
            $context, $id, $visit, $visitId, $component, $units, $indication, $urgency, $requiredBy
        ): void {
            $this->bloodbank->insertRequest([
                'id'              => $id,
                'patient_id'      => (string) $visit['patient_id'],
                'visit_id'        => $visitId,
                'requested_by'    => $context->userId === '' ? null : $context->userId,
                'component'       => $component->value,
                'units_requested' => $units,
                'units_issued'    => 0,
                'indication'      => $indication,
                'urgency'         => $urgency,
                'required_by'     => $requiredBy,
                'status'          => 'requested',
                'cancelled_at'    => null,
                'cancelled_by'    => null,
                'cancel_reason'   => null,
            ], $stamp);
        });

        $this->log($context, 'blood.requested', 'blood_request', $id, [
            'component' => $component->value, 'units' => $units, 'urgency' => $urgency,
        ]);

        return $this->requestView($context, $this->requireRequest($context, $id));
    }

    public function cancelRequest(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $request = $this->requireRequest($context, $id);
        $reason  = Input::reason($input);

        $this->requireOpenRequest($request);

        if ((int) $request['units_issued'] > 0) {
            throw new \DomainException(
                'Units have already been issued for this request. Return them through their transfusions before cancelling it.',
            );
        }

        $this->work->write($context, 'Cancelling a blood request', function (WriteStamp $stamp) use ($context, $id, $reason): void {
            $this->bloodbank->releaseReservationsFor($id, $stamp);

            $this->bloodbank->updateRequest($id, [
                'status'        => 'cancelled',
                'cancelled_at'  => $stamp->at,
                'cancelled_by'  => $context->userId === '' ? null : $context->userId,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'blood.request_cancelled', 'blood_request', $id, ['reason' => $reason]);

        return $this->requestView($context, $this->requireRequest($context, $id));
    }

    // ── Crossmatch ───────────────────────────────────────────────────────────

    public function crossmatches(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters);

        $result = $this->bloodbank->listCrossmatches(
            $context->branchFilterFor('bloodbank'),
            [
                'request_id' => Input::optionalUuid($filters, 'request_id'),
                'unit_id'    => Input::optionalUuid($filters, 'unit_id'),
                'result'     => $this->optionalChoice($filters, 'result', ['compatible', 'incompatible']),
            ],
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

    public function showCrossmatch(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        return $this->requireCrossmatch($context, $id);
    }

    public function recordCrossmatch(HospitalContext $context, string $requestId, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $request = $this->requireRequest($context, $requestId);
        $this->requireOpenRequest($request);

        $unit        = $this->requireUnit($context, Input::uuid($input, 'unit_id'));
        $unitStatus  = BloodUnitStatus::parse((string) $unit['status']);
        $component   = BloodComponent::parse((string) $request['component']);
        $patientGrp  = $this->requireGroup($input, 'patient_blood_group');
        $patientRh   = $this->requireRh($input, 'patient_rhesus');
        $method      = Input::oneOf($input, 'method', ['tube', 'gel', 'automated'], 'gel');
        $result      = Input::oneOf($input, 'result', ['compatible', 'incompatible']);
        $notes       = Input::optionalString($input, 'notes', 255);
        $requestId   = (string) $request['id'];

        if ((string) $unit['component'] !== $component->value) {
            throw Input::refuse('unit_id', sprintf(
                'That unit is %s, and this request is for %s.',
                BloodComponent::parse((string) $unit['component'])->label(),
                $component->label(),
            ));
        }

        if (!$unitStatus->isUsable()) {
            throw Input::refuse('unit_id', sprintf('That unit is %s, so it cannot be crossmatched.', $unitStatus->value));
        }

        $reservedFor = $unit['reserved_for_request_id'] ?? null;

        if ($unitStatus === BloodUnitStatus::Reserved && $reservedFor !== $requestId) {
            throw Input::refuse('unit_id', 'That unit is reserved for another request.');
        }

        if ($result === 'compatible') {
            $refusal = BloodCompatibility::check(
                $component,
                (string) $unit['blood_group'],
                (string) $unit['rhesus'],
                $patientGrp,
                $patientRh,
            );

            if ($refusal !== null) {
                // The bench said compatible; the groups say otherwise. The record
                // is refused, not written as incompatible, so a mis-keyed result
                // is seen and corrected rather than filed.
                throw Input::refuse('result', $refusal . ' Check the sample and the unit before recording a compatible result.');
            }

            if ($this->bloodbank->hasIncompatibleForPatient($unit['id'], (string) $request['patient_id'], $context->branchFilterFor('bloodbank'))) {
                throw Input::refuse('unit_id', 'An incompatible crossmatch of this unit against this patient is already on record. It cannot be used for them.');
            }
        }

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a crossmatch', function (WriteStamp $stamp) use (
            $context, $id, $request, $requestId, $unit, $unitStatus, $patientGrp, $patientRh, $method, $result, $notes
        ): void {
            $this->bloodbank->insertCrossmatch([
                'id'                  => $id,
                'request_id'          => $requestId,
                'unit_id'             => (string) $unit['id'],
                'patient_blood_group' => $patientGrp,
                'patient_rhesus'      => $patientRh,
                'method'              => $method,
                'result'              => $result,
                'valid_until'         => (new \DateTimeImmutable($stamp->at))->modify(self::CROSSMATCH_VALIDITY)->format('Y-m-d H:i:s'),
                'crossmatched_by'     => $context->userId === '' ? null : $context->userId,
                'crossmatched_at'     => $stamp->at,
                'notes'               => $notes,
            ], $stamp);

            if ($result === 'compatible' && $unitStatus === BloodUnitStatus::Available) {
                $this->bloodbank->updateUnit((string) $unit['id'], [
                    'status'                  => BloodUnitStatus::Reserved->value,
                    'reserved_for_request_id' => $requestId,
                ], $stamp);
            }

            if ($result === 'incompatible' && $unitStatus === BloodUnitStatus::Reserved) {
                // Let go of the reservation this patient no longer gets.
                $this->bloodbank->updateUnit((string) $unit['id'], [
                    'status'                  => BloodUnitStatus::Available->value,
                    'reserved_for_request_id' => null,
                ], $stamp);
            }
        });

        $this->log($context, 'blood.crossmatched', 'blood_crossmatch', $id, [
            'request_id' => $requestId, 'unit_id' => (string) $unit['id'], 'result' => $result, 'method' => $method,
        ]);

        return $this->requireCrossmatch($context, $id);
    }

    public function updateCrossmatch(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $this->requireCrossmatch($context, $id);

        if (!\array_key_exists('notes', $input)) {
            return $this->requireCrossmatch($context, $id);
        }

        $notes = Input::optionalString($input, 'notes', 255);

        $this->work->write($context, 'Updating a crossmatch', function (WriteStamp $stamp) use ($id, $notes): void {
            $this->bloodbank->updateCrossmatch($id, ['notes' => $notes], $stamp);
        });

        $this->log($context, 'blood.crossmatch_updated', 'blood_crossmatch', $id, []);

        return $this->requireCrossmatch($context, $id);
    }

    public function voidCrossmatch(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $crossmatch = $this->requireCrossmatch($context, $id);
        $reason     = Input::reason($input);

        $this->work->write($context, 'Voiding a crossmatch', function (WriteStamp $stamp) use ($context, $id, $crossmatch, $reason): void {
            $this->bloodbank->voidCrossmatch($id, $reason, $stamp);

            if ($crossmatch['result'] !== 'compatible') {
                return;
            }

            $unit = $this->bloodbank->findUnit((string) $crossmatch['unit_id'], $context->branchFilterFor('bloodbank'));

            if ($unit === null || $unit['status'] !== BloodUnitStatus::Reserved->value
                || $unit['reserved_for_request_id'] !== $crossmatch['request_id']) {
                return;
            }

            // The reservation stands only while a live compatible crossmatch does.
            $remaining = $this->bloodbank->liveCompatibleFor(
                (string) $crossmatch['request_id'],
                (string) $crossmatch['unit_id'],
                $stamp->at,
                $context->branchFilterFor('bloodbank'),
            );

            if ($remaining === null) {
                $this->bloodbank->updateUnit((string) $unit['id'], [
                    'status'                  => BloodUnitStatus::Available->value,
                    'reserved_for_request_id' => null,
                ], $stamp);
            }
        });

        $this->log($context, 'blood.crossmatch_voided', 'blood_crossmatch', $id, ['reason' => $reason]);
    }

    // ── Issue and transfusion ────────────────────────────────────────────────

    public function issue(HospitalContext $context, string $requestId, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $request = $this->requireRequest($context, $requestId);
        $this->requireOpenRequest($request);

        if ((int) $request['units_issued'] >= (int) $request['units_requested']) {
            throw new \DomainException('Every unit this request asked for has already been issued.');
        }

        $visit = $this->requireVisit($context, (string) $request['visit_id']);
        Visit::reconstitute($visit)->assertOpen('Issuing blood');

        $unit      = $this->requireUnit($context, Input::uuid($input, 'unit_id'));
        $component = BloodComponent::parse((string) $request['component']);
        $now       = $this->work->stampedNow();
        $today     = $this->work->today();
        $scope     = $context->branchFilterFor('bloodbank');

        if ((string) $unit['component'] !== $component->value) {
            throw Input::refuse('unit_id', sprintf('That unit is %s, and this request is for %s.', BloodComponent::parse((string) $unit['component'])->label(), $component->label()));
        }

        if ($unit['status'] !== BloodUnitStatus::Reserved->value || $unit['reserved_for_request_id'] !== $requestId) {
            throw Input::refuse('unit_id', 'This unit is not reserved for this request. Crossmatch it to this patient first.');
        }

        if (BatchPicker::hasExpired((string) $unit['expires_on'], $today)) {
            throw new \DomainException(sprintf('Unit %s expired on %s and cannot be issued.', $unit['unit_no'], $unit['expires_on']));
        }

        if ($this->bloodbank->hasIncompatibleForPatient((string) $unit['id'], (string) $request['patient_id'], $scope)) {
            throw Input::refuse('unit_id', 'An incompatible crossmatch of this unit against this patient is on record. It cannot be issued to them.');
        }

        $crossmatch = $this->bloodbank->liveCompatibleFor($requestId, (string) $unit['id'], $now, $scope);

        if ($crossmatch === null) {
            throw Input::refuse('unit_id', 'This unit has no compatible crossmatch that is still in date. Crossmatch it again.');
        }

        // The crossmatch was run against the patient's group at the bench. The
        // unit is checked against that group once more, here, at the bedside
        // door, in case anything changed between the two.
        $refusal = BloodCompatibility::check(
            $component,
            (string) $unit['blood_group'],
            (string) $unit['rhesus'],
            (string) $crossmatch['patient_blood_group'],
            (string) $crossmatch['patient_rhesus'],
        );

        if ($refusal !== null) {
            throw Input::refuse('unit_id', $refusal);
        }

        $price         = $this->bloodbank->activePriceFor($component->value, $scope);
        $transfusionId = Uuid::v4()->value;
        $issued        = (int) $request['units_issued'] + 1;

        $this->work->write($context, 'Issuing blood', function (WriteStamp $stamp) use (
            $context, $request, $requestId, $unit, $visit, $component, $price, $transfusionId, $issued
        ): void {
            $this->bloodbank->insertTransfusion([
                'id'                    => $transfusionId,
                'request_id'            => $requestId,
                'unit_id'               => (string) $unit['id'],
                'patient_id'            => (string) $request['patient_id'],
                'visit_id'              => (string) $request['visit_id'],
                'status'                => 'issued',
                'issued_by'             => $context->userId === '' ? null : $context->userId,
                'issued_at'             => $stamp->at,
                'administered_by'       => null,
                'checked_by'            => null,
                'started_at'            => null,
                'completed_at'          => null,
                'volume_transfused_ml'  => null,
                'observations'          => null,
            ], $stamp);

            $this->bloodbank->updateUnit((string) $unit['id'], [
                'status'                  => BloodUnitStatus::Issued->value,
                'reserved_for_request_id' => $requestId,
            ], $stamp);

            $this->bloodbank->updateRequest($requestId, [
                'units_issued' => $issued,
                'status'       => $issued >= (int) $request['units_requested'] ? 'issued' : 'partly_issued',
            ], $stamp);

            // Charged only where the hospital charges for this component. Keyed
            // on the transfusion, so returning the unit withdraws exactly this line.
            if ($price !== null) {
                $line = ChargeLine::of(
                    type:        BillItemType::Service,
                    itemId:      (string) $price['service_id'],
                    description: sprintf('Blood: %s (unit %s)', $component->label(), (string) $unit['unit_no']),
                    quantity:    1,
                    unitPrice:   Money::of((int) $price['price']),
                    sourceId:    $transfusionId,
                );

                $this->billing->charge($context, $stamp, (string) $visit['id'], [$line]);
            }
        });

        $this->log($context, 'blood.issued', 'blood_transfusion', $transfusionId, [
            'request_id' => $requestId, 'unit_no' => $unit['unit_no'], 'charged' => $price !== null,
        ]);

        return [
            'request'     => $this->requireRequest($context, $requestId),
            'transfusion' => $this->requireTransfusion($context, $transfusionId),
        ];
    }

    public function transfusions(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters);

        $result = $this->bloodbank->listTransfusions(
            $context->branchFilterFor('bloodbank'),
            [
                'status'     => $this->optionalChoice($filters, 'status', ['issued', 'started', 'completed']),
                'patient_id' => Input::optionalUuid($filters, 'patient_id'),
                'request_id' => Input::optionalUuid($filters, 'request_id'),
                'unit_id'    => Input::optionalUuid($filters, 'unit_id'),
            ],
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

    public function showTransfusion(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        return [
            'transfusion' => $this->requireTransfusion($context, $id),
            'reactions'   => $this->bloodbank->reactionsOf($id, $context->branchFilterFor('bloodbank')),
        ];
    }

    public function updateTransfusion(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $transfusion = $this->requireTransfusion($context, $id);

        if (!\in_array($transfusion['status'], ['issued', 'started'], true)) {
            throw new \DomainException('This transfusion is complete. Its observations are part of the record and are not changed here.');
        }

        $observations = Input::optionalString($input, 'observations', 2000);

        $this->work->write($context, 'Updating a transfusion', function (WriteStamp $stamp) use ($id, $observations): void {
            $this->bloodbank->updateTransfusion($id, ['observations' => $observations], $stamp);
        });

        $this->log($context, 'blood.transfusion_updated', 'blood_transfusion', $id, []);

        return $this->showTransfusion($context, $id);
    }

    public function startTransfusion(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $transfusion = $this->requireTransfusion($context, $id);

        if ($transfusion['status'] !== 'issued') {
            throw new \DomainException('This transfusion has already been started.');
        }

        $checkedBy = Input::uuid($input, 'checked_by');

        if ($checkedBy === strtolower($context->userId)) {
            throw Input::refuse('checked_by', 'The second checker must be a different person from the one hanging the unit.');
        }

        $this->work->write($context, 'Starting a transfusion', function (WriteStamp $stamp) use ($context, $id, $checkedBy): void {
            $this->bloodbank->updateTransfusion($id, [
                'status'          => 'started',
                'administered_by' => $context->userId === '' ? null : $context->userId,
                'checked_by'      => $checkedBy,
                'started_at'      => $stamp->at,
            ], $stamp);
        });

        $this->log($context, 'blood.transfusion_started', 'blood_transfusion', $id, []);

        return $this->showTransfusion($context, $id);
    }

    public function completeTransfusion(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $transfusion = $this->requireTransfusion($context, $id);

        if ($transfusion['status'] !== 'started') {
            throw new \DomainException('The transfusion has to be started before it can be completed.');
        }

        $volume       = (int) Input::int($input, 'volume_transfused_ml', min: 1, max: 1000);
        $observations = Input::optionalString($input, 'observations', 2000);
        $unit         = $this->requireUnit($context, (string) $transfusion['unit_id']);

        $this->moveStatus($unit, BloodUnitStatus::Transfused);

        $this->work->write($context, 'Completing a transfusion', function (WriteStamp $stamp) use ($id, $transfusion, $volume, $observations): void {
            $columns = [
                'status'               => 'completed',
                'completed_at'         => $stamp->at,
                'volume_transfused_ml' => $volume,
            ];

            if ($observations !== null) {
                $columns['observations'] = $observations;
            }

            $this->bloodbank->updateTransfusion($id, $columns, $stamp);
            $this->bloodbank->updateUnit((string) $transfusion['unit_id'], ['status' => BloodUnitStatus::Transfused->value], $stamp);
        });

        $this->log($context, 'blood.transfused', 'blood_transfusion', $id, ['volume_ml' => $volume]);

        return $this->showTransfusion($context, $id);
    }

    public function voidTransfusion(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $transfusion = $this->requireTransfusion($context, $id);
        $reason      = Input::reason($input);

        if ($transfusion['status'] !== 'issued') {
            throw new \DomainException('This unit has been hung. It cannot be returned; record it as completed or as a reaction.');
        }

        $unit    = $this->requireUnit($context, (string) $transfusion['unit_id']);
        $today   = $this->work->today();
        $request = $this->requireRequest($context, (string) $transfusion['request_id']);
        $issued  = max(0, (int) $request['units_issued'] - 1);

        // A bag returned after its date is not shelved again. It is discarded,
        // with the reason, so the register says why it left.
        $expired = BatchPicker::hasExpired((string) $unit['expires_on'], $today);
        $back    = $expired ? BloodUnitStatus::Discarded : BloodUnitStatus::Available;

        $this->moveStatus($unit, $back);

        $this->work->write($context, 'Returning a blood unit', function (WriteStamp $stamp) use ($context, $id, $transfusion, $unit, $back, $request, $issued, $reason, $expired): void {
            $this->bloodbank->voidTransfusion($id, $reason, $stamp);

            $this->bloodbank->updateUnit((string) $unit['id'], [
                'status'                  => $back->value,
                'discard_reason'          => $expired ? 'Returned after its expiry date.' : null,
                'reserved_for_request_id' => null,
            ], $stamp);

            $this->bloodbank->updateRequest((string) $request['id'], [
                'units_issued' => $issued,
                'status'       => match (true) {
                    $issued === 0 => 'requested',
                    $issued >= (int) $request['units_requested'] => 'issued',
                    default => 'partly_issued',
                },
            ], $stamp);

            // Refused by the billing contract if the patient has paid for it:
            // the money going back is then a refund, recorded as one.
            $this->billing->withdrawCharge($context, $stamp, (string) $transfusion['visit_id'], $id, $reason);
        });

        $this->log($context, 'blood.transfusion_returned', 'blood_transfusion', $id, ['reason' => $reason, 'unit_no' => $unit['unit_no']]);
    }

    // ── Reactions ────────────────────────────────────────────────────────────

    public function reactions(HospitalContext $context, array $filters): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        $paging = Input::paging($filters);

        $result = $this->bloodbank->listReactions(
            $context->branchFilterFor('bloodbank'),
            [
                'transfusion_id' => Input::optionalUuid($filters, 'transfusion_id'),
                'severity'       => $this->optionalChoice($filters, 'severity', self::SEVERITIES),
            ],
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

    public function showReaction(HospitalContext $context, string $id): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        return $this->requireReaction($context, $id);
    }

    public function recordReaction(HospitalContext $context, string $transfusionId, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $transfusion = $this->requireTransfusion($context, $transfusionId);

        if (!\in_array($transfusion['status'], ['started', 'completed'], true)) {
            throw new \DomainException('A reaction is recorded once the unit has been hung.');
        }

        $type     = Input::oneOf($input, 'reaction_type', self::REACTION_TYPES);
        $severity = Input::oneOf($input, 'severity', self::SEVERITIES);
        $action   = Input::string($input, 'action_taken', 2000);
        $urgent   = \in_array($severity, ['severe', 'life_threatening'], true)
            || \in_array($type, ['haemolytic', 'anaphylactic'], true);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Recording a transfusion reaction', function (WriteStamp $stamp) use (
            $context, $id, $transfusion, $transfusionId, $type, $severity, $action, $urgent
        ): void {
            $this->bloodbank->insertReaction([
                'id'              => $id,
                'transfusion_id'  => $transfusionId,
                'onset'           => $stamp->at,
                'reaction_type'   => $type,
                'severity'        => $severity,
                'action_taken'    => $action,
                'reported_by'     => $context->userId === '' ? null : $context->userId,
                'reported_at'     => $stamp->at,
            ], $stamp);

            if ($urgent) {
                // The blood bank is told at once, in the same write, so a severe
                // reaction cannot be recorded without the people who must act on
                // it hearing about it.
                $this->audit->notify([
                    'id'               => Uuid::v4()->value,
                    'audience_role'    => Role::BloodBank->value,
                    'audience_user_id' => null,
                    'kind'             => 'transfusion.reaction',
                    'title'            => sprintf('Transfusion reaction: %s, %s', $type, $severity),
                    'body'             => $action,
                    'entity'           => 'blood_transfusion',
                    'entity_id'        => $transfusionId,
                    'read_at'          => null,
                    'read_by'          => null,
                ], $stamp);
            }
        });

        $this->log($context, 'blood.reaction_recorded', 'blood_transfusion', $transfusionId, [
            'reaction_type' => $type, 'severity' => $severity, 'urgent' => $urgent, 'reaction_id' => $id,
        ]);

        return $this->requireReaction($context, $id);
    }

    public function updateReaction(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::Create);

        $this->requireReaction($context, $id);

        $columns = [];

        if (\array_key_exists('severity', $input)) {
            $columns['severity'] = Input::oneOf($input, 'severity', self::SEVERITIES);
        }

        if (\array_key_exists('action_taken', $input)) {
            $columns['action_taken'] = Input::string($input, 'action_taken', 2000);
        }

        if ($columns !== []) {
            $this->work->write($context, 'Updating a transfusion reaction', function (WriteStamp $stamp) use ($id, $columns): void {
                $this->bloodbank->updateReaction($id, $columns, $stamp);
            });

            $this->log($context, 'blood.reaction_updated', 'blood_reaction', $id, ['fields' => array_keys($columns)]);
        }

        return $this->requireReaction($context, $id);
    }

    public function voidReaction(HospitalContext $context, string $id, array $input): void
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $this->requireReaction($context, $id);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a transfusion reaction', function (WriteStamp $stamp) use ($id, $reason): void {
            $this->bloodbank->voidReaction($id, $reason, $stamp);
        });

        $this->log($context, 'blood.reaction_voided', 'blood_reaction', $id, ['reason' => $reason]);
    }

    // ── Prices and setup ─────────────────────────────────────────────────────

    public function prices(HospitalContext $context): array
    {
        $context->assertCan('bloodbank', AccessLevel::View);

        return $this->priceTable($context);
    }

    public function setPrice(HospitalContext $context, string $component, array $input): array
    {
        $context->assertCan('bloodbank', AccessLevel::All);

        $comp     = BloodComponent::parse($component);
        $price    = (int) Input::money($input, 'price');
        $existing = $this->bloodbank->findPrice($comp->value, $context->branchId);

        // The default is the STORED state, not `true`. The console draws this
        // as a three-way select whose "leave as it is" posts an empty string,
        // and `Input::bool` reads an empty string as the default — so
        // defaulting to `true` would switch a withdrawn component back on
        // every time anybody corrected its price. A component being priced for
        // the first time has nothing to keep and starts on.
        $isActive = Input::bool(
            $input,
            'is_active',
            $existing === null || (int) ($existing['is_active'] ?? 1) === 1,
        );

        $this->work->write($context, 'Setting a blood price', function (WriteStamp $stamp) use ($context, $comp, $price, $isActive, $existing): void {
            if ($existing === null) {
                $serviceId = Uuid::v4()->value;

                // The price lives on a service row, as an imaging modality's does,
                // so it appears on the bill and in the price list like any other.
                $this->catalog->insert(CatalogKind::Service, [
                    'id'           => $serviceId,
                    'name'         => 'Blood: ' . $comp->label(),
                    'service_type' => 'blood',
                    'price'        => $price,
                    'is_active'    => $isActive ? 1 : 0,
                ], $stamp);

                $this->recordPriceIfChanged($context, $serviceId, 0, $price, $stamp);

                $this->bloodbank->insertPrice([
                    'id'         => Uuid::v4()->value,
                    'component'  => $comp->value,
                    'service_id' => $serviceId,
                    'is_active'  => $isActive ? 1 : 0,
                ], $stamp);

                return;
            }

            $serviceId = (string) $existing['service_id'];
            $service   = $this->catalog->find(CatalogKind::Service, $serviceId, null);
            $old       = (int) ($service['price'] ?? 0);

            if ($old !== $price) {
                $this->catalog->update(CatalogKind::Service, $serviceId, ['price' => $price], $stamp);
                $this->recordPriceIfChanged($context, $serviceId, $old, $price, $stamp);
            }

            if ((bool) $existing['is_active'] !== $isActive) {
                $this->catalog->setActive(CatalogKind::Service, $serviceId, $isActive, $stamp);
                $this->bloodbank->updatePrice((string) $existing['id'], ['is_active' => $isActive ? 1 : 0], $stamp);
            }
        });

        $this->log($context, 'blood.price_set', 'blood_price', $comp->value, ['price' => $price, 'active' => $isActive]);

        foreach ($this->priceTable($context) as $row) {
            if ($row['component'] === $comp->value) {
                return $row;
            }
        }

        return [];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private const array DONOR_TYPES = ['voluntary', 'replacement', 'directed', 'autologous'];
    private const array URGENCIES   = ['routine', 'urgent', 'emergency'];
    private const array SEVERITIES  = ['mild', 'moderate', 'severe', 'life_threatening'];
    private const array REACTION_TYPES = ['febrile', 'allergic', 'haemolytic', 'anaphylactic', 'circulatory_overload', 'other'];

    /** @param array<string, mixed> $donor */
    private function eligibilityOf(array $donor, string $today): array
    {
        return DonorEligibility::assess(
            isActive:       (bool) $donor['is_active'],
            sex:            (string) $donor['sex'],
            dateOfBirth:    (string) $donor['date_of_birth'],
            isDeferred:     (bool) $donor['is_deferred'],
            deferredUntil:  $donor['deferred_until'] === null ? null : substr((string) $donor['deferred_until'], 0, 10),
            lastDonatedOn:  $donor['last_donated_on'] === null ? null : substr((string) $donor['last_donated_on'], 0, 10),
            today:          $today,
        );
    }

    /**
     * Mark every unit of a donation still on the shelf as discarded, with the
     * reason, and say how many. A unit already out of the fridge is not
     * touched here: a reactive screen after issue is refused upstream.
     */
    private function discardDonationUnits(HospitalContext $context, WriteStamp $stamp, string $donationId, string $reason): void
    {
        foreach ($this->bloodbank->unitsOfDonation($donationId, $context->branchId) as $unit) {
            if (\in_array($unit['status'], ['reserved', 'issued', 'transfused'], true)) {
                throw new \DomainException(sprintf(
                    'Unit %s from this collection is already %s. A reactive screen cannot be applied to it here; the transfusion service must be consulted.',
                    $unit['unit_no'],
                    $unit['status'],
                ));
            }
        }

        $this->bloodbank->discardShelfUnitsOf($donationId, $reason, $stamp);
    }

    private function moveStatus(array $unit, BloodUnitStatus $to): void
    {
        $from = BloodUnitStatus::parse((string) $unit['status']);

        if (!$from->allows($to)) {
            throw new \DomainException(sprintf('A unit that is %s cannot become %s.', $from->value, $to->value));
        }
    }

    private function requireOpenRequest(array $request): void
    {
        if (!\in_array($request['status'], ['requested', 'partly_issued'], true)) {
            throw new \DomainException(sprintf('This request is %s.', (string) $request['status']));
        }
    }

    private function assertAdult(string $dob): void
    {
        $age = DonorEligibility::ageOn($dob, $this->work->today());

        if ($age < 0 || $age > 120) {
            throw Input::refuse('date_of_birth', 'That date of birth is not possible.');
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private function optionalGroupAndRh(array $input): array
    {
        $hasGroup = trim((string) ($input['blood_group'] ?? '')) !== '';
        $hasRh    = trim((string) ($input['rhesus'] ?? '')) !== '';

        if ($hasGroup !== $hasRh) {
            throw Input::refuse($hasGroup ? 'rhesus' : 'blood_group', 'Give the blood group and the Rh together, or neither.');
        }

        if (!$hasGroup) {
            return [null, null];
        }

        return [$this->requireGroup($input, 'blood_group'), $this->requireRh($input, 'rhesus')];
    }

    /** @param array<string, mixed> $input */
    private function requireGroup(array $input, string $field): string
    {
        return strtoupper(Input::oneOf($input, $field, ['o', 'a', 'b', 'ab']));
    }

    /** @param array<string, mixed> $input */
    private function requireRh(array $input, string $field): string
    {
        return Input::oneOf($input, $field, ['pos', 'neg']);
    }

    /** @param array<string, mixed> $filters */
    private function optionalGroup(array $filters, string $field): ?string
    {
        if (trim((string) ($filters[$field] ?? '')) === '') {
            return null;
        }

        return strtoupper(Input::oneOf($filters, $field, ['o', 'a', 'b', 'ab']));
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $allowed
     */
    private function optionalChoice(array $filters, string $field, array $allowed): ?string
    {
        if (trim((string) ($filters[$field] ?? '')) === '') {
            return null;
        }

        return Input::oneOf($filters, $field, $allowed);
    }

    /** @return list<array<string, mixed>> */
    private function priceTable(HospitalContext $context): array
    {
        $byComponent = [];

        foreach ($this->bloodbank->priceRows($context->branchFilterFor('bloodbank')) as $row) {
            $byComponent[(string) $row['component']] = $row;
        }

        $table = [];

        foreach (BloodComponent::cases() as $component) {
            $row     = $byComponent[$component->value] ?? null;
            $table[] = [
                'component'      => $component->value,
                'label'          => $component->label(),
                'configured'     => $row !== null,
                'price'          => $row === null ? null : (int) $row['price'],
                'isActive'       => $row === null ? false : (bool) $row['is_active'],
                'serviceId'      => $row === null ? null : (string) $row['service_id'],
            ];
        }

        return $table;
    }

    /** @return array<string, mixed> */
    private function requestView(HospitalContext $context, array $request): array
    {
        $id    = (string) $request['id'];
        $scope = $context->branchFilterFor('bloodbank');

        return [
            'request'      => $request,
            'crossmatches' => $this->bloodbank->crossmatchesOfRequest($id, $scope),
            'transfusions' => $this->bloodbank->transfusionsOfRequest($id, $scope),
        ];
    }

    private function nextDay(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function requireDonor(HospitalContext $context, string $id): array
    {
        $donor = $this->bloodbank->findDonor($id, $context->branchFilterFor('bloodbank'));

        if ($donor === null) {
            throw $this->notFound('That blood donor was not found.', 'donor', $id);
        }

        return $donor;
    }

    /** @return array<string, mixed> */
    private function requireDonation(HospitalContext $context, string $id): array
    {
        $donation = $this->bloodbank->findDonation($id, $context->branchFilterFor('bloodbank'));

        if ($donation === null) {
            throw $this->notFound('That blood collection was not found.', 'donation', $id);
        }

        return $donation;
    }

    /** @return array<string, mixed> */
    private function requireUnit(HospitalContext $context, string $id): array
    {
        $unit = $this->bloodbank->findUnit($id, $context->branchFilterFor('bloodbank'));

        if ($unit === null) {
            throw $this->notFound('That blood unit was not found.', 'unit', $id);
        }

        return $unit;
    }

    /** @return array<string, mixed> */
    private function requireRequest(HospitalContext $context, string $id): array
    {
        $request = $this->bloodbank->findRequest($id, $context->branchFilterFor('bloodbank'));

        if ($request === null) {
            throw $this->notFound('That blood request was not found.', 'request', $id);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function requireCrossmatch(HospitalContext $context, string $id): array
    {
        $row = $this->bloodbank->findCrossmatch($id, $context->branchFilterFor('bloodbank'));

        if ($row === null) {
            throw $this->notFound('That crossmatch was not found.', 'crossmatch', $id);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireTransfusion(HospitalContext $context, string $id): array
    {
        $row = $this->bloodbank->findTransfusion($id, $context->branchFilterFor('bloodbank'));

        if ($row === null) {
            throw $this->notFound('That transfusion was not found.', 'transfusion', $id);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireReaction(HospitalContext $context, string $id): array
    {
        $row = $this->bloodbank->findReaction($id, $context->branchFilterFor('bloodbank'));

        if ($row === null) {
            throw $this->notFound('That transfusion reaction was not found.', 'reaction', $id);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $visitId): array
    {
        $row = $this->visits->find($visitId, $context->branchFilterFor('bloodbank'));

        if ($row === null) {
            throw $this->notFound('That visit was not found.', 'visit', $visitId);
        }

        return $row;
    }

    private function notFound(string $message, string $what, string $id): ServiceException
    {
        return new ServiceException(
            $message,
            layer:   'service.hospital.bloodbank',
            context: [$what => $id],
            code:    404,
        );
    }

    private function recordPriceIfChanged(HospitalContext $context, string $serviceId, int $old, int $new, WriteStamp $stamp): void
    {
        if ($old === $new) {
            return;
        }

        $this->catalog->recordPriceChange([
            'id'         => Uuid::v4()->value,
            'catalog'    => CatalogKind::Service->value,
            'item_id'    => $serviceId,
            'field'      => 'price',
            'old_price'  => $old,
            'new_price'  => $new,
            'reason'     => null,
            'changed_at' => $stamp->at,
            'changed_by' => $context->userId === '' ? null : $context->userId,
        ], $stamp);
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, ?string $entityId, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $entityId, $details,
            $context->ip, $this->work->stampedNow(),
        );
    }
}
