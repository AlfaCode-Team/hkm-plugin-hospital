<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 9.4, acceptance criterion six:
 *
 *   "With internet unplugged for a full day, all work continues. After
 *    reconnecting, data appears correctly in the owner's cloud view with no
 *    duplicates."
 *
 * Two databases are provisioned — a branch and a cloud — and the batch is
 * carried between them by hand, which is exactly what the HTTP transport does
 * on a live deployment. Nothing here touches the network, so the test proves
 * the SYNC rules rather than the plumbing.
 */
final class OfflineSyncTest extends TestCase
{
    private HospitalHarness $branch;
    private HospitalHarness $cloud;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    protected function setUp(): void
    {
        $this->branch = HospitalHarness::start('hms_branch');
        // The cloud starts EMPTY. A cloud pre-seeded with its own branch RS
        // and its own `owner` would collide with the branch's on the unique
        // indexes, and the test would be measuring the fixture.
        $this->cloud  = HospitalHarness::startEmpty('hms_cloud');

        $this->admin = $this->branch->user('batte', [Role::Admin]);

        $cashier       = $this->branch->user('nakato', [Role::Cashier]);
        $this->cashier = $cashier->withShift(
            (string) $this->branch->shifts()->open($cashier, ['opening_float' => 0])['id'],
        );
    }

    protected function tearDown(): void
    {
        $this->branch->stop();
        $this->cloud->stop();
    }

