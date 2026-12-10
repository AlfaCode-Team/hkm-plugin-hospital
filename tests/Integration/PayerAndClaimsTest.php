<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Insurance and corporate billing, against the real schema.
 *
 * The claim this suite exists to make: **whatever the payer will not pay goes
 * back onto the patient's balance, immediately.** Attaching a payer, a short
 * approval and a rejection all run through one function, and each is tested
 * by reading the bill afterwards rather than by reading the claim.
 */
final class PayerAndClaimsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    private string $payerId;
    private string $schemeId;
    private string $consultationId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_payers', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        $this->payerId = (string) $this->hms->payers()->createPayer($this->admin, [
            'code'          => 'UAP',
            'name'          => 'UAP Insurance',
            'payer_type'    => 'insurance',
            'copay_percent' => 20,
        ])['id'];

        $this->schemeId = (string) $this->hms->payers()->createScheme($this->admin, [
            'payer_id' => $this->payerId,
            'code'     => 'GOLD',
            'name'     => 'Gold',
            // The scheme overrides the payer: 10%, not 20%.
            'copay_percent' => 10,
        ])['id'];

        $this->consultationId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 100_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** @return array{member: string, bill: string, patient: string} */
    private function patientOnCover(array $memberOverrides = []): array
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Grace Atim', 'sex' => 'female', 'age_years' => 31,
        ])['patient'];

        $member = $this->hms->payers()->registerMember($this->cashier, $memberOverrides + [
            'payer_id'   => $this->payerId,
            'scheme_id'  => $this->schemeId,
            'patient_id' => $patient['id'],
            'member_no'  => 'UAP-' . substr((string) $patient['id'], 0, 6),
        ]);

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => [$this->consultationId],
        ]);

        $bill = $this->hms->billing()->forVisit($this->cashier, (string) ($visit['visit']['id'] ?? $visit['id']));

        return [
            'member'  => (string) $member['id'],
            'bill'    => (string) $bill['bill']['id'],
            'patient' => (string) $patient['id'],
        ];
    }

    private function bill(string $billId): array
    {
        return $this->hms->billing()->show($this->cashier, $billId)['bill'];
    }

    // ── The split ────────────────────────────────────────────────────────────

    public function test_a_quote_answers_before_anything_is_written(): void
    {
        $case  = $this->patientOnCover();
        $quote = $this->hms->payers()->quote($this->cashier, $case['bill'], $case['member']);

        // The SCHEME's 10% wins over the payer's 20%.
        self::assertSame(10, $quote['copayPercent']);
        self::assertSame(10_000, $quote['patient']);
        self::assertSame(90_000, $quote['payer']);

        // Nothing was written: the patient still owes the whole bill.
        self::assertSame(100_000, (int) $this->bill($case['bill'])['balance']);
    }

    public function test_attaching_a_payer_leaves_the_patient_owing_only_the_copay(): void
    {
        $case = $this->patientOnCover();

        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);

        $bill = $this->bill($case['bill']);

        // THE POINT. The cashier collects 10,000, not 100,000, and no
        // arithmetic anywhere had to learn about insurance to get there.
        self::assertSame(100_000, (int) $bill['total']);
        self::assertSame(90_000, (int) $bill['paid']);
        self::assertSame(10_000, (int) $bill['balance']);
        self::assertSame(90_000, (int) $bill['payer_amount']);
        self::assertSame(10_000, (int) $bill['copay_amount']);
    }

    public function test_the_payers_money_never_enters_the_till(): void
    {
        $case = $this->patientOnCover();
        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);

        // `method = 'insurance'`, and the shift reconciliation filters on
        // `method = 'cash'` — so a drawer counted at the end of the day
        // balances against cash that is actually in it.
        $rows = $this->hms->rows(
            'SELECT method, amount, shift_id FROM hms_payments WHERE bill_id = :b',
            ['b' => $case['bill']],
        );

        self::assertCount(1, $rows);
        self::assertSame('insurance', (string) $rows[0]['method']);
        self::assertNull($rows[0]['shift_id'], 'insurance money is not on anybody\'s till');
    }

    public function test_a_second_payer_cannot_be_attached_to_the_same_bill(): void
    {
        $case = $this->patientOnCover();
        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);

        $this->expectExceptionMessage('already on a payer');

        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);
    }

    // ── The one mechanism ────────────────────────────────────────────────────

    public function test_a_rejected_claim_puts_the_whole_bill_back_on_the_patient(): void
    {
        $case  = $this->patientOnCover();
        $claim = $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);
        $claimId = (string) $claim['claim']['id'];

        self::assertSame(10_000, (int) $this->bill($case['bill'])['balance']);

        $this->hms->payers()->submitClaim($this->cashier, $claimId, ['reference' => 'UAP/2026/889']);

        $this->hms->payers()->decideClaim($this->admin, $claimId, [
            'status' => 'rejected',
            'notes'  => 'Member was not on cover on the date of service.',
        ]);

        // THE DEFECT THIS PREVENTS: without restating the payer's credit, the
        // patient goes home owing 10,000, the insurer pays nothing, and the
        // 90,000 is discovered at a reconciliation months later.
        $bill = $this->bill($case['bill']);
        self::assertSame(0, (int) $bill['paid']);
        self::assertSame(100_000, (int) $bill['balance']);
        self::assertSame(0, (int) $bill['payer_amount']);
    }

    public function test_a_short_approval_returns_only_the_difference(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()
            ->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']])['claim']['id'];

        $this->hms->payers()->submitClaim($this->cashier, $claimId, []);

        // They claimed 90,000 and the insurer allowed 60,000.
        $this->hms->payers()->decideClaim($this->admin, $claimId, [
            'status'          => 'partially_approved',
            'approved_amount' => 60_000,
            'notes'           => 'Consultation allowed at panel rate.',
        ]);

        $bill = $this->bill($case['bill']);
        self::assertSame(60_000, (int) $bill['paid']);
        self::assertSame(40_000, (int) $bill['balance'], 'the 30,000 shortfall falls to the patient');
    }

    public function test_a_payer_cannot_approve_more_than_was_claimed(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()
            ->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']])['claim']['id'];

        $this->expectExceptionMessage('cannot approve more than was claimed');

        $this->hms->payers()->decideClaim($this->admin, $claimId, [
            'status' => 'partially_approved', 'approved_amount' => 200_000, 'notes' => 'More than asked',
        ]);
    }

    public function test_a_claim_cannot_be_decided_twice(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()
            ->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']])['claim']['id'];

        $this->hms->payers()->decideClaim($this->admin, $claimId, ['status' => 'approved']);

        $this->expectExceptionMessage('already been decided');

        $this->hms->payers()->decideClaim($this->admin, $claimId, ['status' => 'rejected', 'notes' => 'changed mind']);
    }

    public function test_detaching_a_payer_returns_the_whole_balance(): void
    {
        $case = $this->patientOnCover();
        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);

        $this->hms->payers()->detachFromBill($this->admin, $case['bill'], [
            'reason' => 'Card turned out to belong to the sister.',
        ]);

        $bill = $this->bill($case['bill']);
        self::assertSame(100_000, (int) $bill['balance']);
        self::assertNull($bill['payer_id']);
    }

    // ── The cover limit ──────────────────────────────────────────────────────

    public function test_consumed_cover_follows_the_claim_and_comes_back_on_rejection(): void
    {
        $case = $this->patientOnCover(['cover_limit' => 500_000]);

        $claimId = (string) $this->hms->payers()
            ->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']])['claim']['id'];

        $cover = $this->hms->payers()->coverFor($this->cashier, $case['patient'])[0];
        self::assertSame(410_000, $cover['coverRemaining']);

        $this->hms->payers()->decideClaim($this->admin, $claimId, [
            'status' => 'rejected', 'notes' => 'Not a covered benefit.',
        ]);

        // A family whose claim was refused must get their cover back, or the
        // next member is turned away for a limit nobody actually spent.
        $cover = $this->hms->payers()->coverFor($this->cashier, $case['patient'])[0];
        self::assertSame(500_000, $cover['coverRemaining']);
    }

    public function test_a_limit_nearly_used_up_pushes_the_rest_onto_the_patient(): void
    {
        // 95,000 of cover left against a 100,000 bill with a 10% co-pay: the
        // payer's 90,000 fits, so nothing unusual happens.
        $case = $this->patientOnCover(['cover_limit' => 95_000]);
        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);
        self::assertSame(10_000, (int) $this->bill($case['bill'])['balance']);

        // A second patient with only 40,000 of cover: the payer takes 40,000
        // and the patient is told the other 60,000 AT THE DESK.
        $second = $this->patientOnCover(['cover_limit' => 40_000]);
        $quote  = $this->hms->payers()->quote($this->cashier, $second['bill'], $second['member']);

        self::assertSame(40_000, $quote['payer']);
        self::assertSame(60_000, $quote['patient']);
        self::assertTrue($quote['limited']);
        self::assertStringContainsString('falls to the patient', (string) $quote['note']);
    }

    public function test_an_expired_card_is_refused_with_the_date(): void
    {
        $case = $this->patientOnCover(['valid_to' => '2026-11-30']);

        $this->expectExceptionMessage('That cover expired on 2026-11-30.');

        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);
    }

    public function test_a_suspended_membership_is_refused(): void
    {
        $case = $this->patientOnCover();
        $this->hms->payers()->updateMember($this->cashier, $case['member'], ['status' => 'suspended']);

        $this->expectExceptionMessage('That membership is suspended.');

        $this->hms->payers()->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']]);
    }

    public function test_the_credit_limit_is_checked_at_reception_not_at_the_claim(): void
    {
        $this->hms->payers()->updatePayer($this->admin, $this->payerId, ['credit_limit' => 50_000]);

        $first = $this->patientOnCover();
        $this->hms->payers()->attachToBill($this->cashier, $first['bill'], ['member_id' => $first['member']]);

        // 90,000 now outstanding against a 50,000 limit. The next patient is
        // stopped HERE — the only moment anybody can still ask for cash.
        $second = $this->patientOnCover();

        $this->expectExceptionMessage('is at its credit limit');

        $this->hms->payers()->attachToBill($this->cashier, $second['bill'], ['member_id' => $second['member']]);
    }

    // ── Dependants ───────────────────────────────────────────────────────────

    public function test_a_dependant_must_hang_off_a_principal_of_the_same_payer(): void
    {
        $case  = $this->patientOnCover();
        $child = $this->hms->patients()->register($this->cashier, ['full_name' => 'Child Atim'])['patient'];

        $other = (string) $this->hms->payers()->createPayer($this->admin, [
            'code' => 'JUB', 'name' => 'Jubilee',
        ])['id'];

        $this->expectExceptionMessage('not on this payer');

        $this->hms->payers()->registerMember($this->cashier, [
            'payer_id'            => $other,
            'patient_id'          => $child['id'],
            'member_no'           => 'JUB-1',
            'principal_member_id' => $case['member'],
        ]);
    }

    public function test_a_family_is_listed_under_its_principal(): void
    {
        $case  = $this->patientOnCover();
        $child = $this->hms->patients()->register($this->cashier, ['full_name' => 'Child Atim'])['patient'];

        $this->hms->payers()->registerMember($this->cashier, [
            'payer_id'            => $this->payerId,
            'scheme_id'           => $this->schemeId,
            'patient_id'          => $child['id'],
            'member_no'           => 'UAP-CHILD',
            'principal_member_id' => $case['member'],
            'relation'            => 'child',
        ]);

        $family = $this->hms->payers()->members($this->cashier, ['principal_member_id' => $case['member']]);

        self::assertSame(1, $family['total']);
        self::assertSame('child', (string) $family['data'][0]['relation']);
    }

    // ── Pre-authorisation ────────────────────────────────────────────────────

    public function test_an_approved_preauthorisation_must_carry_the_payers_reference(): void
    {
        $case    = $this->patientOnCover();
        $preauth = $this->hms->payers()->requestPreauth($this->cashier, [
            'member_id'        => $case['member'],
            'description'      => 'CT scan of the head',
            'requested_amount' => 450_000,
        ]);

        // An approval with no reference cannot be quoted back to the insurer,
        // which is the only thing it is for.
        try {
            $this->hms->payers()->decidePreauth($this->admin, (string) $preauth['id'], ['status' => 'approved']);
            self::fail('an approval with no reference should be refused');
        } catch (\Throwable $e) {
            self::assertStringContainsString('required', $e->getMessage());
        }

        $decided = $this->hms->payers()->decidePreauth($this->admin, (string) $preauth['id'], [
            'status'    => 'approved',
            'reference' => 'UAP/PA/5512',
        ]);

        self::assertSame('approved', (string) $decided['status']);
        self::assertSame(450_000, (int) $decided['approved_amount']);
    }

    // ── Invoicing the payer ──────────────────────────────────────────────────

    public function test_only_approved_claims_reach_the_monthly_invoice(): void
    {
        $approved = $this->patientOnCover();
        $rejected = $this->patientOnCover();

        $a = (string) $this->hms->payers()->attachToBill($this->cashier, $approved['bill'],
            ['member_id' => $approved['member']])['claim']['id'];
        $r = (string) $this->hms->payers()->attachToBill($this->cashier, $rejected['bill'],
            ['member_id' => $rejected['member']])['claim']['id'];

        $this->hms->payers()->decideClaim($this->admin, $a, ['status' => 'approved']);
        $this->hms->payers()->decideClaim($this->admin, $r, ['status' => 'rejected', 'notes' => 'Not covered.']);

        $invoice = $this->hms->payers()->generateInvoice($this->admin, [
            'payer_id' => $this->payerId,
            'from'     => '2026-12-01',
            'to'       => '2026-12-31',
        ]);

        // Billing a company for a claim the insurer refused is how a dispute
        // starts.
        self::assertSame(1, (int) $invoice['invoice']['claim_count']);
        self::assertSame(90_000, (int) $invoice['invoice']['total_amount']);
        self::assertCount(1, $invoice['claims']);
    }

    public function test_an_empty_period_refuses_rather_than_raising_a_nil_invoice(): void
    {
        $this->expectExceptionMessage('no approved, uninvoiced claims');

        $this->hms->payers()->generateInvoice($this->admin, [
            'payer_id' => $this->payerId, 'from' => '2026-12-01', 'to' => '2026-12-31',
        ]);
    }

    public function test_paying_an_invoice_in_full_settles_its_claims(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()->attachToBill($this->cashier, $case['bill'],
            ['member_id' => $case['member']])['claim']['id'];
        $this->hms->payers()->decideClaim($this->admin, $claimId, ['status' => 'approved']);

        $invoiceId = (string) $this->hms->payers()->generateInvoice($this->admin, [
            'payer_id' => $this->payerId, 'from' => '2026-12-01', 'to' => '2026-12-31',
        ])['invoice']['id'];

        // A part payment settles nothing: it cannot say which claim it was
        // for, and guessing would mark the wrong ones paid.
        $part = $this->hms->payers()->recordInvoicePayment($this->admin, $invoiceId, ['amount' => 40_000]);
        self::assertSame('part_paid', (string) $part['invoice']['status']);
        self::assertSame('approved', (string) $part['claims'][0]['status']);

        $full = $this->hms->payers()->recordInvoicePayment($this->admin, $invoiceId, ['amount' => 50_000]);
        self::assertSame('paid', (string) $full['invoice']['status']);
        self::assertSame('paid', (string) $full['claims'][0]['status']);
    }

    public function test_an_invoice_cannot_be_overpaid(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()->attachToBill($this->cashier, $case['bill'],
            ['member_id' => $case['member']])['claim']['id'];
        $this->hms->payers()->decideClaim($this->admin, $claimId, ['status' => 'approved']);

        $invoiceId = (string) $this->hms->payers()->generateInvoice($this->admin, [
            'payer_id' => $this->payerId, 'from' => '2026-12-01', 'to' => '2026-12-31',
        ])['invoice']['id'];

        $this->expectExceptionMessage('more than the invoice outstanding');

        $this->hms->payers()->recordInvoicePayment($this->admin, $invoiceId, ['amount' => 200_000]);
    }

    public function test_the_corporate_debtors_list_shows_what_each_payer_owes(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()->attachToBill($this->cashier, $case['bill'],
            ['member_id' => $case['member']])['claim']['id'];
        $this->hms->payers()->decideClaim($this->admin, $claimId, ['status' => 'approved']);

        $balances = $this->hms->payers()->balances($this->admin);

        self::assertCount(1, $balances);
        self::assertSame('UAP Insurance', $balances[0]['name']);
        self::assertSame(90_000, $balances[0]['outstanding']);
    }

    // ── The matrix ───────────────────────────────────────────────────────────

    public function test_a_cashier_may_attach_a_card_but_not_decide_a_claim(): void
    {
        $case    = $this->patientOnCover();
        $claimId = (string) $this->hms->payers()
            ->attachToBill($this->cashier, $case['bill'], ['member_id' => $case['member']])['claim']['id'];

        $this->expectException(SecurityException::class);

        $this->hms->payers()->decideClaim($this->cashier, $claimId, ['status' => 'approved']);
    }

    public function test_clinical_staff_cannot_see_the_payers_at_all(): void
    {
        $doctor = $this->hms->user('mukasa', [Role::Doctor]);

        $this->expectException(SecurityException::class);

        $this->hms->payers()->payers($doctor, []);
    }
}
