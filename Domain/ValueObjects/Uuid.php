<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The primary key of every row in this module.
 *
 * SRS 6.1: "Primary key is a UUID generated on the client or server, never an
 * auto-increment number, so offline branches never collide." That is the whole
 * reason. A branch with no internet cannot ask anybody what the next number is,
 * so it must be able to mint a key that is still unique when four branches
 * reconnect at once.
 *
 * The PRINTED numbers — patient, visit, bill, receipt — are a different thing
 * entirely and are sequential per branch; see {@see SequenceFormat}. A person
 * reads those. Nobody reads a UUID.
 */
final readonly class Uuid
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    private function __construct(public string $value)
    {
    }

    /** A fresh v4, from the CSPRNG. */
    public static function v4(): self
    {
        $bytes = random_bytes(16);

        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);  // version 4
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);  // variant RFC 4122

        return new self(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)));
    }

    /**
     * A uuid that arrived from somewhere else — a client-minted key on a sync
     * push, or a path parameter.
     *
     * @throws \DomainException when it is not one
     */
    public static function from(string $value): self
    {
        $value = strtolower(trim($value));

        if (!self::looksValid($value)) {
            throw new \DomainException('Not a version 4 UUID.');
        }

        return new self($value);
    }

    public static function looksValid(string $value): bool
    {
        return preg_match(self::PATTERN, trim($value)) === 1;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