    public function test_a_days_work_reaches_the_cloud_and_sending_it_twice_changes_nothing(): void
    {
        // SYNC-1: a full day's work, with no cloud anywhere in sight.
        $this->aDaysWork();

        $before = $this->branch->sync()->status($this->admin);

        self::assertGreaterThan(0, $before['pendingRecords'], 'nothing is waiting to go up');
        self::assertNull($before['lastSuccessAt'], 'this branch has never synced');

        // The branch serves a pull; the cloud applies it (SYNC-4).
        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        self::assertGreaterThan(0, $page['count']);
        self::assertFalse($page['hasMore']);

        $first = $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $page['rows']]);

        self::assertGreaterThan(0, $first['inserted']);
        self::assertSame([], $first['rejected'], 'a row was rejected');

        $patientsOnCloud = $this->cloud->rows('SELECT id, patient_no, full_name FROM hms_patients');
        $billsOnCloud    = $this->cloud->rows('SELECT id, bill_no, total, paid FROM hms_bills');

        self::assertCount(2, $patientsOnCloud);
        self::assertCount(2, $billsOnCloud);

        // SYNC-5: "sending the same change twice must not duplicate a record."
        // The dropped connection case: the branch never saw the acknowledgement
        // and sends the identical batch again.
        $second = $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $page['rows']]);

        self::assertSame(0, $second['inserted'], 'a replayed batch inserted rows');
        self::assertGreaterThan(0, $second['updated'] + $second['ignored']);

        self::assertCount(2, $this->cloud->rows('SELECT id FROM hms_patients'), 'the replay duplicated patients');
        self::assertCount(2, $this->cloud->rows('SELECT id FROM hms_bills'), 'the replay duplicated bills');
        self::assertSame(
            $billsOnCloud,
            $this->cloud->rows('SELECT id, bill_no, total, paid FROM hms_bills'),
            'the replay changed the figures',
        );
    }

    public function test_the_keys_that_crossed_are_the_keys_the_branch_minted(): void
    {
        // 6.1's UUIDs are what make SYNC-5 free: there is no generated key to
        // diverge and no insert-race to lose.
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);
        $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $page['rows']]);

        $branchIds = array_column($this->branch->rows('SELECT id FROM hms_patients ORDER BY id'), 'id');
        $cloudIds  = array_column($this->cloud->rows('SELECT id FROM hms_patients ORDER BY id'), 'id');

        self::assertSame($branchIds, $cloudIds);
    }

    public function test_the_revision_a_row_carries_is_the_receivers_own(): void
    {
        // Two branches' counters are unrelated. Storing a foreign revision
        // would make the receiver's own pull cursor meaningless.
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);
        $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $page['rows']]);

        $revisions = array_unique(array_column(
            $this->cloud->rows('SELECT rev FROM hms_patients'),
            'rev',
        ));

        // Everything the cloud applied in one batch carries one of its own
        // revisions, not the branch's spread of them.
        self::assertCount(1, $revisions);
    }

    public function test_the_cursor_advances_and_a_second_pull_returns_only_what_is_new(): void
    {
        // SYNC-4: incremental.
        $this->aDaysWork();

        $first = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        self::assertGreaterThan(0, $first['through']);

        // Nothing has happened since.
        $empty = $this->branch->sync()->changesSince($this->admin, ['since' => $first['through']]);

        self::assertSame(0, $empty['count']);

        // One more patient.
        $this->branch->patients()->register($this->cashier, ['full_name' => 'Late Arrival']);

        $second = $this->branch->sync()->changesSince($this->admin, ['since' => $first['through']]);

        self::assertGreaterThan(0, $second['count']);
        self::assertArrayHasKey('hms_patients', $second['rows']);
        self::assertCount(1, $second['rows']['hms_patients'], 'only the new patient should be in the page');
    }

    public function test_a_page_is_bounded_and_says_there_is_more(): void
    {
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 3]);

        self::assertTrue($page['hasMore']);
        self::assertGreaterThanOrEqual(3, $page['count']);
    }

    public function test_stock_crosses_as_movements_so_two_branches_add_up(): void
    {
        // SYNC-8: "Stock movements are synced as events, never as an
        // overwritten quantity, so totals stay correct."
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        self::assertArrayHasKey('hms_stock_movements', $page['rows']);

        // There is no quantity column anywhere to overwrite.
        self::assertNotContains('quantity_on_hand', $this->branch->database->columns('hms_medicines'));
        self::assertNotContains('stock', $this->branch->database->columns('hms_medicines'));
    }

    public function test_live_sessions_and_number_counters_never_leave_the_branch(): void
    {
        // Shipped credentials, and a receipt number issued twice.
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        foreach (['hms_sessions', 'hms_number_sequences', 'hms_sync_state', 'hms_pos_carts'] as $table) {
            self::assertArrayNotHasKey($table, $page['rows'], $table . ' crossed to the cloud');
        }
    }

    public function test_a_row_naming_a_column_this_schema_does_not_have_is_trimmed_not_rejected(): void
    {
        // 2.3 upgrades machines one at a time, so a newer branch pushing to an
        // older cloud is the normal case during a rollout, not an error.
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        $rows = $page['rows'];
        $rows['hms_patients'][0]['a_column_from_version_2'] = 'something new';

        $result = $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $rows]);

        self::assertSame([], $result['rejected']);
        self::assertGreaterThan(0, $result['inserted']);
    }

    public function test_a_row_with_no_id_is_named_rather_than_losing_the_batch(): void
    {
        $this->aDaysWork();

        $page = $this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]);

        $rows = $page['rows'];
        $rows['hms_patients'][] = ['full_name' => 'No Identity'];

        $result = $this->cloud->sync()->receive($this->cloud->owner, ['rows' => $rows]);

        self::assertCount(1, $result['rejected']);
        self::assertSame('hms_patients', $result['rejected'][0]['table']);
        // And the rest of the batch still landed.
        self::assertGreaterThan(0, $result['inserted']);
    }

    public function test_the_status_tells_an_admin_what_is_happening_in_plain_words(): void
    {
        // SYNC-9: "last successful sync, number of records waiting, last
        // error", and never a silent failure.
        $this->aDaysWork();

        $status = $this->branch->sync()->status($this->admin);

        self::assertSame('branch', $status['role']);
        self::assertFalse($status['peerConfigured'], 'no peer is configured in the test environment');
        self::assertGreaterThan(0, $status['pendingRecords']);
        self::assertNull($status['lastError']);
        self::assertTrue($status['isStale'], 'a branch with work waiting and no successful sync is stale');
        self::assertSame(SyncCatalogue::all(), $status['tables']);
    }

    public function test_a_branch_cannot_dial_out_without_the_http_client(): void
    {
        // Everything else works without it — only /sync/now dials out, and it
        // says so rather than failing obscurely.
        $this->expectExceptionMessageMatches('/No cloud address is configured|HttpClient plugin is not installed/');

        $this->branch->sync()->syncNow($this->admin);
    }

    public function test_a_cashier_cannot_trigger_a_sync(): void
    {
        $this->expectExceptionMessageMatches('/does not allow this \(sync\)/');

        $this->branch->sync()->status($this->cashier);
    }

    public function test_a_natural_key_collision_is_explained_rather_than_swallowed(): void
    {
        // Two nodes that were both offline created a user called `admin`.
        // Their UUIDs differ, so neither is an update of the other, and the
        // unique index refuses the second. Nothing can resolve that
        // automatically — somebody has to rename one — so SYNC-9's job is to
        // say so in words rather than to fail quietly.
        $this->aDaysWork();

        // The cloud independently has a user with the same username.
        $other = HospitalHarness::start('hms_other');

        try {
            $page   = $other->sync()->changesSince($other->owner, ['since' => 0, 'limit' => 5000]);
            $result = $this->branch->sync()->receive($this->branch->owner, ['rows' => $page['rows']]);
        } finally {
            $other->stop();
        }

        // The batch is NOT lost: everything that could land, landed.
        self::assertNotSame([], $result['rejected'], 'the collision went unnoticed');

        $reasons = array_column($result['rejected'], 'reason');
        $tables  = array_column($result['rejected'], 'table');

        self::assertContains('hms_users', $tables, 'the duplicate username should be the collision');

        foreach ($reasons as $reason) {
            // Not "Failed to apply an incoming row." — that tells an operator
            // nothing they can act on.
            self::assertStringContainsString(
                'has to be renamed by hand',
                $reason,
                'the rejection does not say what a person must do',
            );
        }

        // And the rows that did not collide are through.
        self::assertGreaterThan(0, $result['inserted']);
    }

    /** A day at the branch, with the internet unplugged. */
    private function aDaysWork(): void
    {
        $consultation = (string) $this->branch->catalog()->create($this->admin, CatalogKind::Service, [
            'name'  => 'Consultation',
            'price' => 20_000,
        ])['id'];

        $medicine = (string) $this->branch->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name'       => 'Paracetamol',
            'unit'       => 'tablet',
            'buy_price'  => 100,
            'sell_price' => 200,
        ])['id'];

        $this->branch->stock()->receive($this->admin, [
            'medicine_id'   => $medicine,
            'movement_type' => 'opening',
            'quantity'      => 100,
        ]);

        foreach (['Amina Nakato', 'Joseph Ssemakula'] as $name) {
            $patient = $this->branch->patients()->register($this->cashier, ['full_name' => $name])['patient'];

            $visit = $this->branch->visits()->open($this->cashier, [
                'patient_id'  => $patient['id'],
                'type'        => 'opd',
                'service_ids' => [$consultation],
            ]);

            $this->branch->billing()->pay($this->cashier, (string) $visit['bill']['id'], ['amount' => 20_000]);
        }
    }
}
