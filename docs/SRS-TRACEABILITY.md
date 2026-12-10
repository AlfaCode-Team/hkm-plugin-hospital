# SRS traceability

SRS 5: *"Requirement IDs (FR-x.y) are for traceability in testing."* This is the
other half of that promise — every requirement, where it is implemented, and
the test that proves it.

`—` in the Tested column means the requirement is implemented and exercised
only indirectly. Those are the rows to look at first when adding tests.

## 3 · Users, roles and shifts

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| 3.1 | eight roles; one person may hold several | `Domain/ValueObjects/Role.php` | `PermissionMatrixTest::test_several_roles_widen_and_never_narrow` |
| 3.2 | the permissions matrix | `Domain/Services/PermissionMatrix.php` | `PermissionMatrixTest` (18 cells + scopes) |
| 3.3 | two shifts; night crosses midnight as one dated shift | `Domain/Services/ShiftWindow.php`, `Application/Services/ShiftService.php` | `ShiftWindowTest`, `DebtsAndShiftsTest::test_a_shift_opened_at_night_*` |
| 3.3 | cash per shift: float, count, difference | `Domain/Services/CashReconciliation.php` | `RegistrationRulesTest`, `DebtsAndShiftsTest::test_a_shift_closes_with_*` |
| 3.4 | lockout after 5 attempts for 10 minutes | `Application/Services/AuthService.php` | `AuthAndReportsTest::test_five_wrong_passwords_*` |
| 3.4 | idle auto-logout, default 15 minutes | `AuthService::resolve()` | `AuthAndReportsTest::test_an_idle_session_expires` |
| 3.4 | audit log; records voided, never deleted | `Infrastructure/Persistence/AuditRepository.php`, `HospitalRepository::voidRow()` | `PatientJourneyTest`, `SchemaAndWiringTest` |
| 3.4 | the audit log reaches the owner's cloud | `Application/Support/AuditTrail.php` | `AuditAndPasswordPolicyTest::test_every_audit_line_carries_a_revision_*` |
| 3.4 | a reset password must be changed before use | `AuthenticateStage`, `AuthService::login()`/`resolve()` | `AuditAndPasswordPolicyTest`, `HttpPipelineTest::test_a_temporary_password_blocks_*` |

## 4 · Patient workflow

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| 4.1 | the eight-step flow | `Application/Services/VisitService.php` | `PatientJourneyTest::test_the_whole_journey` |
| 4.2 | ten statuses; every change logged | `Domain/Services/VisitTransition.php`, `Domain/Entities/Visit.php` | `VisitTransitionTest` |
| 4.2 | a receptionist may send a patient anywhere | `VisitTransition::mayOverride()` | `VisitTransitionTest::test_a_receptionist_may_send_*` |
| 4.3 | walk-in may skip triage | `VisitType::maySkipTriage()` | `PatientJourneyTest::test_a_walk_in_may_go_straight_*` |
| 4.3 | IPD type and admission/discharge dates stored | `Visit::open()` | `VisitTransitionTest::test_an_inpatient_records_an_admission_time` |

## 5.1 · Patient registration

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-1.1 | the registration fields | `PatientService::columnsFrom()` | `PatientJourneyTest` |
| FR-1.2 | unique patient number per branch | `Domain/Services/SequenceFormat.php`, `SequenceRepository` | `RegistrationRulesTest`, `DebtsAndShiftsTest::test_numbers_are_never_reissued` |
| FR-1.3 | partial search; duplicate warning | `PatientRepository::search()`, `Domain/Services/DuplicateMatch.php` | `RegistrationRulesTest`, `PatientJourneyTest::test_registering_the_same_person_twice_*` |
| FR-1.4 | full history | `PatientService::history()` | `PatientJourneyTest::test_the_whole_journey` |
| FR-1.5 | visit of type walk-in / OPD / IPD | `VisitService::open()` | `PatientJourneyTest` |
| FR-1.6 | edit with an audit trail | `PatientService::update()` | — |

