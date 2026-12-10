<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Buying, storing and counting, against the real schema.
 *
 * The two claims worth proving here:
 *
 *   • a transfer moves stock BETWEEN stores and changes the hospital's total
 *     by nothing, because nothing entered or left the building;
 *   • a ward that receives eighteen of twenty reports a discrepancy, rather
 *     than absorbing two boxes into its next stock take.
 */
final class ProcurementTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $pharmacy;

    private string $vendorId;
    private string $mainStore;
    private string $dispensary;
    private string $medicineId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_procure', '2026-12-01 09:00:00');

        $this->admin    = $this->hms->user('batte', [Role::Admin]);
        $this->pharmacy = $this->hms->user('achan', [Role::Pharmacy]);

        $this->vendorId = (string) $this->hms->procurement()->createVendor($this->admin, [
            'code' => 'ABC', 'name' => 'Abacus Pharma', 'payment_terms_days' => 45,
        ])['id'];

        $this->mainStore = (string) $this->hms->procurement()->createLocation($this->admin, [
            'code' => 'MAIN', 'name' => 'Main store', 'location_type' => 'main_store', 'is_default' => true,
        ])['id'];

        $this->dispensary = (string) $this->hms->procurement()->createLocation($this->admin, [
            'code' => 'DISP', 'name' => 'Dispensary', 'location_type' => 'pharmacy',
        ])['id'];

        $this->medicineId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Amoxicillin 500mg', 'unit' => 'capsule', 'sell_price' => 500, 'buy_price' => 300,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function onHand(): int
    {
        foreach ($this->hms->stock()->report($this->admin, []) as $row) {
            if ((string) $row['id'] === $this->medicineId) {
                return (int) $row['onHand'];
            }
        }

        return 0;
    }

    /** @return string the purchase order id, approved and ready to receive */
    private function approvedOrder(int $quantity = 100, int $unitCost = 300): string
    {
        $order = $this->hms->procurement()->createPurchaseOrder($this->pharmacy, [
            'vendor_id' => $this->vendorId,
            'items'     => [['medicine_id' => $this->medicineId, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]);

        $id = (string) $order['order']['id'];
        $this->hms->procurement()->submitPurchaseOrder($this->pharmacy, $id, []);
        $this->hms->procurement()->approvePurchaseOrder($this->admin, $id, []);

        return $id;
    }

    // ── Purchase orders ──────────────────────────────────────────────────────

    public function test_an_order_gets_a_number_and_totals_its_lines(): void
    {
        $order = $this->hms->procurement()->createPurchaseOrder($this->pharmacy, [
            'vendor_id' => $this->vendorId,
            'items'     => [['medicine_id' => $this->medicineId, 'quantity' => 200, 'unit_cost' => 250]],
        ]);

        self::assertStringStartsWith('RS-PO', (string) $order['order']['po_no']);
        self::assertSame('draft', (string) $order['order']['status']);
        self::assertSame(50_000, (int) $order['order']['total_amount']);
        self::assertSame('Amoxicillin 500mg', (string) $order['items'][0]['medicine_name']);
    }

    public function test_a_delivery_cannot_be_booked_against_an_unapproved_order(): void
    {
        $order = $this->hms->procurement()->createPurchaseOrder($this->pharmacy, [
            'vendor_id' => $this->vendorId,
            'items'     => [['medicine_id' => $this->medicineId, 'quantity' => 100]],
        ]);

        // Receiving against a draft would let anybody bring stock in — and a
        // cost price with it — without anybody who may spend money agreeing.
        $this->expectExceptionMessage('a delivery can only be booked against an approved one');

        $this->hms->procurement()->receiveDelivery($this->pharmacy, (string) $order['order']['id'], [
            'items' => [['item_id' => (string) $order['items'][0]['id'], 'quantity' => 10]],
        ]);
    }

    public function test_a_delivery_creates_a_batch_and_moves_the_stock(): void
    {
        $orderId = $this->approvedOrder();
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        self::assertSame(0, $this->onHand());

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [[
                'item_id'    => (string) $items[0]['id'],
                'quantity'   => 100,
                'batch_no'   => 'AM-2026-11',
                'expires_on' => '2028-06-30',
                'unit_cost'  => 280,
            ]],
        ]);

        self::assertSame(100, $this->onHand());

        $batches = $this->hms->procurement()->batchesOf($this->pharmacy, $this->medicineId, []);
        self::assertCount(1, $batches);
        self::assertSame('AM-2026-11', (string) $batches[0]['batch_no']);
        self::assertSame(100, (int) $batches[0]['on_hand']);
        self::assertSame(280, (int) $batches[0]['unit_cost']);

        // FR-7.1: the catalogue's buy price follows the delivery.
        $medicine = $this->hms->catalog()->show($this->admin, CatalogKind::Medicine, $this->medicineId);
        self::assertSame(280, (int) ($medicine['item']['buy_price'] ?? $medicine['buy_price']));

        $order = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId);
        self::assertSame('received', (string) $order['order']['status']);
    }

    public function test_a_part_delivery_leaves_the_order_open(): void
    {
        $orderId = $this->approvedOrder(100);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 60]],
        ]);

        $order = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId);
        self::assertSame('part_received', (string) $order['order']['status']);
        self::assertSame(60, (int) $order['items'][0]['received_quantity']);

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 40]],
        ]);

        self::assertSame('received',
            (string) $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['order']['status']);
        self::assertSame(100, $this->onHand());
    }

    public function test_over_delivery_is_refused_rather_than_absorbed(): void
    {
        $orderId = $this->approvedOrder(100);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        // A supplier who sent more than was ordered has sent somebody else's
        // stock, and booking it in makes it the hospital's problem to pay for.
        $this->expectExceptionMessage('100 ordered, 0 already delivered. 150 more is too many.');

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 150]],
        ]);
    }

    public function test_expired_stock_is_not_booked_in(): void
    {
        $orderId = $this->approvedOrder();
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        $this->expectExceptionMessage('expired on 2026-11-01');

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [[
                'item_id' => (string) $items[0]['id'], 'quantity' => 10, 'expires_on' => '2026-11-01',
            ]],
        ]);
    }

    public function test_the_pharmacy_cannot_approve_its_own_order(): void
    {
        $order = $this->hms->procurement()->createPurchaseOrder($this->pharmacy, [
            'vendor_id' => $this->vendorId,
            'items'     => [['medicine_id' => $this->medicineId, 'quantity' => 100]],
        ]);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->procurement()->approvePurchaseOrder($this->pharmacy, (string) $order['order']['id'], []);
    }

    // ── Batches and expiry ───────────────────────────────────────────────────

    public function test_the_expiry_report_shows_what_is_still_on_the_shelf(): void
    {
        $orderId = $this->approvedOrder(100);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [[
                'item_id' => (string) $items[0]['id'], 'quantity' => 100,
                'batch_no' => 'SHORT', 'expires_on' => '2027-01-15',
            ]],
        ]);

        $expiring = $this->hms->procurement()->expiring($this->pharmacy, ['within_days' => 90]);

        self::assertCount(1, $expiring);
        self::assertSame('SHORT', (string) $expiring[0]['batch_no']);
        self::assertSame(45, $expiring[0]['daysToExpiry']);
        self::assertFalse($expiring[0]['hasExpired']);
        self::assertSame(100 * 300, $expiring[0]['valueAtCost']);
    }

    public function test_quarantining_a_batch_keeps_it_in_the_valuation(): void
    {
        $orderId = $this->approvedOrder(50);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];

        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 50, 'batch_no' => 'RECALL']],
        ]);

        $batchId = (string) $this->hms->procurement()->batchesOf($this->pharmacy, $this->medicineId, [])[0]['id'];

        $this->hms->procurement()->quarantineBatch($this->admin, $batchId, [
            'quarantined' => true,
            'reason'      => 'Manufacturer recall notice 2026/114.',
        ]);

        // Quarantined stock is still on the shelf and still in the valuation —
        // it is a flag, not a deletion.
        self::assertSame(50, $this->onHand());

        $batch = $this->hms->procurement()->batchesOf($this->pharmacy, $this->medicineId, [])[0];
        self::assertTrue($batch['is_quarantined']);
    }

    // ── Transfers ────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: array<int, array<string, mixed>>} */
    private function dispatchedTransfer(int $requested = 20, int $issued = 20): array
    {
        $orderId = $this->approvedOrder(100);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 100]],
        ]);

        $transfer = $this->hms->procurement()->requestTransfer($this->pharmacy, [
            'from_location_id' => $this->mainStore,
            'to_location_id'   => $this->dispensary,
            'items'            => [['medicine_id' => $this->medicineId, 'quantity' => $requested]],
        ]);

        $id = (string) $transfer['transfer']['id'];
        $this->hms->procurement()->approveTransfer($this->admin, $id, []);

        $this->hms->procurement()->dispatchTransfer($this->pharmacy, $id, [
            'items' => [['item_id' => (string) $transfer['items'][0]['id'], 'issued_quantity' => $issued]],
        ]);

        return [$id, $this->hms->procurement()->showTransfer($this->pharmacy, $id)['items']];
    }

    public function test_a_transfer_moves_stock_between_stores_and_changes_the_total_by_nothing(): void
    {
        [$transferId, $items] = $this->dispatchedTransfer(20, 20);

        // IN TRANSIT the hospital really is twenty short: the boxes have left
        // the main store and nobody has confirmed they arrived. That is the
        // honest figure — holding the total at 100 until receipt would mean
        // stock that never arrives is never missing from anything.
        self::assertSame(80, $this->onHand(), 'stock on a trolley is in neither store');

        $this->hms->procurement()->acknowledgeTransfer($this->pharmacy, $transferId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'received_quantity' => 20]],
        ]);

        // Received in full, so the two legs cancel: nothing entered or left
        // the building, it only changed rooms.
        self::assertSame(100, $this->onHand());

        $transfer = $this->hms->procurement()->showTransfer($this->pharmacy, $transferId);
        self::assertSame('acknowledged', (string) $transfer['transfer']['status']);
        self::assertFalse($transfer['transfer']['has_discrepancy']);
    }

    public function test_receiving_fewer_than_were_sent_is_flagged_as_a_discrepancy(): void
    {
        // THE WHOLE REASON FOR FOUR STEPS. Twenty left, eighteen arrived.
        [$transferId, $items] = $this->dispatchedTransfer(20, 20);

        $this->hms->procurement()->acknowledgeTransfer($this->pharmacy, $transferId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'received_quantity' => 18]],
        ]);

        $transfer = $this->hms->procurement()->showTransfer($this->pharmacy, $transferId);

        self::assertTrue(
            $transfer['transfer']['has_discrepancy'],
            'the two boxes nobody can account for must be visible, not absorbed',
        );
        self::assertSame(20, (int) $transfer['items'][0]['issued_quantity']);
        self::assertSame(18, (int) $transfer['items'][0]['received_quantity']);

        // And the hospital really is two short — the ledger agrees with the
        // discrepancy rather than contradicting it.
        self::assertSame(98, $this->onHand());
    }

    public function test_a_line_nobody_reports_on_is_treated_as_not_arrived(): void
    {
        // Two medicines sent; the ward reports on one and says nothing about
        // the other. SILENCE IS NOT AGREEMENT — the unreported line is
        // recorded as nothing arrived, and the transfer is flagged.
        $second = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Paracetamol 500mg', 'unit' => 'tablet', 'sell_price' => 200, 'buy_price' => 100,
        ])['id'];

        $orderId = $this->approvedOrder(100);
        $poItems = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $poItems[0]['id'], 'quantity' => 100]],
        ]);

        $order2 = $this->hms->procurement()->createPurchaseOrder($this->pharmacy, [
            'vendor_id' => $this->vendorId,
            'items'     => [['medicine_id' => $second, 'quantity' => 50]],
        ]);
        $order2Id = (string) $order2['order']['id'];
        $this->hms->procurement()->approvePurchaseOrder($this->admin, $order2Id, []);
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $order2Id, [
            'items' => [['item_id' => (string) $order2['items'][0]['id'], 'quantity' => 50]],
        ]);

        $transfer = $this->hms->procurement()->requestTransfer($this->pharmacy, [
            'from_location_id' => $this->mainStore,
            'to_location_id'   => $this->dispensary,
            'items'            => [
                ['medicine_id' => $this->medicineId, 'quantity' => 20],
                ['medicine_id' => $second,           'quantity' => 10],
            ],
        ]);

        $transferId = (string) $transfer['transfer']['id'];
        $this->hms->procurement()->approveTransfer($this->admin, $transferId, []);
        $this->hms->procurement()->dispatchTransfer($this->pharmacy, $transferId, [
            'items' => [
                ['item_id' => (string) $transfer['items'][0]['id'], 'issued_quantity' => 20],
                ['item_id' => (string) $transfer['items'][1]['id'], 'issued_quantity' => 10],
            ],
        ]);

        $this->hms->procurement()->acknowledgeTransfer($this->pharmacy, $transferId, [
            'items' => [['item_id' => (string) $transfer['items'][0]['id'], 'received_quantity' => 20]],
        ]);

        $after = $this->hms->procurement()->showTransfer($this->pharmacy, $transferId);

        self::assertTrue($after['transfer']['has_discrepancy']);

        $byId = array_column($after['items'], null, 'id');
        self::assertSame(20, (int) $byId[(string) $transfer['items'][0]['id']]['received_quantity']);
        self::assertSame(0, (int) $byId[(string) $transfer['items'][1]['id']]['received_quantity'],
            'a line nobody mentioned did not arrive');
    }

    public function test_a_store_cannot_send_what_it_does_not_have(): void
    {
        $transfer = $this->hms->procurement()->requestTransfer($this->pharmacy, [
            'from_location_id' => $this->dispensary,
            'to_location_id'   => $this->mainStore,
            'items'            => [['medicine_id' => $this->medicineId, 'quantity' => 5]],
        ]);

        $id = (string) $transfer['transfer']['id'];
        $this->hms->procurement()->approveTransfer($this->admin, $id, []);

        // The main store having stock is no use when the boxes are supposed to
        // leave the dispensary.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('has only 0 in Dispensary');

        $this->hms->procurement()->dispatchTransfer($this->pharmacy, $id, [
            'items' => [['item_id' => (string) $transfer['items'][0]['id'], 'issued_quantity' => 5]],
        ]);
    }

    public function test_a_transfer_cannot_be_cancelled_once_it_is_on_a_trolley(): void
    {
        [$transferId] = $this->dispatchedTransfer();

        $this->expectExceptionMessage('The stock has already left.');

        $this->hms->procurement()->cancelTransfer($this->admin, $transferId, [
            'reason' => 'Changed our minds.',
        ]);
    }

    public function test_a_transfer_has_to_go_somewhere_else(): void
    {
        $this->expectExceptionMessage('has to go somewhere else');

        $this->hms->procurement()->requestTransfer($this->pharmacy, [
            'from_location_id' => $this->mainStore,
            'to_location_id'   => $this->mainStore,
            'items'            => [['medicine_id' => $this->medicineId, 'quantity' => 5]],
        ]);
    }

    // ── Stock takes ──────────────────────────────────────────────────────────

    public function test_a_stock_take_freezes_what_the_system_believed(): void
    {
        $orderId = $this->approvedOrder(100);
        $items   = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $items[0]['id'], 'quantity' => 100]],
        ]);

        $count = $this->hms->procurement()->startStockCount($this->pharmacy, []);

        self::assertStringStartsWith('RS-SC', (string) $count['count']['count_no']);
        self::assertSame('open', (string) $count['count']['status']);
        self::assertSame(100, (int) $count['items'][0]['system_quantity']);
    }

    public function test_approving_a_count_posts_the_adjustments(): void
    {
        $orderId = $this->approvedOrder(100);
        $poItems = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $poItems[0]['id'], 'quantity' => 100]],
        ]);

        $count   = $this->hms->procurement()->startStockCount($this->pharmacy, []);
        $countId = (string) $count['count']['id'];

        // Ninety-two on the shelf: eight short.
        $recorded = $this->hms->procurement()->recordCount($this->pharmacy, $countId, [
            'items' => [[
                'item_id'          => (string) $count['items'][0]['id'],
                'counted_quantity' => 92,
                'reason'           => 'Eight capsules broken in the blister pack.',
            ]],
        ]);

        self::assertSame('counted', (string) $recorded['count']['status']);
        self::assertSame(-8, $recorded['summary']['variance']);
        self::assertSame(8, $recorded['summary']['shortage']);
        self::assertSame(2_400, $recorded['summary']['lossValue']);

        // Nothing has moved yet — a count in progress is a worksheet.
        self::assertSame(100, $this->onHand());

        $this->hms->procurement()->approveStockCount($this->admin, $countId, []);

        self::assertSame(92, $this->onHand(), 'the ledger follows the count only once it is approved');
    }

    public function test_a_count_cannot_be_approved_before_it_is_counted(): void
    {
        $count = $this->hms->procurement()->startStockCount($this->pharmacy, []);

        $this->expectExceptionMessage('has to be counted before it is approved');

        $this->hms->procurement()->approveStockCount($this->admin, (string) $count['count']['id'], []);
    }

    public function test_a_discrepancy_worth_reviewing_must_say_why(): void
    {
        $orderId = $this->approvedOrder(100);
        $poItems = $this->hms->procurement()->showPurchaseOrder($this->pharmacy, $orderId)['items'];
        $this->hms->procurement()->receiveDelivery($this->pharmacy, $orderId, [
            'items' => [['item_id' => (string) $poItems[0]['id'], 'quantity' => 100]],
        ]);

        $count = $this->hms->procurement()->startStockCount($this->pharmacy, []);

        // Thirty of a hundred missing: a third of the stock, and no reason.
        $this->expectExceptionMessageMatches('/Say why before this is posted/');

        $this->hms->procurement()->recordCount($this->pharmacy, (string) $count['count']['id'], [
            'items' => [['item_id' => (string) $count['items'][0]['id'], 'counted_quantity' => 70]],
        ]);
    }

    public function test_the_pharmacy_cannot_approve_its_own_stock_take(): void
    {
        $count = $this->hms->procurement()->startStockCount($this->pharmacy, []);
        $this->hms->procurement()->recordCount($this->pharmacy, (string) $count['count']['id'], [
            'items' => [['item_id' => (string) $count['items'][0]['id'], 'counted_quantity' => 0]],
        ]);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->procurement()->approveStockCount($this->pharmacy, (string) $count['count']['id'], []);
    }

    // ── Stores ───────────────────────────────────────────────────────────────

    public function test_a_branch_has_exactly_one_default_store(): void
    {
        $this->hms->procurement()->updateLocation($this->admin, $this->dispensary, ['is_default' => true]);

        $defaults = array_values(array_filter(
            $this->hms->procurement()->locations($this->admin, []),
            static fn(array $l): bool => $l['is_default'] === true,
        ));

        // Two would mean the pharmacy sold from whichever the query returned
        // first.
        self::assertCount(1, $defaults);
        self::assertSame('Dispensary', (string) $defaults[0]['name']);
    }
}
