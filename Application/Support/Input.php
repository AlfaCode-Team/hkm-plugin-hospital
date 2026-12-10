<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;

/**
 * Turning what arrived over the wire into something the domain will accept.
 *
 * Every refusal is a {@see ValidationException} carrying the FIELD, so the
 * desktop client can put the message under the box it belongs to rather than
 * in a dialog that says "invalid input" and leaves the user hunting.
 *
 * Nothing here is clever. It exists so that fourteen services do not each
 * invent their own idea of what an empty string means.
 */
final class Input
{
    /**
     * A refusal, carrying the message TWICE on purpose.
     *
     * The field map is what the client renders under the right box. The
     * exception MESSAGE is what reaches a log, an exception report and
     * anything that catches a Throwable and prints it — and the kernel's
     * default, "The request data is invalid.", says nothing a person can act
     * on. The two must not be allowed to drift, so there is one place that
     * sets both.
     */
    public static function refuse(string $field, string $message): ValidationException
    {
        return new ValidationException([$field => $message], $message);
    }

    /** @param array<string, mixed> $input */
    public static function string(array $input, string $field, int $max = 255): string
    {
        $value = trim((string) ($input[$field] ?? ''));

        if ($value === '') {
            throw self::refuse($field, 'This is required.');
        }

        if (mb_strlen($value) > $max) {
            throw self::refuse($field, sprintf('Keep this under %d characters.', $max));
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    public static function optionalString(array $input, string $field, int $max = 255): ?string
    {
        $value = trim((string) ($input[$field] ?? ''));

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $max) {
            throw self::refuse($field, sprintf('Keep this under %d characters.', $max));
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    public static function uuid(array $input, string $field): string
    {
        $value = trim((string) ($input[$field] ?? ''));

        if (!Uuid::looksValid($value)) {
            throw self::refuse($field, 'This is required.');
        }

        return strtolower($value);
    }

    /** @param array<string, mixed> $input */
    public static function optionalUuid(array $input, string $field): ?string
    {
        $value = trim((string) ($input[$field] ?? ''));

        if ($value === '') {
            return null;
        }

        if (!Uuid::looksValid($value)) {
            throw self::refuse($field, 'This does not look like a valid reference.');
        }

        return strtolower($value);
    }

    /**
     * Money, in whole shillings (6.1).
     *
     * A float is REFUSED rather than rounded. `1500.5` from a client means the
     * client has a bug, and quietly turning it into 1500 or 1501 puts the
     * difference somewhere nobody will look for it.
     *
     * @param array<string, mixed> $input
     */
    public static function money(array $input, string $field, bool $required = true): ?int
    {
        $raw = $input[$field] ?? null;

        if ($raw === null || $raw === '') {
            if ($required) {
                throw self::refuse($field, 'An amount is required.');
            }

            return null;
        }

        try {
            return Money::parse($raw, $field)->amount;
        } catch (\DomainException $e) {
            throw self::refuse($field, $e->getMessage());
        }
    }

    /** @param array<string, mixed> $input */
    public static function int(array $input, string $field, ?int $min = null, ?int $max = null, bool $required = true): ?int
    {
        $raw = $input[$field] ?? null;

        if ($raw === null || $raw === '') {
            if ($required) {
                throw self::refuse($field, 'A number is required.');
            }

            return null;
        }

        // A float is refused, not truncated: "2.5 tablets" from a client is a
        // bug in the client, and silently dispensing 2 hides it.
        $value = match (true) {
            \is_int($raw) => $raw,
            \is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1 => (int) trim($raw),
            default => throw self::refuse($field, 'This must be a whole number.'),
        };

        if ($min !== null && $value < $min) {
            throw self::refuse($field, sprintf('This cannot be below %d.', $min));
        }

        if ($max !== null && $value > $max) {
            throw self::refuse($field, sprintf('This cannot be above %d.', $max));
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    public static function decimal(array $input, string $field, ?float $min = null, ?float $max = null): ?float
    {
        $raw = $input[$field] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (!is_numeric($raw)) {
            throw self::refuse($field, 'This must be a number.');
        }

        $value = (float) $raw;

        if ($min !== null && $value < $min) {
            throw self::refuse($field, sprintf('This cannot be below %s.', $min));
        }

        if ($max !== null && $value > $max) {
            throw self::refuse($field, sprintf('This cannot be above %s.', $max));
        }

        return $value;
    }

    public static function bool(array $input, string $field, bool $default = false): bool
    {
        $raw = $input[$field] ?? null;

        if ($raw === null || $raw === '') {
            return $default;
        }

        if (\is_bool($raw)) {
            return $raw;
        }

        return \in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * A date as Y-m-d.
     *
     * Checked by round-tripping through DateTimeImmutable rather than a regex:
     * "2026-02-31" matches every regex anyone writes and is not a date.
     *
     * @param array<string, mixed> $input
     */
    public static function date(array $input, string $field, bool $required = true): ?string
    {
        $raw = trim((string) ($input[$field] ?? ''));

        if ($raw === '') {
            if ($required) {
                throw self::refuse($field, 'A date is required.');
            }

            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw self::refuse($field, 'Write the date as YYYY-MM-DD.');
        }

        return $raw;
    }

    /**
     * One of a fixed set.
     *
     * @param  array<string, mixed> $input
     * @param  list<string>         $allowed
     */
    public static function oneOf(array $input, string $field, array $allowed, ?string $default = null): string
    {
        $value = strtolower(trim((string) ($input[$field] ?? '')));

        if ($value === '' && $default !== null) {
            return $default;
        }

        if (!\in_array($value, $allowed, true)) {
            throw self::refuse($field, sprintf('Choose one of: %s.', implode(', ', $allowed)));
        }

        return $value;
    }

    /**
     * A list of rows — a cart, a prescription, a set of lab orders.
     *
     * @param  array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    public static function rows(array $input, string $field, int $min = 1, int $max = 200): array
    {
        $raw = $input[$field] ?? null;

        if (!\is_array($raw)) {
            throw self::refuse($field, 'A list of items is required.');
        }

        $rows = array_values(array_filter($raw, static fn(mixed $r): bool => \is_array($r)));

        if (\count($rows) < $min) {
            throw self::refuse($field, sprintf('Add at least %d item.', $min));
        }

        if (\count($rows) > $max) {
            throw self::refuse($field, sprintf('No more than %d items at a time.', $max));
        }

        return $rows;
    }

    /**
     * Page and size, clamped.
     *
     * The ceiling is not politeness: UI-4 gives every screen two seconds on a
     * dual-core PC, and an unbounded `per_page` from a client is how one
     * request takes the branch server down for everybody else on the LAN.
     *
     * @param  array<string, mixed> $input
     * @return array{page: int, perPage: int, offset: int}
     */
    public static function paging(array $input, int $default = 25, int $ceiling = 200): array
    {
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = (int) ($input['per_page'] ?? $default);
        $perPage = max(1, min($ceiling, $perPage === 0 ? $default : $perPage));

        return ['page' => $page, 'perPage' => $perPage, 'offset' => ($page - 1) * $perPage];
    }

    /**
     * A reason, for anything irreversible — a void, a stock adjustment, a
     * cancelled visit.
     *
     * FR-7.5 makes it mandatory on a stock adjustment and FR-8.5 on a voided
     * sale, and 3.4 puts both in the audit log. A blank reason in an audit log
     * is a row that records that something happened and nothing about why.
     *
     * @param array<string, mixed> $input
     */
    public static function reason(array $input, string $field = 'reason'): string
    {
        $value = trim((string) ($input[$field] ?? ''));

        if (mb_strlen($value) < 3) {
            throw self::refuse($field, 'Say why. This is recorded in the audit log and cannot be left blank.');
        }

        return mb_substr($value, 0, 255);
    }
}
