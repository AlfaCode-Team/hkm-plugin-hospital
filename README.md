# hkm-plugin-hospital

**Red Sea Specialized Medical Service — Hospital Management System, v1.**

An HKM Kernel plugin providing `hospital.operations`: the complete server side
of the Software Requirements Specification dated 17 November 2026 — patients and
visits, triage vitals, consultations, laboratory, nursing procedures, the four
catalogues, medicine stock, the pharmacy POS, billing with cash receipts and
debts, shifts and cash reconciliation, expenditures, ten reports and six
dashboards, the audit log, in-app notices, ESC/POS printing, and two-way
branch-to-cloud synchronisation.

- **33 tables**, **90 routes**, **12 published contracts**
- **241 tests**, 1,370 assertions
- PHP 8.4+, kernel ^1.22.0, MySQL / PostgreSQL / SQLite / SQL Server

---

## The one thing to understand first

**The hospital works with no internet, and the cloud is never on the path of a
clinical or cash operation.** (SRS 1, SYNC-1.)

Every design decision below follows from that. Primary keys are client-minted
UUIDs because an offline branch cannot ask anyone for the next number (6.1).
Printed numbers carry a branch prefix because two offline branches must never
issue the same receipt number (6.3). Stock is a movement log rather than a
quantity because two branches' days have to add up rather than overwrite each
other (SYNC-8). Records are voided rather than deleted because a deletion
cannot travel (6.1).

---

## Installing

```bash
hkm plugins install hospital
hkm cli migrate                 # 31 tables into the branch database
```

Add it to the project's modules, and give the branch its identity:

```dotenv
HMS_BRANCH_CODE=RS             # prefixes every printed number — set once, never change
HMS_TIMEZONE=Africa/Kampala
HMS_HOSPITAL_NAME="Red Sea Specialized Medical Service"
```

The system **ships empty** (5.6). Create the branch and the first administrator,
then let them enter the catalogues through the screens or import them as CSV.

---

## The twelve contracts

Consumers reach this module through `API/Contracts/` and nothing else; the
repositories are internal and the container refuses them from any other scope.

| Contract | SRS | What it owns |
|---|---|---|
| `AuthServiceContract` | 2.2, 3.4 | sign-in, sessions, the lockout |
| `PatientServiceContract` | 5.1 | registration, search, duplicate warning, history |
| `VisitServiceContract` | 4, 5.2, 5.3, 5.5 | visits, queues, vitals, consultations, orders |
| `LabServiceContract` | 5.4 | lab queue, collection, results, release |
| `CatalogServiceContract` | 5.6 | medicines, tests, procedures, fees, CSV import, price history |
| `StockServiceContract` | 5.7 | receipts, adjustments, on-hand, low stock |
| `PharmacyServiceContract` | 5.8 | counter sales, dispensing, held carts, voids |
| `BillingServiceContract` | 5.9 | bills, payments, receipts, invoices, debts |
| `ShiftServiceContract` | 3.3, 5.10 | cash sessions, reconciliation, expenditures |
| `ReportServiceContract` | 8.2, 8.3 | ten reports, six dashboards |
| `AdminServiceContract` | 5.11, 5.12 | users, roles, settings, branches, audit, notices |
| `SyncServiceContract` | 7 | pull, push, status |

Every service method takes a `HospitalContext` — who is acting, at which
branch, on which shift. SRS 3: *"Every action is tied to a logged-in user and a
shift"*, and this is that tie made impossible to forget.

---

## Permissions

The SRS 3.2 matrix is transcribed once, in
`Domain/Services/PermissionMatrix.php`, and enforced twice:

- **declaratively**, by the `hms.can:<module>,<level>` route filter, which
  refuses before a controller is built or a row is read;
- **in the service**, by `assertCan()`, because a CLI command or a queued job
  reaches the same code and must be checked too.

Two cells of the matrix are written in words rather than a letter, and both are
modelled as a **scope** rather than flattened away:

| Cell | Meaning |
|---|---|
| Reports · Cashier / Pharmacy — *"own shift"* | the query is narrowed to that user and that shift |
| Users, branches, settings · Admin — *"branch only"* | only the owner crosses branches |

A module missing from the matrix denies everybody. A feature whose permissions
were forgotten is unreachable, and somebody reports that on the first day; the
other default ships it to the whole hospital and nobody reports anything.

---

## Route filters this plugin publishes

| Alias | Purpose |
|---|---|
| `hms.auth` | resolve the bearer token into a `HospitalContext` |
| `hms.can:<module>,<level>` | the 3.2 matrix, at the door |
| `hms.sync-key` | SYNC-10's pre-shared branch key, machine to machine |

Authentication is a **route filter**, not a kernel SecurityLayer, and that is
deliberate: the gateway runs before any module loads, and resolving one of this
hospital's own users needs this module's repositories. A filter runs at
`after.load`, which is the first moment they exist.

`hms.auth` is declared **once**, on the route group that holds 87 of the 90
routes. The three routes outside it are the ones that cannot have a session:

