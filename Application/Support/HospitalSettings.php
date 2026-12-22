<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use Plugins\Hospital\Domain\Services\ReleaseGate;
use Plugins\Hospital\Domain\Services\ShiftWindow;
use Plugins\Hospital\Domain\Services\VitalSigns;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;

/**
 * Every switch the SRS leaves to the hospital, resolved once per request.
 *
 * THREE LAYERS, narrowest first: the branch's own `hms_settings` row, then the
 * environment variable, then the value written here. The environment layer is
 * what makes a fresh install work before anybody has opened the settings screen
 * — 5.6 says "The system ships empty", and a hospital that cannot take a
 * payment until an administrator has configured the receipt footer has not
 * shipped at all.
 *
 * Read ONCE per request and held, not re-read per call: the settings table is
 * consulted by the POS on every line of a sale, and UI-4's two-second budget
 * does not survive a round trip per keystroke. The holding is done by
 * {@see \Plugins\Hospital\Infrastructure\Persistence\SettingsRepository},
 * which memoizes per branch for the life of the request — this object is
 * constructed freely wherever it is needed and costs a query only the first
 * time, so a service does not have to thread it through its arguments to
 * avoid paying for it.
 */
final readonly class HospitalSettings
{
    /**
     * Every setting key this class reads — the whole vocabulary.
     *
     * WHY A LIST AND NOT A PATTERN. The write side
     * ({@see \Plugins\Hospital\Application\Services\AdminService::saveSettings()})
     * used to accept any key shaped like `a.b`, which meant a typo —
     * `recipt.footer`, `sync.batchsize` — was validated, stored, audited and
     * answered 200, and then read by nobody for ever. The administrator saw the
     * save succeed and had no way to learn the receipt footer was still the
     * default. A key that nothing here reads is not a setting, and the only
     * place that knows which keys are read is this file.
     *
     * Adding a setting means adding its key here and the accessor below. The
     * list is asserted against the accessors by the test suite, so the two
     * cannot drift.
     *
     * @var list<string>
     */
    /**
     * The colour schemes the console offers, `slate` first because it is the
     * default and the fallback.
     *
     * A closed set, and closed in BOTH directions: the settings form draws its
     * options from here, and {@see self::theme()} refuses anything else — so a
     * value posted straight at the API cannot put a colour on a sidebar that
     * the stylesheet has no rules for, which would render it transparent.
     *
     * Each name has a block in the console's stylesheet
     * (`frontend/src/surfaces/app/styles/index.css`). Adding one here without
     * adding that block is the transparent sidebar, so the two are named in
     * each other's comments.
     *
     * @var list<string>
     */
    public const array THEMES = ['slate', 'maroon', 'blue', 'green'];

    public const array KEYS = [
        'hospital.name',
        'hospital.short_name',
        'hospital.address',
        'hospital.phone',
        'hospital.logo',
        'appearance.theme',
        'receipt.footer',
        'shift.day_start',
        'shift.night_start',
        'vitals.ranges',
        'lab.hold_until_paid',
        'billing.deposit_release_percent',
        'consultation.grace_days',
        'visits.doctor_scoped',
        'stock.allow_negative',
        'pos.void_needs_admin',
        'security.idle_minutes',
        'security.max_attempts',
        'security.lockout_minutes',
        'sync.interval_seconds',
        'sync.batch_size',
    ];

    /** Is this a key the module actually reads? */
    public static function knows(string $key): bool
    {
        return \in_array($key, self::KEYS, true);
    }

    /** @param array<string, mixed> $values */
    private function __construct(private array $values)
    {
    }

    public static function load(SettingsRepository $repository, ?string $branchId): self
    {
        return new self($repository->all($branchId));
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    // ── The hospital on the receipt (FR-11.2, PRN-2) ─────────────────────────

    public function hospitalName(): string
    {
        return $this->text('hospital.name', (string) (env('HMS_HOSPITAL_NAME') ?: 'Red Sea Specialized Medical Service'));
    }

    /**
     * What the hospital calls itself in two or three words.
     *
     * The full name belongs on a receipt and on an invoice, where it is a
     * legal identity: "Red Sea Specialized Medical Service". It does not
     * belong at the top of a sidebar 240px wide, where it wraps to three
     * lines or is cut mid-word — so a console showed the generic word
     * "Hospital" instead, and every deployment looked like the same one.
     *
     * Falls back to the FULL name rather than to a guess. A short form
     * derived by cutting at the second space gives "Red Sea" here and
     * "Mulago National" somewhere else, and a name a hospital did not choose
     * for itself is worse than a long one it did.
     */
    public function hospitalShortName(): string
    {
        $short = $this->text('hospital.short_name', (string) (env('HMS_HOSPITAL_SHORT_NAME') ?: ''));

        return trim($short) !== '' ? trim($short) : $this->hospitalName();
    }

    public function hospitalAddress(): string
    {
        return $this->text('hospital.address', (string) (env('HMS_HOSPITAL_ADDRESS') ?: ''));
    }

    public function hospitalPhone(): string
    {
        return $this->text('hospital.phone', (string) (env('HMS_HOSPITAL_PHONE') ?: ''));
    }

    public function receiptFooter(): string
    {
        return $this->text('receipt.footer', (string) (env('HMS_RECEIPT_FOOTER') ?: 'Thank you. Get well soon.'));
    }

    public function logoPath(): string
    {
        return $this->text('hospital.logo', (string) (env('HMS_HOSPITAL_LOGO') ?: ''));
    }

    /**
     * The console's colour scheme — one of {@see self::THEMES}.
     *
     * "Solid-colour sidebar with muted professional themes (deep red/maroon,
     * blue, green)" was asked for as a LOOK, but it is stored as a setting
     * rather than compiled in because the three colours were offered as a
     * choice and a hospital that runs two brands on one deployment picks per
     * branch — which is what a branch-scoped setting already does for free.
     *
     * The value is a NAME, not a colour. A stored `#7f1d1d` would mean the
     * console trusting a hospital administrator to pick a foreground that can
     * be read on it, and the first unreadable sidebar would be unreachable
     * through the very menu it had just hidden. A name maps to a palette
     * somebody designed, and an unknown name falls back to `slate`.
     *
     * `slate` is the default and is the console as it was: the neutral chrome
     * every screenshot in the manual shows. A hospital that never opens
     * Settings sees no change.
     */
    public function theme(): string
    {
        $theme = strtolower($this->text('appearance.theme', (string) (env('HMS_THEME') ?: self::THEMES[0])));

        return \in_array($theme, self::THEMES, true) ? $theme : self::THEMES[0];
    }

    // ── Shifts (3.3: "editable in settings") ─────────────────────────────────

    public function shiftWindow(): ShiftWindow
    {
        try {
            return ShiftWindow::of(
                $this->text('shift.day_start', (string) (env('HMS_SHIFT_DAY_START') ?: '08:00')),
                $this->text('shift.night_start', (string) (env('HMS_SHIFT_NIGHT_START') ?: '20:00')),
            );
        } catch (\DomainException) {
            // A mistyped boundary must not stop a cashier opening a till. The
            // SRS defaults are used and the bad value is left visible on the
            // settings screen for an administrator to correct.
            return ShiftWindow::of();
        }
    }

    // ── Clinical switches ────────────────────────────────────────────────────

    /** FR-2.4: "thresholds editable by admin". */
    public function vitalRanges(): array
    {
        return VitalSigns::rangesFrom($this->values['vitals.ranges'] ?? null);
    }

    /**
     * FR-4.6: "a setting to block result release until the test is paid."
     *
     * OFF by default, and deliberately so. 9.5 lists this as an open question
     * for the client ("Whether lab results must be paid before release"), and
     * the safe default for an unanswered clinical question is the one that
     * cannot withhold a result from a doctor who needs it.
     */
    public function holdLabResultsUntilPaid(): bool
    {
        return $this->flag('lab.hold_until_paid', 'HMS_LAB_HOLD_UNTIL_PAID', false);
    }

    /**
     * How many days a paid consultation keeps the patient out of paying again.
     *
     * "Allow patients who have paid for medical consultation to return within
     * 14 days without paying another consultation fee" — so 14 is the default,
     * and it is a SETTING because the number is a commercial decision a
     * hospital changes without a deploy.
     *
     * ZERO TURNS IT OFF, and that is the documented way to turn it off: a
     * hospital that charges every visit sets 0 rather than having the waiver
     * applied invisibly with no way to stop it. Negative values are clamped to
     * zero for the same reason — a mistyped `-14` must not become a window
     * stretching backwards into last year.
     */
    public function consultationGraceDays(): int
    {
        return max(0, $this->number('consultation.grace_days', 'HMS_CONSULTATION_GRACE_DAYS', 14));
    }

    /**
     * How much of a bill must be paid before the work is released.
     *
     * "The lab, pharmacy or nurse should be released once a set deposit is
     * paid, or when an administrator approves it. Today they are released only
     * when the whole bill reaches zero."
     *
     * ── THIS NUMBER IS A FLOOR, NOT THE DECISION — 2.2.0 CHANGED THAT ───────
     * It used to be the whole rule, and this block used to say that at the
     * default of 100 the required deposit is the whole bill, so the gate can
     * only release on a zero balance. That is no longer true, and leaving the
     * claim here would send the next reader to set a number expecting it to
     * hold medicine back.
     *
     * What is being paid for decides now. {@see ReleaseGate::decide()} gates
     * the charges {@see \Plugins\Hospital\Domain\ValueObjects\BillItemType::mustBePaidInFull()} names — the
     * consultation and the lab tests — and releases treatment and medicine on
     * any payment once those are covered, with the rest standing as the
     * patient's debt. This setting is the floor that applies when nothing on
     * the bill is gated.
     *
     * 50 is the number a hospital taking "half now, half later" sets for such a
     * bill. 0 means treat first and bill afterwards, and is a real policy
     * rather than an unset value — see the gate, which says so in both
     * directions. 100 remains the default because a hospital that has never
     * been asked has not said "release on part payment" about an ungated bill.
     *
     * Clamped to 0–100 HERE as well as in the gate: a settings box can be typed
     * into, and a stored 250 should read back as "the whole bill" rather than
     * as a demand for two and a half times it.
     */
    public function depositReleasePercent(): int
    {
        return max(0, min(100, $this->number(
            'billing.deposit_release_percent',
            'HMS_DEPOSIT_RELEASE_PERCENT',
            ReleaseGate::DEFAULT_PERCENT,
        )));
    }

    /**
     * Does a doctor's queue show only the patients assigned to that doctor?
     *
     * "Assign patients to specific doctors. Restrict patient visibility to the
     * assigned doctor."
     *
     * ── ON BY DEFAULT, AND WHAT IT DOES *NOT* HIDE ──────────────────────────
     * The restriction is on the QUEUE, which is what "visibility" means at a
     * desk: the list a doctor works down. It is deliberately not a rule about
     * reading a visit by its id, and that distinction is the safety margin —
     * a doctor handed a visit number in an emergency can still open it, and
     * the assigned doctor going off shift does not make a patient in the
     * building unreachable.
     *
     * Two further exemptions, both load-bearing:
     *
     *   doctor_id IS NULL    on everybody's queue. A visit reception did not
     *                        assign belongs to whichever doctor is free, and
     *                        hiding it would mean an unassigned patient is
     *                        seen by nobody — the opposite of the intent.
     *   administrative roles see every queue. An owner or administrator has to
     *                        be able to answer "where is this patient", and
     *                        they are not treating anybody from a list.
     *
     * A hospital with one doctor on at a time, or one that rotates mid-visit,
     * turns it off and gets the shared queue back.
     */
    public function doctorScopedQueue(): bool
    {
        return $this->flag('visits.doctor_scoped', 'HMS_DOCTOR_SCOPED_QUEUE', true);
    }

    /** FR-7.6: "unless an admin allows negative stock in settings". */
    public function allowNegativeStock(): bool
    {
        return $this->flag('stock.allow_negative', 'HMS_ALLOW_NEGATIVE_STOCK', false);
    }

    /** FR-8.5: "Must void a sale only with a reason and an admin approval". */
    public function requireAdminForVoid(): bool
    {
        return $this->flag('pos.void_needs_admin', 'HMS_VOID_NEEDS_ADMIN', true);
    }

    // ── Security (3.4) ───────────────────────────────────────────────────────

    /** "Auto-logout after a configurable idle time (default 15 minutes)." */
    public function idleTimeoutMinutes(): int
    {
        return max(1, $this->number('security.idle_minutes', 'HMS_IDLE_MINUTES', 15));
    }

    /** "Lock after 5 wrong attempts for 10 minutes". */
    public function maxLoginAttempts(): int
    {
        return max(1, $this->number('security.max_attempts', 'HMS_MAX_LOGIN_ATTEMPTS', 5));
    }

    public function lockoutMinutes(): int
    {
        return max(1, $this->number('security.lockout_minutes', 'HMS_LOCKOUT_MINUTES', 10));
    }

    // ── Sync (SYNC-2) ────────────────────────────────────────────────────────

    /** "syncs every 5 minutes (configurable)". */
    public function syncIntervalSeconds(): int
    {
        return max(30, $this->number('sync.interval_seconds', 'HMS_SYNC_INTERVAL', 300));
    }

    public function syncBatchSize(): int
    {
        return max(10, min(5000, $this->number('sync.batch_size', 'HMS_SYNC_BATCH', 500)));
    }

    /** @return array<string, mixed> everything, for the settings screen */
    public function all(): array
    {
        return $this->values;
    }

    /** @return array<string, mixed> the resolved values a client needs to render itself */
    public function toArray(): array
    {
        return [
            'hospital' => [
                'name'    => $this->hospitalName(),
                'short'   => $this->hospitalShortName(),
                'address' => $this->hospitalAddress(),
                'phone'   => $this->hospitalPhone(),
                'logo'    => $this->logoPath(),
            ],
            'appearance' => ['theme' => $this->theme()],
            'receipt'  => ['footer' => $this->receiptFooter()],
            'shift'    => [
                'dayStart'   => $this->text('shift.day_start', (string) (env('HMS_SHIFT_DAY_START') ?: '08:00')),
                'nightStart' => $this->text('shift.night_start', (string) (env('HMS_SHIFT_NIGHT_START') ?: '20:00')),
            ],
            'clinical' => [
                'vitalRanges'            => $this->vitalRanges(),
                'holdLabResultsUntilPaid' => $this->holdLabResultsUntilPaid(),
            ],
            'billing'  => ['depositReleasePercent' => $this->depositReleasePercent()],
            'stock'    => ['allowNegative' => $this->allowNegativeStock()],
            'pos'      => ['voidNeedsAdmin' => $this->requireAdminForVoid()],
            'security' => [
                'idleMinutes'    => $this->idleTimeoutMinutes(),
                'maxAttempts'    => $this->maxLoginAttempts(),
                'lockoutMinutes' => $this->lockoutMinutes(),
            ],
            'sync'     => [
                'intervalSeconds' => $this->syncIntervalSeconds(),
                'batchSize'       => $this->syncBatchSize(),
            ],
        ];
    }

    private function text(string $key, string $fallback): string
    {
        $value = $this->values[$key] ?? null;

        return \is_string($value) && trim($value) !== '' ? trim($value) : $fallback;
    }

    /**
     * A boolean setting.
     *
     * The stored value is JSON, so `false` arrives as a real boolean and is
     * honoured. Only a MISSING key falls through to the environment — an
     * administrator who switched something off must not have it switched back
     * on by an env var they have never seen.
     */
    private function flag(string $key, string $envKey, bool $fallback): bool
    {
        if (\array_key_exists($key, $this->values) && $this->values[$key] !== null) {
            $value = $this->values[$key];

            if (\is_bool($value)) {
                return $value;
            }

            return \in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
        }

        $env = env($envKey);

        if ($env === null || $env === '') {
            return $fallback;
        }

        return \in_array(strtolower(trim((string) $env)), ['1', 'true', 'yes', 'on'], true);
    }

    private function number(string $key, string $envKey, int $fallback): int
    {
        $value = $this->values[$key] ?? null;

        if (is_numeric($value)) {
            return (int) $value;
        }

        $env = env($envKey);

        return is_numeric($env) ? (int) $env : $fallback;
    }
}
