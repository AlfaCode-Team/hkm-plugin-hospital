# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project
follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.2.0] - 2026-12-22

### Changed

- **A part payment now releases treatment and medicine, and what is being paid
  for decides rather than how much.** A 619,500 bill with 350,000 handed over
  was refused, and the answer from the hospital was that the rule is wrong and
  not the number: *"The consultation fee (paid before the doctor) and lab tests
  (paid before the laboratory is notified) must still be paid in full. Treatment
  and medicine should accept part payment. The balance should be recorded
  against the patient as a debt, to collect later."*

  The split is not about the amounts. A consultation and a lab test are bought
  *before* they are delivered — the doctor's time and the reagent are spent the
  moment the work starts, and a hospital that releases them on a part payment
  has given away the thing it was holding. Treatment and medicine go to a
  patient who is in front of you and whose balance can be collected; refusing
  them over it means sending a diagnosed patient home untreated.

  So `BillItemType::mustBePaidInFull()` carries which charges are gated
  (`Service`, covering the consultation, registration and admission fees, and
  `LabTest`), every bill read carries the gated total as a `pay_first` column,
  and `ReleaseGate::decide()` releases once that is covered and any money at all
  has been taken. The shortfall a refusal reports is the gated amount — what the
  cashier has to collect to get the work moving — rather than the whole balance,
  which read as money the patient did not owe yet.

  **This changes what an existing hospital sees without anyone touching a
  setting.** `billing.deposit_release_percent` survives as a *floor* a hospital
  may raise above the gated amount, not as the decision; at the default of 100
  it used to mean nothing released until the balance was zero, and that is the
  behaviour this replaces. 0 still means "treat first, bill afterwards". A bill
  array built without the column — a test fixture, a sync payload, a path that
  predates it — is read as nothing gated, which is the behaviour that came
  before.

  `ReleaseDecision::needsPayment()` is now asked of the shortfall instead of
  comparing `because` to `'owing'`. The old form would have answered "no" for a
  `pay_first` refusal, which means a screen showing no shortfall and a cashier
  with no number to collect.

### Fixed

- **An outpatient visit could be opened with no consultation, and the patient
  reached the doctor without paying.** `service_ids` raises charges;
  `consultation_service_id` says which of them is the fee *at the door*, and only
  the second gates the doctor. A visit saved with that box blank was accepted,
  queued the patient and left nothing to pay, so `Visit::feeOutstanding()` read
  zero and the fee gate had nothing to hold.

  Two fixes, because there were two ways in. A consultation charged as an
  ordinary line is now **adopted** as the gate — it charges nothing extra, and it
  is the reading that matches what reception did: they chose a consultation, just
  not in the box that gates the door. Every caller in this repository's own suite
  charged them that way, which is how this went unnoticed; the money was right and
  only the gate was missing. And an outpatient saved with the key present and
  empty is refused, which is a person standing at the form having been shown the
  box. A caller that never sends the key is not using that form — admissions,
  theatre lists, blood-bank requests — and is left alone, because an inpatient is
  charged an admission fee and a walk-in may go straight to the laboratory.
  `VisitType::needsConsultation()` is true for outpatients only, and states both
  exemptions in its own words. Two consultations on one visit is a refusal rather
  than a guess at which one is the door fee.

- **The radiographer, theatre, midwife and records officer were shown the
  hospital's takings.** Money taken today, the month's performance, sales and
  best-selling medicines — and nothing about their own work: a radiographer
  signed in to the month's profit with no mention of the scans waiting. The
  permission matrix was not wrong about who may open a *report*; it was being
  asked who may see the *takings*, which it does not answer, so `scopeFor('reports')`
  returned the branch for a radiographer exactly as for an owner.

  The business figures are now gated on `Role::isAdministrative()` — the
  hospital's own answer, *"Owner and Administrator: everything"* — and money at
  all on that or the cashier. The seven departments that are to see "only their
  own waiting patients or orders, no money" get a panel of their own, including a
  radiology worklist count that reads what the worklist screen reads. A till
  stays with whoever is holding the drawer: a pharmacy attendant is shown no
  money figures but still has to balance a shift, and `Scope::OwnShift` is what
  keeps that to their own takings.

### Added

- **The CSV import carries `result_fields`, so an imported lab test can say what
  it reports.** An imported test was given a generic default set, which made it
  reportable but not correct: a sickling test reports "Sickling", and nobody
  imports two hundred tests in order to open two hundred forms and say so. One
  cell, fields separated by `|` and parts within a field by `:`, every part after
  the name optional:

  ```
  Sickling:boolean | Haemoglobin:numeric:g/dL:12:16 | Comment:text
  ```

  Those separators and not a comma because a spreadsheet writes a cell containing
  one as a quoted cell and operators lose the quotes editing it by hand, and not
  a semicolon because some locales delimit the file itself with it. A spec this
  cannot read is **refused with its line number** rather than skipped, since a
  laboratory handed half of what the file said reports half of what the doctor
  ordered. Fields are written on the insert branch only, so re-running a file
  does not resurrect fields an administrator has since replaced; a file that says
  nothing still gets the default set.

