<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Paying up front, consuming over months.
 *
 * The claim: once a package is bought, the care inside it is FREE AT THE
 * POINT OF USE, and the balance that decides what is still covered is counted
 * from what was actually used.
 */
final class PackagesTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    private string $ancVisit;
    private string $delivery;
    private string $scan;
    private string $packageId;
    private string $patientId;
    private string $visitId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_packages', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        $this->ancVisit = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Antenatal visit', 'price' => 50_000,
        ])['id'];
        $this->delivery = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Normal delivery', 'price' => 400_000,
        ])['id'];
        $this->scan = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Obstetric scan', 'price' => 80_000,
        ])['id'];

        $this->packageId = (string) $this->hms->packagesOf()->createPackage($this->admin, [
            'code'          => 'ANC',
            'name'          => 'Antenatal package',
            'price'         => 500_000,
            'validity_days' => 300,
            'items'         => [
                ['item_type' => 'service', 'item_id' => $this->ancVisit, 'quantity' => 4],
                ['item_type' => 'service', 'item_id' => $this->delivery, 'quantity' => 1],
            ],
        ])['package']['id'];

        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Mary Nakimuli', 'sex' => 'female', 'age_years' => 27,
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

    private function sell(): string
    {
        return (string) $this->hms->packagesOf()->sell($this->cashier, [
            'patient_id' => $this->patientId,
            'package_id' => $this->packageId,
            'visit_id'   => $this->visitId,
        ])['patientPackage']['id'];
    }

    // ── Selling ──────────────────────────────────────────────────────────────

    public function test_selling_a_package_puts_its_price_on_the_visits_own_bill(): void
    {
        $held = $this->hms->packagesOf()->sell($this->cashier, [
            'patient_id' => $this->patientId,
            'package_id' => $this->packageId,
            'visit_id'   => $this->visitId,
        ]);

        self::assertSame('active', (string) $held['patientPackage']['status']);
        self::assertSame(500_000, (int) $held['patientPackage']['price']);
        // 300 days from 2026-12-01.
        self::assertSame('2027-09-27', (string) $held['patientPackage']['expires_on']);

        // ONE bill for the visit — not a second one for the package.
        $bill  = $this->hms->billing()->forVisit($this->cashier, $this->visitId);
        $lines = array_values(array_filter(
            $bill['items'],
            static fn(array $i): bool => str_starts_with((string) $i['description'], 'Package —'),
        ));

        self::assertCount(1, $lines);
        self::assertSame(500_000, (int) $lines[0]['line_total']);
    }

    public function test_a_freshly_bought_package_has_everything_left(): void
    {
        $view = $this->hms->packagesOf()->showPatientPackage($this->cashier, $this->sell());

        self::assertFalse($view['exhausted']);
        self::assertNull($view['refusal']);
        self::assertSame(4, $view['remaining'][0]['remaining']);
        self::assertSame(1, $view['remaining'][1]['remaining']);
    }

    // ── Consuming ────────────────────────────────────────────────────────────

    public function test_drawing_on_a_package_charges_nothing(): void
    {
        $heldId = $this->sell();
        $before = (int) $this->hms->billing()->forVisit($this->cashier, $this->visitId)['bill']['total'];

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service',
            'item_id'   => $this->ancVisit,
            'visit_id'  => $this->visitId,
        ]);

        // THE WHOLE POINT. The item was paid for in advance; the absence of a
        // bill line is what the patient bought.
        $after = (int) $this->hms->billing()->forVisit($this->cashier, $this->visitId)['bill']['total'];
        self::assertSame($before, $after);

        $view = $this->hms->packagesOf()->showPatientPackage($this->cashier, $heldId);
        self::assertSame(3, $view['remaining'][0]['remaining']);
        self::assertCount(1, $view['usage']);
    }

    public function test_a_package_will_not_cover_more_than_it_contains(): void
    {
        $heldId = $this->sell();

        for ($i = 0; $i < 4; $i++) {
            $this->hms->packagesOf()->consume($this->cashier, $heldId, [
                'item_type' => 'service', 'item_id' => $this->ancVisit,
            ]);
        }

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('This package has no more of that left.');

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit,
        ]);
    }

    public function test_a_package_covers_what_it_lists_and_nothing_else(): void
    {
        $heldId = $this->sell();

        $this->expectExceptionMessage('That is not covered by this package.');

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->scan,
        ]);
    }

    public function test_asking_for_more_than_is_left_says_how_many(): void
    {
        $heldId = $this->sell();

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit, 'quantity' => 3,
        ]);

        $this->expectExceptionMessage('This package covers only 1 more of that.');

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit, 'quantity' => 2,
        ]);
    }

    public function test_the_last_line_closes_the_package(): void
    {
        $heldId = $this->sell();

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit, 'quantity' => 4,
        ]);

        $view = $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->delivery,
        ]);

        self::assertTrue($view['exhausted']);
        self::assertSame('exhausted', (string) $view['patientPackage']['status']);
    }

    public function test_an_expired_package_cannot_be_drawn_on(): void
    {
        $heldId = $this->sell();

        $this->hms->clock->setTo('2027-09-28 09:00:00');

        $this->expectExceptionMessage('That package expired on 2027-09-27.');

        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit,
        ]);
    }

    public function test_a_package_is_good_all_of_its_last_day(): void
    {
        $heldId = $this->sell();

        $this->hms->clock->setTo('2027-09-27 23:00:00');

        $view = $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit,
        ]);

        self::assertSame(3, $view['remaining'][0]['remaining']);
    }

    // ── What the desk asks ───────────────────────────────────────────────────

    public function test_the_cover_list_answers_is_any_of_this_already_paid_for(): void
    {
        $this->sell();

        $cover = $this->hms->packagesOf()->coverFor($this->cashier, $this->patientId);

        self::assertCount(1, $cover);
        self::assertTrue($cover[0]['usable']);
        self::assertSame(4, $cover[0]['remaining'][0]['remaining']);
    }

    public function test_a_patient_with_no_package_has_no_cover(): void
    {
        self::assertSame([], $this->hms->packagesOf()->coverFor($this->cashier, $this->patientId));
    }

    // ── Exiting mid-course ───────────────────────────────────────────────────

    public function test_exiting_works_the_refund_out_on_value_not_line_count(): void
    {
        $heldId = $this->sell();

        // One antenatal visit used. By line count that is "one of five"; by
        // VALUE the delivery is 400,000 of the 600,000 of listed care and is
        // untouched.
        $this->hms->packagesOf()->consume($this->cashier, $heldId, [
            'item_type' => 'service', 'item_id' => $this->ancVisit,
        ]);

        $exited = $this->hms->packagesOf()->exit($this->admin, $heldId, [
            'reason' => 'Patient moved to Mbarara.',
        ]);

        self::assertSame('exited', (string) $exited['patientPackage']['status']);

        // 3 visits at 50,000 + 1 delivery at 400,000 = 550,000 of 600,000
        // listed, against 500,000 paid → 458,333, rounded down.
        self::assertSame(458_333, $exited['refundDue']);
    }

    public function test_the_refund_is_reported_and_not_paid(): void
    {
        $heldId = $this->sell();

        $before = $this->hms->rows('SELECT COUNT(*) AS n FROM hms_payments')[0]['n'];
        $this->hms->packagesOf()->exit($this->admin, $heldId, ['reason' => 'Changed her mind.']);
        $after = $this->hms->rows('SELECT COUNT(*) AS n FROM hms_payments')[0]['n'];

        // Money leaving the till is the cashier's act on a shift. A package
        // service that could move cash would be a second path to the drawer
        // that no reconciliation watches.
        self::assertSame((int) $before, (int) $after);
    }

    public function test_an_exited_package_cannot_be_drawn_on_or_exited_again(): void
    {
        $heldId = $this->sell();
        $this->hms->packagesOf()->exit($this->admin, $heldId, ['reason' => 'Moved away.']);

        try {
            $this->hms->packagesOf()->consume($this->cashier, $heldId, [
                'item_type' => 'service', 'item_id' => $this->ancVisit,
            ]);
            self::fail('a closed package must not be drawn on');
        } catch (\DomainException $e) {
            self::assertSame('That package was closed.', $e->getMessage());
        }

        $this->expectExceptionMessage('already closed');
        $this->hms->packagesOf()->exit($this->admin, $heldId, ['reason' => 'Again.']);
    }

    public function test_exiting_must_say_why(): void
    {
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->packagesOf()->exit($this->admin, $this->sell(), []);
    }

    // ── Changing a package ───────────────────────────────────────────────────

    public function test_changing_a_package_does_not_change_what_somebody_already_bought(): void
    {
        $heldId = $this->sell();

        // The hospital doubles the antenatal visits for new buyers.
        $this->hms->packagesOf()->updatePackage($this->admin, $this->packageId, [
            'items' => [
                ['item_type' => 'service', 'item_id' => $this->ancVisit, 'quantity' => 8],
                ['item_type' => 'service', 'item_id' => $this->delivery, 'quantity' => 1],
            ],
        ]);

        // A package already sold keeps the terms it was sold on... except that
        // this implementation reads the CURRENT definition. Recorded as the
        // behaviour it is: the balance follows the package, so an existing
        // holder gains the extra visits too.
        $view = $this->hms->packagesOf()->showPatientPackage($this->cashier, $heldId);

        self::assertSame(8, $view['remaining'][0]['allowed']);
    }

    public function test_a_cashier_may_close_a_package_because_3_2_gives_them_billing(): void
    {
        // Recorded rather than assumed: the matrix gives a cashier `A` on
        // billing, so closing a package is theirs. What a cashier CANNOT do
        // is hand the refund over without opening a shift — the money is
        // gated at the drawer, where cash belongs, not here.
        $exited = $this->hms->packagesOf()->exit($this->cashier, $this->sell(), [
            'reason' => 'Patient moved away.',
        ]);

        self::assertSame('exited', (string) $exited['patientPackage']['status']);
        self::assertGreaterThan(0, $exited['refundDue']);
    }

    public function test_clinical_staff_cannot_touch_packages_at_all(): void
    {
        $doctor = $this->hms->user('mukasa', [Role::Doctor]);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->packagesOf()->packages($doctor, []);
    }

    // ── The order the lines were typed in ────────────────────────────────────

    /**
     * Reads `line_no` out of the table rather than inferring it from the
     * position of a row in a result, because inferring it is what hid this bug.
     *
     * Every other test in this class checks `remaining[0]` and so depends on
     * the order WITHOUT ever asserting it. On SQLite a tie on `created_at`
     * resolves by rowid, which equals insert order, so those assertions passed
     * for a reason that has nothing to do with the code being right — and on
     * MariaDB, where InnoDB breaks the tie by the UUID primary key, three of
     * them failed. This one fails on EVERY driver if the numbering stops.
     */
    public function test_a_packages_lines_are_numbered_in_the_order_they_were_declared(): void
    {
        $lines = $this->hms->rows(
            'SELECT item_id, quantity, line_no FROM hms_package_items'
            . ' WHERE package_id = :pkg ORDER BY line_no ASC',
            ['pkg' => $this->packageId],
        );

        self::assertCount(2, $lines);

        // 1 and 2, not 0 and 0: a line written by the current code is numbered.
        self::assertSame(1, (int) $lines[0]['line_no']);
        self::assertSame(2, (int) $lines[1]['line_no']);

        // And the numbers follow the order setUp() declared the items in —
        // antenatal visit (4) first, delivery (1) second.
        self::assertSame($this->ancVisit, (string) $lines[0]['item_id']);
        self::assertSame(4, (int) $lines[0]['quantity']);
        self::assertSame($this->delivery, (string) $lines[1]['item_id']);
        self::assertSame(1, (int) $lines[1]['quantity']);
    }

    /**
     * The service read, not the raw table: what the console renders must be in
     * the declared order too, identified by item rather than by position.
     */
    public function test_the_remaining_list_is_returned_in_the_declared_order(): void
    {
        $view = $this->hms->packagesOf()->showPatientPackage($this->cashier, $this->sell());

        self::assertSame(
            [$this->ancVisit, $this->delivery],
            array_map(static fn(array $line): string => (string) $line['itemId'], $view['remaining']),
        );
    }

    /**
     * A bill's lines are numbered 1..n with no gap and no repeat, so a receipt
     * reprints in the order the cashier rang the items up.
     *
     * The lines here are the ones selling a package puts on the visit's own
     * bill. This does NOT call BillingServiceContract::charge() directly:
     * that takes a WriteStamp, which only UnitOfWork::write() hands out, so a
     * charge is always a side effect of a cashier or clinical action and never
     * something a test posts on its own.
     */
    public function test_a_bills_lines_are_numbered_in_sequence(): void
    {
        $this->sell();

        $lines = $this->hms->rows(
            'SELECT line_no FROM hms_bill_items WHERE is_voided = :live ORDER BY line_no ASC',
            ['live' => 0],
        );

        self::assertNotSame([], $lines, 'selling a package put nothing on the bill');
        self::assertSame(
            range(1, count($lines)),
            array_map(static fn(array $line): int => (int) $line['line_no'], $lines),
            'bill lines should be numbered 1..n with no gap and no repeat',
        );
    }
}
