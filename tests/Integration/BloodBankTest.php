<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Services\BloodBankService;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\BloodBankRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The blood bank on the real schema: a donor is checked before a gift, a
 * donation is quarantined until its screen clears, a unit is bound to a patient
 * only by a compatible crossmatch, and issue is the one charge.
 */
final class BloodBankTest extends TestCase
{
    private HospitalHarness $hms;
    private BloodBankService $bb;

    private HospitalContext $admin;
    private HospitalContext $bloodbank;
    private HospitalContext $nurse;
    private HospitalContext $cashier;

    private string $visitId;
    private string $patientId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_bloodbank', '2026-12-01 09:00:00');

        $this->admin     = $this->hms->user('batte', [Role::Admin]);
        $this->bloodbank = $this->hms->user('namusoke', [Role::BloodBank]);
        $this->nurse     = $this->hms->user('nakato', [Role::Nurse]);
        $this->cashier   = $this->hms->user('namara', [Role::Cashier]);

        $db = $this->hms->makeInScope(Connection::class)->db;

        $this->bb = new BloodBankService(
            bloodbank: new BloodBankRepository($db),
            catalog:   $this->hms->makeInScope(CatalogRepository::class),
            visits:    $this->hms->makeInScope(VisitRepository::class),
            billing:   $this->hms->billing(),
            audit:     $this->hms->makeInScope(AuditTrail::class),
            work:      $this->hms->makeInScope(UnitOfWork::class),
        );

        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Ruth Akello', 'sex' => 'female', 'age_years' => 34,
        ])['patient'];
        $this->patientId = (string) $patient['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $this->patientId, 'type' => 'opd',
        ]);
        $this->visitId = (string) ($visit['visit']['id'] ?? $visit['id']);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function donor(string $group = 'O', string $rh = 'pos', string $sex = 'male', string $dob = '1990-05-01'): string
    {
        return (string) $this->bb->registerDonor($this->bloodbank, [
            'full_name' => 'Donor ' . bin2hex(random_bytes(3)),
            'date_of_birth' => $dob,
            'sex' => $sex,
            'blood_group' => $group,
            'rhesus' => $rh,
        ])['id'];
    }

    private function allNonReactive(): array
    {
        return ['hiv' => 'non_reactive', 'hepatitis_b' => 'non_reactive', 'hepatitis_c' => 'non_reactive', 'syphilis' => 'non_reactive'];
    }

    /**
     * A donation with units booked in, screened clear: the units are on the shelf.
     *
     * @return array{donation: string, units: list<array<string, mixed>>}
     */
    private function shelfStock(string $group = 'O', string $rh = 'pos', int $count = 1, string $component = 'packed_cells'): array
    {
        $donor    = $this->donor($group, $rh);
        $donation = (string) $this->bb->collect($this->bloodbank, [
            'donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => $group, 'rhesus' => $rh,
        ])['id'];

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['unit_no' => 'U' . bin2hex(random_bytes(4)), 'component' => $component, 'volume_ml' => 450];
        }

        $units = $this->bb->receiveUnits($this->bloodbank, $donation, ['units' => $rows]);
        $this->bb->screen($this->bloodbank, $donation, $this->allNonReactive());

        return ['donation' => $donation, 'units' => $units];
    }

    private function raise(string $component = 'packed_cells', int $units = 1): string
    {
        return (string) $this->bb->raise($this->bloodbank, $this->visitId, [
            'component' => $component,
            'units_requested' => $units,
            'indication' => 'Post-partum haemorrhage',
            'urgency' => 'urgent',
        ])['request']['id'];
    }

    private function crossmatch(string $requestId, string $unitId, string $group = 'O', string $rh = 'pos', string $result = 'compatible'): array
    {
        return $this->bb->recordCrossmatch($this->bloodbank, $requestId, [
            'unit_id' => $unitId,
            'patient_blood_group' => $group,
            'patient_rhesus' => $rh,
            'method' => 'gel',
            'result' => $result,
        ]);
    }

    private function billItems(): array
    {
        return $this->hms->billing()->forVisit($this->cashier, $this->visitId)['items'];
    }

    // ── donors ───────────────────────────────────────────────────────────────

    public function test_donors_are_numbered_in_sequence(): void
    {
        $first  = $this->bb->registerDonor($this->bloodbank, ['full_name' => 'A One', 'date_of_birth' => '1990-01-01', 'sex' => 'male']);
        $second = $this->bb->registerDonor($this->bloodbank, ['full_name' => 'B Two', 'date_of_birth' => '1991-01-01', 'sex' => 'female']);

        $this->assertNotSame($first['donor_no'], $second['donor_no']);
    }

    public function test_a_donor_under_eighteen_is_registered_but_not_eligible(): void
    {
        $donor = $this->bb->registerDonor($this->bloodbank, ['full_name' => 'Too Young', 'date_of_birth' => '2010-01-01', 'sex' => 'male']);

        $view = $this->bb->showDonor($this->bloodbank, (string) $donor['id']);
        $this->assertFalse($view['eligibility']['eligible']);
        $this->assertStringContainsString('18', implode(' ', $view['eligibility']['reasons']));
    }

    public function test_a_donor_who_gave_inside_the_interval_is_refused_again(): void
    {
        $donor = $this->donor();
        $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos']);

        $this->expectException(ValidationException::class);

        $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos']);
    }

    public function test_a_deferred_donor_cannot_give_until_the_deferral_ends(): void
    {
        $donor = $this->donor();
        $this->bb->deferDonor($this->bloodbank, $donor, ['until' => '2026-12-20', 'reason' => 'Recent malaria']);

        $this->expectException(ValidationException::class);

        $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos']);
    }

    // ── quarantine and screening ─────────────────────────────────────────────

    public function test_a_unit_stays_in_quarantine_until_its_donation_is_screened_clear(): void
    {
        $donor    = $this->donor();
        $donation = (string) $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos'])['id'];
        $unit     = $this->bb->receiveUnits($this->bloodbank, $donation, ['units' => [['unit_no' => 'Q-1', 'component' => 'packed_cells', 'volume_ml' => 450]]])[0];

        $this->assertSame('quarantine', $unit['status']);

        $this->expectException(\DomainException::class);
        $this->bb->releaseUnit($this->bloodbank, (string) $unit['id'], []);
    }

    public function test_a_clear_screen_releases_the_units_from_quarantine(): void
    {
        $stock = $this->shelfStock();

        $unit = $this->bb->showUnit($this->bloodbank, (string) $stock['units'][0]['id'])['unit'];

        $this->assertSame('available', $unit['status']);
    }

    public function test_a_reactive_screen_discards_the_shelf_units_and_defers_the_donor_indefinitely(): void
    {
        $donor    = $this->donor();
        $donation = (string) $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos'])['id'];
        $unit     = $this->bb->receiveUnits($this->bloodbank, $donation, ['units' => [['unit_no' => 'R-1', 'component' => 'packed_cells', 'volume_ml' => 450]]])[0];

        $this->bb->screen($this->bloodbank, $donation, array_merge($this->allNonReactive(), ['hiv' => 'reactive']));

        $this->assertSame('discarded', $this->bb->showUnit($this->bloodbank, (string) $unit['id'])['unit']['status']);

        $this->expectException(ValidationException::class);
        $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos']);
    }

    public function test_a_nurse_cannot_screen_a_donation(): void
    {
        $donor    = $this->donor();
        $donation = (string) $this->bb->collect($this->bloodbank, ['donor_id' => $donor, 'volume_ml' => 450, 'blood_group' => 'O', 'rhesus' => 'pos'])['id'];

        $this->expectException(SecurityException::class);

        $this->bb->screen($this->nurse, $donation, $this->allNonReactive());
    }

    // ── crossmatch, issue and charge ─────────────────────────────────────────

    public function test_an_incompatible_group_cannot_be_crossmatched_as_compatible(): void
    {
        $stock   = $this->shelfStock('A', 'pos');
        $request = $this->raise();

        $this->expectException(ValidationException::class);

        $this->crossmatch($request, (string) $stock['units'][0]['id'], 'B', 'pos', 'compatible');
    }

    public function test_an_incompatible_crossmatch_bars_the_unit_from_that_patient(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId, 'O', 'pos', 'incompatible');

        $this->expectException(ValidationException::class);

        $this->crossmatch($request, $unitId, 'O', 'pos', 'compatible');
    }

    /**
     * The price form is an upsert drawn with a three-way select for
     * `is_active`, whose "leave as it is" posts an EMPTY STRING. The default
     * used to be a hard `true`, and `Input::bool` reads an empty string as the
     * default — so correcting the PRICE of a withdrawn component switched it
     * back on and the bank started issuing it again.
     */
    public function test_correcting_a_price_does_not_switch_a_withdrawn_component_back_on(): void
    {
        $this->bb->setPrice($this->admin, 'packed_cells', ['price' => 80_000, 'is_active' => false]);

        $after = $this->bb->setPrice($this->admin, 'packed_cells', [
            'price' => 95_000,
            // Exactly what the three-way select posts for "leave as it is".
            'is_active' => '',
        ]);

        self::assertSame(95_000, (int) $after['price']);
        self::assertFalse(
            (bool) $after['isActive'],
            'correcting the price switched the component back on',
        );
    }

    public function test_a_component_priced_for_the_first_time_starts_switched_on(): void
    {
        $row = $this->bb->setPrice($this->admin, 'platelets', ['price' => 120_000]);

        self::assertTrue((bool) $row['isActive']);
    }

    public function test_issue_requires_a_live_compatible_crossmatch_and_charges_the_visit(): void
    {
        $this->bb->setPrice($this->admin, 'packed_cells', ['price' => 80_000, 'is_active' => true]);

        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $result = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);

        $this->assertSame('issued', $result['request']['status']);

        $charge = array_values(array_filter($this->billItems(), static fn(array $i): bool => str_contains((string) $i['description'], 'Blood')));
        $this->assertCount(1, $charge);
        $this->assertSame(80_000, (int) $charge[0]['line_total']);
    }

    public function test_a_component_with_no_price_is_issued_without_a_charge(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);

        $this->assertSame([], array_values(array_filter($this->billItems(), static fn(array $i): bool => str_contains((string) $i['description'], 'Blood'))));
    }

    public function test_returning_an_issued_unit_withdraws_its_charge(): void
    {
        $this->bb->setPrice($this->admin, 'packed_cells', ['price' => 80_000, 'is_active' => true]);

        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $issued = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);

        $this->bb->voidTransfusion($this->bloodbank, (string) $issued['transfusion']['id'], ['reason' => 'Unit returned unused']);

        $this->assertSame([], array_values(array_filter($this->billItems(), static fn(array $i): bool => str_contains((string) $i['description'], 'Blood'))));
    }

    public function test_a_hung_unit_cannot_be_returned(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $issued = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);
        $this->bb->startTransfusion($this->nurse, (string) $issued['transfusion']['id'], ['checked_by' => $this->bloodbank->userId]);

        $this->expectException(\DomainException::class);

        $this->bb->voidTransfusion($this->bloodbank, (string) $issued['transfusion']['id'], ['reason' => 'Changed mind']);
    }

    public function test_the_second_checker_must_be_a_different_person(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $issued = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);

        $this->expectException(ValidationException::class);

        $this->bb->startTransfusion($this->nurse, (string) $issued['transfusion']['id'], ['checked_by' => $this->nurse->userId]);
    }

    public function test_a_nurse_can_start_and_complete_a_transfusion(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $issued = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);
        $id     = (string) $issued['transfusion']['id'];

        $this->bb->startTransfusion($this->nurse, $id, ['checked_by' => $this->bloodbank->userId]);
        $done = $this->bb->completeTransfusion($this->nurse, $id, ['volume_transfused_ml' => 450]);

        $this->assertSame('completed', $done['transfusion']['status']);
    }

    public function test_a_severe_reaction_notifies_the_blood_bank(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $issued = $this->bb->issue($this->bloodbank, $request, ['unit_id' => $unitId]);
        $id     = (string) $issued['transfusion']['id'];
        $this->bb->startTransfusion($this->nurse, $id, ['checked_by' => $this->bloodbank->userId]);

        $this->bb->recordReaction($this->nurse, $id, [
            'reaction_type' => 'haemolytic',
            'severity' => 'severe',
            'action_taken' => 'Stopped infusion, IV fluids, senior review',
        ]);

        $rows = $this->hms->rows('SELECT kind FROM hms_notifications WHERE entity_id = :id', ['id' => $id]);
        $this->assertNotEmpty($rows);
        $this->assertSame('transfusion.reaction', $rows[0]['kind']);
    }

    public function test_cancelling_a_request_releases_its_reserved_unit(): void
    {
        $stock   = $this->shelfStock('O', 'pos');
        $unitId  = (string) $stock['units'][0]['id'];
        $request = $this->raise();

        $this->crossmatch($request, $unitId);
        $this->bb->cancelRequest($this->bloodbank, $request, ['reason' => 'Patient delivered without need']);

        $this->assertSame('available', $this->bb->showUnit($this->bloodbank, $unitId)['unit']['status']);
    }

    public function test_an_expired_unit_is_swept_off_the_shelf(): void
    {
        $stock = $this->shelfStock('O', 'pos', 1, 'platelets');
        $unitId = (string) $stock['units'][0]['id'];

        $this->hms->rows('UPDATE hms_blood_units SET expires_on = :d WHERE id = :id', ['d' => '2026-11-01', 'id' => $unitId]);
        $this->bb->sweepExpired($this->bloodbank);

        $this->assertSame('expired', $this->bb->showUnit($this->bloodbank, $unitId)['unit']['status']);
    }
}