- **`BillItemType::mustBePaidInFull()` and `::paidInFullValues()`** — the one
  statement of which charges are gated, as a predicate and as the strings a query
  binds. `BillingRepository::payInFullSelect()` puts the total on the bill row
  with a correlated subquery, so the rule travels with the thing it is about:
  `ReleaseGate::decide()` is asked in six places across three services, and
  passing it in would be six call sites to change and six chances for the next
  one to forget. Voided items are excluded, because voiding unwinds the charge.

## [2.1.0] - 2026-12-22

### Fixed

- **A lab test could be saved with no result fields at all, and then nothing
  could be reported against it.** The result-fields form is not prefilled and
  empty rows are dropped from the payload, so opening that screen for an
  existing test and pressing Save sent an empty field set. `CatalogService::update()`
  obeyed it: every field was voided and none inserted. "Enter results" then
  offered an empty "Result field" list and the doctor's order could not be
  completed. Nothing in the audit log said it had happened.

  `update()` now refuses an empty set with a message the operator can act on.
  `create()` already guards the same state with `defaultResultFields()`; a
  silent default here would be worse than a refusal, because the fields it
  invented would not be the ones the test reports.

- **Closing a branch as a branch administrator said it had worked and had
  not.** `updateBranch()` dropped `is_active` for anyone without global admin
  scope and still answered "Branch updated." It now refuses, as
  `issueBranchSyncKey()` already did in the same situation. The Status control
  is still drawn for a branch administrator — that is a separate gap in how
  the console decides what to draw — but the answer is now honest.

### Added

- **`CatalogServiceContract::fieldLoss()` and `::restoreFields()`** — finding
  and repairing tests damaged before the guard existed. `voidWhere()` only ever
  writes bookkeeping columns, so every definition survives in the rows.
  `fieldLoss()` reports each affected test, whether it is recoverable and how
  many orders are waiting on it that cannot be reported; `restoreFields()`
  re-applies the last voided generation through `update()`, so the repair takes
  a real revision, is audited, and branch nodes pull it. Only the most recent
  void batch comes back, so fields that were legitimately replaced stay gone.
  `hospital:lab:fields` in the platform plugin drives both.

- **A catalogue edit writes a `catalog.updated` audit line.** Only `create()`
  audited before, which is why the field wipe left no trace anywhere but
  `voided_at` on the rows. The line records the shape of the change — the
  columns touched and a field count — never the definitions themselves; the
  rows are the record of what they became.

- **`Domain\Services\BranchDetails`** — the one definition of a valid branch
  row (code pattern, name and address lengths, how a blank phone is stored),
  shared with the control plane so both paths that create a branch validate
  identically.

## [2.0.0] - 2026-12-22

### Removed

- **BREAKING. `POST /api/hms/admin/branches` is gone**, with
  `AdminController::createBranch()` behind it. This is the first route this
  plugin has ever taken away, and the major is for that alone: no known
  consumer called it — the branch nodes never did, and the hospital console's
  own form moved in the same change — but a published endpoint disappearing
  is something an upgrader should read about rather than discover. The route
  manifest goes from 441 declarations to 440, and
  `SchemaAndWiringTest` records why.

  Creating a branch is a control-plane act now, done by a platform
  administrator through HospitalPlatform's `HospitalBranchesContract::add()`
  (v1.3.0) and recorded in `platform_audit`. A branch is a second till, a
  machine somebody installs and supports, and a unit this product bills for,
  so an Owner adding one was an Owner deciding what the cloud must carry.

  It is also the only way the refusal could ever have held. The console gates
  actions on a route's `hms.can:` filter alone, which cannot express "the
  owner, and nobody else in this hospital", so the `Scope::Global` check
  inside `AdminService::createBranch()` could only fire after the button had
  already been drawn for a branch administrator.

  **`AdminServiceContract::createBranch()` stays.** It is still this module's
  own definition of what a branch row is, and the test suite builds second
  branches with it. It keeps its `Scope::Global` check: if it is ever put
  back on a route, it must not come back weaker than it went away.

### Fixed

