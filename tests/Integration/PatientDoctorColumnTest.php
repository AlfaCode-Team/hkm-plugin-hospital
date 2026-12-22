<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * WHO IS LOOKING AFTER THIS PATIENT.
 *
 * "Add a Doctor column showing the assigned doctor, so any role viewing
 * patients knows who will work on each one."
 *
 * A patient has no doctor; a VISIT does. So `doctor_name` is the doctor on
 * their most recent visit THAT HAS ONE, and the qualifier carries the whole
 * fault this is written to avoid: a patient registered this morning and not
 * yet seen has a visit with a null `doctor_id`, so taking the latest visit
 * unconditionally would report NO doctor for somebody who has been under the
 * same one for a year.
 */
final class PatientDoctorColumnTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $mukasa;
    private HospitalContext $okello;

    private string $consultation = '';

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_patient_doctor');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->mukasa  = $this->hms->user('mukasa', [Role::Doctor]);
        $this->okello  = $this->hms->user('okello', [Role::Doctor]);

        $this->consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_the_list_names_the_doctor_from_the_latest_visit_that_has_one(): void
    {
        $cashier = $this->withShift($this->cashier);
        $patient = (string) $this->hms->patients()->register($cashier, ['full_name' => 'Amina Nakato'])['patient']['id'];

        // Never seen: a patient with no visit at all has no doctor, and that
        // is a blank rather than a missing key — the column must still exist.
        $row = $this->rowFor($cashier, 'Amina Nakato');

        self::assertArrayHasKey('doctor_name', $row, 'the column must be sent even when it is empty');
        self::assertNull($row['doctor_name']);

        // Seen by Mukasa.
        $this->visitSeenBy($cashier, $patient, $this->mukasa);
        self::assertSame($this->mukasa->fullName, $this->rowFor($cashier, 'Amina Nakato')['doctor_name']);

        // Seen again, by Okello: the LATEST wins.
        $this->visitSeenBy($cashier, $patient, $this->okello);
        self::assertSame($this->okello->fullName, $this->rowFor($cashier, 'Amina Nakato')['doctor_name']);

        // ── THE CASE THIS IS WRITTEN FOR ────────────────────────────────
        // A new visit opened at the desk this morning and not yet triaged has
        // NO doctor. The answer must stay Okello, not fall back to blank: a
        // column that forgets who is looking after a patient the moment they
        // walk in again is worse than no column.
        $this->hms->visits()->open($cashier, [
            'patient_id'  => $patient,
            'type'        => 'opd',
            'complaint'   => 'Fever again',
            'service_ids' => [$this->consultation],
        ]);

        self::assertSame(
            $this->okello->fullName,
            $this->rowFor($cashier, 'Amina Nakato')['doctor_name'],
            'an unassigned new visit must not erase who is looking after them',
        );
    }

    public function test_the_count_still_agrees_with_the_rows(): void
    {
        $cashier = $this->withShift($this->cashier);

        foreach (['Amina Nakato', 'Joseph Ssemakula', 'Grace Atim'] as $name) {
            $this->hms->patients()->register($cashier, ['full_name' => $name]);
        }

        // The doctor subquery binds a placeholder the COUNT does not name.
        // If that ever leaks into the COUNT's parameters, a native prepare
        // throws HY093 — and the SQLite suites would not notice, so this
        // asserts the two halves agree instead.
        $listed = $this->hms->patients()->search($cashier, []);

        self::assertCount(3, $listed['data']);
        self::assertSame(3, $listed['total']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function rowFor(HospitalContext $context, string $name): array
    {
        foreach ($this->hms->patients()->search($context, [])['data'] as $row) {
            if ((string) $row['full_name'] === $name) {
                return $row;
            }
        }

        self::fail(sprintf('%s is not in the register', $name));
    }

    private function visitSeenBy(HospitalContext $cashier, string $patientId, HospitalContext $doctor): void
    {
        $visit = $this->hms->visits()->open($cashier, [
            'patient_id'  => $patientId,
            'type'        => 'opd',
            'complaint'   => 'Fever',
            'service_ids' => [$this->consultation],
        ]);

        // The consultation charged above IS the door fee — `open()` adopts it —
        // so it is paid before the doctor opens the visit, which is the order
        // the hospital works in. Without this the doctor is refused, and what
        // this test is about is the doctor COLUMN, not the gate.
        $this->hms->billing()->pay(
            $cashier,
            (string) $this->hms->billing()->forVisit($cashier, (string) $visit['visit']['id'])['bill']['id'],
            ['amount' => 20_000],
        );

        $this->hms->visits()->saveConsultation($doctor, (string) $visit['visit']['id'], [
            'diagnosis' => 'Malaria',
            'notes'     => 'Treat.',
        ]);
    }

    private function withShift(HospitalContext $context): HospitalContext
    {
        $shift = $this->hms->shifts()->open($context, ['opening_float' => 50_000]);

        return $context->withShift((string) $shift['id']);
    }
}
