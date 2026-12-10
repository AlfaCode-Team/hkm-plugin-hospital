<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use Plugins\Hospital\API\Contracts\SyncServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue;
use Plugins\Hospital\Infrastructure\Persistence\SyncRepository;

/**
 * SRS 7 — two-way synchronisation between a branch server and the cloud.
 *
 * WHAT THIS CLASS GUARANTEES, AND HOW
 * -----------------------------------
 * SYNC-1  Nothing here is on the path of any clinical or cash operation. The
 *         whole module writes to the local database and returns; this runs
 *         afterwards, on a timer, and can be down for a week.
 * SYNC-4  Incremental and resumable: a pull asks for everything above a
 *         revision cursor and advances the cursor only on success, so a dropped
 *         connection costs the batch and nothing else.
 * SYNC-5  Idempotent: every row carries the UUID it was born with (6.1), so
 *         applying a batch twice is an UPDATE of rows it already created.
 *         There is no generated key to diverge and no insert-race to lose.
 * SYNC-6  Transactional rows go UP only. The branch that made them is the only
 *         writer, so there is no conflict to resolve.
 * SYNC-7  Shared rows come DOWN too, and the cloud wins. Not "the newest wins"
 *         — the OWNER wins, because the owner is who the SRS says is right.
 * SYNC-8  Stock crosses as movements, never as a quantity, so two branches'
 *         days add up instead of overwriting each other.
 * SYNC-9  Every failure is written to `hms_sync_state` in words the Admin
 *         screen shows. Nothing fails silently.
 * SYNC-10 The transport is HTTPS and the branch authenticates with its own key.
 *
 * THE HTTP CLIENT IS OPTIONAL ON PURPOSE. Everything above works without it:
 * {@see changesSince()} and {@see receive()} are the two halves a peer calls
 * over HTTP, and they are what the acceptance test in 9.4 exercises. Only
 * {@see syncNow()} — the side that DIALS OUT — needs a client, and a branch
 * that never dials out (because the cloud polls it) should not have to install
 * one. Asked for without it, it says so plainly rather than failing obscurely.
 */