- **The Lab orders badge counted visits, so it disagreed with the screen it
  sat on.** `queueCounts()` answers per visit status, which is the right
  answer for every queue that is a queue of patients. The lab is not one of
  them: a visit sent to the lab carries however many tests the doctor
  ordered, so "1 waiting" beside a screen listing 3 tests was two numbers
  each right about a different question, and an attendant reading the badge
  went looking for work that was not there.

  `queues.lab_open` now counts the ORDERS, through
  `OrderRepository::labOpenCount()`. It is a `COUNT(*)`, not
  `count(labQueue(...))`: that method caps at 100 rows and joins the patient,
  the visit and the bill to build each one, so counting through it would cost
  four joins a page load and silently stop at 100 — a hospital with 140
  samples waiting would show a badge of 100 and nobody would know which was
  true. It is narrowed exactly as `labQueue()` is: same `liveIn()`, same
  statuses.

  `OrderRepository::LAB_OPEN_STATUSES` (`ordered`, `collected`) is now the
  one declaration of "a lab order still to be worked on", named in one place
  because the badge and `LabService::queue()`'s default used to carry their
  own copies and drifted apart. `done` is deliberately absent: a reported
  test is finished, and a badge is a to-do list.

  The `orders` dependency on `AuthService` is nullable for the same reason
  `approvals` is — this service authenticates every request in the hospital,
  and a badge is not worth failing a sign-in over. Missing, the count is
  absent and the menu row carries no number.

- **An unknown `status` filter on the lab queue now fails the screen instead
  of emptying it.** The explicit branch passes through `Input::oneOf()`,
  which refuses a value outside `ordered`, `collected`, `done` rather than
  ignoring it.

## [1.9.0] - 2026-12-20

Everything here answers the change requests written up after the 20 December
test run, in which a malaria patient was taken through the whole flow by a staff
member holding four roles at once.

### Added

- **A part-paid bill can release the work.** "Let a patient pay part of a bill
  now and the rest later. The bill stays open with the balance owing and who
  owes it. The lab, pharmacy or nurse should be released once a set deposit is
  paid, or when an administrator approves it. Today they are released only when
  the whole bill reaches zero."

  Part payment itself already worked — `pay()` takes any amount up to the
  balance and `recalculate()` derives the totals from the payment rows. What did
  not work is what a part payment was FOR: two places asked "is the balance
  zero" and refused everything until it was, so a patient who paid 30,000 of a
  50,000 bill had paid for nothing. No slide was run and no medicine was handed
  over.

  `Domain\Services\ReleaseGate` is now the one rule, and the four places that
  used to ask it in their own words all ask it the same way:
  `PharmacyService::dispense()`, `LabService::isPaid()` and both queues'
  one-word `feeState`. Three grounds, in order: the balance is zero; an
  administrator released it; the deposit has been reached.

  - **`billing.deposit_release_percent`** (env `HMS_DEPOSIT_RELEASE_PERCENT`),
    **default 100**. At 100 the required deposit IS the total, so the rule can
    only release on a zero balance — which is exactly what this system did
    before. A hospital that never touches the setting sees no change, and that
    is the only safe default for a rule that decides whether a patient is
    treated. 0 is a real policy (treat first, bill after), not an unset value.
  - **`POST /bills/{id}/release`** — one bill, by name, for a reason, gated on
    `admin` and NOT on `billing`. A cashier holds `A` on billing, and a release
    the person at the window can grant herself is the deposit policy with an
    opt-out rather than an administrator approving anything. It moves no money:
    the total, the payments and the balance are untouched and the patient still
    owes what they owed. Migration `2026_12_20_000001_add_bill_release`
    (additive) carries `released_at`, `released_by` and `release_reason`.
  - The clearance hand-off now fires when the work is RELEASED rather than only
    when the bill is settled, so a payment that crosses the deposit tells the
    lab, the pharmacy and the ward — and says how much is still owing. Before
    this, crossing a deposit released the work and told nobody.
  - A refusal now carries the SHORTFALL — what must still be paid to release —
    and not the balance. On a 50,000 bill with a 50% deposit and 10,000 paid
    those are 15,000 and 40,000, and the cashier needs the first. The pharmacy's
    sentence changed with it: "not been paid for" became "not released yet",
    because at a deposit policy those stop being the same thing.

- **`appearance.theme`** (env `HMS_THEME`), default `slate`. "Solid-colour
  sidebar with muted professional themes (deep red/maroon, blue, green)."

  Stored as a setting rather than compiled into the console because the three
  colours were offered as a CHOICE, and because the setting is branch-scoped
  for free — a group running two brands on one deployment gives each its own.

  The value is a NAME from a closed set (`HospitalSettings::THEMES`), never a
  colour. A stored `#7f1d1d` would be the console trusting an administrator to
  pick a foreground readable on it, and the first unreadable sidebar would be
  unreachable through the very menu it had just hidden. Anything else reads
  back as `slate`, which is the fallback and also the first member.