## 5.2 · Triage and vitals

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-2.1 | live triage queue, oldest first | `VisitRepository::queue()` | `PatientJourneyTest` |
| FR-2.2 | the measurements | `VisitService::recordVitals()` | `PatientJourneyTest` |
| FR-2.3 | BMI from weight and height | `Domain/Services/VitalSigns::bmi()` | `ClinicalRulesTest` |
| FR-2.4 | abnormal flagging, thresholds editable | `VitalSigns::abnormal()`, `rangesFrom()` | `ClinicalRulesTest` |
| FR-2.5 | visible to the doctor at once | the visit moves to `waiting_doctor` on save | `PatientJourneyTest` |

## 5.3 · Doctor consultation

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-3.1 | queue with name, age, type, waiting time | `VisitService::queue()` | `PatientJourneyTest` |
| FR-3.2 | vitals and history on one screen | `VisitService::show()` | `PatientJourneyTest` |
| FR-3.3 | complaints, examination, diagnosis, notes | `VisitService::saveConsultation()` | `PatientJourneyTest` |
| FR-3.4 | order lab tests from the catalogue | `VisitService::orderLabTests()` | `PatientJourneyTest` |
| FR-3.5 | order procedures | `VisitService::orderProcedures()` | — |
| FR-3.6 | prescribe, with stock shown | `VisitService::prescribe()` | `PatientJourneyTest` |
| FR-3.7 | results ready, notified in app | `LabService::enterResults()` → `hms_notifications` | `PharmacyAndStockTest` (same mechanism) |
| FR-3.8 | which doctor attended | `Visit::attendedBy()` | `VisitTransitionTest`, `PatientJourneyTest` |

## 5.4 · Laboratory

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-4.1 | the ordered-tests queue | `OrderRepository::labQueue()` | `PatientJourneyTest` |
| FR-4.2 | collect, enter, mark done | `LabService` | `PatientJourneyTest` |
| FR-4.3 | per-test result fields | `hms_lab_test_fields`, `CatalogService::resultFieldsFrom()` | `PatientJourneyTest` |
| FR-4.4 | flag results outside the range | `Domain/Services/ReferenceRange.php` | `ClinicalRulesTest`, `PatientJourneyTest` |
| FR-4.5 | printable result sheet | `Infrastructure/Printing/DocumentBuilder::labResults()` | `PatientJourneyTest` |
| FR-4.6 | hold release until paid (setting) | `LabService::resultSheet()` | — |

## 5.5 · Procedures

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-5.1 | procedure catalogue with prices | `CatalogKind::Procedure` | `CsvCatalogTest` |
| FR-5.2 | mark done, with who and when | `VisitService::performProcedure()` | — |
| FR-5.3 | charged when ordered | `VisitService::orderProcedures()` | — |

## 5.6 · Catalogues

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-6.1 … 6.4 | the four catalogues | `Domain/ValueObjects/CatalogKind.php`, `CatalogRepository` | `SchemaAndWiringTest`, `PatientJourneyTest` |
| FR-6.5 | deactivate, not delete; price history | `CatalogService::setActive()`, `recordPrices()` | `PharmacyAndStockTest::test_a_price_change_*` |
| 5.6 | CSV import for large lists | `Domain/Services/CsvCatalog.php` | `CsvCatalogTest` (10 cases) |

## 5.7 · Medicine stock

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-7.1 | opening stock and deliveries | `StockService::receive()` | `PharmacyAndStockTest` |
| FR-7.2 | reduce on every sale or dispensing | `StockService::take()` | `PatientJourneyTest`, `PharmacyAndStockTest` |
| FR-7.3 | on hand, sold in period, stock value | `StockRepository::stockReport()` | `PharmacyAndStockTest` |
| FR-7.4 | low-stock list | `StockLedger::isLow()` | `StockLedgerTest`, `PharmacyAndStockTest` |
| FR-7.5 | adjustment with a mandatory reason | `StockService::adjust()` | `PharmacyAndStockTest` |
| FR-7.6 | block a sale beyond stock unless allowed | `StockLedger::refuseSale()` | `StockLedgerTest`, `PharmacyAndStockTest` |
| FR-7.7 | expiry, batches, purchase orders out of scope | — | — |

