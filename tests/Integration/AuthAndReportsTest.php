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
 * SRS 3.4's sign-in rules, and 9.4's last acceptance criterion:
 *
 *   "Every report in 8.2 gives totals that match a manual count on test data."
 *
 * The figures below are counted by hand in the test and compared with what the
 * reports produce. That is the only form of the check that means anything — a
 * report compared against another query is a report compared with itself.
 */
final class AuthAndReportsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_reports');
        $this->admin = $this->hms->user('batte', [Role::Admin]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── 3.4, sign-in ─────────────────────────────────────────────────────────

    public function test_a_correct_password_opens_a_session(): void
    {
        $result = $this->hms->auth()->login([
            'username'    => 'batte',
            'password'    => HospitalHarness::PASSWORD,
            'client_name' => 'Reception PC',
        ], '192.168.1.20');

        self::assertSame(64, \strlen($result['token']), 'a 256-bit token, hex encoded');
        self::assertSame('batte', $result['user']['username']);
        self::assertSame(['admin'], $result['user']['roles']);

        // UI-2: the client is told what it may show, once.
        self::assertArrayHasKey('admin', $result['user']['permissions']);
        // Every module arrives at `all`, vitals included: the Branch
        // Administrator holds full control across the matrix, so there is no
        // screen it signs in to and cannot finish a job on. The level is still
        // what decides whether the save button is drawn — this asserts the
        // value that decides it, not merely that the key is there.
        self::assertSame('all', $result['user']['permissions']['vitals']['level']);
        self::assertSame('all', $result['user']['permissions']['admin']['level']);
        self::assertSame('all', $result['user']['permissions']['consultations']['level']);
        self::assertSame('all', $result['user']['permissions']['lab']['level']);

        // FR-11.2: enough to print a receipt header without a second request.
        self::assertSame('Red Sea Specialized Medical Service', $result['settings']['hospital']['name']);
        self::assertSame('RS', $result['branch']['code']);
    }

    public function test_the_token_is_never_stored_only_its_digest(): void
    {
        // A copy of the database must not be a set of live logins.
        $token = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD])['token'];

        $stored = $this->hms->rows('SELECT token_hash FROM hms_sessions');

        self::assertCount(1, $stored);
        self::assertNotSame($token, $stored[0]['token_hash']);
        self::assertSame(hash('sha256', $token), $stored[0]['token_hash']);
    }

    public function test_a_session_resolves_to_a_context_and_an_unknown_token_does_not(): void
    {
        $token   = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD])['token'];
        $context = $this->hms->auth()->resolve($token);

        self::assertNotNull($context);
        self::assertSame('batte', $context->username);
        self::assertTrue($context->hasRole(Role::Admin));

        self::assertNull($this->hms->auth()->resolve(str_repeat('a', 64)));
        self::assertNull($this->hms->auth()->resolve('not-a-token'));
        self::assertNull($this->hms->auth()->resolve(''));
    }

    public function test_signing_out_at_one_till_leaves_the_other_signed_in(): void
    {
        // One account signed in at reception and at a till is ordinary in a
        // small hospital. Ending the shift at one must not log the other out
        // mid-sale. The credential is not in question here — the sitting is.
        $reception = $this->hms->auth()->login([
            'username' => 'batte', 'password' => HospitalHarness::PASSWORD, 'client_name' => 'reception',
        ])['token'];

        $till = $this->hms->auth()->login([
            'username' => 'batte', 'password' => HospitalHarness::PASSWORD, 'client_name' => 'till-1',
        ])['token'];

        $this->hms->auth()->logout($this->hms->auth()->resolve($reception));

        self::assertNull($this->hms->auth()->resolve($reception), 'the station that signed out is still in');
        self::assertNotNull($this->hms->auth()->resolve($till), 'signing out at one station ended the other');
    }

    public function test_reading_a_session_twice_in_a_moment_writes_it_once(): void
    {
        // The desktop client shows a screen by making several requests, so
        // every read in the hospital was becoming a write — a row lock and an
        // fsync per poll. The sliding window is written at most once a minute.
        $token = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD])['token'];

        $this->hms->auth()->resolve($token);
        $after = $this->hms->rows('SELECT last_seen_at, expires_at FROM hms_sessions')[0];

        $this->hms->clock->travel('+5 seconds');
        $this->hms->auth()->resolve($token);

        self::assertSame(
            $after,
            $this->hms->rows('SELECT last_seen_at, expires_at FROM hms_sessions')[0],
            'a second read five seconds later rewrote the session row',
        );

        // A minute on it is written again, which is what keeps a steadily
        // working user signed in — and 3.4's window therefore never trails
        // reality by more than that minute.
        $this->hms->clock->travel('+61 seconds');
        $this->hms->auth()->resolve($token);

        self::assertNotSame(
            $after,
            $this->hms->rows('SELECT last_seen_at, expires_at FROM hms_sessions')[0],
            'the sliding window stopped sliding',
        );
    }

    public function test_an_idle_session_expires(): void
    {
        // 3.4: "Auto-logout after a configurable idle time (default 15
        // minutes)."
        $token = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD])['token'];

        $this->hms->clock->travel('+14 minutes');
        self::assertNotNull($this->hms->auth()->resolve($token), 'still inside the window');

        // And the window SLID forward on that use, so a user working steadily
        // is never logged out mid-sale.
        $this->hms->clock->travel('+14 minutes');
        self::assertNotNull($this->hms->auth()->resolve($token));

        $this->hms->clock->travel('+16 minutes');
        self::assertNull($this->hms->auth()->resolve($token), 'an abandoned session should have expired');
    }

    public function test_five_wrong_passwords_lock_the_account_for_ten_minutes(): void
    {
        // 3.4: "Lock after 5 wrong attempts for 10 minutes (admin can unlock)."
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $this->hms->auth()->login(['username' => 'batte', 'password' => 'wrong']);
                self::fail('a wrong password was accepted');
            } catch (SecurityException $e) {
                self::assertSame(401, $e->getCode(), 'attempt ' . $attempt);
            }
        }

        // The sixth attempt is refused even with the RIGHT password.
        try {
            $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD]);
            self::fail('a locked account signed in');
        } catch (SecurityException $e) {
            self::assertSame(423, $e->getCode());
            self::assertStringContainsString('locked until', $e->getMessage());
        }

        // Ten minutes later it is free again.
        $this->hms->clock->travel('+11 minutes');

        $result = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD]);

        self::assertSame('batte', $result['user']['username']);
    }

    public function test_an_administrator_can_unlock_an_account(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $this->hms->auth()->login(['username' => 'batte', 'password' => 'wrong']);
            } catch (SecurityException) {
            }
        }

        $user = $this->userNamed('batte');
        $this->hms->admin()->unlockUser($this->hms->owner, $user);

        self::assertNotSame('', $this->hms->auth()->login([
            'username' => 'batte',
            'password' => HospitalHarness::PASSWORD,
        ])['token']);
    }

    public function test_the_refusal_never_says_which_half_was_wrong(): void
    {
        // Otherwise the login box becomes a staff directory.
        $messages = [];

        foreach ([['nobody_here', 'anything'], ['batte', 'wrong']] as [$username, $password]) {
            try {
                $this->hms->auth()->login(['username' => $username, 'password' => $password]);
            } catch (SecurityException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertCount(2, $messages);
        self::assertSame($messages[0], $messages[1]);
    }

    public function test_a_deactivated_user_cannot_sign_in_and_their_session_dies(): void
    {
        $token = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD])['token'];

        self::assertNotNull($this->hms->auth()->resolve($token));

        $this->hms->admin()->updateUser($this->hms->owner, $this->userNamed('batte'), ['is_active' => false]);

        self::assertNull($this->hms->auth()->resolve($token), 'a deactivated user kept working');

        $this->expectException(SecurityException::class);
        $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD]);
    }

    public function test_changing_a_password_ends_every_session(): void
    {
        $login   = $this->hms->auth()->login(['username' => 'batte', 'password' => HospitalHarness::PASSWORD]);
        $context = $this->hms->auth()->resolve($login['token']);

        self::assertNotNull($context);

        $this->hms->auth()->changePassword($context, [
            'current_password' => HospitalHarness::PASSWORD,
            'new_password'     => 'a brand new secret',
        ]);

        // A password changed because it may have been seen must not leave the
        // sessions it opened alive.
        self::assertNull($this->hms->auth()->resolve($login['token']));

        self::assertNotSame('', $this->hms->auth()->login([
            'username' => 'batte',
            'password' => 'a brand new secret',
        ])['token']);
    }

    public function test_only_the_owner_can_grant_the_owner_role(): void
    {
        // An admin who could promote themselves already has the owner role,
        // which would make the whole 3.2 matrix a formality.
        $this->expectExceptionMessageMatches('/Only the owner can grant the owner role/');

        $this->hms->admin()->createUser($this->admin, [
            'username'  => 'sneaky',
            'full_name' => 'Sneaky Admin',
            'password'  => 'password123',
            'roles'     => ['owner'],
        ]);
    }

    // ── 8.2, the reports ─────────────────────────────────────────────────────

    public function test_the_days_reports_match_a_count_done_by_hand(): void
    {
        $consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 20_000,
        ])['id'];

        $labTest = (string) $this->hms->catalog()->create($this->admin, CatalogKind::LabTest, [
            'name' => 'Full blood count', 'price' => 15_000,
            'fields' => [['field_name' => 'Haemoglobin', 'result_type' => 'numeric', 'normal_min' => 12, 'normal_max' => 16]],
        ])['id'];

        $medicine = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Paracetamol', 'unit' => 'tablet', 'buy_price' => 100, 'sell_price' => 200,
        ])['id'];

        $this->hms->stock()->receive($this->admin, [
            'medicine_id' => $medicine, 'movement_type' => 'opening', 'quantity' => 1000, 'unit_cost' => 100,
        ]);

        $cashier       = $this->hms->user('nakato', [Role::Cashier, Role::Doctor]);
        $this->cashier = $cashier->withShift(
            (string) $this->hms->shifts()->open($cashier, ['opening_float' => 100_000])['id'],
        );

        // Two patients, counted by hand as we go.
        //   A: consultation 20,000 + lab 15,000               = 35,000, paid in full
        //   B: consultation 20,000 + 10 Paracetamol at 200    = 22,000, paid 12,000
        $billA = $this->visitFor('Patient A', [$consultation]);
        $this->hms->visits()->orderLabTests($this->cashier, $billA['visitId'], ['lab_test_ids' => [$labTest]]);
        $this->hms->billing()->pay($this->cashier, $billA['billId'], ['amount' => 35_000]);

        $billB = $this->visitFor('Patient B', [$consultation]);
        $this->hms->visits()->prescribe($this->cashier, $billB['visitId'], [
            'items' => [['medicine_id' => $medicine, 'quantity' => 10]],
        ]);
        $this->hms->billing()->pay($this->cashier, $billB['billId'], ['amount' => 12_000]);

        $this->hms->shifts()->recordExpense($this->cashier, [
            'amount'          => 8_000,
            'category'        => 'supplies',
            'description'     => 'Gloves',
            'paid_from_shift' => true,
        ]);

        // ── Daily and shift sales summary (8.2) ──────────────────────────────
        $sales = $this->hms->reports()->run($this->admin, 'sales_summary', []);

        // Cash RECEIVED, by hand: 35,000 + 12,000 = 47,000.
        self::assertSame(47_000, $sales['data']['total']);
        self::assertSame(2, $sales['data']['payments']);

        // A's 35,000 splits 20,000 service + 15,000 lab exactly.
        // B paid 12,000 of a 22,000 bill, apportioned 20,000:2,000 —
        // so 10,909 service and 1,091 medicine, which sum back to 12,000.
        $byCategory = $sales['data']['byCategory'];

        self::assertSame(47_000, array_sum($byCategory), 'the categories must add back to the cash taken');
        self::assertSame(15_000, $byCategory['lab_test']);
        self::assertSame(30_909, $byCategory['service']);
        self::assertSame(1_091, $byCategory['medicine']);

        // ── Profit summary (8.2) ─────────────────────────────────────────────
        $profit = $this->hms->reports()->run($this->admin, 'profit_summary', []);

        self::assertSame(47_000, $profit['data']['revenue']);
        self::assertSame(8_000, $profit['data']['expenses']);
        self::assertSame(39_000, $profit['data']['profit']);
        // 10 tablets billed at 200, bought at 100.
        self::assertSame(2_000, $profit['data']['medicineSales']);
        self::assertSame(1_000, $profit['data']['medicineCost']);
        self::assertSame(1_000, $profit['data']['medicineMargin']);

        // ── Debtors (8.2) ────────────────────────────────────────────────────
        $debtors = $this->hms->reports()->run($this->admin, 'debtors', []);

        self::assertSame(1, $debtors['data']['total'], 'only Patient B still owes');
        self::assertSame(10_000, (int) $debtors['data']['data'][0]['balance']);

        // ── Patient statistics (8.2) ─────────────────────────────────────────
        $patients = $this->hms->reports()->run($this->admin, 'patient_statistics', []);

        self::assertSame(2, $patients['data']['newPatients']);
        self::assertSame(2, $patients['data']['byType'][0]['total']);

        // ── Expenditure (8.2) ────────────────────────────────────────────────
        $expenditure = $this->hms->reports()->run($this->admin, 'expenditure', []);

        self::assertSame(8_000, $expenditure['data']['total']);
        self::assertSame('supplies', $expenditure['data']['rows'][0]['category']);

        // ── Medicine sales and stock status (8.2) ────────────────────────────
        $medicines = $this->hms->reports()->run($this->admin, 'medicine_sales', []);

        self::assertSame(10, $medicines['data']['rows'][0]['quantity']);
        self::assertSame(2_000, $medicines['data']['rows'][0]['revenue']);
        self::assertSame(1_000, $medicines['data']['rows'][0]['margin']);

        $stock = $this->hms->reports()->run($this->admin, 'stock_status', []);

        // Dispensing has not happened, so the shelf is still full; the charge
        // and the shelf are deliberately separate events (4.1 steps 6 and 7).
        self::assertSame(1000, $stock['data']['rows'][0]['onHand']);

        // ── Every named report answers ───────────────────────────────────────
        foreach ($this->hms->reports()->available() as $name) {
            $report = $this->hms->reports()->run($this->admin, $name, []);

            self::assertSame($name, $report['report']);
            self::assertArrayHasKey('data', $report);
            self::assertSame($this->hms->clock->now()->format('Y-m-d'), $report['from']);
        }
    }

    public function test_a_cashier_sees_only_their_own_shift(): void
    {
        // 3.2's "own shift" cell, enforced in the query rather than trusted to
        // the client — and NARROWED rather than refused, so the screen still
        // works.
        $consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 20_000,
        ])['id'];

        $one = $this->hms->user('one', [Role::Cashier]);
        $one = $one->withShift((string) $this->hms->shifts()->open($one, [])['id']);

        $two = $this->hms->user('two', [Role::Cashier]);
        $two = $two->withShift((string) $this->hms->shifts()->open($two, [])['id']);

        $this->cashier = $one;
        $billOne = $this->visitFor('Seen by one', [$consultation]);
        $this->hms->billing()->pay($one, $billOne['billId'], ['amount' => 20_000]);

        $this->cashier = $two;
        $billTwo = $this->visitFor('Seen by two', [$consultation]);
        $this->hms->billing()->pay($two, $billTwo['billId'], ['amount' => 20_000]);

        self::assertSame(40_000, $this->hms->reports()->run($this->admin, 'sales_summary', [])['data']['total']);

        // Each cashier sees only their own.
        self::assertSame(20_000, $this->hms->reports()->run($one, 'sales_summary', [])['data']['total']);
        self::assertSame(20_000, $this->hms->reports()->run($two, 'sales_summary', [])['data']['total']);

        // And asking for the other's shift by name does not widen it.
        $nosy = $this->hms->reports()->run($one, 'sales_summary', ['shift_id' => $two->shiftId]);

        self::assertSame(20_000, $nosy['data']['total']);
        self::assertSame('own_shift', $nosy['scope']);
    }

    public function test_an_unknown_report_is_refused_by_name(): void
    {
        $this->expectExceptionMessageMatches('/Unknown report/');

        $this->hms->reports()->run($this->admin, 'everything_about_everyone', []);
    }

    public function test_the_dashboard_shows_each_role_what_8_3_promises_it(): void
    {
        $doctor = $this->hms->user('mukasa', [Role::Doctor, Role::Admin]);
        $panels = $this->hms->reports()->dashboard($doctor, []);

        // 8.3 Doctor: "my queue, waiting time, lab results ready."
        self::assertArrayHasKey('doctor', $panels);
        self::assertArrayHasKey('queue', $panels['doctor']);

        // 8.3 Branch Admin: "plus current queues and staff on shift."
        self::assertArrayHasKey('queues', $panels);
        self::assertArrayHasKey('staffOnShift', $panels);
        self::assertArrayHasKey('lowStock', $panels);
        self::assertArrayHasKey('debt', $panels);

        // Which shift it is right now, from the clock (3.3).
        self::assertSame('day', $panels['shiftNow']['type']);
        self::assertSame('2026-11-18', $panels['shiftNow']['businessDate']);
    }

    // ── WHO THE DASHBOARD SHOWS MONEY TO ────────────────────────────────────
    //
    // REPORTED FAULT: "The radiographer, theatre, midwife and records officer
    // see money taken today, the month's performance, sales and best-selling
    // medicines. This belongs to the owner."

    public function test_a_radiographer_is_shown_their_worklist_and_no_money(): void
    {
        $panels = $this->hms->reports()->dashboard(
            $this->hms->user('okwir', [Role::Radiographer]),
            [],
        );

        // The money, gone — all four panels the radiographer was being shown.
        self::assertArrayNotHasKey('today', $panels, 'the takings must not be on a radiographer\'s dashboard');
        self::assertArrayNotHasKey('month', $panels);
        self::assertArrayNotHasKey('debt', $panels);
        self::assertArrayNotHasKey('topMedicines', $panels);

        // And their own work, which they were never shown.
        self::assertArrayHasKey('radiology', $panels);
        self::assertArrayHasKey('pending', $panels['radiology']);
    }

    public function test_a_midwife_a_theatre_nurse_and_a_records_officer_see_no_money(): void
    {
        foreach ([
            'maternity' => Role::Midwife,
            'theatre'   => Role::Theatre,
            'records'   => Role::Records,
        ] as $panel => $role) {
            $panels = $this->hms->reports()->dashboard(
                $this->hms->user('staff_' . $role->value, [$role]),
                [],
            );

            self::assertArrayNotHasKey('today', $panels, $role->value . ' is shown the takings');
            self::assertArrayNotHasKey('month', $panels, $role->value . ' is shown the month');
            self::assertArrayNotHasKey('debt', $panels, $role->value . ' is shown the debts');
            self::assertArrayHasKey($panel, $panels, $role->value . ' has no panel of their own');
        }
    }

    public function test_a_cashier_sees_the_takings_and_the_debts_but_not_the_business(): void
    {
        $panels = $this->hms->reports()->dashboard(
            $this->hms->user('nalwoga', [Role::Cashier]),
            [],
        );

        // "Cashier: money taken today and unpaid bills."
        self::assertArrayHasKey('today', $panels);
        self::assertArrayHasKey('debt', $panels);

        // The month's performance and the best-selling medicines are the
        // owner's, and a cashier's `today` is their own shift either way —
        // `Scope::OwnShift` in the matrix.
        self::assertArrayNotHasKey('month', $panels);
        self::assertArrayNotHasKey('topMedicines', $panels);
        self::assertArrayNotHasKey('staffOnShift', $panels);
    }

    public function test_an_owner_still_sees_everything(): void
    {
        $panels = $this->hms->reports()->dashboard($this->hms->owner, []);

        foreach (['today', 'month', 'debt', 'topMedicines', 'lowStock', 'patientsSeen', 'staffOnShift'] as $panel) {
            self::assertArrayHasKey($panel, $panels, 'the owner lost ' . $panel);
        }
    }

    public function test_several_roles_see_the_combined_set(): void
    {
        // "A person with several roles sees the combined set." The 20 December
        // test run was done by one staff member holding four roles at once, so
        // this is the normal case at a small hospital and not a corner.
        $panels = $this->hms->reports()->dashboard(
            $this->hms->user('many_hats', [Role::Radiographer, Role::Cashier]),
            [],
        );

        self::assertArrayHasKey('radiology', $panels, 'the radiographer half');
        self::assertArrayHasKey('today', $panels, 'the cashier half');
        self::assertArrayNotHasKey('month', $panels, 'neither half is administrative');
    }
    private function userNamed(string $username): string
    {
        foreach ($this->hms->admin()->users($this->hms->owner) as $user) {
            if ((string) $user['username'] === $username) {
                return (string) $user['id'];
            }
        }

        self::fail('No user named ' . $username);
    }

    /** @param list<string> $serviceIds */
    private function visitFor(string $name, array $serviceIds): array
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => $serviceIds,
        ]);

        return ['visitId' => (string) $visit['visit']['id'], 'billId' => (string) $visit['bill']['id']];
    }
}
