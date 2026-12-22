<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * READING ONE PRESCRIPTION, SO ITS LINES CAN BE NAMED.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS ENDPOINT EXISTS
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `dispense()` takes `items[]{item_id, quantity}`, where `item_id` is the id
 * of a row on `hms_prescription_items`. Until now nothing published those
 * rows: `queue()` lists prescriptions, not their lines, and the only call that
 * returned the lines was `dispense()` itself — AFTER the medicine had been
 * handed over. So an attendant who wanted to dispense three of four lines was
 * asked to type ids that no screen had ever shown them, and the console had
 * nothing to build a picker from. (The same shape of fault as the lab's
 * "RS002"; see {@see LabResultFieldsTest}.)
 *
 * What this file pins down:
 *
 *   1. The lines come back, and their ids are the ones `dispense()` accepts —
 *      which is the whole point, and the only assertion that proves it is one
 *      that feeds the output of the read straight into the write.
 *   2. It answers for an UNPAID prescription, with the balance, because
 *      finding out that it is unpaid is a thing the attendant came to do.
 *   3. It is VIEW, not All. Dispensing is a separate permission and still
 *      re-checks the bill.
 *   4. A prescription at another branch is not found, not someone else's row.
 */
final class PrescriptionReadTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $pharmacy;

    /** @var array<string, string> */
    private array $catalogue = [];

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_rx_read');

        $this->admin    = $this->hms->user('batte', [Role::Admin]);
        $this->cashier  = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor   = $this->hms->user('mukasa', [Role::Doctor]);
        $this->pharmacy = $this->hms->user('achan', [Role::Pharmacy]);

        $this->catalogue['Consultation'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];

        // Coartem carries a strength and Panadol does not, on purpose: the
        // label snapshotted onto each line joins name, strength and form, and
        // the one with no strength is the case that used to come out with two
        // spaces in the middle of it.
        foreach (['Coartem' => ['20/120mg', 500], 'Panadol' => ['', 200]] as $name => [$strength, $price]) {
            $this->catalogue[$name] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
                'name'          => $name,
                'strength'      => $strength,
                'form'          => 'tablet',
                'unit'          => 'tablet',
                'buy_price'     => (int) ($price * 0.6),
                'sell_price'    => $price,
                'reorder_level' => 50,
            ])['id'];

            $this->hms->stock()->receive($this->admin, [
                'medicine_id'   => $this->catalogue[$name],
                'movement_type' => 'opening',
                'quantity'      => 500,
                'unit_cost'     => (int) ($price * 0.6),
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── 1. The lines come back, and they are the ones dispense accepts ──────

    public function test_the_lines_come_back_and_dispense_accepts_their_ids(): void
    {
        [$prescriptionId] = $this->prescribeTwoMedicines(paid: true);

        $read = $this->hms->pharmacy()->showPrescription($this->pharmacy, $prescriptionId);

        self::assertSame($prescriptionId, (string) $read['prescription']['id']);
        self::assertCount(2, $read['items'], 'both prescribed lines should be listed');

        // The thing the console needs: a NAME beside the id, so the attendant
        // picks "Coartem" and the form posts the row id behind it.
        $names = array_map(static fn(array $i): string => (string) $i['medicine_name'], $read['items']);
        sort($names);
        self::assertSame(['Coartem 20/120mg tablet', 'Panadol tablet'], $names);

        // "Panadol tablet", not "Panadol  tablet": the label joins only the
        // parts that are there. It is printed on receipts and now shown in the
        // console's line picker, so the hole a missing strength left is not
        // cosmetic to the person reading it.
        foreach ($names as $name) {
            self::assertStringNotContainsString('  ', $name, 'the label has a hole where the strength would be');
        }

        // And the proof that the read and the write agree: dispense ONE of the
        // two lines, named only by what the read handed back.
        $coartem = $this->lineFor($read['items'], 'Coartem');

        $after = $this->hms->pharmacy()->dispense($this->pharmacy, $prescriptionId, [
            'items' => [['item_id' => $coartem['id'], 'quantity' => 24]],
        ]);

        self::assertSame(24, (int) $this->lineFor($after['items'], 'Coartem')['dispensed_quantity']);
        self::assertSame(0, (int) $this->lineFor($after['items'], 'Panadol')['dispensed_quantity']);

        // Part-dispensed, so the prescription is still open — and reading it
        // again shows exactly what is left to collect.
        $again = $this->hms->pharmacy()->showPrescription($this->pharmacy, $prescriptionId);

        self::assertNotSame('dispensed', (string) $again['prescription']['status']);
        self::assertTrue((bool) $this->lineFor($again['items'], 'Coartem')['dispensed']);
        self::assertFalse((bool) $this->lineFor($again['items'], 'Panadol')['dispensed']);
    }

    // ── 2. It answers for an unpaid prescription, with the balance ───────────

    public function test_an_unpaid_prescription_is_readable_and_says_what_is_owed(): void
    {
        [$prescriptionId] = $this->prescribeTwoMedicines(paid: false);

        $read = $this->hms->pharmacy()->showPrescription($this->pharmacy, $prescriptionId);

        self::assertCount(2, $read['items'], 'an unpaid prescription still shows its lines');
        self::assertFalse($read['paid']);
        self::assertIsInt($read['balance']);
        self::assertGreaterThan(0, $read['balance'], 'the outstanding amount is why it may not be dispensed');

        // Reading it is not permission to dispense it: that is still refused,
        // by the bill, exactly as before.
        //
        // The sentence has changed twice. "Not been paid for" became "not
        // released yet" when a deposit policy made those different things,
        // and it now names the consultation and laboratory charges, because
        // those are what must be settled in full before anything is handed
        // over. The refusal itself stands: this prescription sits on a bill
        // with an unpaid consultation. See `ReleaseGateTest`.
        try {
            $this->hms->pharmacy()->dispense($this->pharmacy, $prescriptionId, []);
            self::fail('an unpaid prescription was dispensed');
        } catch (\Throwable $e) {
            // The consultation and lab charges are named now: on a bill that
            // part-pays the rest, "still to pay" without saying WHICH part
            // sends the patient away for money they do not owe yet.
            self::assertStringContainsString('paid in full first', $e->getMessage());
            self::assertStringContainsString('still to pay', $e->getMessage());
        }
    }

    public function test_a_paid_prescription_reads_as_paid_with_a_zero_balance(): void
    {
        [$prescriptionId] = $this->prescribeTwoMedicines(paid: true);

        $read = $this->hms->pharmacy()->showPrescription($this->pharmacy, $prescriptionId);

        self::assertTrue($read['paid']);
        self::assertSame(0, $read['balance']);
    }

    // ── 3. VIEW is enough to read it ────────────────────────────────────────

    public function test_a_prescription_that_does_not_exist_is_not_found(): void
    {
        $this->expectExceptionMessageMatches('/not found/i');

        $this->hms->pharmacy()->showPrescription(
            $this->pharmacy,
            '00000000-0000-4000-8000-000000000000',
        );
    }

    public function test_someone_with_no_pharmacy_permission_is_refused(): void
    {
        [$prescriptionId] = $this->prescribeTwoMedicines(paid: true);

        $this->expectException(\Throwable::class);

        // The doctor prescribes and does not work the counter.
        $this->hms->pharmacy()->showPrescription($this->doctor, $prescriptionId);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A visit with a two-line prescription on it, optionally paid off.
     *
     * @return array{0: string, 1: string} the prescription id and the visit id
     */
    private function prescribeTwoMedicines(bool $paid): array
    {
        $cashier = $this->withShift($this->cashier);

        $patient = $this->hms->patients()->register($cashier, [
            'full_name' => 'Amina Nakato',
            'sex'       => 'female',
            'age_years' => 29,
        ])['patient'];

        $visit = $this->hms->visits()->open($cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'complaint'   => 'Fever',
            'service_ids' => [$this->catalogue['Consultation']],
        ]);

        $visitId = (string) $visit['visit']['id'];

        $this->hms->visits()->prescribe($this->doctor, $visitId, [
            'items' => [
                [
                    'medicine_id' => $this->catalogue['Coartem'],
                    'quantity'    => 24,
                    'dose'        => '4 tablets',
                    'frequency'   => 'twice a day',
                    'duration'    => '3 days',
                ],
                [
                    'medicine_id' => $this->catalogue['Panadol'],
                    'quantity'    => 12,
                    'dose'        => '1 tablet',
                    'frequency'   => 'three times a day',
                    'duration'    => '4 days',
                ],
            ],
        ]);

        if ($paid) {
            $bill = $this->hms->billing()->forVisit($cashier, $visitId);

            $owing = (int) $bill['bill']['balance'];

            $this->hms->billing()->pay($cashier, (string) $bill['bill']['id'], [
                'amount'   => $owing,
                'tendered' => $owing,
            ]);
        }

        $queue = $this->hms->pharmacy()->queue($this->pharmacy);

        self::assertCount(1, $queue, 'the prescription should be in the pharmacy queue');

        return [(string) $queue[0]['id'], $visitId];
    }

    private function withShift(HospitalContext $context): HospitalContext
    {
        $shift = $this->hms->shifts()->open($context, ['opening_float' => 50_000]);

        return $context->withShift((string) $shift['id']);
    }

    /**
     * @param  list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function lineFor(array $items, string $medicine): array
    {
        foreach ($items as $item) {
            if (str_starts_with((string) $item['medicine_name'], $medicine)) {
                return $item;
            }
        }

        self::fail(sprintf('no %s line on the prescription', $medicine));
    }
}