- **`listBills()` takes `q`.** It took a `patient_id` and a `visit_id` and
  nothing else — both uuids — so the only way to find a bill was to already be
  holding the id of a record it hangs off. A cashier at the window has a
  printed bill with a number on it, or a name said out loud, and neither
  searched anything.

  `q` matches the bill number, the patient's name AS THE BILL SNAPSHOTTED IT,
  and the visit number. The snapshot is the right column rather than a
  shortcut around a join: a bill should still be findable under the name it
  was raised in after the patient record is corrected.

  One placeholder per column, not one name used three times. SQLite accepts
  the latter; MySQL and PostgreSQL, prepared natively — which is the default —
  throw `SQLSTATE[HY093]: Invalid parameter number`.
  `PatientRepository::search()` carries the same trap's post-mortem: it
  shipped broken on every MySQL deployment and the SQLite suites passed
  throughout.

  The COUNT joins the visits table now too, because `q` can match
  `v.visit_no` and a count whose FROM is narrower than the page's reports a
  total the rows disagree with — the pager then offers a page that is empty.

- **`hospital.short_name`**, what the hospital calls itself in two or three
  words. The full name belongs on a receipt and an invoice, where it is a
  legal identity; at the top of a 240px sidebar "Red Sea Specialized Medical
  Service" wraps to three lines or is cut mid-word, which is why a console
  showed the generic word "Hospital" there and every deployment looked like
  the same one. `settings.hospital.short` carries it, falling back to the
  full name rather than to a guess — a short form cut at the second space
  gives "Red Sea" here and "Mulago National" somewhere else, and a name a
  hospital did not choose is worse than a long one it did. Env fallback
  `HMS_HOSPITAL_SHORT_NAME`.

- **The patients list names the doctor.** "Add a Doctor column showing the
  assigned doctor, so any role viewing patients knows who will work on each
  one." `hms_patients` has no doctor on it and should not grow one: a patient
  is not assigned to anybody, a VISIT is. So `search()` carries the doctor off
  the patient's latest visit THAT NAMED ONE — a fresh walk-in with no doctor
  yet does not blank out the consultant who saw them last week, which is the
  qualifier a plain "latest visit" would have got wrong.

  A correlated subquery rather than a join, so one patient stays one row and
  the COUNT still agrees with the page. `$dialect->page(1)` rather than
  `LIMIT 1`, because SQL Server has neither. `is_voided` is bound rather than
  written as a literal, and the binding is added AFTER the COUNT runs — a
  native prepare rejects a placeholder its own SQL does not name.

- **`unreadNotificationCount()`** — how many alerts are waiting, as a number.
  "Show an unread count beside Alerts, updating in real time and clearing once
  read." A console could already ask for the unread NOTICES; counting what came
  back reports fifty for a desk with more than fifty waiting, and reports it as
  though it were the answer. It also read every column of every row to arrive
  at one integer, on every page render of every open tab. Same WHERE, same
  audience rule, `COUNT(*)`.

### Changed

- **The front desk registers and corrects; the records office undoes.** "Check
  every role against the role table so no role can see or do more than its level
  allows (Add means create but not undo)."

  `cashier` was `A` on `patients`, and `A` is everything: the desk could MERGE
  two records — deciding which file survives — and mark somebody private,
  taking their record out of every colleague's search. Neither is desk work.
  The row now reads `C`, and the four writes it gated were read back against
  what the letters mean:

  | | before | now |
  |---|---|---|
  | register a patient | `all` | **`create`** |
  | correct a record | `all` | **`create`** |
  | merge two records | `all` | `all` |
  | mark a record private | `all` | `all` |
  | take an allergy off a record | `all` | `all` |

  Nothing the desk does all day moved, and no role gained anything. `records`,
  `owner` and `admin` keep `A`, so the undo half has not gone anywhere.
  `MaternityService` lends the newborn's registration `create` rather than
  `all`, which is all it ever needed.

  The level is written in THREE places that are not the same place — the route
  filter in `module.json`, `assertCan()` in the service, and the console's own
  form declaration, which is the only thing that decides whether a button is
  drawn. All three moved together; a check that they agree now runs in the
  project's `dev/console-audit.php`.

  The complaint this answers was "a nurse appeared able to delete patient
  records". She could not: every clinical role is `V` on `patients` and the
  module has no delete route for a patient at all. What she SAW was a row button
  the console drew on a screen that declared no actions of its own — six of them,
  fixed in the project's declaration tables.

### Tests

- **`ServiceGateCoverageTest`** — the audit above, mechanised. It reads every
  service in the module, finds the public methods that write to the database,
  and insists each one asked `assertCan()` first. Ten writers deliberately do
  not, and each is listed with the control it uses instead: three run before
  anybody has a role at all, one is stricter than any letter (`createBranch` is
  owner-only by scope), four act on your own row found by your own user id, one
  is a provider callback, and one is internal to an act that is gated itself.
  The list is checked in both directions, so an entry that stops matching a real
  ungated writer fails too.

  Measured on this module: 420 permission assertions, and the route filter
  agrees with the service gate on every route where both can be resolved.

- Five cases in `PrivacyAndMergeTest` draw the new line on `patients`: the desk
  registers and corrects, the desk may not merge **even holding an approval**
  (the approval answers whether the merge may happen, the matrix answers whether
  this person may be the one to do it), may not decide privacy, may not take an
  allergy off a record — and the records office still can.

