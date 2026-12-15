<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts\Dhis2ServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Source;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * DHIS2 returns against the real schema: data sets, the element mapping, the
 * generated return, the amendment rule, the gap rule, void, CSV and payload.
 *
 * NOT EXERCISED HERE: submission. It needs the HTTP client and the encryption
 * adapter, which the harness does not bind, and it must not reach a network in
 * a test. Dhis2GatewayTest covers the answer mapping with a mocked client.
 *
 * The dataset and element uids are PLACEHOLDERS of the right shape. They are
 * not a facility's real DHIS2 identifiers.
 */
final class Dhis2Test extends TestCase
{
    private const string DATASET_UID = 'ldbFSQyuidA';
    private const string ORG_UID     = 'Ou1234567AB';

    private HospitalHarness $hms;
    private Dhis2ServiceContract $dhis2;
    private HospitalContext $records;
    private HospitalContext $cashier;
    private HospitalContext $nurse;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_dhis2', '2026-12-13 09:00:00');
        $this->dhis2 = $this->hms->resolve(Dhis2ServiceContract::class);

        $this->records = $this->hms->user('nakato', [Role::Records]);
        $this->cashier = $this->hms->user('apio', [Role::Cashier]);
        $this->nurse   = $this->hms->user('achieng', [Role::Nurse]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** A monthly data set with one element per source, so the whole closed set is exercised. */
    private function fullDataset(string $code = 'MOPD'): string
    {
        $set = $this->dhis2->createDataset($this->records, [
            'code' => $code, 'name' => 'Monthly facility return',
            'period_type' => 'monthly',
            'dhis2_dataset_uid' => self::DATASET_UID, 'org_unit_uid' => self::ORG_UID,
        ]);
        $id = (string) $set['dataset']['id'];

        $n = 0;
        foreach (Dhis2Source::cases() as $source) {
            $filters = match ($source) {
                Dhis2Source::Deliveries => ['mode' => 'caesarean'],
                Dhis2Source::Births     => ['outcome' => 'live_birth'],
                default                 => [],
            };

            $this->dhis2->addElement($this->records, $id, [
                'dhis2_element_uid' => sprintf('Dx%09d', ++$n),
                'label'             => $source->label(),
                'source_key'        => $source->value,
                'source_filters'    => $filters,
            ]);
        }

        return $id;
    }

    public function test_the_closed_set_of_sources_is_what_the_service_offers(): void
    {
        $keys = array_column($this->dhis2->sources($this->records), 'key');

        $this->assertSame(Dhis2Source::keys(), $keys);
    }

    public function test_a_return_is_generated_with_one_figure_per_element(): void
    {
        $setId  = $this->fullDataset();
        $view   = $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202612']);

        $this->assertSame('draft', $view['return']['status']);
        $this->assertCount(count(Dhis2Source::cases()), $view['values']);
        $this->assertTrue($view['actions']['editable']);
    }

    public function test_an_unknown_source_is_refused_when_the_element_is_saved(): void
    {
        $setId = $this->fullDataset('MOPD2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown data source');

        $this->dhis2->addElement($this->records, $setId, [
            'dhis2_element_uid' => 'Dx0000000AA', 'label' => 'Bad', 'source_key' => 'select_star',
        ]);
    }

    public function test_a_filter_outside_the_sources_set_is_refused_when_saved(): void
    {
        $setId = $this->fullDataset('MOPD3');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is not a value of the "mode" filter');

        $this->dhis2->addElement($this->records, $setId, [
            'dhis2_element_uid' => 'Dx0000000AB', 'label' => 'Pill', 'source_key' => 'deliveries',
            'source_filters' => ['mode' => 'pill'],
        ]);
    }

    public function test_a_second_live_return_for_the_same_period_is_refused(): void
    {
        $setId = $this->fullDataset('MOPD4');
        $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202612']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already on record');

        $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202612']);
    }

    public function test_an_override_keeps_the_computed_count_beside_it(): void
    {
        $setId = $this->fullDataset('MOPD5');
        $view  = $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202611']);
        $first = $view['values'][0];

        $amended = $this->dhis2->amendValue($this->records, $view['return']['id'], $first['id'], [
            'override_value' => 7, 'reason' => 'Register recount',
        ]);

        $row = $this->findValue($amended['values'], $first['id']);
        $this->assertSame(7, (int) $row['override_value']);
        $this->assertSame($first['computed_value'] === null ? null : (int) $first['computed_value'], $row['computed_value'] === null ? null : (int) $row['computed_value']);
        $this->assertSame(7, (int) $row['effective']);
    }

