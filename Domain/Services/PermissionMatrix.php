<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Grant;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;

/**
 * SRS 3.2, transcribed cell for cell.
 *
 * This table is the ONLY place the matrix is written down. Every route in
 * module.json names a module and a level and gets its answer here, so "every
 * role sees only the screens allowed for it" (9.4, acceptance) is one object to
 * test rather than a judgement repeated in sixty controllers.
 *
 * A module that is not in the table denies everybody. That direction is
 * deliberate: a new feature whose permissions were forgotten is unreachable,
 * which somebody reports on the first day. The other default — unlisted means
 * open — is a feature that silently ships to the whole hospital, which nobody
 * reports at all.
 */
final class PermissionMatrix
{
    /**
     * A = all, C = create/edit, V = view, '' = no access.
     *
     * @var array<string, array<string, string>>
     */
    private const array MATRIX = [
        // ── The eight roles of SRS 3.1 ──────────────────────────────────────
        //
        // THE DESK REGISTERS AND CORRECTS; THE RECORDS OFFICE UNDOES.
        //
        // `cashier` was 'A' here until December 2026, which made the front desk
        // able to MERGE two records and to mark a patient private — two acts
        // that decide which file survives and who may see a person at all.
        // Neither is desk work, and the December change request asked for the
        // row to be read back against what each letter means: "Add means create
        // but not undo."
        //
        // So the desk is 'C': register somebody, correct what was typed, send
        // them a text. Merging, privacy and taking an allergy warning off a
        // record are 'A', which the records office and the two administrative
        // accounts hold. Nothing the desk does all day moved.
        //
        // This is also the row that the complaint "a nurse appeared able to
        // delete patient records" was written about. The nurse could not: every
        // clinical role is 'V' here and there is no delete route for a patient
        // in the module at all. What the nurse SAW was a row button the console
        // drew on a screen that declared no actions of its own — fixed in the
        // declaration tables, not here.
        'patients'      => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => 'V', 'nurse' => 'V',
            'doctor' => 'V', 'lab' => 'V', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => 'A',
        ],
        'visits'        => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'A', 'triage' => 'C', 'nurse' => 'C',
            'doctor' => 'C', 'lab' => 'C', 'pharmacy' => 'C',
            'radiographer' => 'C', 'midwife' => 'C', 'theatre' => 'C', 'bloodbank' => 'V', 'records' => 'V',
        ],
        // ════════════════════════════════════════════════════════════════════
        // `owner` AND `admin` ARE 'A' ON EVERY MODULE — the clinical ones too
        // ════════════════════════════════════════════════════════════════════
        //
        // Until December 2026 `admin` was 'V' on vitals, consultations and lab,
        // and `owner` was 'V' on 23 of the 28 modules — on the reasoning that an
        // administrator configures a department rather than working in it, and
        // an owner reads the hospital rather than working in it at all. In
        // practice that made the owner's console a gallery: measured on the
        // real declaration tables, the owner could see 98 of 100 screens and
        // press 49 of 250 buttons, so the person who had bought the system
        // could not add a medicine to their own price list.
        //
        // The hospital asked for the opposite and that decision stands. These
        // two are the accounts that have to be able to finish any job in the
        // building: a clinic where the only doctor has gone home still has to
        // be able to close a consultation, and nobody wants to be told the
        // person with every other right in the system cannot.
        //
        // What keeps this honest is NOT the permission — it is the write stamp.
        // Every row records the signed-in user who made it, so a consultation
        // written by the owner is a consultation visibly written by the owner.
        // Nothing is hidden by allowing it.
        //
        // The two roles are still NOT the same thing, and the difference is
        // SCOPE, not level: `Role::seesEveryBranch()` is true only for owner,
        // so `forRole()` hands the owner `Scope::Global` and the administrator
        // `Scope::Branch` (SCOPES, below, pins that). Owner is "everything,
        // everywhere"; admin is "everything, in this branch".
        'vitals'        => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'A', 'nurse' => 'A',
            'doctor' => 'V', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => 'A', 'theatre' => 'V', 'bloodbank' => '', 'records' => '',
        ],
        'consultations' => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => 'V',
            'doctor' => 'A', 'lab' => '', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'C', 'theatre' => 'V', 'bloodbank' => '', 'records' => 'V',
        ],
        'lab'           => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => 'V',
            'doctor' => 'C', 'lab' => 'A', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => 'C', 'records' => '',
        ],
        'procedures'    => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => 'A',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => '',
            'radiographer' => 'C', 'midwife' => 'C', 'theatre' => 'A', 'bloodbank' => '', 'records' => '',
        ],
        // The ward. A doctor admits and discharges; a nurse runs the bed board,
        // the rounds and the drug trolley all day, so nursing is 'A' here while
        // remaining 'C' on procedures — the ward IS the nurse's screen.
        // A midwife runs the maternity ward on exactly the same terms.
        'inpatient'     => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'A',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'A', 'theatre' => 'C', 'bloodbank' => 'V', 'records' => 'V',
        ],
        // Money. The new departments raise the charge for the work they do —
        // a scan, a delivery, a theatre list — which is a 'C', the same as the
        // pharmacy's. Taking payment and reversing one stays with the desk.
        'billing'       => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'A', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => 'C',
            'radiographer' => 'C', 'midwife' => 'C', 'theatre' => 'C', 'bloodbank' => 'C', 'records' => '',
        ],
        // Who pays. The cashier runs it day to day — attaching a card at
        // reception is a C, and only an admin may DECIDE a claim or take a
        // bill back off a payer, because both move money between a company
        // and a patient after the fact.
        // The diary. Reception runs it; a doctor books a review from the
        // consulting room, so they create too. Only an admin edits the rota
        // or decides leave — both are management, not clinical, acts.
        'appointments'  => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => 'V', 'nurse' => 'C',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => '',
            'radiographer' => 'C', 'midwife' => 'C', 'theatre' => 'C', 'bloodbank' => '', 'records' => 'V',
        ],
        'payers'        => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => 'V',
        ],
        'debts'         => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'A', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],
        'stock'         => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => '',
            'doctor' => 'V', 'lab' => '', 'pharmacy' => 'A',
            'radiographer' => 'V', 'midwife' => 'V', 'theatre' => 'C', 'bloodbank' => 'C', 'records' => '',
        ],
        // Buying and the store. The pharmacy runs it — raising orders,
        // booking deliveries in, counting — and only an admin APPROVES:
        // an order is the hospital's money and a stock take posts
        // irreversible adjustments.
        'procurement'   => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => 'V',
            'doctor' => '', 'lab' => 'V', 'pharmacy' => 'C',
            'radiographer' => 'V', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => '',
        ],
        'pos'           => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => 'A',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],
        // The accounts office. Nobody clinical, and the cashier only looks:
        // a till reconciles against cash in a drawer (3.3), and the bank
        // reconciles against somebody else's statement. Different job.
        'accounting'    => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],
        'expenses'      => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],
        // The asset register. The pharmacy and the lab look after the
        // machines they use, so they can record a service; buying and
        // retiring equipment is the administrator's. An X-ray tube, an
        // anaesthetic machine and a blood fridge are the same arrangement.
        'assets'        => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => 'C',
            'doctor' => 'V', 'lab' => 'C', 'pharmacy' => 'C',
            'radiographer' => 'C', 'midwife' => 'C', 'theatre' => 'C', 'bloodbank' => 'C', 'records' => '',
        ],
        'reports'       => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => 'A',
        ],
        // Asking somebody else first. EVERYBODY may raise a request — the
        // clerk who needs a visit reopened is the one who knows why — and
        // only an administrator decides one. A 'V' here is the right to
        // ask and to see your own; 'A' is the approvals desk.
        'approvals'     => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'V',
            'doctor' => 'V', 'lab' => 'V', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => 'V',
        ],
        'admin'         => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],
        // Not a row of the printed matrix. Sync is machine-to-machine (SRS 7)
        // and the branch server authenticates with its own key, not a login;
        // the row exists so the admin's "Sync now" button (SYNC-2) has a
        // permission to sit behind.
        'sync'          => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => '',
        ],

        // ════════════════════════════════════════════════════════════════════
        // THE DEPARTMENTS ADDED IN DECEMBER 2026
        // ════════════════════════════════════════════════════════════════════
        //
        // Each row follows the same shape as the eight above: the department
        // that OWNS the work gets 'A', the clinician who ORDERS it gets 'C',
        // and everybody who needs to read a result to treat the patient gets
        // 'V'. The owner and the administrator are 'A' everywhere, for the
        // reason given at the head of the table — they differ by scope, not by
        // level.

        // Imaging. The radiographer runs the room and reports the study; a
        // doctor ORDERS one and reads it back. A nurse and a midwife read a
        // report to nurse the patient. Nobody else has any business in it.
        'radiology'     => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => 'V',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => '',
            'radiographer' => 'A', 'midwife' => 'V', 'theatre' => 'V', 'bloodbank' => '', 'records' => 'V',
        ],

        // Maternity — the ANC register, labour, delivery and postnatal care.
        // The midwife owns it outright: in a Ugandan facility the midwife
        // conducts the delivery and the doctor is called to a complication,
        // so 'A' is hers and 'C' is the doctor's.
        'maternity'     => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'C',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => '',
            'radiographer' => 'V', 'midwife' => 'A', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => 'V',
        ],

        // The operating room — the list, the consent, the count, the notes.
        // Theatre staff run the list and the count; the surgeon writes the
        // operation note, which is why the doctor is 'C' and not 'V'.
        'theatre'       => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => 'C',
            'doctor' => 'C', 'lab' => '', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'C', 'theatre' => 'A', 'bloodbank' => 'V', 'records' => 'V',
        ],

        // The blood bank. The technician owns the fridge, the grouping and
        // the crossmatch; a doctor REQUESTS units and a nurse records the
        // transfusion at the bedside, so nursing is 'C' here — a transfusion
        // reaction is recorded by whoever is standing there.
        'bloodbank'     => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '', 'nurse' => 'C',
            'doctor' => 'C', 'lab' => 'C', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => 'C', 'theatre' => 'C', 'bloodbank' => 'A', 'records' => 'V',
        ],

        // Clinical coding — ICD-10 on a diagnosis. The records officer owns
        // the code book and codes the notes; a doctor codes their own
        // diagnosis as they write it. Everybody clinical may READ a code,
        // because an uncoded allergy or comorbidity is a safety problem.
        'coding'        => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'V',
            'doctor' => 'C', 'lab' => 'V', 'pharmacy' => 'V',
            'radiographer' => 'V', 'midwife' => 'C', 'theatre' => 'V', 'bloodbank' => 'V', 'records' => 'A',
        ],

        // HMIS / DHIS2 reporting. This is a RETURN to the Ministry, not a
        // clinical act: the records officer compiles it and an administrator
        // signs it off. Nobody clinical appears in this row at all, because
        // nothing clinical is decided by it.
        'dhis2'         => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => '', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => '',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => 'A',
        ],

        // Mobile money. Deliberately its OWN row and not folded into
        // `billing`: the thing that has to be gated separately is the
        // PROVIDER CONFIGURATION — an API key and a shortcode that can
        // redirect every collection the hospital takes — and an administrator
        // is the only person who should touch it. Taking a payment through it
        // is still gated by `billing`/`pos` in the service, so a cashier's 'C'
        // here is the right to initiate and reconcile a collection, never to
        // change where the money lands.
        'mobilemoney'   => [
            'owner' => 'A', 'admin' => 'A', 'cashier' => 'C', 'triage' => '', 'nurse' => '',
            'doctor' => '', 'lab' => '', 'pharmacy' => 'C',
            'radiographer' => '', 'midwife' => '', 'theatre' => '', 'bloodbank' => '', 'records' => 'V',
        ],
    ];

    /**
     * The two cells the matrix writes in words rather than a letter.
     *
     * @var array<string, array<string, Scope>>
     */
    private const array SCOPES = [
        'reports' => ['cashier' => Scope::OwnShift, 'pharmacy' => Scope::OwnShift],
        'admin'   => ['admin' => Scope::Branch],   // "branch only"
    ];

    /** @return list<string> every module name the matrix knows */
    public static function modules(): array
    {
        return array_keys(self::MATRIX);
    }

    /** What ONE role may do with one module. */
    public static function forRole(Role $role, string $module): Grant
    {
        $row = self::MATRIX[strtolower(trim($module))] ?? null;

        if ($row === null) {
            return Grant::none();
        }

        $level = AccessLevel::parse($row[$role->value] ?? '');

        if ($level === AccessLevel::None) {
            return Grant::none();
        }

        $scope = self::SCOPES[strtolower(trim($module))][$role->value]
            ?? ($role->seesEveryBranch() ? Scope::Global : Scope::Branch);

        return Grant::of($level, $scope);
    }

    /**
     * What a PERSON may do, holding every role they hold (SRS 3.1: "One person
     * can hold more than one role if the Branch Admin allows it").
     *
     * @param list<Role> $roles
     */
    public static function forRoles(array $roles, string $module): Grant
    {
        $grant = Grant::none();

        foreach ($roles as $role) {
            $grant = $grant->widenedBy(self::forRole($role, $module));
        }

        return $grant;
    }

    /**
     * @param list<Role> $roles
     */
    public static function allows(array $roles, string $module, AccessLevel $needed): bool
    {
        return self::forRoles($roles, $module)->allows($needed);
    }

    /**
     * The whole matrix for one person, which is what UI-2 renders: "Left menu
     * showing only the modules allowed for the user's role."
     *
     * Sending it once at login means the client never guesses, and never shows
     * a menu item that answers 403.
     *
     * @param  list<Role> $roles
     * @return array<string, array{level: string, scope: string}>
     */
    public static function describe(array $roles): array
    {
        $out = [];

        foreach (self::modules() as $module) {
            $grant = self::forRoles($roles, $module);

            if ($grant->denied()) {
                continue;
            }

            $out[$module] = ['level' => $grant->level->value, 'scope' => $grant->scope->value];
        }

        return $out;
    }
}
