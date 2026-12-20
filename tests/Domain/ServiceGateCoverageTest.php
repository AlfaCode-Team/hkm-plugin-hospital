<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;

/**
 * "Check every role against the role table so no role can see or do more than
 * its level allows."
 *
 * PermissionMatrixTest proves the TABLE is right. This proves the table is
 * ASKED. It reads every service in the module and finds the public methods that
 * write to the database — `work->write()` or a hand-rolled transaction — then
 * insists each one of them put a question to `HospitalContext::assertCan()`
 * first.
 *
 * It exists because the alternative is reading 420 call sites by eye, once,
 * and then trusting that nobody adds the 421st without a gate. A method that
 * writes without asking is not a bug anybody notices: it works perfectly, for
 * everybody, which is the whole problem.
 *
 * The allowlist below is the complete set of writers that deliberately do NOT
 * consult the matrix, each with the control it uses instead. Every entry is
 * checked in both directions — an entry that no longer matches a real ungated
 * writer fails too, so the list cannot quietly rot into a blanket exemption.
 */
final class ServiceGateCoverageTest extends TestCase
{
    /**
     * Writers gated by something OTHER than the role matrix.
     *
     * @var array<string, string> Service::method => the control it uses instead
     */
    private const array GATED_ELSEWHERE = [
        // Before anybody has a role at all.
        'AuthService::login'              => 'pre-authentication: this is where the roles come from',
        'AuthService::changePassword'     => 'your own password, verified against the old one',
        'PasswordSetupService::complete'  => 'pre-authentication: redeems a one-time setup token',

        // Stricter than any letter in the matrix.
        'AdminService::createBranch'      => 'owner only, checked as Scope::Global on `admin` (FR-11.3)',

        // Your own row, found by your own user id — a level would add nothing,
        // because there is nothing here to widen to somebody else's.
        'ShiftService::close'             => 'closes the shift opened by this user, looked up by userId',
        'CommsService::markRead'          => 'writes a read receipt for this user only',
        'CommsService::setReminder'       => 'a reminder is personal; user_id is the signed-in user',
        'CommsService::completeReminder'  => 'refuses any reminder whose user_id is not this user',

        // Not a person.
        'MobileMoneyService::acceptCallback' => 'the provider, authenticated by the callback token',

        // Called BY a gated method, never from a controller: the approval is
        // spent by the act it authorises, which has already been checked.
        'ApprovalService::consume'        => 'internal; the act that spends the approval is gated itself',
    ];

    /** Where a write shows itself. */
    private const array WRITE_MARKERS = ['work->write(', 'transaction->begin('];

    public function test_every_service_method_that_writes_asks_the_matrix_first(): void
    {
        $ungated = [];

        foreach (self::writers() as $key => $gated) {
            if (!$gated && !isset(self::GATED_ELSEWHERE[$key])) {
                $ungated[] = $key;
            }
        }

        sort($ungated);

        $this->assertSame([], $ungated, sprintf(
            "These service methods write to the database without calling assertCan():\n  %s\n\n"
            . "Add the gate, or — if the method is guarded by something stronger than a role "
            . "letter — list it in %s::GATED_ELSEWHERE with the control it uses instead.",
            implode("\n  ", $ungated),
            self::class,
        ));
    }

    public function test_the_allowlist_has_no_stale_entries(): void
    {
        $writers = self::writers();
        $stale   = [];

        foreach (self::GATED_ELSEWHERE as $key => $_why) {
            if (!array_key_exists($key, $writers)) {
                $stale[$key] = 'no longer a public service method that writes';
            } elseif ($writers[$key]) {
                $stale[$key] = 'now calls assertCan() — the exemption is spent';
            }
        }

        $this->assertSame([], $stale, sprintf(
            "GATED_ELSEWHERE lists methods that no longer need to be there:\n  %s\n\n"
            . 'Delete the entry. An allowlist nobody prunes becomes a list of things nobody checks.',
            implode("\n  ", array_map(
                static fn (string $k, string $v): string => $k . ' — ' . $v,
                array_keys($stale),
                array_values($stale),
            )),
        ));
    }