```
POST /api/hms/auth/login    signing in
POST /api/hms/sync/pull     [hms.sync-key]  the branch's own key, not a person
POST /api/hms/sync/push     [hms.sync-key]
```

That list is the plugin's whole unauthenticated surface, and
`SchemaAndWiringTest` fails if a fourth route ever joins it.

---

## Authentication

A session is a 256-bit random token the client keeps. The database holds only
its SHA-256 digest and looks the session up **by** that digest, so a copy of the
database is not a set of live logins and there is no secret compared in PHP to
leak by timing. The sliding idle window of 3.4 is written at most once a minute
rather than on every request.

Three rules in it are worth knowing before changing anything:

**A temporary password blocks everything but replacing it.** `createUser` and an
administrator's password reset both set `must_change_password`, and
`AuthenticateStage` then refuses every route except `auth/password`, `auth/me`
and `auth/logout` with `hms.password_change_required`. The flag is re-read on
**every** request, not carried from sign-in, so resetting a password reaches a
user who is already working. Sign-in also reports it, so a client can show its
own dialog instead of meeting a 403 on whatever screen it opened.

**Signing out ends the session in front of you, not every session you hold.**
One account signed in at reception and at a till is ordinary here, and ending
the shift at one must not log the other out mid-sale. Ending them all is right
for the two cases where the *credential* is in question rather than the sitting
— a password change, and an administrator deactivating a user — and both still
do it.

**A branch's sync key identifies the branch.** `X-Branch-Key` is looked up
against a per-branch digest (`hms_branches.sync_key_hash`) and the branch is
derived from it; `X-Branch-Code` is not consulted. One shared key plus a header
naming your own branch satisfies the words of SYNC-10 and none of its meaning:
every holder of that key could push rows claiming to be any other branch, and
nothing in the data would say so. The deployment-wide `HMS_SYNC_KEY` survives
for exactly one shape — no branch holds a key and there is one branch, which is
a fresh install — and is retired the moment either stops being true. Issue keys
from `POST /admin/branches/{id}/sync-key`, owner only, shown once.

---

## The audit log has to leave the branch

`hms_audit_log` is in the sync catalogue because 3.4's log is for the **owner**,
and the owner reads the cloud. A pull is "every row whose `rev` is above the
cursor you hold", and the lowest cursor anybody can hold is zero — so a line
written with `rev = 0` is invisible to every pull there will ever be.

All thirty-three audit calls were exactly that, because they run *after* their
operation's transaction has committed, where no `WriteStamp` exists. Writing the
line inside that transaction looks like the fix and is not: `record()`
deliberately swallows its failures, so an audit insert that poisoned a
transaction would roll back a sale and report success. So
`Application\Support\AuditTrail` gives each line its own short transaction, and
therefore its own properly locked revision. A logged action is a human one — a
sign-in, a void, a price change — never a loop.

---

## One request, one database connection

`Infrastructure\Persistence\Connection` holds nothing and does nothing, and
removing it breaks every atomicity guarantee in this plugin.

The Database plugin publishes `DatabasePort` with `bind()`, not `singleton()`,
so **every** `make(DatabasePort::class)` is a new adapter with its own PDO
handle. Fourteen repositories each asking the container for one is fourteen
connections — and a transaction belongs to a connection, so `UnitOfWork` would
begin one on a fifteenth handle while the repositories wrote outside it,
committing row by row as they were issued.

Nothing about that is visible from the outside. Every write still succeeds, and
the damage appears only when one FAILS half way: a patient registered with no
visit, a bill with no payment, a sale whose stock never moved. Worse, the
revision lock `SequenceRepository::nextRevision()` takes to serialise this
branch's writers would be held on a connection with no transaction open, so it
would be released at the end of its own statement and serialise nothing — two
tills could be handed the same receipt number, which is the single failure SRS
6.3 exists to prevent.

So the module resolves the port **once** per request and passes that one
connection to every repository and to its own `TransactionManager`.
`bindInternal` is shared within the request and discarded with it, so one
instance is one connection and nothing leaks between requests under OpenSwoole.

`TransactionWiringTest` wires a container the way a live request wires one — a
transient port over a real second connection — and fails if this is undone. The
test **harness** binds the port transiently for the same reason: binding one
shared instance made every write look atomic whether the module shared a
connection or not, which is precisely why this survived 223 passing tests.

---

## Printing

Receipts, invoices, lab result sheets, prescription slips and the shift closing
summary are rendered **on the server** and returned in three forms at once:
structured `lines`, 48-column `text`, and base64 `escpos` bytes the till
pushes straight at an 80mm thermal printer with no print dialog (PRN-1).

The server renders and the client prints, so the layout is one thing to get
right rather than one per till — and a receipt reprinted in March looks exactly
like the one issued in January. A reprint is marked **DUPLICATE** (FR-9.7),
decided by the count of prior prints in `hms_print_log`.

---

## Synchronisation

