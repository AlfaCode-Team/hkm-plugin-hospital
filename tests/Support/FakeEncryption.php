<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;

/**
 * A reversible stand-in for EncryptionPort. It is NOT encryption — it is a
 * marker the tests can see, so that "the column does not hold the plaintext"
 * and "the value round-trips" are both checkable without a real key.
 */
final class FakeEncryption implements EncryptionPort
{
    private const string MARK = 'enc1:';

    public function encrypt(mixed $value, bool $serialize = true): string
    {
        return self::MARK . base64_encode($serialize ? serialize($value) : (string) $value);
    }

    public function decrypt(string $payload, bool $unserialize = true): mixed
    {
        $raw = $this->unwrap($payload);

        return $unserialize ? unserialize($raw) : $raw;
    }

    public function encryptString(string $value): string
    {
        return self::MARK . base64_encode($value);
    }

    public function decryptString(string $payload): string
    {
        return $this->unwrap($payload);
    }

    private function unwrap(string $payload): string
    {
        if (!str_starts_with($payload, self::MARK)) {
            throw new \RuntimeException('Not a payload this fake produced.');
        }

        $decoded = base64_decode(substr($payload, strlen(self::MARK)), true);

        if ($decoded === false) {
            throw new \RuntimeException('Corrupt payload.');
        }

        return $decoded;
    }
}