## 5.8 · Pharmacy POS

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-8.1 | dispense a prescription, or sell over the counter | `PharmacyService::dispense()`, `sell()` | `PatientJourneyTest`, `PharmacyAndStockTest` |
| FR-8.2 | fast medicine search, running total | `PharmacyService::searchMedicines()`, `priceLines()` | — |
| FR-8.3 | cash, change, 80mm receipt | `PharmacyService::sell()`, `EscPos` | `PharmacyAndStockTest`, `EscPosTest` |
| FR-8.4 | hold and resume a cart | `PharmacyService::holdCart()`, `resumeCart()` | `PharmacyAndStockTest` |
| FR-8.5 | void with reason + admin; stock restored | `PharmacyService::voidSale()` | `PharmacyAndStockTest` |
| FR-8.6 | per shift and per day: sales, items, cash | `ShiftRepository::salesSummary()` | `DebtsAndShiftsTest` |

## 5.9 · Billing, receipts, invoices and debts

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-9.1 | one bill per visit, all charges | `BillingService::charge()` | `PatientJourneyTest` |
| FR-9.2 | full or partial payment; debt | `BillingService::pay()` | `DebtsAndShiftsTest` |
| FR-9.3 | numbered receipt with every field | `DocumentBuilder::receipt()` | `PatientJourneyTest` |
| FR-9.4 | invoice before payment | `DocumentBuilder::invoice()` | — |
| FR-9.5 | debtors list with ageing | `BillingRepository::debtors()` | `DebtsAndShiftsTest` |
| FR-9.6 | clear a bill later, with a receipt | `BillingService::pay()` | `DebtsAndShiftsTest` |
| FR-9.7 | reprint marked DUPLICATE | `AuditRepository::printCount()`, `DocumentBuilder` | `PatientJourneyTest` |
| FR-9.8 | no editing; void and reissue | no update path exists; `voidBill()`, `voidPayment()` | `PharmacyAndStockTest` |
| FR-9.9 | discounts, insurance, mobile money, EFRIS out of scope | — | — |

## 5.10 · Expenditures

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-10.1 | record an expense | `ShiftService::recordExpense()` | `DebtsAndShiftsTest` |
| FR-10.2 | paid from the shift's cash reduces expected | `paid_from_shift_id`, `ShiftRepository::cashPaidOut()` | `DebtsAndShiftsTest` |
| FR-10.3 | filter, and include in profit | `ShiftService::expenses()`, `ReportRepository::profitSummary()` | `AuthAndReportsTest` |

## 5.11 / 5.12 · Administration and notices

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| FR-11.1 | users, roles, password reset, shift settings | `AdminService` | `AuthAndReportsTest` |
| FR-11.2 | hospital settings, receipt footer | `HospitalSettings`, `SettingsRepository` | `AuthAndReportsTest` |
| FR-11.3 | branches (owner only) | `AdminService::createBranch()` | — |
| FR-11.4 | last sync time and errors | `SyncService::status()` | `OfflineSyncTest` |
| 5.12 | in-app notices only | `hms_notifications`, `AuditRepository::notify()` | `PharmacyAndStockTest`, `DebtsAndShiftsTest` |

## 6 · Data model

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| 6.1 | UUID keys | `Domain/ValueObjects/Uuid.php` | `OfflineSyncTest::test_the_keys_that_crossed_*` |
| 6.1 | the six common columns | `Application/Context/WriteStamp.php` | `SchemaAndWiringTest` (every synced table) |
| 6.1 | money as whole UGX integers | `Domain/ValueObjects/Money.php` | `MoneyAndBillMathTest` |
| 6.1 | voided, not deleted | `HospitalRepository::voidRow()` | `PharmacyAndStockTest` |
| 6.2 | stock from movements only | `Domain/Services/StockLedger.php` | `StockLedgerTest`, `OfflineSyncTest` |
| 6.3 | per-branch numbering, never reused | `SequenceRepository`, `SequenceFormat` | `DebtsAndShiftsTest::test_numbers_are_never_reissued` |

