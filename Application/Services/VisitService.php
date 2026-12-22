<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\MedicineLabel;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Entities\Visit;
use Plugins\Hospital\Domain\Services\VitalSigns;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Domain\ValueObjects\VisitType;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * The patient's path through the building — SRS 4, and 5.2 to 5.5.
 *
 * THE RULE THAT SHAPES EVERY WRITE HERE: an order and its charge are ONE
 * transaction, under ONE revision.
 *
 * 4.1 step 4 says lab tests are billed when ordered. A test ordered whose
 * charge failed to land is revenue the hospital never learns it lost; a charge
 * whose order failed is a patient paying for a test nobody will run. Both are
 * silent. So {@see BillingServiceContract::charge()} takes the stamp this
 * service is already holding, rather than opening a transaction of its own.
 */
final readonly class VisitService implements VisitServiceContract
{
    public function __construct(
        private VisitRepository $visits,
        private PatientRepository $patients,
        private OrderRepository $orders,
        private CatalogRepository $catalog,
        private StockRepository $stock,
        private BillingRepository $bills,
        private BillingServiceContract $billing,
        private SequenceRepository $sequences,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private UnitOfWork $work,
        /**
         * The allergy check. NULLABLE for the reason the other optional
         * collaborators in this module are: a deployment whose clinical-extras
         * tables have not been migrated must still be able to prescribe. No
         * check is the behaviour v1 had, and it is not made worse by this
         * class existing.
         */
        private ?ClinicalServiceContract $clinical = null,
        /**
         * Staff accounts, read-only, so reception can name the doctor a visit
         * is for. NULLABLE for the reason `clinical` is: a deployment that has
         * not wired it opens visits exactly as it did before, with the doctor
         * left for whoever writes the consultation to claim.
         */
        private ?UserRepository $users = null,
    ) {
    }

    public function queue(HospitalContext $context, string $queue): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $status = VisitStatus::forQueue($queue);
        $branch = $context->branchFilterFor('visits');
        $rows   = $this->visits->queue($branch, $status, doctorId: $this->queueScope($context));
        $now    = $this->work->now();

        // What the cashier has taken on each of these visits, for the whole
        // page in one query. Without it the doctor's queue can say a fee is
        // required but not whether it is settled, which would make every row
        // look blocked — and asking per row is thirty queries on a screen that
        // refreshes on a timer.
        $paid = $this->bills->paidForVisits(array_column($rows, 'id'), $branch);

        return array_map(function (array $row) use ($now, $paid): array {
            // FR-3.1 wants the waiting time on the doctor's queue. Computed
            // here rather than in SQL: the four supported drivers each spell
            // date arithmetic differently and none of them portably.
            // The zone is passed for the reason given in `consultationGrace()`:
            // `created_at` carries no offset, so without it PHP's default
            // decides, and `$now` does not. Left alone, every waiting time on
            // the doctor's queue is out by the hospital's UTC offset — three
            // hours of invented waiting, on the one number FR-3.1 asks for.
            $since = new \DateTimeImmutable((string) $row['created_at'], $this->work->zone());
            $row['waitingMinutes'] = max(0, (int) floor(($now->getTimestamp() - $since->getTimestamp()) / 60));

            // Through the ENTITY, so the queue and the gate cannot disagree
            // about what is owed. A badge that said "paid" over a door that
            // refuses is worse than no badge.
            $row['feeOutstanding'] = Visit::reconstitute($row)
                ->feeOutstanding((int) ($paid[(string) $row['id']] ?? 0));

            return $row;
        }, $rows);
    }

    public function queueCounts(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        return $this->visits->queueCounts($context->branchFilterFor('visits'), $this->queueScope($context));
    }

    /**
     * Whose queue this caller gets to see — their own, or the branch's.
     *
     * Returns a doctor's user id when the hospital has asked for assignment to
     * restrict the queue, and null otherwise. Null means "no narrowing", which
     * is what everybody but a treating doctor reads.
     *
     * ── WHY THE THREE CONDITIONS ────────────────────────────────────────────
     *   setting off          the hospital runs a shared queue. Nothing changes.
     *   not a doctor         reception, triage, the lab and the cashier all
     *                        work the same queue as each other, and narrowing
     *                        theirs by a doctor id would empty it.
     *   administrative       an owner or administrator must be able to answer
     *                        "where is this patient" without being on the list
     *                        that treats them.
     *
     * A doctor who is ALSO an administrator therefore sees everything. That is
     * the right way round: the broader of two roles wins, and the alternative
     * would hide patients from the person who is accountable for them.
     */
    private function queueScope(HospitalContext $context): ?string
    {
        if (!$context->hasRole(Role::Doctor) || $context->isAdministrative()) {
            return null;
        }

        if (!HospitalSettings::load($this->settingsRepository, $context->branchId)->doctorScopedQueue()) {
            return null;
        }

        // An empty id is the machine context, which is not a doctor on a list.
        return $context->userId === '' ? null : $context->userId;
    }

    public function search(HospitalContext $context, array $filters): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $paging   = Input::paging($filters);
        $statuses = $filters['statuses'] ?? [];

        if (\is_string($statuses)) {
            $statuses = array_values(array_filter(array_map('trim', explode(',', $statuses))));
        }

        // Validated against the enum before they reach SQL, so a typo is a
        // clear refusal rather than a query that quietly matches nothing.
        $statuses = array_map(static fn(string $s): string => VisitStatus::parse($s)->value, (array) $statuses);

        $result = $this->visits->search(
            $context->branchFilterFor('visits'),
            [
                'statuses'   => $statuses,
                'patient_id' => $filters['patient_id'] ?? null,
                'type'       => ($filters['type'] ?? '') === '' ? null : VisitType::parse((string) $filters['type'])->value,
                'doctor_id'  => $filters['doctor_id'] ?? null,
                'from'       => Input::date($filters, 'from', required: false),
                'to'         => Input::date($filters, 'to', required: false),
                'q'          => (string) ($filters['q'] ?? ''),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function show(HospitalContext $context, string $id): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $visit  = $this->requireVisit($context, $id);
        $branch = $context->branchFilterFor('visits');

        $labOrders = $this->orders->labOrdersFor($id);

        // The results ride along with their order. A lab screen that fetched
        // them per row would be one query per test on a queue of thirty.
        foreach ($labOrders as $i => $order) {
            $labOrders[$i]['results'] = $this->orders->resultsFor((string) $order['id']);
        }

        $prescriptions = $this->orders->prescriptionsFor($id);

        foreach ($prescriptions as $i => $prescription) {
            $prescriptions[$i]['items'] = $this->orders->prescriptionItems((string) $prescription['id']);
        }

        $bill = $this->bills->findForVisit($id, $branch);

        // What the gate on the doctor's door would say, carried on the visit
        // itself so the screen can show it beside the status rather than
        // leaving the doctor to compare a fee against a bill by eye. Zero
        // whenever nothing is owed, which includes every visit opened before
        // the fee existed.
        $visit['feeOutstanding'] = Visit::reconstitute($visit)
            ->feeOutstanding((int) ($bill['paid'] ?? 0));

        return [
            'visit'         => $visit,
            'vitals'        => $this->visits->vitalsFor($id),
            'consultations' => $this->visits->consultationsFor($id),
            'labOrders'     => $labOrders,
            'procedures'    => $this->orders->procedureOrdersFor($id),
            'prescriptions' => $prescriptions,
            'bill'          => $bill,
            'statusHistory' => $this->visits->statusHistory($id),
            // FR-3.2: "vitals and previous visit history on one screen."
            'history'       => $this->visits->historyFor((string) $visit['patient_id'], $branch, 10),
        ];
    }

    /**
     * The doctors this branch can hand a visit to.
     *
     * Gated on `visits`/view, NOT on `admin`: the person who needs this list
     * is the clerk opening the visit, and `AdminService::users()` is the staff
     * administration screen, which reception rightly cannot reach. Naming the
     * doctor on a visit is part of opening a visit, so it is `visits` that
     * decides — the same permission as the form the picker sits on.
     *
     * @return list<array{id: string, full_name: string, username: string}>
     */
    public function doctors(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        if ($this->users === null) {
            return [];
        }

        return $this->users->listByRole($context->branchFilterFor('visits'), Role::Doctor->value);
    }

    /**
     * The consultations this branch charges for, and what each one costs.
     *
     * FR-6.4 names them: "registration, general consultation, specialist
     * consultation, admission and others". They are `hms_services` rows — there
     * is no second catalogue — and the administrator adds them on the Services
     * price list, which is where a fee belongs: it has a price history (6.5),
     * it is snapshotted onto the bill at sale time, and it is already reported
     * on. A separate consultations table would have been a fifth catalogue with
     * none of that.
     *
     * Gated on `visits`/view and NOT on `admin`, for the reason {@see doctors()}
     * is: the person who needs this list is the clerk opening the visit, and
     * `admin` is the owner and the branch administrator only. A cashier or a
     * triage nurse opening a visit can read nothing from the Services screen,
     * and asking them to type a fee's uuid is not an answer.
     *
     * ACTIVE ONLY. A consultation the hospital has withdrawn is still named on
     * last month's bills (6.5 deactivates rather than deletes), and must not be
     * sellable today.
     *
     * @return list<array<string, mixed>>
     */
    public function consultationFees(HospitalContext $context): array
    {
        $context->assertCan('visits', AccessLevel::View);

        $found = $this->catalog->search(
            CatalogKind::Service,
            $context->branchFilterFor('visits'),
            ['active_only' => true, 'service_type' => VisitServiceContract::CONSULTATION_SERVICE_TYPE],
            // Every consultation a branch offers, on one page. A price list of
            // consultations is a handful of rows — "general", "specialist",
            // "review", "antenatal" — and a picker that paged would hide the
            // one at the bottom behind a control the dialog does not draw.
            200,
            0,
        );

        return array_map(static fn(array $row): array => [
            'id'    => (string) $row['id'],
            'name'  => (string) $row['name'],
            'price' => (int) $row['price'],
        ], $found['data']);
    }

    /**
     * The orderable catalogues, each read by the people who ORDER from it.
     *
     * ── WHY THESE EXIST AND THE CATALOGUE SCREENS DO NOT ANSWER ─────────────
     * `CatalogService::moduleFor()` governs all four catalogues with `admin`
     * (medicines with `stock`), and `admin` in {@see PermissionMatrix} is the
     * owner and the branch administrator — ONLY. Every other role, doctor
     * included, reads it as the empty string.
     *
     * That is right for the price list: a doctor must not re-price a test. But
     * it also means `GET /catalog/lab-tests` REFUSES the doctor, and the three
     * ordering forms on the console all identify their catalogue entries by
     * uuid. A picker pointed at the catalogue screen draws "This list cannot be
     * read" for exactly the clinician the form is for, and typing a uuid is not
     * an answer — see {@see consultationFees()}, which is the same problem
     * already solved once for reception.
     *
     * So: one read endpoint per orderable catalogue, gated on the module that
     * does the ordering, returning what a picker needs and nothing else. No
     * price history, no buy price, no deactivate — the catalogue screen keeps
     * all of that, and keeps `admin`.
     *
     * ACTIVE ONLY, for the reason {@see consultationFees()} gives: a withdrawn
     * entry is still named on old bills and must not be sellable today.
     *
     * @return list<array<string, mixed>>
     */
    public function orderableLabTests(HospitalContext $context): array
    {
        // `lab`/view, not `lab`/create: a nurse who may see the lab queue may
        // see what the lab offers. Ordering is gated where ordering happens.
        return $this->orderable($context, CatalogKind::LabTest, 'lab', 'sample_type');
    }

    /** @return list<array<string, mixed>> */
    public function orderableProcedures(HospitalContext $context): array
    {
        return $this->orderable($context, CatalogKind::Procedure, 'procedures', 'notes');
    }

    /** @return list<array<string, mixed>> */
    public function orderableServices(HospitalContext $context): array
    {
        // `billing`, because `visit.charge` is a billing action — the cashier
        // putting a service on a bill, not a clinician ordering care.
        return $this->orderable($context, CatalogKind::Service, 'billing', 'service_type');
    }

    /**
     * @param  string $about  the one extra column worth showing in a picker:
     *                        what the sample is, what the procedure notes say,
     *                        what kind of service it is. Returned under the one
     *                        name `about` rather than its own, so the three
     *                        lists have ONE shape and the console needs one row
     *                        spec. NOT `detail`, which is already the name of a
     *                        lookup OPTION in the console's declaration table.
     * @return list<array<string, mixed>>
     */
    private function orderable(
        HospitalContext $context,
        CatalogKind $kind,
        string $module,
        string $about,
    ): array {
        $context->assertCan($module, AccessLevel::View);

        $found = $this->catalog->search(
            $kind,
            // Scoped by the ORDERING module, not by `admin`. `branchFilterFor`
            // reads the scope the matrix gives that module, and a doctor's
            // `admin` scope does not exist — passing it would scope the query
            // by a permission the caller was never checked for.
            $context->branchFilterFor($module),
            ['active_only' => true],
            // A hospital's lab menu runs to a few hundred rows at most, and a
            // picker that paged would hide the bottom of the list behind a
            // control the dialog does not draw. Searched in the browser.
            500,
            0,
        );

        return array_map(static fn(array $row): array => [
            'id'     => (string) $row['id'],
            'name'   => (string) $row['name'],
            'price'  => (int) ($row['price'] ?? 0),
            // `isset` and not `$row[$about]`: `hms_procedures` has no
            // `category` column and `hms_lab_tests` no `service_type`, so a
            // catalogue whose extra column is absent returns null rather than
            // raising an undefined-key warning into the JSON.
            'about' => isset($row[$about]) ? (string) $row[$about] : null,
        ], $found['data']);
    }

    /**
     * Has this patient already paid for a consultation inside the grace window?
     *
     * "Allow patients who have paid for medical consultation to return within
     * 14 days without paying another consultation fee. Automatically waive the
     * consultation fee during this period."
     *
     * ── WHAT COUNTS AS "HAVING PAID" ────────────────────────────────────────
     * The same question the doctor's door asks, answered by the same code:
     * {@see Visit::feeOutstanding()} over what that visit's bills actually
     * took. Nothing else is accepted —
     *
     *   a visit opened WITHOUT the tick        did not pay, so it grants
     *                                          nothing. A waived consultation
     *                                          cannot itself start a window, or
     *                                          one waiver would roll forward
     *                                          indefinitely.
     *   a visit whose bill is part-paid        does not qualify. The fee is
     *                                          cleared or it is not.
     *   a visit with no consultation at all    is not in the candidate set; a
     *                                          lab-only walk-in buys nothing.
     *
     * ── WHY THE WINDOW RUNS FROM THE VISIT AND NOT FROM THE PAYMENT ─────────
     * A patient pays at the counter minutes after reception opens the visit,
     * and `hms_payments` would date the window from that. But a bill settled
     * late — the relative who comes back at six with the money — would then
     * start a LONGER window than one settled on the spot, which is a rule no
     * one at the counter could explain. The consultation is what was bought, so
     * the consultation's date is what the fortnight runs from.
     *
     * ── IT IS A READ, AND A FAILED READ MUST NOT REFUSE THE VISIT ───────────
     * Registration cannot be blocked by a question about a discount. Anything
     * thrown here is swallowed and the fee is charged — the outcome the
     * hospital had before this existed, and the one a cashier can correct at
     * the counter. The opposite default would turn a slow query into a day of
     * free consultations.
     *
     * @return array{visit_no: string, visit_id: string, days_ago: int}|null
     *         the qualifying visit, or null when the patient pays
     */
    private function consultationGrace(HospitalContext $context, string $patientId): ?array
    {
        $days = HospitalSettings::load($this->settingsRepository, $context->branchId)
            ->consultationGraceDays();

        if ($days <= 0) {
            return null;
        }

        try {
            $now   = $this->work->now();
            $since = $now->sub(new \DateInterval('P' . $days . 'D'));

            $candidates = $this->visits->feeBearingVisitsSince(
                $patientId,
                $context->branchFilterFor('visits'),
                $since->format('Y-m-d H:i:s'),
            );

            if ($candidates === []) {
                return null;
            }

            $paid = $this->bills->paidForVisits(
                array_column($candidates, 'id'),
                $context->branchFilterFor('visits'),
            );

            foreach ($candidates as $row) {
                $visitId = (string) $row['id'];

                // Through the ENTITY, so the waiver and the door agree about
                // what "paid" means. See the class note on `queue()`.
                if (Visit::reconstitute($row)->feeOutstanding((int) ($paid[$visitId] ?? 0)) > 0) {
                    continue;
                }

                // IN THE HOSPITAL'S ZONE, explicitly. `created_at` is stored
                // as a bare 'Y-m-d H:i:s' with no offset, so parsing it without
                // a zone uses PHP's default — and `$now` is in the zone
                // `UnitOfWork` was configured with. On a machine whose default
                // is UTC that is a silent three-hour error in Kampala, which
                // turns "ten days ago" into nine and can hand a patient a fee
                // on the last day of their window.
                $seenAt = new \DateTimeImmutable((string) $row['created_at'], $this->work->zone());

                return [
                    'visit_id' => $visitId,
                    'visit_no' => (string) ($row['visit_no'] ?? ''),
                    'days_ago' => (int) $seenAt->diff($now)->days,
                ];
            }

            return null;
        } catch (\Throwable) {
            // See the note above: a failed read charges the fee.
            return null;
        }
    }

    public function open(HospitalContext $context, array $input): array
    {
        $context->assertCan('visits', AccessLevel::Create);

        if ($context->branchId === null) {
            throw new ServiceException(
                'This account is not attached to a branch, so a visit number cannot be issued.',
                layer: 'service.hospital.visits',
            );
        }

        $patientId = Input::uuid($input, 'patient_id');
        $patient   = $this->patients->find($patientId, $context->branchFilterFor('patients'));

        if ($patient === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $type = VisitType::parse((string) ($input['type'] ?? VisitType::Outpatient->value));

        // 4.3: a walk-in "may skip triage". Everyone else goes to triage, and
        // only a walk-in can be sent straight on.
        $skipTriage = Input::bool($input, 'skip_triage') && $type->maySkipTriage();
        $firstQueue = $skipTriage ? VisitStatus::WaitingDoctor : VisitStatus::WaitingTriage;

        $serviceIds = $this->uuidList($input, 'service_ids');

        // FR-3.8, from the other end. `doctor_id` has always been on the visit
        // row, but nothing could SET it until a consultation was written: the
        // first doctor to open the visit claimed it. That answers "who saw the
        // patient" and not "who is this visit for", and reception needs the
        // second one — to send a patient to the doctor they came for, and to
        // let a doctor see their own list before anyone has written anything.
        //
        // Both meanings live in the one column, and they do not fight:
        // `Visit::attendedBy()` is `??=`, so a doctor named here is NOT
        // overwritten by whoever writes the consultation, and a visit opened
        // with nobody named still behaves exactly as it did before.
        //
        // Validated against the staff list rather than trusted: an id that is
        // not an active doctor at this branch is a visit queued to nobody.
        $doctorId = Input::optionalUuid($input, 'doctor_id');

        if ($doctorId !== null) {
            $doctors = array_column($this->doctors($context), 'id');

            if (!\in_array($doctorId, $doctors, true)) {
                throw Input::refuse('doctor_id', 'That is not a doctor at this branch.');
            }
        }

        // ── THE CONSULTATION, AND WHETHER IT HAS TO BE PAID FOR FIRST ──────
        //
        // 4.1 step 1 already charged "the registration or consultation fee if
        // applicable" through `service_ids`. What that could not say is which
        // of those lines is the fee AT THE DOOR, and the doctor's gate needs
        // exactly that — see {@see Visit::feeOutstanding()} for why a bill's
        // balance cannot answer it.
        //
        // So the consultation is picked by itself, from the list this branch
        // actually charges for, and its price is SNAPSHOTTED onto the visit the
        // same way `hms_bill_items` snapshots a unit price (5.6): a fee raised
        // tomorrow must not change what this visit was gated on, and a fee cut
        // tomorrow must not clear it retrospectively.
        //
        // Validated against `consultationFees()` rather than the whole
        // catalogue, which refuses two different mistakes with one check: a
        // service id that is not a consultation at all (the admission fee), and
        // one that was withdrawn from the price list.
        $consultationId  = Input::optionalUuid($input, 'consultation_service_id');
        $consultationFee = 0;
        $graceWaiver     = null;

        // A CONSULTATION CHARGED AS AN ORDINARY LINE IS STILL THE DOOR FEE.
        //
        // `service_ids` raises charges; `consultation_service_id` says which of
        // them is the fee AT THE DOOR, and only the second one gates the
        // doctor. A caller that charged a consultation through `service_ids`
        // and named nothing therefore produced a visit WITH a consultation on
        // the bill and NO gate on it — the patient paid at the cashier's
        // convenience, or not at all, and `Visit::feeOutstanding()` read zero
        // because there was no fee to be outstanding. Every caller in this
        // repository's own test suite did exactly that, which is how it went
        // unnoticed: the money was right and only the gate was missing.
        //
        // So a consultation found among the lines is ADOPTED as the gate. It
        // charges nothing extra — the merge below is `array_unique` — and it is
        // the reading that matches what reception did: they chose a
        // consultation, just not in the box that gates the door.
        if ($consultationId === null && $serviceIds !== []) {
            $named = array_values(array_intersect(
                $serviceIds,
                array_column($this->consultationFees($context), 'id'),
            ));

            if (\count($named) > 1) {
                // Two consultations on one visit cannot both be the door fee,
                // and picking one here would gate on a price nobody chose.
                throw Input::refuse(
                    'consultation_service_id',
                    'This visit charges more than one consultation. Say which one is the fee to '
                    . 'be paid before the doctor sees the patient.',
                );
            }

            $consultationId = $named[0] ?? null;
        }

        // AN EMPTY BOX IS AN ANSWER; A MISSING KEY IS NOT.
        //
        // The console always posts a REQUIRED field, even blank, precisely so
        // the server is the one that refuses it — see `TenantConsole::payload()`.
        // So `consultation_service_id` present and empty means a person stood at
        // the Open-a-visit form, was shown the Consultation box, and saved
        // without choosing: the reported fault, exactly.
        //
        // A caller that never mentions the key at all is saying something
        // different — it is not opening a visit through that form. Admissions,
        // theatre lists, blood-bank requests and 128 of this suite's fixture
        // visits are all that caller, and none of them owes a consultation.
        // Distinguishing the two is what lets the refusal be strict where a
        // human is choosing and silent where no choice was offered.
        if ($consultationId === null
            && $type->needsConsultation()
            && \array_key_exists('consultation_service_id', $input)
        ) {
            throw Input::refuse(
                'consultation_service_id',
                'Choose a consultation. An outpatient visit is opened for a doctor to see the '
                . 'patient, and the consultation is what they pay for at the door. For a visit '
                . 'that is not a consultation — a lab-only attendance or a dressing change — '
                . 'open it as a walk-in instead.',
            );
        }

        // WHY THIS SERVICE DOES NOT REFUSE A CONSULTATION-LESS OUTPATIENT
        // WHEN THE FIELD WAS NEVER OFFERED.
        //
        // The reported fault — "a visit saves with none chosen" — is a RECEPTION
        // rule, and it is enforced where reception works: the `visit.open` form
        // marks the Consultation field required whenever the visit type needs
        // one ({@see VisitType::needsConsultation()}).
        //
        // It was tried here first, and the suite showed why it does not belong
        // here: opening a visit is also how 21 test files and the ADMISSION
        // path scaffold a patient into a ward, a theatre list, a blood bank
        // request or a sync batch — 128 of those opens charge nothing at all,
        // because what is being tested is not money. A service that refused
        // them would force a consultation charge onto every one, changing bill
        // totals that other tests assert, and would mean an admission could not
        // be recorded without charging a consultation the patient never had.
        //
        // What this service DOES guarantee is the half that is its own: a
        // consultation present on the bill gates the door, whichever field it
        // arrived in. That is the adoption above.

        if ($consultationId !== null) {
            $fees  = $this->consultationFees($context);
            $index = array_column($fees, 'price', 'id');

            if (!\array_key_exists($consultationId, $index)) {
                throw Input::refuse(
                    'consultation_service_id',
                    'That is not a consultation on this branch\'s price list.',
                );
            }

            $consultationFee = (int) $index[$consultationId];

            // THE GRACE WINDOW. A patient who paid for a consultation inside
            // the window is seen again without paying for another one.
            //
            // Checked HERE and not at the door, because the fee has to be
            // absent from the bill and not merely un-enforced: a charge raised
            // and then waived leaves a line the cashier has to explain and the
            // debtors report has to exclude. Waiving it before it is charged
            // leaves the bill saying what the patient actually owes.
            //
            // Returns the qualifying visit so the waiver can say which one it
            // was — "already paid on visit DM-V000031, 4 days ago" is a
            // sentence reception can read out; "waived" is not.
            $waiver = $this->consultationGrace($context, $patientId);

            if ($waiver !== null) {
                $consultationFee = 0;
                $graceWaiver     = $waiver;
                // The consultation is NOT added to `service_ids` below, so no
                // line is raised for it at all. `consultation_service_id` stays
                // on the visit: what was waived is part of the record, and the
                // reports read it.
            } else {
                // Charged on the SAME transaction as the visit, through the same
                // path as any other fee — so there is no visit without its fee and
                // no fee without its visit, and the double-click guard in
                // `chargeServiceLines()` covers it too. Merged rather than charged
                // separately so that naming the consultation in `service_ids` as
                // well cannot bill it twice.
                $serviceIds = array_values(array_unique([...$serviceIds, $consultationId]));
            }
        }

        // THE TICK, AND WHY ITS DEFAULT IS "YES". Reception decides, because
        // reception is who knows: a staff member's review, a follow-up inside
        // the free window and an NGO-funded clinic day are all consultations
        // that are seen without money changing hands, and none of them is
        // visible from the catalogue row.
        //
        // The default is true because forgetting the tick in the two cases
        // fails very differently. Defaulting it OFF means a clerk who forgets
        // lets every patient through free, silently, and the hospital finds out
        // in the month-end report. Defaulting it ON means a clerk who forgets
        // sends a patient who should not have paid to the cashier, who is
        // standing there and can say so. `Visit::open()` then drops the flag
        // when the fee is zero, so a free consultation is never "awaiting" a
        // payment that could not exist.
        $feeRequired = Input::bool($input, 'fee_required', default: true);

        $visitId = $this->work->write($context, 'Opening a visit', function (WriteStamp $stamp) use ($context, $patientId, $patient, $type, $firstQueue, $serviceIds, $doctorId, $consultationId, $consultationFee, $feeRequired, $input): string {
            $id = Uuid::v4()->value;
            // Held in a variable because the notification below needs it too,
            // and `Visit` publishes no `visitNumber()` accessor — it goes in
            // through the constructor and comes out only in `toRow()`.
            $visitNo = $this->sequences->nextNumber(
                (string) $context->branchId,
                $context->branchCode,
                'visit',
                $stamp->at,
            );
            $visit = Visit::open(
                id:          Uuid::from($id),
                visitNumber: $visitNo,
                patientId:   Uuid::from($patientId),
                type:        $type,
                at:          $stamp->instant(),
                consultationServiceId: $consultationId,
                consultationFee:       $consultationFee,
                feeRequired:           $feeRequired,
            );

            $visit->moveTo($firstQueue, $context->userId, $context->roles, $stamp->instant(), 'Registered at reception');

            if ($doctorId !== null) {
                $visit->attendedBy($doctorId);

                // "Send patient notifications only to the assigned doctor."
                // `role: null` is what makes it ONLY — see `AuditTrail::tell()`
                // on why naming both a role and a user tells the department.
                $this->audit->tell(
                    $stamp,
                    role:     null,
                    userId:   $doctorId,
                    kind:     'visit.assigned',
                    title:    sprintf('Patient waiting: %s', (string) ($patient['full_name'] ?? '')),
                    body:     sprintf(
                        'Visit %s%s',
                        $visitNo,
                        ($input['complaint'] ?? '') === '' ? '' : ' — ' . (string) $input['complaint'],
                    ),
                    entity:   'visit',
                    entityId: $id,
                );
            }

            $row = $visit->toRow();
            $row['complaint'] = Input::optionalString($input, 'complaint', 255);

            $this->visits->insert($row, $stamp);

            foreach ($visit->releaseStatusChanges() as $change) {
                $this->visits->logStatus([
                    'id'          => Uuid::v4()->value,
                    'visit_id'    => $id,
                    'from_status' => $change['from'],
                    'status'      => $change['status'],
                    'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                    'changed_at'  => $change['changed_at'],
                    'note'        => $change['note'],
                    'is_manual'   => $change['manual'] ? 1 : 0,
                ], $stamp);
            }

            // 4.1 step 1: "Charge the registration or consultation fee if
            // applicable." Inside the same transaction as the visit, so there
            // is no visit without its fee and no fee without its visit.
            if ($serviceIds !== []) {
                $this->chargeServiceLines($context, $stamp, $id, $serviceIds);
            }

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'visit.opened',
            'visit', $visitId,
            // The waiver is recorded ON THE VISIT THAT GOT IT, naming the visit
            // that earned it. Without that pair the month-end question — why is
            // this consultation not on any bill — has no answer anywhere.
            $graceWaiver === null
                ? ['patient_id' => $patientId, 'type' => $type->value]
                : [
                    'patient_id'          => $patientId,
                    'type'                => $type->value,
                    'consultation_waived' => true,
                    'waiver_reason'       => 'consultation.grace_window',
                    'paid_on_visit'       => $graceWaiver['visit_no'],
                    'paid_days_ago'       => $graceWaiver['days_ago'],
                ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId);
    }

    public function moveTo(HospitalContext $context, string $id, array $input): array
    {
        $context->assertCan('visits', AccessLevel::Create);

        $row    = $this->requireVisit($context, $id);
        $target = VisitStatus::parse(Input::string($input, 'status', 24));
        $note   = Input::optionalString($input, 'note', 255) ?? '';

        // THE GATE, on the other door into the consultation. `saveConsultation()`
        // is how a doctor normally opens a visit, and it is guarded there — but
        // the status can also be moved by hand (4.2 lets a receptionist step
        // outside the normal path), and a visit parked on `in_consultation`
        // while the fee is unpaid is the same patient in the same chair with a
        // status that says the gate was passed.
        //
        // Only this one target. Moving an unpaid visit onward to the CASHIER is
        // the whole point of the queue, and gating `waiting_payment` would trap
        // the visit where it stands.
        if ($target === VisitStatus::InConsultation) {
            $this->assertFeeCleared($context, Visit::reconstitute($row), $id);
        }

        $this->work->write($context, 'Moving a visit', function (WriteStamp $stamp) use ($context, $id, $row, $target, $note): void {
            // Reconstituted and moved through the entity, not by writing the
            // column: the entity is where "a finished visit cannot be
            // reopened" lives, and a direct UPDATE would walk straight past it.
            $visit = Visit::reconstitute($row);
            $visit->moveTo($target, $context->userId, $context->roles, $stamp->instant(), $note);

            $this->visits->update($id, [
                'status'        => $visit->status()->value,
                'discharged_at' => $visit->dischargedAt(),
            ], $stamp);

            foreach ($visit->releaseStatusChanges() as $change) {
                $this->visits->logStatus([
                    'id'          => Uuid::v4()->value,
                    'visit_id'    => $id,
                    'from_status' => $change['from'],
                    'status'      => $change['status'],
                    'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                    'changed_at'  => $change['changed_at'],
                    'note'        => $change['note'],
                    'is_manual'   => $change['manual'] ? 1 : 0,
                ], $stamp);
            }
        });

        // `hms_visit_status_log` says the visit moved; it does not say the move
        // was made BY HAND. 4.2 lets a receptionist step outside the normal
        // path, which is exactly the move somebody asks about later, and it was
        // reaching the trail as `hms.visits.move.unnamed`.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'visit.moved',
            'visit', $id,
            [
                'from' => (string) ($row['status'] ?? ''),
                'to'   => $target->value,
                'note' => $note,
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $id);
    }

    public function recordVitals(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('vitals', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Recording vitals');

        $weight = Input::decimal($input, 'weight', min: 0.1, max: 500.0);
        $height = Input::decimal($input, 'height', min: 10.0, max: 260.0);

        $measurements = [
            'weight'       => $weight,
            'height'       => $height,
            'bmi'          => VitalSigns::bmi($weight, $height),
            'temperature'  => Input::decimal($input, 'temperature', min: 25.0, max: 45.0),
            'bp_systolic'  => Input::int($input, 'bp_systolic', min: 40, max: 300, required: false),
            'bp_diastolic' => Input::int($input, 'bp_diastolic', min: 20, max: 200, required: false),
            'pulse'        => Input::int($input, 'pulse', min: 20, max: 300, required: false),
            'resp_rate'    => Input::int($input, 'resp_rate', min: 4, max: 90, required: false),
            'spo2'         => Input::decimal($input, 'spo2', min: 30.0, max: 100.0),
            'blood_sugar'  => Input::decimal($input, 'blood_sugar', min: 0.5, max: 60.0),
            // Mid-upper arm circumference, in cm. A MEASUREMENT like the
            // others, so it belongs in this array and not with the assessment
            // below: it counts toward "record at least one", and a nurse who
            // took only a MUAC on a child has recorded vitals.
            'muac'         => Input::decimal($input, 'muac', min: 5.0, max: 60.0),
        ];

        if (array_filter($measurements, static fn(mixed $v): bool => $v !== null) === []) {
            throw Input::refuse('weight', 'Record at least one measurement.');
        }

        // ── THE NURSE'S ASSESSMENT, WHICH IS NOT A MEASUREMENT ──────────────
        // Graded by looking rather than read off an instrument, which is why
        // each is a word and not a number — see the column comments in
        // `2026_12_01_000007_create_hms_clinical_extras`. They are kept out of
        // `$measurements` on purpose: an assessment alone is not a set of
        // vitals, so it must not satisfy the "at least one measurement" check
        // above, and `VitalSigns::abnormal()` has no range to compare it to.
        //
        // Each is written ONLY when its key is present. A missing key is
        // "not assessed", which is a different claim from "no oedema" and from
        // "no fever" — and the two booleans are nullable in the table for
        // exactly that reason.
        $assessment = [];

        foreach ([
            'oedema'           => 16,
            'nutrition_status' => 24,
            'nutrition_reason' => 255,
            'triage_category'  => 16,
        ] as $field => $max) {
            if (\array_key_exists($field, $input)) {
                $assessment[$field] = Input::optionalString($input, $field, $max);
            }
        }

        foreach (['has_fever', 'pv_bleeding'] as $field) {
            if (\array_key_exists($field, $input)) {
                $assessment[$field] = Input::bool($input, $field) ? 1 : 0;
            }
        }

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $abnormal = VitalSigns::abnormal($measurements, $settings->vitalRanges());

        $vitalsId = $this->work->write($context, 'Recording vitals', function (WriteStamp $stamp) use ($context, $visitId, $visit, $measurements, $assessment, $input): string {
            $id = Uuid::v4()->value;

            $this->visits->insertVitals([
                'id'          => $id,
                'visit_id'    => $visitId,
                'notes'       => Input::optionalString($input, 'notes', 2000),
                'recorded_at' => $stamp->at,
                'recorded_by' => $context->userId,
            ] + $measurements + $assessment, $stamp);

            // 4.1 step 2: "The visit moves to the Doctor queue." Only from the
            // triage queue — vitals taken again on an inpatient must not drag
            // the visit back out of the lab.
            if ($visit->status() === VisitStatus::WaitingTriage) {
                $visit->moveTo(VisitStatus::WaitingDoctor, $context->userId, $context->roles, $stamp->instant(), 'Vitals recorded');

                $this->visits->update($visitId, ['status' => $visit->status()->value], $stamp);

                foreach ($visit->releaseStatusChanges() as $change) {
                    $this->visits->logStatus([
                        'id'          => Uuid::v4()->value,
                        'visit_id'    => $visitId,
                        'from_status' => $change['from'],
                        'status'      => $change['status'],
                        'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                        'changed_at'  => $change['changed_at'],
                        'note'        => $change['note'],
                        'is_manual'   => $change['manual'] ? 1 : 0,
                    ], $stamp);
                }
            }

            return $id;
        });

        $vitals = $this->visits->vitalsFor($visitId);

        return [
            'vitals'   => $vitals[0] ?? ['id' => $vitalsId],
            // FR-2.4: what to show in a warning colour. Returned rather than
            // stored, so changing a threshold re-colours the history too.
            'abnormal' => $abnormal,
            'visit'    => $this->requireVisit($context, $visitId),
        ];
    }

    public function saveConsultation(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('A consultation');

        // THE GATE. Before the entity is touched and before the transaction is
        // opened, so an unpaid visit is refused having written nothing — not
        // even the consultation row that would have claimed the doctor's name.
        $this->assertFeeCleared($context, $visit, $visitId);

        $fields = [
            'complaints'  => Input::optionalString($input, 'complaints', 4000),
            'examination' => Input::optionalString($input, 'examination', 4000),
            'diagnosis'   => Input::optionalString($input, 'diagnosis', 4000),
            'notes'       => Input::optionalString($input, 'notes', 4000),
        ];

        $close = Input::bool($input, 'close');

        $this->work->write($context, 'Saving a consultation', function (WriteStamp $stamp) use ($context, $visitId, $visit, $row, $fields, $close): void {
            $existing = $this->visits->openConsultation($visitId);

            if ($existing === null) {
                $this->visits->insertConsultation([
                    'id'         => Uuid::v4()->value,
                    'visit_id'   => $visitId,
                    'doctor_id'  => $context->userId,
                    'started_at' => $stamp->at,
                    'closed_at'  => $close ? $stamp->at : null,
                ] + $fields, $stamp);
            } else {
                $this->visits->updateConsultation((string) $existing['id'], $fields + [
                    'closed_at' => $close ? $stamp->at : null,
                ], $stamp);
            }

            // FR-3.8: record which doctor attended. The FIRST doctor to open
            // it owns it — a later doctor picking the visit up does not rewrite
            // who saw the patient.
            $visit->attendedBy($context->userId);

            $columns = ['doctor_id' => $visit->doctorId()];

            if ($visit->status() === VisitStatus::WaitingDoctor || $visit->status() === VisitStatus::LabDone) {
                $visit->moveTo(VisitStatus::InConsultation, $context->userId, $context->roles, $stamp->instant(), 'Doctor opened the visit');
                $columns['status'] = $visit->status()->value;
            }

            $this->visits->update($visitId, $columns, $stamp);

            $this->logChanges($visitId, $visit, $stamp);

            // "Automatically notify the Nurse/Cashier account when the doctor
            // finishes attending to and clears a patient."
            //
            // On CLOSE only. A consultation saved and left open is a doctor
            // still typing, and a counter told about every keystroke stops
            // reading the notifications at all.
            //
            // Addressed to the ROLE and not to a person: whoever is at the
            // counter when the patient walks up is who needs it, and that is
            // rarely whoever was there when the visit opened.
            if ($close) {
                $this->audit->tell(
                    $stamp,
                    role:     Role::Cashier->value,
                    kind:     'visit.cleared',
                    title:    sprintf('Cleared by the doctor: %s', (string) ($row['patient_name'] ?? '')),
                    // The diagnosis is NOT in the body. 3.4 keeps clinical
                    // detail to the people with a clinical module, and a
                    // notification is read by a cashier. What the counter needs
                    // is which patient and which visit; the instructions are on
                    // the visit, behind the permission that governs them.
                    body:     sprintf('Visit %s — ready at the counter.', (string) ($row['visit_no'] ?? '')),
                    entity:   'visit',
                    entityId: $visitId,
                );
            }
        });

        // The consultation is the visit's clinical centre, and 6's clearance
        // hand-off hangs off it. The fallback's "Saving a consultation" does
        // not say whether the doctor cleared the patient to the counter.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'consultation.saved',
            'visit', $visitId,
            ['closed' => $close],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId);
    }

    public function orderLabTests(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('lab', AccessLevel::Create);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Ordering a lab test');

        $testIds = $this->uuidList($input, 'lab_test_ids', min: 1);
        $tests   = $this->catalog->findMany(CatalogKind::LabTest, $testIds, $context->branchFilterFor('lab'));

        $missing = array_values(array_diff($testIds, array_keys($tests)));

        if ($missing !== []) {
            throw Input::refuse('lab_test_ids', sprintf('%d of the tests chosen are not in the catalogue.', \count($missing)));
        }

        $this->work->write($context, 'Ordering lab tests', function (WriteStamp $stamp) use ($context, $visitId, $row, $visit, $testIds, $tests): void {
            $lines = [];

            foreach ($testIds as $testId) {
                $test    = $tests[$testId];
                $orderId = Uuid::v4()->value;

                $this->orders->insertLabOrder([
                    'id'           => $orderId,
                    'order_no'     => $this->sequences->nextNumber(
                        (string) $context->branchId,
                        $context->branchCode,
                        'lab_order',
                        $stamp->at,
                    ),
                    'visit_id'     => $visitId,
                    'patient_id'   => (string) $row['patient_id'],
                    'lab_test_id'  => $testId,
                    // Snapshotted: renaming a test next month must not change
                    // what this order says it was.
                    'test_name'    => (string) $test['name'],
                    'ordered_by'   => $context->userId,
                    'status'       => 'ordered',
                    'ordered_at'   => $stamp->at,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::LabTest,
                    itemId:      $testId,
                    description: (string) $test['name'],
                    quantity:    1,
                    unitPrice:   Money::of((int) $test['price']),
                    sourceId:    $orderId,
                );
            }

            // 4.1 step 4: "Lab tests are billed when ordered." Same stamp, same
            // transaction — see the class note.
            $this->billing->charge($context, $stamp, $visitId, $lines);

            // "Send the laboratory request to the Nurse/Cashier account for
            // billing." The charge is already on the bill — what the counter
            // does not otherwise have is any reason to look at it. A cashier
            // reads a queue of bills, not a queue of lab orders, and a patient
            // standing there with tests to pay for is invisible until she does.
            //
            // The count, not the names: the tests are clinical and the cashier
            // is being asked for money, not a diagnosis.
            $this->audit->tell(
                $stamp,
                role:     Role::Cashier->value,
                kind:     'lab.awaiting_payment',
                title:    sprintf('To bill: %s', (string) ($row['patient_name'] ?? '')),
                body:     sprintf(
                    '%d lab test%s on visit %s.',
                    \count($testIds),
                    \count($testIds) === 1 ? '' : 's',
                    (string) ($row['visit_no'] ?? ''),
                ),
                entity:   'visit',
                entityId: $visitId,
            );

            $visit->moveTo(VisitStatus::WaitingLab, $context->userId, $context->roles, $stamp->instant(), 'Lab tests ordered');
            $this->visits->update($visitId, ['status' => $visit->status()->value], $stamp);
            $this->logChanges($visitId, $visit, $stamp);
        });

        // `tell()` POSTS A NOTICE; only `record()` writes the audit line. With
        // the notice alone this request reaches `AuditFallback` and is filed as
        // `hms.visits.lab_orders.unnamed` — "No service recorded an audit line
        // for this request" — which is measured, not theoretical: every lab
        // order placed through the console landed that way. Ordering a test is
        // a clinical act charged to a patient, so it names itself.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'lab.ordered',
            'visit', $visitId,
            [
                'tests' => array_values(array_map(
                    static fn (array $test): string => (string) $test['name'],
                    array_intersect_key($tests, array_flip($testIds)),
                )),
                'count' => \count($testIds),
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId);
    }

    public function orderProcedures(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('procedures', AccessLevel::Create);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Ordering a procedure');

        $procedureIds = $this->uuidList($input, 'procedure_ids', min: 1);
        $procedures   = $this->catalog->findMany(CatalogKind::Procedure, $procedureIds, $context->branchFilterFor('procedures'));

        if (array_diff($procedureIds, array_keys($procedures)) !== []) {
            throw Input::refuse('procedure_ids', 'One or more procedures are not in the catalogue.');
        }

        $notes = Input::optionalString($input, 'notes', 2000);

        $this->work->write($context, 'Ordering procedures', function (WriteStamp $stamp) use ($context, $visitId, $row, $procedureIds, $procedures, $notes): void {
            $lines = [];

            foreach ($procedureIds as $procedureId) {
                $procedure = $procedures[$procedureId];
                $orderId   = Uuid::v4()->value;

                $this->orders->insertProcedureOrder([
                    'id'             => $orderId,
                    'visit_id'       => $visitId,
                    'patient_id'     => (string) $row['patient_id'],
                    'procedure_id'   => $procedureId,
                    'procedure_name' => (string) $procedure['name'],
                    'ordered_by'     => $context->userId,
                    'ordered_at'     => $stamp->at,
                    'status'         => 'ordered',
                    'notes'          => $notes,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::Procedure,
                    itemId:      $procedureId,
                    description: (string) $procedure['name'],
                    quantity:    1,
                    unitPrice:   Money::of((int) $procedure['price']),
                    sourceId:    $orderId,
                );
            }

            // FR-5.3: "Must add the procedure charge to the visit bill when
            // ordered." Not when performed — a dressing ordered and then
            // refused by the patient is still a conversation at the counter,
            // not a charge that silently never appeared.
            $this->billing->charge($context, $stamp, $visitId, $lines);

            // Same hand-off as the lab's, for the same reason. See
            // `orderLabTests()`.
            $this->audit->tell(
                $stamp,
                role:     Role::Cashier->value,
                kind:     'procedure.awaiting_payment',
                title:    sprintf('To bill: %s', (string) ($row['patient_name'] ?? '')),
                body:     sprintf(
                    '%d procedure%s on visit %s.',
                    \count($procedureIds),
                    \count($procedureIds) === 1 ? '' : 's',
                    (string) ($row['visit_no'] ?? ''),
                ),
                entity:   'visit',
                entityId: $visitId,
            );
        });

        // The same gap as `orderLabTests()`, and the same reason. Both of the
        // procedure orders placed through the console were filed as
        // `hms.visits.procedures.unnamed`. `procedure.performed` already names
        // itself below; the ORDER did not, so the record showed a procedure
        // done and never showed who asked for it.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'procedure.ordered',
            'visit', $visitId,
            [
                'procedures' => array_values(array_map(
                    static fn (array $procedure): string => (string) $procedure['name'],
                    array_intersect_key($procedures, array_flip($procedureIds)),
                )),
                'count' => \count($procedureIds),
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId);
    }

    public function performProcedure(HospitalContext $context, string $orderId, array $input): array
    {
        $context->assertCan('procedures', AccessLevel::All);

        $order = $this->orders->findProcedureOrder($orderId, $context->branchFilterFor('procedures'));

        if ($order === null) {
            throw new ServiceException('That procedure order was not found.', layer: 'service.hospital.procedures', code: 404);
        }

        if ($order['status'] === 'done') {
            throw new \DomainException('That procedure is already recorded as done.');
        }

        $notes = Input::optionalString($input, 'notes', 2000);

        $this->work->write($context, 'Recording a procedure', function (WriteStamp $stamp) use ($context, $orderId, $order, $notes): void {
            $this->orders->updateProcedureOrder($orderId, [
                'status'       => 'done',
                'performed_by' => $context->userId,
                'performed_at' => $stamp->at,
                // The nurse's note is APPENDED to the doctor's, not written
                // over it: the order said what to do and the note says what was
                // done, and both belong in the record.
                'notes'        => $this->mergeNotes($order['notes'] ?? null, $notes),
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'procedure.performed',
            'procedure_order', $orderId, ['procedure' => $order['procedure_name']],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->orders->findProcedureOrder($orderId, $context->branchFilterFor('procedures')) ?? [];
    }

    public function procedureQueue(HospitalContext $context): array
    {
        $context->assertCan('procedures', AccessLevel::View);

        return $this->orders->procedureQueue($context->branchFilterFor('procedures'), ['ordered']);
    }

    public function prescribe(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('consultations', AccessLevel::All);

        $row   = $this->requireVisit($context, $visitId);
        $visit = Visit::reconstitute($row);
        $visit->assertOpen('Prescribing');

        $items       = Input::rows($input, 'items', min: 1, max: 50);
        $medicineIds = [];

        foreach ($items as $i => $item) {
            $medicineIds[] = Input::uuid($item, 'medicine_id');

            if (Input::int($item, 'quantity', min: 1, max: 10000) === null) {
                throw Input::refuse('items', sprintf('Line %d needs a quantity.', $i + 1));
            }
        }

        $medicines = $this->catalog->findMany(CatalogKind::Medicine, $medicineIds, $context->branchFilterFor('stock'));

        if (array_diff($medicineIds, array_keys($medicines)) !== []) {
            throw Input::refuse('items', 'One or more medicines are not in the catalogue.');
        }

        // FR-3.6: "show current stock status while prescribing". Read, reported
        // and NOT enforced: a doctor must be able to prescribe what the patient
        // needs even when the pharmacy is out of it, and FR-7.6's block belongs
        // at the point of DISPENSING, where the shelf is actually emptied.
        $onHand = $this->stock->onHandFor($medicineIds, $context->branchFilterFor('stock'));

        $prescriptionId = $this->work->write($context, 'Prescribing', function (WriteStamp $stamp) use ($context, $visitId, $row, $items, $medicines): string {
            $id    = Uuid::v4()->value;
            $lines = [];

            $this->orders->insertPrescription([
                'id'            => $id,
                'visit_id'      => $visitId,
                'patient_id'    => (string) $row['patient_id'],
                'prescribed_by' => $context->userId,
                'prescribed_at' => $stamp->at,
                'status'        => 'pending',
            ], $stamp);

            foreach ($items as $item) {
                $medicineId = Input::uuid($item, 'medicine_id');
                $medicine   = $medicines[$medicineId];
                $itemId     = Uuid::v4()->value;
                $quantity   = (int) Input::int($item, 'quantity', min: 1, max: 10000);

                $this->orders->insertPrescriptionItem([
                    'id'                 => $itemId,
                    'prescription_id'    => $id,
                    'medicine_id'        => $medicineId,
                    'medicine_name'      => MedicineLabel::of($medicine),
                    'quantity'           => $quantity,
                    'dose'               => Input::optionalString($item, 'dose', 64),
                    'frequency'          => Input::optionalString($item, 'frequency', 64),
                    'duration'           => Input::optionalString($item, 'duration', 64),
                    'unit_price'         => (int) $medicine['sell_price'],
                    'dispensed'          => 0,
                    'dispensed_quantity' => 0,
                ], $stamp);

                $lines[] = ChargeLine::of(
                    type:        BillItemType::Medicine,
                    itemId:      $medicineId,
                    description: (string) $medicine['name'],
                    quantity:    $quantity,
                    unitPrice:   Money::of((int) $medicine['sell_price']),
                    sourceId:    $itemId,
                    // Snapshotted so 8.2's "medicine margin (sell minus buy
                    // price)" uses the cost that applied on the day, not
                    // whatever the supplier charges by the time the report runs.
                    unitCost:    Money::of((int) ($medicine['buy_price'] ?? 0)),
                );
            }

            // 4.1 step 6: the cashier sees "consultation, tests, procedures and
            // prescribed medicine" on one bill, and step 7 dispenses only AFTER
            // payment. So the charge belongs here, at prescribing — not at
            // dispensing, which would leave the cashier with nothing to charge
            // for and the pharmacy handing out medicine on credit.
            //
            // A prescription the patient chooses to fill elsewhere is handled
            // the way FR-9.8 handles every correction: the line is voided with
            // a reason. It is not handled by never charging in the first place.
            $this->billing->charge($context, $stamp, $visitId, $lines);

            // "Send the prescription to the Nurse/Cashier account for billing."
            // Same hand-off as `orderLabTests()`, and the same reason: the
            // charge is on the bill, and until somebody tells the counter, the
            // only person who knows the patient is waiting is the patient.
            //
            // The medicine names are NOT in the body. A cashier is owed the
            // amount and the patient; what was prescribed is clinical, and the
            // pharmacy — which does need it — reads the prescription itself.
            $this->audit->tell(
                $stamp,
                role:     Role::Cashier->value,
                kind:     'prescription.awaiting_payment',
                title:    sprintf('To bill: %s', (string) ($row['patient_name'] ?? '')),
                body:     sprintf(
                    '%d item%s prescribed on visit %s.',
                    \count($items),
                    \count($items) === 1 ? '' : 's',
                    (string) ($row['visit_no'] ?? ''),
                ),
                entity:   'prescription',
                entityId: $id,
            );

            return $id;
        });

        // Named for the same reason as `lab.ordered` and `procedure.ordered`:
        // all three are a clinician committing the patient to a charge, and
        // all three are what somebody asks the trail about later. Without it
        // `AuditFallback` still logs the request — route, user, IP and "act":
        // "Prescribing" — but a bespoke line is queryable and says WHAT.
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'prescription.written',
            'prescription', $prescriptionId,
            [
                'visit_id'  => $visitId,
                'medicines' => array_values(array_map(
                    static fn (array $m): string => (string) $m['name'],
                    $medicines,
                )),
                'lines' => \count($items),
            ],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $visitId) + [
            'prescriptionId' => $prescriptionId,
            'stockOnHand'    => $onHand,
            // WARNS, never refuses. A doctor who knows the patient tolerated a
            // test dose last month must be able to prescribe anyway — a system
            // that made that impossible would be worked around by deleting the
            // allergy, which loses the warning for everybody afterwards.
            //
            // Returned WITH the prescription rather than instead of it, so the
            // client shows the warning beside what was written and the doctor
            // can act on it now.
            'allergyWarnings' => $this->allergyWarnings($context, (string) $row['patient_id'], $medicineIds),
        ];
    }

    public function chargeServices(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::Create);

        $this->requireVisit($context, $visitId);
        $serviceIds = $this->uuidList($input, 'service_ids', min: 1);

        $this->work->write($context, 'Adding a charge', function (WriteStamp $stamp) use ($context, $visitId, $serviceIds): void {
            $this->chargeServiceLines($context, $stamp, $visitId, $serviceIds);
        });

        return $this->show($context, $visitId);
    }

    /**
     * Refuse to open a consultation that has not been paid for.
     *
     * The rule itself is {@see Visit::assertConsultationFeeCleared()} — in the
     * entity, with "a finished visit cannot be reopened", because it is a fact
     * about a visit and not a policy of this service. What lives here is the
     * one thing the entity cannot know: how much the cashier has taken.
     *
     * READ WITH THE `visits` FILTER, not `billing`. A doctor holds nothing at
     * all on `billing` (the matrix is blank for the role), so a billing-scoped
     * read would hand back null for the very bill the gate is about and the
     * fee would read as unpaid for every doctor in the building. The bill is
     * being read here as part of the visit — the same way {@see show()} reads
     * it — not as a billing screen, and the only field taken off it is `paid`.
     *
     * A VOIDED BILL reads as null and therefore as nothing paid, which is
     * correct: voiding a bill (6.6) unwinds the charge, so there is no longer a
     * settled consultation fee behind it.
     */
    private function assertFeeCleared(HospitalContext $context, Visit $visit, string $visitId): void
    {
        if (!$visit->feeRequired()) {
            return;
        }

        $bill = $this->bills->findForVisit($visitId, $context->branchFilterFor('visits'));

        $visit->assertConsultationFeeCleared((int) ($bill['paid'] ?? 0));
    }

    /**
     * Put a set of catalogue services on a visit's bill.
     *
     * Called from inside an open transaction. Each line's `sourceId` is the
     * visit plus the service, so charging the same consultation fee twice by a
     * double-click charges once — while a GENUINE second fee (a second
     * consultation on an inpatient's stay) is a different service id or a
     * different visit and still lands.
     *
     * @param list<string> $serviceIds
     */
    private function chargeServiceLines(HospitalContext $context, WriteStamp $stamp, string $visitId, array $serviceIds): void
    {
        $services = $this->catalog->findMany(CatalogKind::Service, $serviceIds, $context->branchFilterFor('billing'));

        if (array_diff($serviceIds, array_keys($services)) !== []) {
            throw Input::refuse('service_ids', 'One or more fees are not in the catalogue.');
        }

        $lines = [];

        foreach ($serviceIds as $serviceId) {
            $service = $services[$serviceId];

            $lines[] = ChargeLine::of(
                type:        BillItemType::Service,
                itemId:      $serviceId,
                description: (string) $service['name'],
                quantity:    1,
                unitPrice:   Money::of((int) $service['price']),
                sourceId:    substr(hash('sha256', $visitId . '|' . $serviceId), 0, 36),
            );
        }

        $this->billing->charge($context, $stamp, $visitId, $lines);
    }

    private function logChanges(string $visitId, Visit $visit, WriteStamp $stamp): void
    {
        foreach ($visit->releaseStatusChanges() as $change) {
            $this->visits->logStatus([
                'id'          => Uuid::v4()->value,
                'visit_id'    => $visitId,
                'from_status' => $change['from'],
                'status'      => $change['status'],
                'changed_by'  => $change['changed_by'] === '' ? null : $change['changed_by'],
                'changed_at'  => $change['changed_at'],
                'note'        => $change['note'],
                'is_manual'   => $change['manual'] ? 1 : 0,
            ], $stamp);
        }
    }

    /**
     * @param  array<string, mixed> $input
     * @return list<string>
     */
    private function uuidList(array $input, string $field, int $min = 0): array
    {
        $raw = $input[$field] ?? [];

        if (\is_string($raw)) {
            $raw = array_filter(array_map('trim', explode(',', $raw)));
        }

        if (!\is_array($raw)) {
            throw Input::refuse($field, 'Expected a list.');
        }

        $ids = [];

        foreach (array_values($raw) as $value) {
            $id = trim((string) $value);

            if ($id === '') {
                continue;
            }

            if (!Uuid::looksValid($id)) {
                throw Input::refuse($field, 'One of the references is not valid.');
            }

            $ids[] = strtolower($id);
        }

        $ids = array_values(array_unique($ids));

        if (\count($ids) < $min) {
            throw Input::refuse($field, 'Choose at least one.');
        }

        return $ids;
    }

    private function mergeNotes(?string $existing, ?string $added): ?string
    {
        $existing = trim((string) $existing);
        $added    = trim((string) $added);

        return match (true) {
            $added === ''    => $existing === '' ? null : $existing,
            $existing === '' => $added,
            default          => mb_substr($existing . "\n" . $added, 0, 4000),
        };
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $id): array
    {
        $visit = $this->visits->findWithPatient($id, $context->branchFilterFor('visits'));

        if ($visit === null) {
            throw new ServiceException(
                'That visit was not found.',
                layer:   'service.hospital.visits',
                context: ['id' => $id],
                code:    404,
            );
        }

        return $visit;
    }

    /**
     * What this patient's allergies say about what was just prescribed.
     *
     * NEVER THROWS. A failure to check is not a reason to lose the
     * prescription — the medicines are already written and the stock is
     * already reserved by the time this runs. An empty list is the same
     * answer v1 gave, and the client shows no warning rather than an error.
     *
     * @param  list<string> $medicineIds
     * @return array<string, array<string, mixed>>
     */
    private function allergyWarnings(HospitalContext $context, string $patientId, array $medicineIds): array
    {
        if ($this->clinical === null) {
            return [];
        }

        try {
            return $this->clinical->allergyWarningsFor($context, $patientId, $medicineIds);
        } catch (\Throwable) {
            return [];
        }
    }
}