    public function test_the_scan_finds_the_services_at_all(): void
    {
        // A scanner that silently matches nothing is a green test that proves
        // nothing, which is worse than a red one. The floor is deliberately far
        // below the real figure; it is here to catch a moved directory or a
        // tokenizer change, not to be kept in step with the module.
        $writers = self::writers();

        $this->assertGreaterThan(150, count($writers), 'The service scan found almost nothing — has Application/Services moved?');
        $this->assertContains(true, array_values($writers), 'The scan found no gated writer, so its gate detection is broken.');
    }

    /**
     * Every public method of every service that writes, and whether it gates.
     *
     * Brace-counted off the real tokens rather than matched with a regular
     * expression: a service is two thousand lines of closures passed to
     * `work->write()`, and "the next `public function`" is not where a method
     * body ends when one of those closures declares its own.
     *
     * @return array<string, bool> Service::method => calls assertCan()
     */
    private static function writers(): array
    {
        $out = [];

        foreach (self::serviceFiles() as $file) {
            $class  = basename($file, '.php');
            $tokens = token_get_all((string) file_get_contents($file));
            $count  = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                if (!self::isPublicFunctionAt($tokens, $i)) {
                    continue;
                }

                $name = self::nameAfterFunction($tokens, $i);

                if ($name === null || $name === '__construct') {
                    continue;
                }

                $body = self::bodyAfter($tokens, $i);

                if ($body === null || !self::writes($body)) {
                    continue;
                }

                $out[$class . '::' . $name] = str_contains($body, 'assertCan(');
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function serviceFiles(): array
    {
        return glob(dirname(__DIR__, 2) . '/Application/Services/*.php') ?: [];
    }

    /**
     * Is token $i a `function` that is public?
     *
     * Public is the DEFAULT in PHP, so this cannot look for the keyword: it
     * looks backwards for `private`/`protected` and accepts anything else.
     *
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     */
    private static function isPublicFunctionAt(array $tokens, int $i): bool
    {
        if (!\is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            return false;
        }

        for ($j = $i - 1; $j >= 0; $j--) {
            $t = $tokens[$j];

            if (\is_string($t)) {
                return true;                       // `{`, `;`, `}` — nothing modified it
            }

            if (\in_array($t[0], [T_PRIVATE, T_PROTECTED], true)) {
                return false;
            }

            if ($t[0] === T_PUBLIC) {
                return true;
            }

            if (!\in_array($t[0], [T_WHITESPACE, T_STATIC, T_ABSTRACT, T_FINAL, T_COMMENT, T_DOC_COMMENT], true)) {
                return true;
            }
        }

        return true;
    }

    /** @param array<int, array{0:int,1:string,2:int}|string> $tokens */
    private static function nameAfterFunction(array $tokens, int $i): ?string
    {
        $count = count($tokens);

        for ($j = $i + 1; $j < $count; $j++) {
            $t = $tokens[$j];

            if (\is_array($t) && $t[0] === T_STRING) {
                return $t[1];
            }

            if (\is_string($t) && $t === '(') {
                return null;                       // an anonymous function
            }
        }

        return null;
    }

    /**
     * The method body, from its opening brace to the matching close.
     *
     * Returns null for an abstract or interface method, which has none.
     *
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     */
    private static function bodyAfter(array $tokens, int $i): ?string
    {
        $count = count($tokens);
        $depth = 0;
        $body  = '';

        for ($j = $i + 1; $j < $count; $j++) {
            $text = \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];

            if ($depth === 0) {
                if ($text === ';') {
                    return null;                   // declaration only
                }

                if ($text !== '{') {
                    continue;
                }
            }

            if ($text === '{' || (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;

                if ($depth === 0) {
                    return $body;
                }
            }

            $body .= $text;
        }

        return null;
    }

    private static function writes(string $body): bool
    {
        foreach (self::WRITE_MARKERS as $marker) {
            if (str_contains($body, $marker)) {
                return true;
            }
        }

        return false;
    }
}