## 7 · Offline and synchronisation

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| SYNC-1 | everything works offline | nothing in a write path touches the network | `OfflineSyncTest` (the whole file) |
| SYNC-2 | timer + "Sync now" | `SyncService::syncNow()`, `HospitalSettings::syncIntervalSeconds()` | `OfflineSyncTest` |
| SYNC-3 | two-way | `changesSince()` / `receive()` | `OfflineSyncTest` |
| SYNC-4 | incremental, batched, resumable | revision cursor + bounded page | `OfflineSyncTest::test_the_cursor_advances_*` |
| SYNC-5 | idempotent | UUID keys + upsert by id | `OfflineSyncTest::test_a_days_work_reaches_the_cloud_*` |
| SYNC-6 | transactional data is branch-owned | `SyncCatalogue::TRANSACTIONAL` | `SchemaAndWiringTest` |
| SYNC-7 | shared data: last write wins, cloud wins | `SyncRepository::applyIncoming()` | — |
| SYNC-8 | stock as events | `SyncCatalogue` includes `hms_stock_movements` | `OfflineSyncTest` |
| SYNC-9 | failures in plain words | `hms_sync_state.last_error`, `SyncService::explain()` | `OfflineSyncTest::test_a_natural_key_collision_*` |
| SYNC-10 | HTTPS + per-branch key | `SyncService::call()`, `SyncKeyStage`, `BranchRepository::findBySyncKey()`, `AdminService::issueBranchSyncKey()` | `SyncKeyTest` |

## 8 · Printing, reports, dashboards

| ID | Requirement | Implemented | Tested |
|---|---|---|---|
| PRN-1 | ESC/POS, 80mm, no dialog | `Infrastructure/Printing/EscPos.php` | `EscPosTest` |
| PRN-2 | the receipt layout | `DocumentBuilder::receipt()` | `PatientJourneyTest` |
| PRN-3 | invoice, lab sheet, prescription, shift summary | `DocumentBuilder` | `PatientJourneyTest`, `DebtsAndShiftsTest` |
| PRN-4 | every print logged; reprints DUPLICATE | `hms_print_log` | `PatientJourneyTest` |
| PRN-5 | printer offline: retry or PDF | the document is returned as data; the sale is committed first | — |
| PRN-6 | per-PC default printer | a client setting; `hms_print_log.printer` records it | — |
| 8.2 | the ten reports | `Application/Services/ReportService.php` | `AuthAndReportsTest::test_the_days_reports_match_a_count_done_by_hand` |
| 8.3 | the six dashboards | `ReportService::dashboard()` | `AuthAndReportsTest` |
| UI-2 | menu shows only permitted modules | `PermissionMatrix::describe()` | `PermissionMatrixTest`, `AuthAndReportsTest` |
| UI-6 | DD/MM/YYYY and UGX separators | `DocumentBuilder::readable()`, `Money::format()` | `MoneyAndBillMathTest`, `PatientJourneyTest` |

## 9.4 · Acceptance criteria

| Criterion | Test |
|---|---|
| register → triage → doctor → lab → doctor → bill → dispense, with receipts | `PatientJourneyTest::test_the_whole_journey` |
| medicine-only customer at the POS; stock reduces | `PharmacyAndStockTest::test_a_counter_customer_*` |
| partial payment creates a debt; a later payment clears it | `DebtsAndShiftsTest::test_a_partial_payment_*` |
| day and night shifts; expected vs counted | `DebtsAndShiftsTest::test_a_shift_closes_*`, `test_a_shift_opened_at_night_*` |
| every role sees only what it may | `PermissionMatrixTest`, `PatientJourneyTest::test_a_doctor_cannot_take_money_*` |
| a day offline, then no duplicates in the cloud | `OfflineSyncTest` |
| daily backup and restore | **not implemented** — see below |
| every report matches a manual count | `AuthAndReportsTest::test_the_days_reports_match_a_count_done_by_hand` |

### What this plugin does not cover

**Backup and restore (2.3, FR-11.4, 9.1) are deployment concerns, not module
code.** They belong to the branch server's install — a scheduled dump, thirty
days of retention, and a one-click restore in the operator's tooling. A plugin
cannot schedule a job on a Windows machine, and pretending otherwise would put
the hospital's only safety net inside the thing it is meant to protect.

The desktop client (2.2), the Windows installer and the sync service's timer
are likewise outside this plugin: it is the server side, and it exposes
`/api/hms/sync/now` for whatever drives the timer.

---

# Beyond the SRS — what was added to replace Medic v2.1.9.9.7