## [1.8.0] - 2026-12-20

The same fault the 1.7.0 release fixed in the laboratory, found again at the
pharmacy counter: a form asking for an id that no screen had ever shown.

### Added

- **`GET /prescriptions/{id}` — one prescription and its lines.** Dispensing
  takes `items[]{item_id, quantity}`, where `item_id` is the id of a row on
  `hms_prescription_items`. Nothing published those rows: `queue()` lists
  prescriptions, not their lines, and the only call that returned the lines was
  `dispense()` itself — *after* the medicine had been handed over. So an
  attendant dispensing three of four lines was asked to type ids they could not
  have seen, and a console had nothing to build a picker from.

  The response is the shape `dispense()` already returns — `prescription` and
  `items` — plus `paid` and `balance`. It is `pos`/view, not `all`: reading
  what is on a prescription is not permission to hand it over, and `dispense`
  still needs `all` and still re-checks the bill. It answers for an UNPAID
  prescription, with the amount outstanding, because finding out that it is
  unpaid is one of the things the attendant came to do. Branch-filtered like
  the queue, so a prescription raised elsewhere is "not found" rather than a
  row from another branch.

### Fixed

- **A medicine with no strength recorded had a hole in its name.** The label
  snapshotted onto a prescription line and onto a counter-sale line was built,
  in both services, as `trim(sprintf('%s %s %s', $name, $strength, $form))` —
  and `trim` strips the ends, not the middle. A medicine with no strength, which
  is most of them in a catalogue filled in a hurry, came out as `Coartem  tablet`
  with two spaces: on the prescription, on the dispensing screen, and printed on
  the receipt. Both copies now call one `MedicineLabel::of()`, which joins only
  the parts that are there. Stored labels are snapshots and are not rewritten;
  this is what gets written from now on.

## [1.7.0] - 2026-12-18

A hospital added a lab test called "Typhoid", ordered it, took the money and
collected the sample — and the laboratory could not save the result:

> The test 'Typhoid' has no result fields configured. An administrator must
> add them before results can be entered.

Three faults stacked up behind that one sentence, and the patient had already
paid before any of them showed.

### Fixed

- **A lab test is reportable the moment it exists.** `create()` and `update()`
  have always accepted a `fields` list, but no screen ever drew it and
  `import()` never carried it at all — so by every route a hospital actually
  uses, a lab test arrived with NO result fields, and `enterResults()` refuses
  a test that has none. Reaching the laboratory and finding the test cannot be
  reported was therefore the normal outcome, not an edge case, and the only way
  out was a direct API call. A test created without fields now receives one
  free-text field called `Result`, and a CSV import gives each test it INSERTS
  the same. Free text deliberately: a placeholder unit or normal range would be
  a clinical claim nobody made, and a wrong range flags a healthy result as
  abnormal on a printed sheet. Only on insert, so a re-import of the same file
  — which hospitals do, after fixing three rows — never resurrects a field an
  administrator has since replaced.

- **A result field can be named in words.** `enterResults()` matched a field by
  its UUID and nothing else, and the console's help text sent the technician to
  the RESULT SHEET to read those ids — but `resultSheet()` refuses until results
  exist, so the id was unknowable at the only moment it was needed. The
  reporter typed `RS002`; field ids are UUIDs and never looked like that. A
  line is now matched three ways: by id, by the field's name (case and
  surrounding spaces ignored), or — when the test reports exactly one thing,
  which is every test that took the default — by leaving the reference empty.

- **A refusal that answers its own question.** A line naming no field of the
  test now comes back as "Line 2 does not name a field of this test. This test
  reports: Haemoglobin, White cell count." A blank reference is still refused
  when the test reports more than one thing, because guessing there would file
  a haemoglobin under a white cell count.

### Tests

- `tests/Integration/LabResultFieldsTest.php` — seven tests covering the
  default field on create and on import, that the default never displaces
  fields an administrator gave, that a re-import does not resurrect it, and
  result entry by name, by an empty reference, and the two refusals.

## [1.6.1] - 2026-12-18

Found by driving the medication workflow through the console, which 1.6.0
shipped without anyone having run it end to end.

### Added

- **`prescription.written` and `consultation.saved`.** Writing a prescription
  and saving a consultation were the last two clinical acts that posted a
  notification with `tell()` and recorded no audit line of their own, so they
  reached `AuditFallback` like the three 1.6.0 named. They now sit beside
  `lab.ordered` and `procedure.ordered`, which is where a reader looking for
  "what did this doctor commit the patient to" expects them.

### Corrected

