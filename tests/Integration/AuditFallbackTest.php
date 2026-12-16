<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts\AuditFallbackContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Application\Support\WriteLedger;
use Plugins\Hospital\Infrastructure\Http\Stages\AuditFallbackStage;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * NOTHING CHANGES IN THIS HOSPITAL WITHOUT A LINE SAYING WHO CHANGED IT.
 *
 * SRS 3.4 asks for an audit log, and the services write one by name — a sale, a
 * void, a price change. Measured across this module's services, though, coverage
 * was never complete: `SyncService` and `ReportService` recorded nothing at all,
 * `LabService` one line, `VisitService` two. That is not a list to go and fix,
 * because the next service written will be no different. So the write path
 * itself now reports, and whatever reached the database unexplained gets a line
 * at the end of the request.
 *
 * These tests drive the real chain: a real database, the real `UnitOfWork`, the
 * real `AuditTrail`, and the contract resolved EXACTLY as the pipeline stage
 * resolves it — from outside the module, through `make()`. That last detail is
 * the one worth having a test for. The first version of this held
 * {@see WriteLedger} in the stage directly and served a 500 on every hospital
 * route, because a route filter runs in the kernel's scope and the kernel
 * refuses an internal binding from there, in as many words.
 */
final class AuditFallbackTest extends TestCase
{
    private HospitalHarness $hms;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_auditfallback');
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /**
     * The bug this file exists for. `resolve()` goes through `make()` from
     * outside the module, which is what a filter stage does; if the contract is
     * ever demoted to `bindInternal()`, or quietly dropped from `exposes[]`,
     * this fails here rather than on a tenant's first request.
     */
    public function test_the_contract_resolves_from_outside_the_module(): void
    {
        $fallback = $this->hms->resolve(AuditFallbackContract::class);

        self::assertInstanceOf(AuditFallbackContract::class, $fallback);
    }

    public function test_a_write_nobody_audited_gets_a_line(): void
    {
        $before = $this->lines();

        // A committed change with no audit call after it — the shape of every
        // write in the two services that audit nothing.
        $this->hms->makeInScope(UnitOfWork::class)->write(
            $this->hms->owner,
            'Renaming a tariff',
            static function (): void {
            },
        );

        $wrote = $this->hms->resolve(AuditFallbackContract::class)
            ->recordIfSilent('hms.tariffs.update' . AuditFallbackContract::UNNAMED_SUFFIX, ['method' => 'POST']);

        self::assertTrue($wrote, 'the fallback declined to write a line for an unexplained change');

        $lines = $this->lines();

        self::assertCount($before === [] ? 1 : count($before) + 1, $lines);

        $line = $lines[array_key_last($lines)];

        self::assertSame('hms.tariffs.update.unnamed', $line['action']);
        self::assertSame($this->hms->owner->userId, (string) $line['user_id']);
        self::assertSame($this->hms->owner->username, (string) $line['username']);
        self::assertSame('hms_audit_log', (string) $line['entity']);

        // A line the owner can never read is the bug AuditTrail exists to fix.
        self::assertGreaterThan(0, (int) $line['rev']);

        $details = json_decode((string) $line['details'], true);

        self::assertSame('Renaming a tariff', $details['act'] ?? null);
        self::assertSame('POST', $details['method'] ?? null);
    }

    public function test_a_request_that_audited_itself_gets_no_second_line(): void
    {
        $ledger = $this->hms->makeInScope(WriteLedger::class);

        $this->hms->makeInScope(UnitOfWork::class)->write(
            $this->hms->owner,
            'Registering a patient',
            static function (): void {
            },
        );

        // What a service's own `audit->record()` does, through the same trail.
        $this->hms->makeInScope(AuditTrail::class)->record(
            $this->hms->branchId,
            $this->hms->owner->userId,
            $this->hms->owner->username,
            'patient.registered',
            'patient',
            'p-1',
            [],
            null,
            '2026-11-18 10:30:00',
        );

        self::assertTrue($ledger->audited(), 'AuditTrail did not mark the ledger');
        self::assertFalse($ledger->isSilent());

        $wrote = $this->hms->resolve(AuditFallbackContract::class)->recordIfSilent('hms.patients.store.unnamed');

        self::assertFalse($wrote);

        $actions = array_column($this->lines(), 'action');

        self::assertContains('patient.registered', $actions);
        self::assertNotContains('hms.patients.store.unnamed', $actions);
    }

    /** A request that only read something has nothing to explain. */
    public function test_a_read_only_request_gets_no_line(): void
    {
        $before = count($this->lines());

        $wrote = $this->hms->resolve(AuditFallbackContract::class)->recordIfSilent('hms.patients.index.unnamed');

        self::assertFalse($wrote);
        self::assertCount($before, $this->lines());
    }

    /** A change that was rolled back changed nothing, so it owes nothing. */
    public function test_a_rolled_back_write_gets_no_line(): void
    {
        $before = count($this->lines());

        try {
            $this->hms->makeInScope(UnitOfWork::class)->write(
                $this->hms->owner,
                'Selling medicine',
                static function (): void {
                    throw new \DomainException('deliberate');
                },
            );

            self::fail('the write did not fail');
        } catch (\DomainException) {
            // Expected.
        }

        $wrote = $this->hms->resolve(AuditFallbackContract::class)->recordIfSilent('hms.sales.store.unnamed');

        self::assertFalse($wrote, 'a rolled-back act was recorded as a change');
        self::assertCount($before, $this->lines());
    }

    /**
     * The ledger the stage reports on is the one the write path marks. Two
     * instances would mean the stage asking a ledger nothing ever wrote to, and
     * every fallback line silently missing.
     */
    public function test_one_ledger_serves_the_whole_request(): void
    {
        self::assertSame(
            $this->hms->makeInScope(WriteLedger::class),
            $this->hms->makeInScope(WriteLedger::class),
        );
    }

    /**
     * The first act names the request, not the last. `AuditTrail` writes its own
     * line through `UnitOfWork` too, so the last description a request leaves
     * behind is often "Recording an audit line" — which explains nothing.
     */
    public function test_the_line_names_the_first_act_not_the_last(): void
    {
        $work = $this->hms->makeInScope(UnitOfWork::class);

        $work->write($this->hms->owner, 'Adjusting stock', static function (): void {
        });
        $work->write($this->hms->owner, 'Recording an audit line', static function (): void {
        });

        $this->hms->resolve(AuditFallbackContract::class)->recordIfSilent('hms.stock.adjust.unnamed');

        $lines   = $this->lines();
        $details = json_decode((string) $lines[array_key_last($lines)]['details'], true);

        self::assertSame('Adjusting stock', $details['act'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        return $this->hms->rows('SELECT * FROM hms_audit_log ORDER BY rev ASC');
    }
}