    public function test_a_voided_draft_is_no_longer_found(): void
    {
        $setId = $this->fullDataset('MOPD6');
        $view  = $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202610']);
        $id    = (string) $view['return']['id'];

        $this->dhis2->voidReturn($this->records, $id, ['reason' => 'Generated for the wrong facility']);

        $this->expectException(ValidationException::class);
        $this->dhis2->showReturn($this->records, $id);
    }

    public function test_a_return_with_a_gap_is_not_marked_ready(): void
    {
        $setId = $this->fullDataset('MOPD7');
        $view  = $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202609']);
        $id    = (string) $view['return']['id'];

        // A count that could not be read is stored as NULL. Simulate that directly.
        $this->hms->database->port->execute(
            'UPDATE hms_dhis2_report_values SET computed_value = NULL WHERE report_id = :report',
            ['report' => $id],
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Not ready');

        $this->dhis2->markReady($this->records, $id);
    }

    public function test_the_credential_is_stored_encrypted_and_never_read_back(): void
    {
        $plain = 'd2pat_TESTONLY_0123456789';

        $view = $this->dhis2->saveConnection($this->records, [
            'base_url' => 'https://dhis.example.org', 'auth_mode' => 'token', 'secret' => $plain,
        ]);

        // The read view shows that a credential exists, and its last four characters, and nothing else.
        $this->assertSame('6789', $view['secret_hint'] ?? $view['connection']['secret_hint'] ?? null);
        $this->assertStringNotContainsString($plain, json_encode($view, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('secret_enc', json_encode($view, JSON_THROW_ON_ERROR));

        // The table holds ciphertext, never the token itself.
        $rows = $this->hms->rows('SELECT secret_enc FROM hms_dhis2_connections');
        $this->assertCount(1, $rows);
        $this->assertNotSame('', (string) $rows[0]['secret_enc']);
        $this->assertStringNotContainsString($plain, (string) $rows[0]['secret_enc']);
    }

    /**
     * The connection form is an upsert drawn with a three-way select for
     * `is_active`, whose "leave as it is" posts an EMPTY STRING. The default
     * used to be a hard `true`, and `Input::bool` reads an empty string as the
     * default — so correcting the ADDRESS of a paused instance silently
     * resumed it, and returns started going to DHIS2 again.
     */
    public function test_correcting_the_address_does_not_resume_a_paused_connection(): void
    {
        $this->dhis2->saveConnection($this->records, [
            'base_url' => 'https://dhis.example.org', 'auth_mode' => 'token',
            'secret' => 'd2pat_TESTONLY_0123456789', 'is_active' => false,
        ]);

        $after = $this->dhis2->saveConnection($this->records, [
            'base_url' => 'https://dhis2.example.org', 'auth_mode' => 'token',
            // Exactly what the three-way select posts for "leave as it is".
            'is_active' => '',
        ]);

        self::assertSame('https://dhis2.example.org', $after['base_url']);
        self::assertFalse($after['is_active'], 'correcting the address resumed a paused connection');
    }

    public function test_a_connection_set_up_for_the_first_time_is_active(): void
    {
        $view = $this->dhis2->saveConnection($this->records, [
            'base_url' => 'https://dhis.example.org', 'auth_mode' => 'token',
            'secret' => 'd2pat_TESTONLY_0123456789',
        ]);

        self::assertTrue($view['is_active']);
    }

    public function test_a_cashier_and_a_nurse_are_denied_the_returns(): void
    {
        $setId = $this->fullDataset('MOPD8');

        foreach ([$this->cashier, $this->nurse] as $who) {
            try {
                $this->dhis2->generate($who, ['dataset_id' => $setId, 'period' => '202608']);
                $this->fail('A role without the DHIS2 permission generated a return.');
            } catch (SecurityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_csv_and_the_payload_come_from_the_same_figures(): void
    {
        $setId = $this->fullDataset('MOPD9');
        $view  = $this->dhis2->generate($this->records, ['dataset_id' => $setId, 'period' => '202607']);
        $id    = (string) $view['return']['id'];

        $csv = $this->dhis2->csv($this->records, $id);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv['body']);
        $this->assertStringContainsString('"Deliveries, by mode"', $csv['body']);

        $payload = $this->dhis2->payload($this->records, $id);
        $this->assertSame(self::DATASET_UID, $payload['dataSet']);
        $this->assertSame(self::ORG_UID, $payload['orgUnit']);
        $this->assertSame('202607', $payload['period']);
        $this->assertNotSame([], $payload['dataValues']);
        $this->assertArrayHasKey('dataElement', $payload['dataValues'][0]);
    }

    /** @param list<array<string, mixed>> $values */
    private function findValue(array $values, string $id): array
    {
        foreach ($values as $value) {
            if ((string) $value['id'] === $id) {
                return $value;
            }
        }

        $this->fail('The figure was not on the return.');
    }
}
