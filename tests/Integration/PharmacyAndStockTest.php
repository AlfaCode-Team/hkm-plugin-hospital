<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 9.4, acceptance criterion two:
 *
 *   "A medicine-only customer can be sold to at the POS and stock reduces
 *    correctly."
 *
 * Plus 5.7's stock rules and FR-8.5's void, which is the one that has to put
 * the stock back.
 */
final class PharmacyAndStockTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $attendant;
    private string $paracetamol;
    private string $amoxicillin;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_pos');
        $this->admin = $this->hms->user('batte', [Role::Admin]);

        $attendant       = $this->hms->user('achan', [Role::Pharmacy]);
        $this->attendant = $attendant->withShift(
            (string) $this->hms->shifts()->open($attendant, ['opening_float' => 20_000])['id'],
        );

        $this->paracetamol = $this->medicine('Paracetamol', buy: 100, sell: 200, reorder: 50);
        $this->amoxicillin = $this->medicine('Amoxicillin', buy: 300, sell: 600, reorder: 10);

        $this->hms->stock()->receive($this->admin, [
            'medicine_id'   => $this->paracetamol,
            'movement_type' => 'opening',
            'quantity'      => 200,
            'unit_cost'     => 100,
        ]);
        $this->hms->stock()->receive($this->admin, [
            'medicine_id' => $this->amoxicillin,
            'quantity'    => 15,
            'unit_cost'   => 300,
        ]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_a_counter_customer_is_sold_to_and_the_stock_reduces(): void
    {
        $sale = $this->hms->pharmacy()->sell($this->attendant, [
            'customer_name' => 'Walk-in customer',
            'lines'         => [
                ['medicine_id' => $this->paracetamol, 'quantity' => 10],
                ['medicine_id' => $this->amoxicillin, 'quantity' => 5],
            ],
            'tendered' => 10_000,
        ]);

        // 10 × 200 + 5 × 600 = 5,000.
        self::assertSame(5_000, (int) $sale['bill']['total']);
        self::assertSame(5_000, $sale['change']);
        self::assertSame('cleared', $sale['bill']['status']);

        // FR-8.1: no visit, no patient record. That nullability IS the feature.
        self::assertNull($sale['bill']['visit_id']);
        self::assertTrue($sale['bill']['is_counter_sale']);

        self::assertSame(190, $this->onHand($this->paracetamol));
        self::assertSame(10, $this->onHand($this->amoxicillin));

        // FR-8.3: "print an 80mm receipt".
        self::assertStringContainsString('UGX 5,000', $sale['receipt']['text']);
        self::assertStringContainsString('Paracetamol', $sale['receipt']['text']);
        self::assertSame(48, $sale['receipt']['width']);
    }

    public function test_a_sale_beyond_the_shelf_is_refused_and_leaves_nothing_behind(): void
    {
        // FR-7.6, and 7.3's "A half-saved sale must never exist": the refusal
        // happens inside the transaction, so no bill, no payment, no movement.
        $billsBefore = \count($this->hms->rows('SELECT id FROM hms_bills'));

        try {
            $this->hms->pharmacy()->sell($this->attendant, [
                'lines' => [['medicine_id' => $this->amoxicillin, 'quantity' => 50]],
            ]);
            self::fail('a sale of 50 from a shelf of 15 should have been refused');
        } catch (\DomainException $e) {
            self::assertStringContainsString('only 15 in stock', $e->getMessage());
        }

        self::assertSame($billsBefore, \count($this->hms->rows('SELECT id FROM hms_bills')));
        self::assertSame(15, $this->onHand($this->amoxicillin), 'stock moved on a refused sale');
    }

    public function test_one_medicine_on_two_lines_is_checked_against_the_total(): void
    {
        // Otherwise each line passes against the same stock and the cart as a
        // whole empties a shelf that could not cover it.
        $this->expectException(\DomainException::class);

        $this->hms->pharmacy()->sell($this->attendant, [
            'lines' => [
                ['medicine_id' => $this->amoxicillin, 'quantity' => 10],
                ['medicine_id' => $this->amoxicillin, 'quantity' => 10],
            ],
        ]);
    }

    public function test_voiding_a_sale_puts_the_stock_back(): void
    {
        // FR-8.5: "Must void a sale only with a reason and an admin approval;
        // stock is restored on void."
        $sale = $this->hms->pharmacy()->sell($this->attendant, [
            'lines' => [['medicine_id' => $this->paracetamol, 'quantity' => 30]],
        ]);

        self::assertSame(170, $this->onHand($this->paracetamol));

        $billId = (string) $sale['bill']['id'];

        // The attendant alone cannot: it needs an administrator.
        try {
            $this->hms->pharmacy()->voidSale($this->attendant, $billId, ['reason' => 'Wrong medicine handed over']);
            self::fail('a pharmacy attendant should not be able to void a sale alone');
        } catch (ServiceException $e) {
            self::assertStringContainsString('administrator', $e->getMessage());
        }

        $this->hms->pharmacy()->voidSale($this->admin, $billId, ['reason' => 'Wrong medicine handed over']);

        self::assertSame(200, $this->onHand($this->paracetamol), 'the stock was not restored');

        $bill = $this->hms->billing()->show($this->admin, $billId);

        self::assertSame('voided', $bill['bill']['status']);
        self::assertSame(0, (int) $bill['bill']['paid'], 'the payment should have been voided with it');

        // 6.1: voided, not deleted. The row and its movements are all still
        // there, which is what an auditor reads and what syncs (SYNC-8).
        $movements = $this->hms->rows(
            'SELECT movement_type FROM hms_stock_movements WHERE medicine_id = :m ORDER BY created_at, rev, id',
            ['m' => $this->paracetamol],
        );

        self::assertSame(['opening', 'sale', 'void'], array_column($movements, 'movement_type'));
    }

    public function test_a_void_without_a_reason_is_refused(): void
    {
        $sale = $this->hms->pharmacy()->sell($this->attendant, [
            'lines' => [['medicine_id' => $this->paracetamol, 'quantity' => 1]],
        ]);

        // A blank reason in an audit log records that something happened and
        // nothing about why.
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->pharmacy()->voidSale($this->admin, (string) $sale['bill']['id'], ['reason' => '']);
    }

    public function test_a_held_cart_is_resumed_at_the_current_price(): void
    {
        // FR-8.4. A queue forms and somebody has forgotten their money.
        $cart = $this->hms->pharmacy()->holdCart($this->attendant, [
            'label' => 'the lady in blue',
            'lines' => [['medicine_id' => $this->paracetamol, 'quantity' => 4]],
        ]);

        self::assertSame(800, (int) $cart['total']);
        self::assertCount(1, $this->hms->pharmacy()->heldCarts($this->attendant));

        // Nothing is sold and no stock has moved.
        self::assertSame(200, $this->onHand($this->paracetamol));

        // The price goes up over lunch.
        $this->hms->catalog()->update($this->admin, CatalogKind::Medicine, $this->paracetamol, ['sell_price' => 250]);

        $resumed = $this->hms->pharmacy()->resumeCart($this->attendant, (string) $cart['id']);

        self::assertSame(1_000, $resumed['total'], 'a resumed cart must charge the current price');

        $sale = $this->hms->pharmacy()->sell($this->attendant, [
            'cart_id' => (string) $cart['id'],
            'lines'   => [['medicine_id' => $this->paracetamol, 'quantity' => 4]],
        ]);

        self::assertSame(1_000, (int) $sale['bill']['total']);
        self::assertCount(0, $this->hms->pharmacy()->heldCarts($this->attendant), 'the cart should be closed');
    }

    public function test_a_price_change_is_recorded_in_the_history_and_the_audit_log(): void
    {
        // FR-6.5 and 3.4.
        $this->hms->catalog()->update($this->admin, CatalogKind::Medicine, $this->paracetamol, ['sell_price' => 250]);

        $history = $this->hms->catalog()->priceHistory($this->admin, CatalogKind::Medicine, $this->paracetamol);

        // The opening price is recorded too, so the history is complete from
        // the item's first day rather than from its first CHANGE.
        self::assertCount(3, $history, 'expected: opening buy, opening sell, and the rise');

        $rise = $history[0];
        self::assertSame('sell_price', $rise['field']);
        self::assertSame(200, (int) $rise['old_price']);
        self::assertSame(250, (int) $rise['new_price']);
    }

    public function test_an_adjustment_needs_a_reason_and_appears_in_the_audit_log(): void
    {
        // FR-7.5: "with a mandatory reason, logged to the audit trail."
        try {
            $this->hms->stock()->adjust($this->admin, [
                'medicine_id' => $this->paracetamol,
                'quantity'    => -5,
            ]);
            self::fail('an adjustment without a reason should be refused');
        } catch (\Throwable $e) {
            self::assertStringContainsString('Say why', $e->getMessage());
        }

        $this->hms->stock()->adjust($this->admin, [
            'medicine_id' => $this->paracetamol,
            'quantity'    => -5,
            'reason'      => 'Damaged in the store room',
        ]);

        self::assertSame(195, $this->onHand($this->paracetamol));

        $audit = $this->hms->admin()->auditLog($this->hms->owner, ['action' => 'stock.adjusted']);

        self::assertCount(1, $audit['data']);
        self::assertSame('Damaged in the store room', $audit['data'][0]['details']['reason']);
        self::assertSame(200, $audit['data'][0]['details']['was']);
        self::assertSame(195, $audit['data'][0]['details']['now']);
    }

    public function test_an_adjustment_cannot_take_a_shelf_below_zero(): void
    {
        $this->expectExceptionMessageMatches('/below zero/');

        $this->hms->stock()->adjust($this->admin, [
            'medicine_id' => $this->amoxicillin,
            'quantity'    => -100,
            'reason'      => 'Stock take',
        ]);
    }

    public function test_the_stock_report_shows_on_hand_value_and_low_stock(): void
    {
        // FR-7.3 and FR-7.4, and 8.2's stock status report.
        $this->hms->pharmacy()->sell($this->attendant, [
            'lines' => [['medicine_id' => $this->amoxicillin, 'quantity' => 8]],
        ]);

        $report = $this->hms->stock()->report($this->admin, []);
        $byName = [];

        foreach ($report as $row) {
            $byName[$row['name']] = $row;
        }

        self::assertSame(7, $byName['Amoxicillin']['onHand']);
        self::assertSame(8, $byName['Amoxicillin']['sold']);
        // Valued at COST (300), not at the selling price.
        self::assertSame(2_100, $byName['Amoxicillin']['stockValue']);
        self::assertTrue($byName['Amoxicillin']['isLow'], '7 is at or below the reorder level of 10');
        self::assertFalse($byName['Paracetamol']['isLow']);

        self::assertCount(1, $this->hms->stock()->lowStock($this->admin));
    }

    public function test_dropping_below_the_reorder_level_raises_an_in_app_notice(): void
    {
        // 5.12: "Admin and Owner: low stock". In-app only — no SMS, no email,
        // no running cost.
        $this->hms->pharmacy()->sell($this->attendant, [
            'lines' => [['medicine_id' => $this->amoxicillin, 'quantity' => 8]],
        ]);

        $notices = $this->hms->admin()->notifications($this->attendant);
        $kinds   = array_column($notices, 'kind');

        self::assertContains('stock.low', $kinds);
    }

    public function test_a_sale_without_an_open_shift_is_refused(): void
    {
        // 3.3: cash is counted per shift. A sale with no shift cannot appear on
        // any reconciliation, so the drawer it went into can never be balanced.
        $noShift = $this->hms->user('idle', [Role::Pharmacy]);

        $this->expectExceptionMessageMatches('/Open your shift/');

        $this->hms->pharmacy()->sell($noShift, [
            'lines' => [['medicine_id' => $this->paracetamol, 'quantity' => 1]],
        ]);
    }

    private function medicine(string $name, int $buy, int $sell, int $reorder): string
    {
        return (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name'          => $name,
            'unit'          => 'tablet',
            'buy_price'     => $buy,
            'sell_price'    => $sell,
            'reorder_level' => $reorder,
        ])['id'];
    }

    private function onHand(string $medicineId): int
    {
        return $this->hms->stock()->movements($this->admin, $medicineId, [])['onHand'];
    }
}
