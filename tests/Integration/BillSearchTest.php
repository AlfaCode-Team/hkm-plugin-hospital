<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * FINDING A BILL WITH WHAT THE CASHIER ACTUALLY HAS.
 *
 * `listBills()` took a `patient_id` and a `visit_id` and nothing else — both
 * uuids — so the only way to find a bill was to already be holding the id of
 * a record it hangs off. A cashier at the window has a printed bill with a
 * number on it, or a name said out loud. Neither searched anything.
 *
 * `q` matches the bill number, the patient's name AS THE BILL SNAPSHOTTED IT,
 * and the visit number. The snapshot is the right column and not a shortcut
 * around a join: a bill should still be findable under the name it was raised
 * in after the patient record is corrected.
 */
final class BillSearchTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    /** @var array<string, string> */
    private array $catalogue = [];

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_bill_search');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        $this->catalogue['Consultation'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_a_bill_is_found_by_number_by_patient_and_by_visit(): void
    {
        $cashier = $this->withShift($this->cashier);

        [$aminaBill, $aminaVisit] = $this->billFor($cashier, 'Amina Nakato');
        [$josephBill]             = $this->billFor($cashier, 'Joseph Ssemakula');

        self::assertCount(2, $this->list($cashier, [])['data'], 'both bills exist');

        // By the number printed on the bill.
        $byNumber = $this->list($cashier, ['q' => (string) $aminaBill['bill_no']]);

        self::assertCount(1, $byNumber['data']);
        self::assertSame($aminaBill['id'], $byNumber['data'][0]['id']);
        self::assertSame(1, $byNumber['total'], 'the total must agree with the rows');

        // By a name said at the window — part of one, and in the wrong case.
        $byName = $this->list($cashier, ['q' => 'ssemak']);

        self::assertCount(1, $byName['data']);
        self::assertSame($josephBill['id'], $byName['data'][0]['id']);

        // By the visit number, which is on the card the patient carries.
        $byVisit = $this->list($cashier, ['q' => (string) $aminaVisit['visit_no']]);

        self::assertCount(1, $byVisit['data']);
        self::assertSame($aminaBill['id'], $byVisit['data'][0]['id']);

        // And a term that matches nothing is empty rather than everything — a
        // search that silently ignores its term looks exactly like one that
        // matched the lot.
        self::assertSame([], $this->list($cashier, ['q' => 'Nobody At All'])['data']);
        self::assertSame(0, $this->list($cashier, ['q' => 'Nobody At All'])['total']);
    }

    public function test_an_empty_term_does_not_narrow_anything(): void
    {
        $cashier = $this->withShift($this->cashier);

        $this->billFor($cashier, 'Amina Nakato');
        $this->billFor($cashier, 'Joseph Ssemakula');

        self::assertCount(2, $this->list($cashier, ['q' => ''])['data']);
        self::assertCount(2, $this->list($cashier, ['q' => '   '])['data'], 'a term of spaces is no term');
    }

    public function test_the_term_narrows_alongside_the_other_filters(): void
    {
        $cashier = $this->withShift($this->cashier);

        [$aminaBill] = $this->billFor($cashier, 'Amina Nakato');

        // Open, and it is: nothing has been paid.
        self::assertCount(1, $this->list($cashier, ['q' => 'Amina', 'status' => 'open'])['data']);

        // Settled, and it is not — so the term must not widen past the status.
        self::assertSame([], $this->list($cashier, ['q' => 'Amina', 'status' => 'cleared'])['data']);

        self::assertNotSame('', (string) $aminaBill['bill_no']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the bill and the visit */
    private function billFor(HospitalContext $cashier, string $name): array
    {
        $patient = $this->hms->patients()->register($cashier, ['full_name' => $name])['patient'];

        $visit = $this->hms->visits()->open($cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'complaint'   => 'Fever',
            'service_ids' => [$this->catalogue['Consultation']],
        ]);

        return [$visit['bill'], $visit['visit']];
    }

    /**
     * @param  array<string, mixed> $filters
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    private function list(HospitalContext $context, array $filters): array
    {
        return $this->hms->billing()->listBills($context, $filters);
    }

    private function withShift(HospitalContext $context): HospitalContext
    {
        $shift = $this->hms->shifts()->open($context, ['opening_float' => 50_000]);

        return $context->withShift((string) $shift['id']);
    }
}
