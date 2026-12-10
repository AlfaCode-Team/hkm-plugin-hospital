<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Uuid;

/**
 * `hms_settings` — FR-11.2, and the home of every switch the SRS leaves to the
 * hospital: the receipt footer, the vitals thresholds (FR-2.4), whether lab
 * results are held until paid (FR-4.6), whether stock may go negative
 * (FR-7.6), and the two shift boundaries (3.3).
 *
 * Values are stored as JSON text and decoded on read. A column per setting
 * would mean a migration per setting, and the hospital changing its receipt
 * footer must not be a deployment.
 */
final class SettingsRepository extends HospitalRepository
{
    /**
     * Settings already read in this request, keyed by branch.
     *
     * HospitalSettings' own note says the table is read once per request and
     * held — and that was true of one service, not of a request. A POS sale
     * reaches four services and each one loaded the settings again, so the
     * sentence described an intention rather than the behaviour. The memo lives
     * HERE because a repository is bound `bindInternal`, which is shared within
     * the request and discarded with it: there is no instance to leak between
     * requests under OpenSwoole, which a static would have been.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $cache = [];

    protected function table(): string
    {
        return 'hms_settings';
    }

    /**
     * Every setting for a branch, decoded.
     *
     * @return array<string, mixed>
     */
    public function all(?string $branchId): array
    {
        $key = $branchId ?? '';

        if (\array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        return $this->cache[$key] = $this->guard('read settings', function () use ($branchId): array {
            [$where, $params] = $this->liveIn($branchId);

            $rows = $this->db->query(
                'SELECT setting_key, setting_value FROM hms_settings WHERE ' . $where,
                $params,
            );

            $settings = [];

            foreach ($rows as $row) {
                $settings[(string) $row['setting_key']] = self::decode($row['setting_value']);
            }

            return $settings;
        });
    }

    /**
     * Write one setting. Upserted by hand rather than through
     * DatabasePort::upsert(), because the unique key is (branch_id,
     * setting_key) and the row still has to carry a fresh revision either way —
     * which means reading it first regardless.
     */
    public function put(?string $branchId, string $key, mixed $value, WriteStamp $stamp): void
    {
        // Whatever was read earlier in this request is now stale.
        $this->cache = [];

        $this->guard('save a setting', function () use ($branchId, $key, $value, $stamp): void {
            $encoded = self::encode($value);

            $existing = $this->db->queryOne(
                'SELECT id FROM hms_settings WHERE setting_key = :key AND '
                . ($branchId === null ? 'branch_id IS NULL' : 'branch_id = :branch'),
                $branchId === null ? ['key' => $key] : ['key' => $key, 'branch' => $branchId],
            );

            if ($existing === null) {
                $this->insertRow(
                    ['id' => Uuid::v4()->value, 'setting_key' => $key, 'setting_value' => $encoded],
                    $stamp,
                );

                return;
            }

            // A setting that was voided and is being set again comes back to
            // life; otherwise "reset to default" would make the key
            // permanently unwritable.
            $this->db->execute(
                'UPDATE hms_settings SET setting_value = :value, is_voided = :live, void_reason = :cleared,'
                . ' rev = :rev, device_id = :device, updated_at = :now, updated_by = :by WHERE id = :id',
                [
                    'value'   => $encoded,
                    'live'    => 0,
                    'cleared' => null,
                    'rev'     => $stamp->rev,
                    'device'  => $stamp->deviceId,
                    'now'     => $stamp->at,
                    'by'      => $stamp->userId,
                    'id'      => (string) $existing['id'],
                ],
            );
        });
    }

    /**
     * Encoded as JSON so a value keeps its TYPE.
     *
     * Stored bare, `false` and the string "false" are the same four
     * characters, and a hospital that turned negative stock off would find it
     * read back as the truthy string "false" — the exact opposite of what the
     * administrator set, with no error anywhere.
     */
    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function decode(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // A value written by hand in a database client, or carried over
            // from an older format. Returned as the plain string it is: losing
            // the hospital's receipt footer because it was not valid JSON
            // would be worse than returning it untyped.
            return (string) $raw;
        }
    }
}