The sections above trace the v1 SRS. Everything below was added after an
inventory of the Windows system this replaces
([`docs/legacy/MEDIC-V2-FEATURE-INVENTORY.md`](../../../PROJECTS/hospital/docs/legacy/MEDIC-V2-FEATURE-INVENTORY.md)
in the deploying project), which found five whole domains the SRS had
deliberately deferred and a dozen smaller features inside domains it covered.

Four of the five were explicit v1 scope cuts (FR-7.7, FR-9.9, 4.3, 5.10). They
are implemented here because "ship the SRS" and "replace Medic" turned out to be
different projects, and the difference is this table.

## The ward (4.3's "a ward module")

| Feature | Implemented | Tested |
|---|---|---|
| Wards and beds, with a sex policy and a per-bed rate | `hms_wards`, `hms_beds`, `BedBoard` | `InpatientRulesTest`, `InpatientWardTest` |
| Admit, move bed, discharge, over-stay list | `InpatientService` | `InpatientWardTest` |
| **A bed-day is a NIGHT**, and a move bills each bed for the nights it held the patient | `StayCalculator::price()` | `InpatientRulesTest::test_moving_bed_mid_day_*` |
| The stay goes on the VISIT's bill, once | `InpatientService::discharge()` | `test_a_stay_is_charged_once_*` |
| Nursing rounds and the handover report | `hms_nursing_rounds` | `test_the_handover_lists_every_patient_*` |
| The medication record; only a dose GIVEN moves stock | `hms_medication_administrations` | `test_only_a_dose_actually_given_moves_stock` |

## Payers, insurance and corporate billing (FR-9.9 reversed)

| Feature | Implemented | Tested |
|---|---|---|
| Payers, schemes, members, family dependants | `PayerService` | `PayerAndClaimsTest` |
| Co-pay by percent **and** fixed amount, together | `CoverSplit::split()` | `CoverSplitTest::test_both_copay_terms_apply_together` |
| Cover limits; the excess falls to the patient AT THE DESK | `CoverSplit` | `test_what_the_limit_will_not_take_falls_to_the_patient` |
| **The payer's share is a PAYMENT on the bill**, so the balance is the co-pay | the 000002 migration's note | `test_attaching_a_payer_leaves_the_patient_owing_only_the_copay` |
| A rejected claim returns the money to the patient automatically | `PayerService::restatePayerShare()` | `test_a_rejected_claim_puts_the_whole_bill_back_*` |
| Pre-authorisation, monthly payer invoices, corporate debtors | `PayerService` | `PayerAndClaimsTest` |

## The diary (new)

| Feature | Implemented | Tested |
|---|---|---|
| Appointments; **a booking never enters a queue** | `ScheduleService::arrive()` | `test_a_booking_does_not_appear_in_any_queue` |
| Double-booking refused; back-to-back slots allowed | `Diary::refuse()` | `DiaryTest` |
| No-shows swept BY A PERSON, not a timer | `sweepNoShows()` | `test_the_no_show_sweep_leaves_a_clinic_running_late_alone` |
| The recall list; a follow-up is not an appointment | `hms_followups` | `test_a_followup_is_not_an_appointment_*` |
| Staff rota and leave; nobody approves their own | `ScheduleService::decideLeave()` | `SchedulingTest` |

## Procurement and the store (FR-7.7 reversed)

| Feature | Implemented | Tested |
|---|---|---|
| Vendors, purchase orders, approval before delivery | `ProcurementService` | `ProcurementTest` |
| Batches with expiry; **first expiry, first out** | `BatchPicker` | `ProcurementRulesTest` |
| Several stores; transfers in four steps | `ProcurementService` | `ProcurementTest` |
| **A short receipt is flagged, not absorbed** | `acknowledgeTransfer()` | `test_receiving_fewer_than_were_sent_*` |
| Stock takes; the system figure is FROZEN at counting | `CountVariance` | `test_a_stock_take_freezes_what_the_system_believed` |

## The accounts office (5.10 widened)