The **same code** runs on the branch and in the cloud; `HMS_SYNC_ROLE` picks
which part a deployment plays. That is one implementation of idempotence rather
than two that have to agree.

```
POST /api/hms/sync/pull    serve a peer's pull        [hms.sync-key]
POST /api/hms/sync/push    receive a peer's batch     [hms.sync-key]
GET  /api/hms/sync/status  SYNC-9's plain words       [hms.auth, hms.can:sync,view]
POST /api/hms/sync/now     dial out                   [hms.auth, hms.can:sync,all]
```

`Infrastructure/Persistence/SyncCatalogue.php` is the whole policy: which
tables cross, which are owner-owned (last write wins, the cloud's edit beats a
branch's), and which deliberately never leave the branch — live sessions, the
number counters and a held POS cart.

**`http.client` is NOT a requirement — of the module or of the route.** The
kernel validates route-level `requires[]` at boot, so declaring it there would
make every deployment without the HttpClient plugin refuse to start. Instead
`SyncService` takes a nullable `HttpClientPort` and says so plainly when asked
to dial out without one. A branch the cloud polls, or a single-site hospital
still in phases 1 to 3 of 9.3, installs no HTTP client at all and boots
normally.

---

## Configuration

Everything is read through `HospitalSettings`, which resolves three layers,
narrowest first: the branch's `hms_settings` row, the environment variable,
then a built-in default. The environment layer is what makes a fresh install
work before anybody has opened the settings screen.

| Setting key | Env | Default | SRS |
|---|---|---|---|
| `shift.day_start` | `HMS_SHIFT_DAY_START` | `08:00` | 3.3 |
| `shift.night_start` | `HMS_SHIFT_NIGHT_START` | `20:00` | 3.3 |
| `vitals.ranges` | — | adult reference values | FR-2.4 |
| `lab.hold_until_paid` | `HMS_LAB_HOLD_UNTIL_PAID` | `false` | FR-4.6 |
| `stock.allow_negative` | `HMS_ALLOW_NEGATIVE_STOCK` | `false` | FR-7.6 |
| `pos.void_needs_admin` | `HMS_VOID_NEEDS_ADMIN` | `true` | FR-8.5 |
| `security.idle_minutes` | `HMS_IDLE_MINUTES` | `15` | 3.4 |
| `security.max_attempts` | `HMS_MAX_LOGIN_ATTEMPTS` | `5` | 3.4 |
| `security.lockout_minutes` | `HMS_LOCKOUT_MINUTES` | `10` | 3.4 |
| `receipt.footer` | `HMS_RECEIPT_FOOTER` | *"Thank you. Get well soon."* | PRN-2 |

`lab.hold_until_paid` is **off** by default on purpose: 9.5 lists it as an open
question for the client, and the safe default for an unanswered clinical
question is the one that cannot withhold a result from a doctor who needs it.

---

## Running the tests

```bash
HKM_KERNEL_PATH=/path/to/hkm-kernel vendor/bin/phpunit
```

Two suites:

- **domain** — the rule engines as pure functions. No database, no clock.
- **integration** — the REAL migrations into a throwaway database, driven
  through the REAL Provider and a real `ModuleContainer`. A fake
  `DatabasePort` would hide the two things most worth knowing: whether the SQL
  is valid, and whether the columns exist.

`HttpPipelineTest` goes one layer further: it boots the actual kernel, compiles
the actual route manifest and pushes requests through `HttpPipeline`. That is
the only place the boot compiler and the three route filters are exercised, and
the first run of it found a route-level `requires[]` that failed the entire
boot — with every other test passing.

SQLite is the default and needs no server. **Run on a second driver before
believing a release** — SQLite has no strict mode, rewrites repeated named
placeholders, and does not require globally unique index names:

```bash
HKM_TEST_DB=mysql HKM_TEST_DB_USERNAME=… HKM_TEST_DB_PASSWORD=… vendor/bin/phpunit
HKM_TEST_DB=pgsql HKM_TEST_DB_USERNAME=… HKM_TEST_DB_PASSWORD=… vendor/bin/phpunit
```

---

## What is deliberately NOT here

SRS 9.2 puts these out of scope for version 1, and the design does not block
any of them:

EFRIS tax e-invoicing · mobile money · discounts · insurance · corporate
billing · medicine expiry dates and batch tracking · purchase orders and
supplier accounts · beds, wards and bed charges · SMS and email notifications ·
barcode scanning · patient ID cards · appointments and online booking ·
languages other than English.

The nearest seams: `hms_payments.method` already exists so mobile money is a
value rather than a migration; the IPD visit type and its admission and
discharge dates are stored so a ward module needs no backfill; and a batch
number belongs on `hms_stock_movements`, not on a reshape of `hms_medicines`.

---

## Traceability

`docs/SRS-TRACEABILITY.md` maps every requirement ID in the specification to
the file that implements it and the test that proves it. SRS 5 says the IDs are
"for traceability in testing"; that document is the other half of the promise.

---

## Licence

MIT.