final readonly class SyncService implements SyncServiceContract
{
    public function __construct(
        private SyncRepository $sync,
        private SequenceRepository $sequences,
        private BranchRepository $branches,
        private SettingsRepository $settingsRepository,
        private UnitOfWork $work,
        private ?HttpClientPort $http = null,
    ) {
    }

    public function machineContextFor(string $branchCode): ?HospitalContext
    {
        $code = strtoupper(trim($branchCode));

        if ($code === '') {
            return null;
        }

        $branch = $this->branches->findByCode($code);

        return $branch === null
            ? null
            : HospitalContext::machine(
                branchId:   (string) $branch['id'],
                branchCode: (string) $branch['code'],
                deviceId:   'sync',
            );
    }

    /**
     * SYNC-10, done properly: the branch is DERIVED from the key presented,
     * never read from a header beside it.
     *
     * The difference matters the moment there are two branches. With one shared
     * key and the branch named in `X-Branch-Code`, anybody holding that key —
     * which is every branch server, plus whoever has read one of their `.env`
     * files — can push rows claiming to be any other branch. A branch's takings
     * could be written into its neighbour's books, and nothing in the data
     * would say so.
     *
     * Returns null when no active branch holds that key, which the caller must
     * treat as a refusal and not as "fall back to the header".
     */
    public function machineContextForKey(string $presentedKey): ?HospitalContext
    {
        $branch = $this->branches->findBySyncKey($presentedKey);

        return $branch === null
            ? null
            : HospitalContext::machine(
                branchId:   (string) $branch['id'],
                branchCode: (string) $branch['code'],
                deviceId:   'sync',
            );
    }

    /**
     * Whether the deployment-wide `HMS_SYNC_KEY` may still be used.
     *
     * It may, but ONLY while no branch has a key of its own AND there is only
     * one branch — which is how a fresh install works out of the box, and the
     * one shape in which naming your own branch in a header cannot be a lie.
     * A second branch, or a single branch key issued anywhere, retires it.
     */
    public function sharedKeyIsAcceptable(): bool
    {
        return $this->branches->countWithSyncKey() === 0 && $this->branches->countLive() <= 1;
    }

    public function status(HospitalContext $context): array
    {
        $context->assertCan('sync', AccessLevel::View);

        $state   = $this->sequences->state($context->branchId);
        $peer    = $this->peer();
        $pending = $this->sync->pendingCount($context->branchId, $this->cursor($context));

        return [
            'role'           => $this->role(),
            'peerConfigured' => $peer !== null,
            'canDialOut'     => $this->http !== null,
            'currentRev'     => (int) $state['current_rev'],
            'pulledThrough'  => (int) $state['pulled_through'],
            // SYNC-9's three facts, named as the Admin screen labels them.
            'pendingRecords' => $pending,
            'lastSuccessAt'  => $state['last_success_at'],
            'lastPushAt'     => $state['last_push_at'],
            'lastPullAt'     => $state['last_pull_at'],
            'lastError'      => $state['last_error'],
            'lastErrorAt'    => $state['last_error_at'],
            // 5.12: "Admin and Owner: … sync failed for more than 24 hours."
            'isStale'        => $this->isStale($state),
            'tables'         => SyncCatalogue::all(),
        ];
    }

    public function changesSince(HospitalContext $context, array $input): array
    {
        $context->assertCan('sync', AccessLevel::View);

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $since    = (int) (Input::int($input, 'since', min: 0, required: false) ?? 0);
        $limit    = (int) (Input::int($input, 'limit', min: 1, max: 5000, required: false) ?? $settings->syncBatchSize());

        $batch = $this->sync->changesSince($context->branchId, $since, $limit);

        return [
            'rows'    => $batch['rows'],
            'through' => $batch['through'],
            'count'   => $batch['count'],
            // Reported by the page builder, not inferred from the row count: a
            // page holds whole revisions, so a full page may be one row over
            // the limit and a last page may be one row under it. Guessing from
            // the count would tell the peer to stop while work was still
            // waiting.
            'hasMore' => $batch['hasMore'],
        ];
    }

    public function receive(HospitalContext $context, array $input): array
    {
        $context->assertCan('sync', AccessLevel::All);

        $rows = $input['rows'] ?? null;

        if (!\is_array($rows)) {
            throw Input::refuse('rows', 'Expected a set of rows, keyed by table.');
        }

        // Who sent it decides SYNC-7's tie-break. A branch cannot claim to be
        // the cloud: this flag is set by the receiving node from its OWN role,
        // not read from the request body.
        $fromCloud = $this->role() !== 'cloud';

        $applied = ['inserted' => 0, 'updated' => 0, 'ignored' => 0];
        $rejected = [];

        $this->work->write($context, 'Applying a sync batch', function (WriteStamp $stamp) use ($rows, $fromCloud, &$applied, &$rejected): void {
            // Walked in CATALOGUE order, not in the order the sender happened
            // to serialise them: patients before visits, bills before their
            // lines. Nothing at the database enforces it (there are no foreign
            // keys, by design), but applying parents first means a genuinely
            // orphaned row can be reported rather than created.
            foreach (SyncCatalogue::all() as $table) {
                $incoming = $rows[$table] ?? null;

                if (!\is_array($incoming) || $incoming === []) {
                    continue;
                }

                $columns = $this->sync->columnsOf($table);

                foreach ($incoming as $row) {
                    if (!\is_array($row) || !isset($row['id'])) {
                        $rejected[] = ['table' => $table, 'reason' => 'The row has no id.'];
                        continue;
                    }

                    try {
                        // A sender on an older release may be missing a column
                        // this node has, and a NEWER one may send a column this
                        // node does not know. Both happen during a rollout
                        // (2.3 upgrades machines one at a time), so the row is
                        // trimmed to what this schema holds rather than killing
                        // the batch.
                        $trimmed = $columns === [] ? $row : array_intersect_key($row, array_flip($columns));

                        $outcome = $this->sync->applyIncoming($table, $trimmed, $stamp, $fromCloud);
                        $applied[$outcome]++;
                    } catch (\Throwable $e) {
                        // One bad row does not lose the other four hundred.
                        // It is named, with its id, so somebody can look.
                        $rejected[] = [
                            'table'  => $table,
                            'id'     => (string) $row['id'],
                            'reason' => self::explain($e),
                        ];
                    }
                }
            }
        });

        $total = $applied['inserted'] + $applied['updated'] + $applied['ignored'];

        // Receiving is not pushing: this node advanced nobody's cursor by
        // accepting rows. Only the timestamp is touched, and the push cursor is
        // left where it stood — writing 0 here would rewind it and make the
        // next push resend everything this branch has ever recorded.
        $state = $this->sequences->state($context->branchId);
        $this->sequences->recordSuccess(
            $context->branchId,
            'push',
            (int) ($state['pushed_through'] ?? 0),
            $this->work->stampedNow(),
        );

        return [
            'applied'  => $total,
            'inserted' => $applied['inserted'],
            'updated'  => $applied['updated'],
            'ignored'  => $applied['ignored'],
            'rejected' => $rejected,
        ];
    }

    public function syncNow(HospitalContext $context): array
    {
        $context->assertCan('sync', AccessLevel::All);

        $peer = $this->peer();

        if ($peer === null) {
            throw new ServiceException(
                'No cloud address is configured. Set HMS_SYNC_PEER_URL and HMS_SYNC_KEY on this branch server.',
                layer: 'service.hospital.sync',
                code:  409,
            );
        }

        if ($this->http === null) {
            throw new ServiceException(
                'This deployment cannot dial out: the HttpClient plugin is not installed. '
                . 'Install it, or have the cloud pull from this branch instead.',
                layer: 'service.hospital.sync',
                code:  501,
            );
        }

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $now      = $this->work->stampedNow();
        $result   = ['pushed' => 0, 'pulled' => 0, 'errors' => []];

        // PUSH first. The branch's own work is the data that exists nowhere
        // else; shared data coming down can always be fetched again.
        try {
            $state = $this->sequences->state($context->branchId);
            $batch = $this->sync->changesSince(
                $context->branchId,
                (int) ($state['pushed_through'] ?? 0),
                $settings->syncBatchSize(),
            );

            if ($batch['count'] > 0) {
                $this->call($peer, '/api/hms/sync/push', ['rows' => $batch['rows']]);
                $result['pushed'] = $batch['count'];
            }

            $this->sequences->recordSuccess($context->branchId, 'push', $batch['through'], $now);
        } catch (\Throwable $e) {
            // SYNC-9: recorded, not re-thrown. The timer has nobody on the
            // stack to catch it, and a branch that cannot reach the cloud must
            // keep working (SYNC-1).
            $result['errors'][] = 'push: ' . $e->getMessage();
            $this->sequences->recordError($context->branchId, 'push: ' . $e->getMessage(), $now);
        }

        // PULL the shared setup data the owner maintains (SYNC-3).
        try {
            $state    = $this->sequences->state($context->branchId);
            $response = $this->call($peer, '/api/hms/sync/pull', [
                'since' => (int) $state['pulled_through'],
                'limit' => $settings->syncBatchSize(),
            ]);

            $rows = \is_array($response['rows'] ?? null) ? $response['rows'] : [];

            if ($rows !== []) {
                $applied          = $this->receive($context, ['rows' => $rows]);
                $result['pulled'] = $applied['applied'];
            }

            $this->sequences->recordSuccess(
                $context->branchId,
                'pull',
                (int) ($response['through'] ?? $state['pulled_through']),
                $now,
            );
        } catch (\Throwable $e) {
            $result['errors'][] = 'pull: ' . $e->getMessage();
            $this->sequences->recordError($context->branchId, 'pull: ' . $e->getMessage(), $now);
        }

        return $result + ['status' => $this->status($context)];
    }

    /**
     * One call to the peer.
     *
     * SYNC-10: "Data in transit uses HTTPS/TLS. Each branch server
     * authenticates to the cloud with its own key." The key goes in a header,
     * never in the URL — a URL is logged by every proxy between here and there.
     *
     * @param  array{url: string, key: string} $peer
     * @param  array<string, mixed>            $body
     * @return array<string, mixed>
     */
    private function call(array $peer, string $path, array $body): array
    {
        $url = rtrim($peer['url'], '/') . $path;

        if (!str_starts_with(strtolower($url), 'https://')) {
            // Refused rather than warned about. Patient data over plain HTTP is
            // the one failure that cannot be undone once it has happened.
            throw new ServiceException(
                'The cloud address must be an https:// URL (SYNC-10).',
                layer: 'service.hospital.sync',
            );
        }

        $response = $this->http
            ?->pending()
            ->withHeader('X-Branch-Key', $peer['key'])
            ->withHeader('Accept', 'application/json')
            ->post($url, $body);

        if ($response === null) {
            throw new ServiceException('No HTTP client is available.', layer: 'service.hospital.sync');
        }

        $status = $response->status();

        if ($status < 200 || $status >= 300) {
            throw new ServiceException(
                sprintf('The cloud answered %d.', $status),
                layer:   'service.hospital.sync',
                context: ['url' => $path, 'status' => $status],
            );
        }

        $decoded = $response->json();

        return \is_array($decoded) ? $decoded : [];
    }

    /** @return array{url: string, key: string}|null */
    private function peer(): ?array
    {
        $url = trim((string) (env('HMS_SYNC_PEER_URL') ?: ''));
        $key = trim((string) (env('HMS_SYNC_KEY') ?: ''));

        return $url === '' || $key === '' ? null : ['url' => $url, 'key' => $key];
    }

    private function role(): string
    {
        return strtolower(trim((string) (env('HMS_SYNC_ROLE') ?: 'branch'))) === 'cloud' ? 'cloud' : 'branch';
    }

    private function cursor(HospitalContext $context): int
    {
        $state = $this->sequences->state($context->branchId);

        return (int) ($state['pushed_through'] ?? 0);
    }

    /**
     * Why a row was refused, in words an administrator can act on.
     *
     * SYNC-9 says problems "must show in plain words to the Admin … never
     * silently fail", and the repository's own message — "Failed to apply an
     * incoming row" — is not that. The CAUSE is what matters, and the one that
     * actually happens is a natural-key collision: two nodes that were offline
     * both created a user called `admin`, or a branch coded `RS`. Their UUIDs
     * differ, so neither is an update of the other, and the unique index
     * refuses the second. That needs a person, and the message has to say so.
     */
    private static function explain(\Throwable $e): string
    {
        $cause = $e;

        while ($cause->getPrevious() !== null) {
            $cause = $cause->getPrevious();
        }

        $detail = trim($cause->getMessage());

        if (preg_match('/unique|duplicate/i', $detail) === 1) {
            return 'A different record already holds one of this row\'s unique values '
                . '(a username, a branch code or a printed number). Both were created while '
                . 'offline, so one of them has to be renamed by hand. ' . $detail;
        }

        return $detail === '' ? $e->getMessage() : $detail;
    }

    /** 5.12: "sync failed for more than 24 hours." */
    private function isStale(array $state): bool
    {
        $last = $state['last_success_at'] ?? null;

        if (!\is_string($last) || $last === '') {
            // Never synced is not stale on day one; it becomes stale once
            // there is something waiting that has never got out.
            return (int) ($state['current_rev'] ?? 0) > 0;
        }

        return $last < $this->work->now()->modify('-24 hours')->format('Y-m-d H:i:s');
    }
}
