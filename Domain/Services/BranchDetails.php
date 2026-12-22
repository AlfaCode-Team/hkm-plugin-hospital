<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * What a branch row has to look like, in ONE place.
 *
 * FR-11.3 gives a hospital more than one branch, and there are two ways a
 * branch comes into being:
 *
 *   the hospital's own owner   {@see \Plugins\Hospital\Application\Services\AdminService::createBranch()}
 *   the platform operator      {@see \Plugins\HospitalPlatform\Application\Services\HospitalBranches::add()}
 *
 * Both write `hms_branches`, and until this class existed both carried their
 * own copy of the code pattern and the four column widths — in two different
 * repositories, which is where a rule change lands in one of them and nowhere
 * else. The two paths still DIFFER, deliberately (one issues a sync key, one
 * does not), but what a branch IS cannot be allowed to differ with them.
 *
 * ── WHY THE CODE IS SHAPED THE WAY IT IS ────────────────────────────────────
 * The code prefixes every number this branch will ever print (6.3,
 * {@see SequenceFormat}), so it is read off a receipt by people and typed back
 * in. Upper-case letters and digits only, because `RS-000123` has to survive a
 * phone call and a photocopy; 2 to 8 characters, because it is a prefix and
 * not a name.
 *
 * It is also the reason the code can never be CHANGED once issued: yesterday's
 * receipts carry the old prefix and today's would carry the new one, with
 * nothing to tie the two series together.
 *
 * ── REFUSALS ARE \DomainException ───────────────────────────────────────────
 * PHP's own, per the kernel's layer rules — a Domain class imports nothing
 * outside `Domain/`, so it is the only exception available here, and it maps
 * to a 422 with its message intact. The messages are written for the person
 * typing into the form, not for a log: they say what is wrong AND what to do.
 */
final class BranchDetails
{
    /** Upper-case letters and digits, 2 to 8. See the class note. */
    public const string CODE_PATTERN = '/^[A-Z0-9]{2,8}$/';

    public const int NAME_MAX    = 160;
    public const int ADDRESS_MAX = 255;
    public const int PHONE_MAX   = 40;

    /**
     * Normalise and check one branch's details.
     *
     * Returns the values as they should be STORED: the code upper-cased, the
     * strings trimmed, and an omitted address or phone as null rather than the
     * empty string — `hms_branches` makes both nullable, and a row holding `''`
     * for a phone number claims the hospital gave one.
     *
     * The caller still owns the duplicate-code check, because that needs the
     * repository and this class may not have one.
     *
     * @param  array<string, mixed> $input  code, name, address, phone
     * @return array{code: string, name: string, address: ?string, phone: ?string}
     *
     * @throws \DomainException if anything is missing, mis-shaped or too long
     */
    public static function clean(array $input): array
    {
        $code    = strtoupper(trim((string) ($input['code'] ?? '')));
        $name    = trim((string) ($input['name'] ?? ''));
        $address = trim((string) ($input['address'] ?? ''));
        $phone   = trim((string) ($input['phone'] ?? ''));

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new \DomainException(
                'Use 2 to 8 letters or digits for the branch code — it prefixes every number '
                . 'this branch prints, so it has to be readable off a receipt.',
            );
        }

        if ($name === '') {
            throw new \DomainException('Give the branch a name — it is what staff pick it by.');
        }

        foreach ([
            ['name', $name, self::NAME_MAX],
            ['address', $address, self::ADDRESS_MAX],
            ['phone', $phone, self::PHONE_MAX],
        ] as [$field, $value, $max]) {
            if (mb_strlen($value) > $max) {
                throw new \DomainException(
                    "The branch {$field} is too long — {$max} characters at most, and this is "
                    . mb_strlen($value) . '.',
                );
            }
        }

        return [
            'code'    => $code,
            'name'    => $name,
            'address' => $address === '' ? null : $address,
            'phone'   => $phone === '' ? null : $phone,
        ];
    }
}