| Feature | Implemented | Tested |
|---|---|---|
| Chart of accounts; ten seeded, not a hundred | `AccountingService::SEED` | `AccountingTest` |
| **Debits equal credits or nothing posts**, to the shilling | `Ledger::refuse()` | `LedgerTest` |
| Supplier bills — money OWED, with a due date | `recordVendorBill()` | `test_a_bill_is_money_owed_*` |
| Bank transfers as two rows that add to zero | `transferBetweenAccounts()` | `test_a_transfer_writes_two_rows_*` |
| Reconciliation against a statement | `Ledger::reconcile()` | `AccountingTest` |

## Asking somebody else first (new)

| Feature | Implemented | Tested |
|---|---|---|
| 17 privileged actions, each with who may approve | `ApprovalAction` | `ApprovalRulesTest` |
| **An approval is one-time**, short-lived, and not self-granted | `ApprovalService::consume()` | `ApprovalsTest` |
| Proved on a real operation: writing a debt off | `BillingService::writeOff()` | `test_an_approved_write_off_*` |
| Temporary access that widens the matrix and expires | `hms_access_grants`, `HospitalContext::grants` | `test_a_grant_widens_the_matrix_*` |

## Clinical safety (new)

| Feature | Implemented | Tested |
|---|---|---|
| **Allergies by DRUG and by COMPOSITION** — the Augmentin/Amoxil case | `AllergyCheck` | `AllergyCheckTest`, `ClinicalSafetyTest` |
| It warns at prescribing; it never refuses | `VisitService::prescribe()` | `test_the_prescription_is_still_written` |
| TB and nutrition screening; the statutory count | `hms_screenings` | `ClinicalSafetyTest` |
| MUAC, oedema, nutrition status, triage category | the 000007 migration | `ClinicalSafetyTest` |
| Referrals in and out, with a partner report | `ClinicalService` | `ClinicalSafetyTest` |

## The rest

| Feature | Implemented | Tested |
|---|---|---|
| Packages: paid once, consumed over months, free at the point of use | `PackageBalance`, `PackageService` | `PackageBalanceTest`, `PackagesTest` |
| Staff messenger, notice board, personal reminders | `CommsService` | `CommsAndAssetsTest` |
| SMS as a QUEUE, off until `HMS_SMS_ENABLED` | `CommsService::queueSms()` | `test_sms_is_refused_outright_*` |
| Asset register and service schedule | `AssetService` | `CommsAndAssetsTest` |
| Private records, out of the general search | `PatientRepository::search($includePrivate)` | `PrivacyAndMergeTest` |
| Patient merge, owner-approved, voided not deleted | `PatientService::merge()` | `PrivacyAndMergeTest` |
| Eight more reports; gate pass and claim form | `ReportService`, `DocumentBuilder` | `ReportsAndDocumentsTest` |

## Defects this work found in existing code

Each was already in the module before any of the above was written.

| Defect | Where | Fixed by |
|---|---|---|
| Every `ValidationException` raised inside a transaction was wrapped, so "Say why — this is recorded in the audit log" reached users as "could not be completed", with no field. Every service reads some input inside its write. | `UnitOfWork::write()` | re-throwing it like a `DomainException` |
| `salesSummary()` summed EVERY payment method into a column named `cash`. Correct while v1 took only cash; wrong the moment an insurer's share was credited. | `ShiftRepository` | filtering on `method = 'cash'`, reporting `nonCash` beside it |
| `$asset` was never captured by the service-recording closure, so it was null and every serviced machine returned to "in service" — including retired ones. | `AssetService` (introduced and caught here) | capturing it; all 14 services then swept for the same mistake |

## Still not done

- **No driver but SQLite has been exercised.** The suite is SQLite-only, and
  this work added fifteen migrations and roughly forty tables of SQL. MySQL and
  PostgreSQL are the most valuable next test.
- **Nothing here has run against a browser or a real request.** Every test
  drives the published contracts; the HTTP layer is covered only by the route
  manifest check.
- **Stock in transit lowers the hospital's total** between dispatch and
  acknowledgement. Deliberate — see `ProcurementService`'s class note — but it
  is a visible behaviour worth knowing before anybody reconciles mid-transfer.
- **A package already sold follows the CURRENT package definition.** Changing
  what a package contains changes what existing holders may draw. Recorded in
  `PackagesTest`; a snapshot per sale would be the alternative.