- **1.6.0's notes overstated the audit finding, and this corrects the record.**
  They described reaching `AuditFallback` as a defect that left the trail
  saying nothing. It does not. `AuditFallback` is a deliberate safety net: it
  guarantees no write goes unlogged, and the line it writes carries the branch,
  the user, the IP, the route and the `UnitOfWork` prose for what the request
  was attempting. **193 write methods across the module rely on it**, so it is
  the normal path, not an oversight in five places.

  What was actually missing from those five was a *specific, queryable action
  name* — `lab.ordered` rather than `hms.visits.lab_orders.unnamed`. That is
  worth having for the acts an audit is asked about later, and worth nothing
  for the other 193. No audit data was ever lost.

## [1.6.0] - 2026-12-18

The nine amendments filed as "FINAL HMS AMENDMENTS AND OUTSTANDING ISSUES",
and four defects found while verifying them in a browser.

### Added

- **A patient is assigned to ONE doctor, and only that doctor is told.**
  `visit.assigned` is addressed with `audience_user_id` and no
  `audience_role`, because `AuditRepository::unreadFor()` matches
  `audience_user_id = :me OR audience_role IN (...)` — setting both tells
  everybody. The doctor's queues and inbox are scoped to their own patients;
  `HMS_DOCTOR_SCOPED_QUEUE` (default on) turns the scoping off for a hospital
  with one consulting room, where every visit is that doctor's anyway.
- **The laboratory request walks doctor → cashier → laboratory.** Ordering a
  test charges the visit immediately and tells the cashier there is money to
  take (`lab.awaiting_payment`); settling the bill tells the laboratory the
  work may start (`lab.cleared_for_collection`). The lab's own queue carries a
  **fee state** column, so a test whose bill is not settled is visible as
  unpaid rather than absent.
- **Ordering a procedure, and the procedures queue.** Charged when ordered,
  not when performed: a dressing ordered and then refused is a conversation at
  the counter, not a charge that silently never appeared. `procedure.ordered`
  → cashier, and on payment `procedure.cleared_to_perform` → nurse.
- **Prescribing, billing and clearing medication** follow the same three
  steps, so the pharmacy is told once the money is in rather than once the
  prescription is written.
- **A two-week consultation grace period.** A patient who paid a consultation
  within `HMS_CONSULTATION_GRACE_DAYS` (default 14) opens a new visit with no
  consultation fee and no bill line at all. The waiver is recorded on the
  visit that received it, naming the visit that earned it — without that pair,
  "why is this consultation on no bill" has no answer anywhere.
- **Extending a shift past its close.** A manager may push a till's deadline
  (`POST /shifts/extend`, `admin/all`); `mustCloseBy()` honours an extension
  only when it is later than the window's own end, so an extension can never
  shorten a shift. `GET /shifts/open-tills` lists what is still open.
- **A reprint is logged** (`POST /print-log`), with the copy number and
  whether it is a duplicate, so "who ran off a second receipt" has an answer.

### Fixed

- **Ordering a lab test, ordering a procedure and moving a visit by hand
  recorded no audit line of their own.** All three posted a notification with
  `AuditTrail::tell()` — which writes to `hms_notifications`, not to the audit
  trail — and so reached `AuditFallback`, which filed them as
  `hms.visits.lab_orders.unnamed`, `hms.visits.procedures.unnamed` and
  `hms.visits.move.unnamed` with "No service recorded an audit line for this
  request." This was not theoretical: every order placed through the console
  landed that way, and `procedure.performed` already named itself, so the
  record showed a procedure done and never showed who asked for it. They now
  record `lab.ordered`, `procedure.ordered` and `visit.moved`. A manual move
  matters most of the three — `hms_visit_status_log` says a visit moved, but
  not that a person moved it outside the normal path.
- **`recordPrint()` fell through to the same fallback**, filing
  `hms.print.log.unnamed`. A reprint is exactly the event an audit is asked
  about later, so it names itself.
- **The doctor's pickers read the catalogue tables, and the catalogue could
  only be filled from a CSV.** `GET /visits/lab-tests`, `/visits/procedures`
  and `/visits/services` publish what is orderable, so a picker shows the
  price list rather than nothing.

### Changed

- `HMS_CONSULTATION_GRACE_DAYS` (int, default 14) and
  `HMS_DOCTOR_SCOPED_QUEUE` (bool, default true) are declared in `config[]`.
- The night shift keeps the date it started on, so a till opened at 20:00 and
  closed at 02:00 belongs to one business day and one count.
- `shift.night_start` ships as **20:00**. A hospital whose night shift begins
  at 18:00 sets it per hospital, in the console's settings or through
  `HMS_SHIFT_NIGHT_START`.

## [1.1.0] - 2026-12-10

### Fixed

- **A sync push could advance its cursor past work it had not sent.**
  `changesSince()` walked the tables in catalogue order, taking rows until a
  row budget ran out, and reported the highest revision it had taken as the new
  cursor. Fill the budget on an early table — `hms_medicines` on a hospital with
  a few hundred of them, or `hms_price_history`, which only grows — and the walk
  stopped before it reached `hms_bills`, yet the cursor had moved past those
  bills' revisions. They were then never sent, silently and permanently. A page
  is now chosen as a set of WHOLE revisions, across every table at once, so the
  cursor can only pass work that has actually crossed. `hasMore` is reported by
  the page builder rather than guessed from the row count.
- **Every write in the module ran outside its own transaction.** `DatabasePort`
  is published with `bind()`, not `singleton()`, so each of the fourteen
  repositories resolved its own adapter with its own connection, and
  `UnitOfWork` began its transaction on yet another. A transaction belongs to a
  connection, so the writes were simply not in it: a failure half way through
  left the first half committed, and the revision lock that serialises a
  branch's writers was taken on a connection holding no transaction and
  therefore serialised nothing — two tills could have been handed the same
  receipt number. The module now resolves the port once per request
  (`Infrastructure\Persistence\Connection`) and hands that one connection to
  every repository and to its own transaction manager.
- **A payment's balance was checked before any lock was held**, so two tills
  settling one bill at the same moment could both pass the check. The second
  payment landed on an already-clear bill, where `recalculate()` clamps the
  balance at zero — leaving the bill looking settled and the day's takings
  carrying money the drawer did not have. The balance is now re-read inside the
  transaction.

- **The audit log never left the branch.** All 33 audit calls run after their
  operation's transaction has committed, where no `WriteStamp` exists, so every
  line took the revision parameter's default of zero. `hms_audit_log` is in the
  sync catalogue because 3.4's log is for the owner, and a pull is `rev >
  cursor` — which is never true of zero. The owner's cloud held no audit trail
  at all, and nothing reported a problem because `record()` swallows its
  failures by design. `Application\Support\AuditTrail` now gives each line its
  own short transaction and a properly locked revision.
- **`applyIncoming()` could not apply an audit line at all.** It began with
  `SELECT id, updated_at, rev`, and `hms_audit_log` has no `updated_at` — it is
  append-only. The path had never run, because no audit row had ever reached a
  push.
- **A temporary password was never enforced.** `createUser` and an
  administrator's password reset both set `must_change_password`, the column was
  selected on every session lookup, and nothing ever read it. A user handed a
  password an administrator typed — and may have written on a note — could work
  indefinitely without replacing it. `AuthenticateStage` now refuses every route
  but `auth/password`, `auth/me` and `auth/logout` with
  `hms.password_change_required`, and sign-in reports the flag so a client can
  prompt. The flag is re-read per request, so a reset reaches a user already
  working.
- **One sync key let any branch act as any other.** `SyncKeyStage` checked a
  deployment-wide `HMS_SYNC_KEY` and then took the branch from the
  `X-Branch-Code` header, so every holder of that key — every branch server,
  plus whoever had read one of their `.env` files — could push rows claiming to
  be another branch, writing one branch's takings into its neighbour's books
  with nothing in the data to say so. SYNC-10 says each branch authenticates
  with *its own* key: the branch is now derived from a per-branch digest
  (`hms_branches.sync_key_hash`), the header is not consulted, and the shared
  key is accepted only while no branch holds one and a single branch exists.
  Keys are issued by an owner from `POST /admin/branches/{id}/sync-key` and
  shown once.
- **`HospitalContext::withShift()` passed its nine arguments positionally**, so
  a tenth constructor argument would have been silently given its default —
  which would have cleared `mustChangePassword` the moment a cashier opened a
  till. Now named.

### Changed

- **Signing out ends the presenting session, not every session the user holds.**
  The old behaviour was justified by the context not carrying the token, which
  was a limitation rather than a reason: one account signed in at reception and
  at a till is ordinary in a small hospital, and ending a shift at one logged
  the other out mid-sale. A password change and an administrator's deactivation
  still end every session, because there the credential is in question rather
  than the sitting.

- The sync cursor index on every synchronised table is now `(branch_id, rev)`
  rather than `(rev)`. On a branch server the two are the same shape; on the
  cloud, which holds every branch and where each branch counts its revisions
  from one, the old index meant walking every other branch's revisions to serve
  one branch a page.
- `hms.auth` is declared once on a route group instead of being repeated on 86
  of the 89 routes. Which routes are reachable without a session — sign-in and
  the two branch-key sync endpoints — is now readable at a glance rather than
  inferred by scanning the list.
- The sliding idle window is written at most once a minute per session rather
  than on every authenticated request. The desktop client makes several requests
  per screen, so every read in the hospital was becoming a write; the window can
  now trail reality by at most that minute, and no session ends earlier than
  before.
- Settings are read once per request and memoized on the repository. The
  intention was documented but not implemented: a POS sale reaches four services
  and each one read the table again.

### Testing

- The test harness now binds `DatabasePort` **transiently**, as the Database
  plugin does. Binding one shared instance made every write look atomic whether
  the module shared a connection or not, which is exactly why the defect above
  survived 223 passing tests.
- `TransactionWiringTest` wires a container the way a live request wires one and
  fails if the shared connection is ever undone.
- `SyncPagingTest` pages a backlog at four page sizes, down to one revision at a
  time, and asserts the result is identical to a single large page.
- `AuditAndPasswordPolicyTest` fails if an audit line is ever written without a
  revision again, and if a temporary password stops being enforced.
- `SyncKeyTest` presents one branch's key while claiming to be another over
  real HTTP, and asserts only the key's own branch comes back.
- `test_every_route_handler_exists` now descends into `groups[]` and asserts the
  route count. Moving the authenticated routes into a group had taken it from
  checking 89 handlers to checking 3 — still green, and no longer testing
  anything.

## [1.0.0] - 2026-11-18

First release: the complete server side of the Red Sea Specialized Medical
Service Software Requirements Specification, version 1.

### Added

**Patients and visits (SRS 4, 5.1)**
- Registration with per-branch patient numbers, partial search by name, phone
  or number, and a duplicate warning that warns rather than refuses.
- Visits of type walk-in, outpatient and inpatient, with the ten statuses of
  4.2 as the queues themselves, every change logged with who made it and when.
- A receptionist may send a patient to any queue; a finished visit cannot be
  reopened by anybody.

**Clinical (5.2 to 5.5)**
- Triage vitals with automatic BMI and abnormal-value flagging against
  admin-editable thresholds.
- Consultations recording complaints, examination, diagnosis and notes, and
  which doctor attended.
- Laboratory: ordered-test queue, sample collection, per-test result fields,
  out-of-range flagging, and a printable result sheet with an optional hold
  until the bill is settled. A corrected result supersedes rather than
  overwrites.
- Nursing procedures, ordered by a doctor or added directly, charged when
  ordered and marked done with who performed them.

**Catalogues and stock (5.6, 5.7)**
- Medicines, lab tests, procedures and service fees, with deactivation instead
  of deletion and a complete price history from each item's first day.
- CSV import that reports every rejected row with its line number and imports
  the rest.
- Stock as a movement log with no editable quantity anywhere; receipts,
  signed adjustments with a mandatory reason, on-hand, stock value at cost and
  a low-stock list.

**Money (5.8 to 5.10)**
- One bill per visit collecting fees, tests, procedures and medicine, with all
  totals recomputed as a sum over live rows and never incremented.
- Cash payments with change, numbered receipts, invoices, partial payments
  becoming debts, and a debtors list with ageing.
- Pharmacy POS: over-the-counter sales with no patient record, prescription
  dispensing per item, held carts re-priced on resume, and voids that restore
  the stock.
- Shifts with opening float, expected against counted cash, and a signed
  difference; expenditures, with only drawer-paid ones reducing expected cash.

**Reporting and administration (5.11, 5.12, 8.2, 8.3)**
- The ten reports of 8.2 and the six dashboards of 8.3, with the "own shift"
  cells of the permissions matrix enforced in the query.
- Users, roles, settings, branches and an append-only audit log.
- In-app notices for lab results, low stock and a shift closed with a cash
  difference. No SMS, no email, no running cost.

**Printing (8.1)**
- Receipts, invoices, lab result sheets, prescription slips and shift closing
  summaries rendered server-side as structured lines, 48-column text and
  base64 ESC/POS bytes at once. Reprints are marked DUPLICATE.

**Security (2.2, 3.4)**
- Username and password authentication against the hospital's own user table,
  with hashed sessions, a sliding idle timeout, and a lockout that survives a
  server restart.
- The SRS 3.2 permissions matrix transcribed once and enforced twice: as a
  declarative route filter and in every service method.

**Synchronisation (7)**
- Two-way branch-to-cloud sync, idempotent by construction, incremental by
  revision cursor, resumable after a dropped connection, with transactional
  data flowing only up and shared setup data flowing both ways.
- Failures recorded in words an administrator can act on; a natural-key
  collision between two offline nodes is named rather than swallowed.

**Schema**
- 31 tables, all with UUID primary keys, branch id, the SRS 6.1 audit columns
  and a sync revision. Money is a whole-shilling integer everywhere.

### Notes for the deploying team

- **Backup and restore are not in this plugin.** 2.3 and FR-11.4 are deployment
  concerns: a scheduled dump on the branch server, thirty days of retention and
  a one-click restore in the operator's tooling.
- `http.client` is not a requirement of the module or of any route. Declaring
  it on a route would fail the boot on deployments without the HttpClient
  plugin, because the kernel validates route-level `requires[]` at boot.
  `SyncService` takes a nullable port instead.
- `HMS_BRANCH_CODE` prefixes every printed number and must be set before the
  first receipt is issued. It cannot be changed afterwards without splitting
  the hospital's paperwork into two unrelated series.
- Tested on SQLite. **Run the suite against MySQL or PostgreSQL before
  deploying** — see the README.
