---
description: "Task list for 004-grade-entry-approval (raw-mark entry, staged approval, single-cell unlock, seats, load gate)"
---

# Tasks: رصد الدرجات والاعتماد المرحلي وفك الاعتماد (Grade Entry & Staged Approval)

**Input**: `specs/004-grade-entry-approval/` (spec.md, plan.md, research.md, data-model.md, contracts/marks-api.md, contracts/internal-services.md, quickstart.md) and the authoritative `docs/studies-exams/INTEGRATION.md` (it wins on any naming conflict; see analysis.md for the drift list).
**Release**: changelog **2.9.0** | migrations `2026_12_01_*` | module key `marks_entry` | API prefix `/api/v1/marks` | envelope `{success,status,message,data?,errors?,code?}` | module closed = HTTP **423** `MODULE_CLOSED`.
**Tests**: REQUIRED (Constitution VII, spec SC-002..SC-009). In every phase the test tasks come first and MUST fail before the implementation tasks are started.

## Format: `[ID] [P?] [Story] Description with exact path`

- **[P]** = different files, no dependency on an unfinished task in the same phase.
- **[USn]** = user story from spec.md (US1..US9). Setup / Foundational / Polish carry no story label.
- Hard prerequisites (release gate G4, INTEGRATION section 7): 001 (`AuditLedger::record/recordMany`, `SerialNumberAllocator::issue/issueInt/withRetry`, `AppendOnlyGuard`, `DeletionGuard`), 002 (role `hq_studies_exams_office_director`, `config/admin_requests.php`, `AdministrativeRequestService`), 003 (`RuleSetResolver`, `RuleEngine::evaluate`, `PeriodAvailabilityService::isOpen`, `student_enrollments`, `EnrollmentLedger`, `branches.exam_center_code`) are live or bound as test doubles.
- Never touched by this feature: `ModuleStateController::CLOSED_MODULES`, `ShieldedFeatureMiddleware`, legacy `grade_batches` / `student_grades` / `grade_logs` and their controllers.

---

## Phase 1: Setup

**Purpose**: skeleton, fixtures and the prerequisite contract check.

- [x] T001 Create namespace folders and empty placeholders: `app/Models/Marks/`, `app/Services/Marks/`, `app/Contracts/Marks/`, `app/Http/Controllers/Api/Marks/`, `app/Http/Requests/Marks/`, `resources/views/marks/`, `tests/Feature/Marks/`, `tests/Load/` (no behaviour yet).
- [x] T002 Write `tests/Feature/Marks/PrerequisiteContractsTest.php`: asserts (reflection) that 001/002/003 symbols exist with the INTEGRATION signatures: `AuditLedger::recordMany`, `SerialNumberAllocator::issueInt`, `RuleSetResolver::{effectiveFor,limitsFor,requiresCentral}`, `PeriodAvailabilityService::isOpen`, `RuleEngine::evaluate`, `EnrollmentLedger`, `student_enrollments.annual_status/seat_number`, role `hq_studies_exams_office_director`, `branches.exam_center_code`. Fails loudly with "gate G4 not met" if any is missing.
- [x] T003 [P] Create test base + fixtures `tests/Feature/Marks/MarksTestCase.php` and `database/factories/Marks/*` (rule-set version with limits 80/20 and `central_approval.required_period_keys`, 3+ `ENROLLED` enrollments incl. one blind and one INTISAB, open `operational_windows` row per period for branch A, closed for branch B, users with each marks.* permission for two branches, HQ director and HQ exams director users). Reuse the existing Tripoli branch_manager QA account for manual checks; do not create another.
- [x] T004 [P] Register the 004 audit event types in `config/audit.php` (AuditLedger rejects unknown types): `MARK_ENTERED, MARK_CHANGED, SHEET_BRANCH_APPROVED, SHEET_CENTRAL_APPROVED, SHEET_RETURNED, SHEET_REAPPROVED, UNLOCK_REQUESTED, UNLOCK_APPROVED, UNLOCK_REJECTED, CELL_RELOCKED, SEAT_ISSUED, CONFIDENTIAL_SET, PERIOD_OVERRIDE_USED, FEATURE_SWITCH_CHANGED`.

---

## Phase 2: Foundational (blocks every story)

**Purpose**: FeatureSwitch (004 owns it), schema, models, permissions, events, writer plumbing.

### Tests first

- [x] T005 [P] `tests/Feature/Marks/FeatureSwitchTest.php`: (a) a key from `config/feature_modules.php` with NO row in `administrative_settings` is closed (HTTP 423 `MODULE_CLOSED`, fail-closed, finding K-4); (b) legacy `CLOSED_MODULES` constant still closes `grading` etc.; (c) opening requires `super_admin` + mandatory reason via `PUT /api/v1/system/feature-switches/{key}` and writes `FEATURE_SWITCH_CHANGED` through `AuditLedger`; (d) non-super-admin gets 403; (e) unknown key 404; (f) a DB read failure closes the module (fail-closed).
- [x] T006 [P] `tests/Feature/Marks/MarksMigrationsTest.php`: migrations run twice (idempotent, `hasTable/hasColumn`), all FKs `restrictOnDelete`, unique indexes `uk_sheet`, `uk_mark`, `uk_unlock_open`, `uk_seat`, `uk_seat_enrollment`, `uk_conf_year_code`; `down()` refuses when rows exist; the 11 `marks.*` permissions exist and are attached to `super_admin` in the same migration; DIR role missing => migration fails (gate G3); optional roles missing => skipped with log line; legacy `grade_batches/student_grades/grade_logs` row counts + ordered-dump SHA-256 identical before/after (SC-007).
- [x] T007 [P] `tests/Feature/Marks/MarksPortabilityTest.php`: static scan of `app/Services/Marks`, `app/Models/Marks`, `app/Http/Controllers/Api/Marks`, `database/migrations/2026_12_01_*` fails on `json_extract`, `INSERT OR`, `PRAGMA`, `lockForUpdate`, DB enums/CHECK (Principle VIII); status columns are plain strings.
- [x] T008 [P] `tests/Feature/Marks/MarkSheetModelGuardsTest.php`: `mark_approval_events` cannot be updated/deleted (`AppendOnly` trait + trigger from 001 `AppendOnlyGuard`); `MarkSheet`/`Mark`/`UnlockRequest`/`SeatNumber` use `BelongsToBranch` (a branch-B user cannot load branch-A rows); `DeletionGuard` refuses deleting a student/enrollment that owns marks.

### Implementation

- [x] T009 `database/migrations/2026_12_01_000001_create_marks_core_tables.php`: `mark_sheets` (incl. `period_key`, nullable `operational_window_id`, `source` default `ENTRY`, `component`, `rule_set_version_id` nullable only for IMPORT, `requires_central`, `reapproval`, `version`, unique `uk_sheet (branch_id, academic_year_id, study_level_id, subject_id, period_key, round)`), `marks` (`uk_mark`, `version`, `last_batch_uuid`, `roster_state`, `unlock_request_id`, nullable `max_value/min_value`), `mark_approval_events` + AppendOnlyGuard triggers. No derived columns.
- [x] T010 `database/migrations/2026_12_01_000002_create_unlock_requests_table.php` (`request_number` unique, `open_key` unique, `origin_type`, `origin_id`, `administrative_request_id` restrict). `GRADE_UNLOCK` is a string constant, no schema change.
- [x] T011 `database/migrations/2026_12_01_000003_create_seat_and_confidential_tables.php`: `seat_number_patterns`, `seat_numbers` (`uk_seat`, `uk_seat_enrollment`, max-sequence index), `confidential_numbers` (no BranchScope; unique per year code and per enrollment).
- [x] T012 `database/migrations/2026_12_01_000004_create_academic_year_grade_systems_table.php` with idempotent backfill (years having >=1 `grade_batches` row => `LEGACY`, others `MARKS`); read-only access to legacy tables.
- [x] T013 `database/migrations/2026_12_01_000005_seed_marks_permissions_and_roles.php`: 11 permissions (`marks.view, marks.enter, marks.enter_diploma, marks.approve_branch, marks.approve_central, marks.unlock_request, marks.unlock_decide, marks.seats_branch, marks.seats_central, marks.confidential_manage, marks.audit_view`) attached to `super_admin`; defaults per INTEGRATION 3.2 (BM/BEO: view, enter, approve_branch, unlock_request, seats_branch; DIR: approve_central, unlock_decide, seats_branch, seats_central, confidential_manage, audit_view, view, approve_branch; HQX: approve_central, enter_diploma, view; DIR also enter_diploma). Role attach uses `Role::where('name', ...)->firstOrFail()` for DIR only. IT never receives write permissions.
- [x] T014 `database/migrations/2026_12_01_000006_seed_default_seat_patterns.php` (per existing year; requires 003 `branches.exam_center_code`).
- [x] T015 [P] Models in `app/Models/Marks/`: `MarkSheet`, `Mark`, `UnlockRequest`, `SeatNumber` (all `BelongsToBranch`), `MarkApprovalEvent` (`AppendOnly`), `SeatNumberPattern`, `ConfidentialNumber`, `AcademicYearGradeSystem`; status/entry-status/component/round constants as string consts; no hard-delete paths.
- [x] T016 [P] `app/Support/Modules/FeatureSwitch.php` + `config/feature_modules.php` (keys `marks_entry, results_rollover, official_documents, historical_import, reports_statistics`, default closed; state in `administrative_settings` key `modules.feature_switches`, JSON map, fail-closed on error) and the one-line change `|| FeatureSwitch::isClosed($module)` in `app/Http/Middleware/ModuleClosedMiddleware.php` (423 `MODULE_CLOSED`). Do not edit `CLOSED_MODULES`.
- [x] T017 `app/Http/Controllers/Api/System/FeatureSwitchController.php` + route `PUT /api/v1/system/feature-switches/{key}` (super_admin only, reason required, `AuditLedger::record` `FEATURE_SWITCH_CHANGED`, failure fails the action).
- [x] T018 Route skeleton in `routes/api.php`: group `prefix('marks')` under the existing `/api/v1` group with `auth`, `module.closed:marks_entry`, per-route `permission:<code>` (routes filled by story phases).
- [x] T019 [P] Events in `app/Events/`: `SheetBranchApproved`, `SheetCentralApproved`, `SheetReturned` (`sheetId, branchId, academicYearId, studyLevelId, subjectId, periodKey, round`), `MarkChangedAfterApproval(enrollmentId, subjectId, academicYearId, branchId, round)`, `UnlockCycleCompleted(unlockRequestId, markId, enrollmentId)`. Synchronous.
- [x] T020 [P] `app/Contracts/Marks/MarksAuditor.php` (test seam) + `app/Services/Marks/LedgerMarksAuditor.php` bound to `AuditLedger::record/recordMany` (no own writer, no per-entry fallback loop); service-provider binding in `app/Providers/AppServiceProvider.php`.
- [x] T021 [P] `app/Support/Database/BusyRetry.php` (shared with 005): replays a closure up to 3 times on SQLite busy/locked (jitter 50/150/400 ms), then throws `RetryLaterException` (maps to 503 `retry_later`); unique-violation retry is delegated to 001 `SerialNumberAllocator::withRetry`.
- [x] T022 [P] `app/Services/Marks/MarksPeriodGate.php`: wraps `PeriodAvailabilityService::isOpen(periodKey, branchId, yearId, levelOrder)`; returns open/closed + end date for the message; super_admin override path stays audited (`PERIOD_OVERRIDE_USED`); no `AssessmentPeriod` class.
- [x] T023 Update permission-count tests `tests/Feature/RolePermissionMatrixTest.php` and `tests/Feature/BranchManagerPermissionsTest.php` for the 11 new codes (per INTEGRATION 3.2).
- [x] T024 [P] Append 004 rows to 001's `config/deletion_guard.php`: `mark_sheets`, `marks` (table, fk, label).

**Checkpoint**: T005..T008 green; module `marks_entry` is closed on a clean DB; legacy tables untouched.

---

## Phase 3: User Story 1 - Raw-mark entry in a mark sheet (P1) MVP

**Goal**: open a sheet, enter raw totals within rule-set limits, optimistic concurrency, derived values shown but never accepted.
**Independent test**: fixtures from T003 -> create sheet, save marks, reload, out-of-limit rejected.

### Tests first

- [x] T025 [P] [US1] `tests/Feature/Marks/SheetCreationTest.php`: `POST /sheets` idempotent on natural key (201 then 200); 422 `period_closed` outside window; bound `rule_set_version_id` never changes; `requires_central` resolved from `RuleSetResolver::requiresCentral` (S2_EXAM yes, S1 no, level-3 diploma always yes); `RuleSetVersionService::markUsed` called once; no effective rule set => 422; `GET /sheets/{id}` creates nothing and works read-only without `marks.enter`; roster = `StudentEnrollment::active()` only (`ENROLLED`, not voided).
- [x] T026 [P] [US1] `tests/Feature/Marks/MarkEntryLimitsTest.php`: 85 on max-80 => 422 `limit_exceeded` naming the max, nothing saved (US1.1); negative / non-numeric / 3 decimals rejected; derived keys (`total`, `percentage`, `grade`, `result`) => 422 `derived_field_rejected` (FR-006); level-3 branch user sees only PERIOD cells, never `DIPLOMA_EXAM` (US1.3, FR-002); blind student: computer cell `is_required=false`; INTISAB limits/required from `limitsFor` (edge cases).
- [x] T027 [P] [US1] `tests/Feature/Marks/OptimisticConcurrencyTest.php`: two users, same cell, `expected_version` stale => **409** `version_conflict` with `{mark_id, server_value, server_status, server_version, updated_by, updated_at}`; whole batch rolled back (all-or-nothing); winner unchanged; unchanged cell produces no audit row; sheet transition with stale `version` => 409.
- [x] T028 [P] [US1] `tests/Feature/Marks/MarksBranchIsolation_SheetsTest.php`: for `GET/POST /sheets`, `GET /sheets/{id}`, `POST /sheets/{id}/marks`: own branch allowed, other-branch user 404 (no mutation, no audit row), user without permission 403, module closed 423.
- [x] T029 [P] [US1] `tests/Unit/Marks/MarkWriterValidationTest.php` (pure validation of shape/limits/2dp, no DB).

### Implementation

- [x] T030 [P] [US1] `app/Contracts/Marks/SheetRosterResolver.php` + default `app/Services/Marks/DefaultSheetRosterResolver.php` (FIRST round = `StudentEnrollment::active()` of branch/level/section; 005 binds the round-specific one).
- [x] T031 [US1] `app/Services/Marks/SheetFactory.php`: lazy create on explicit POST only; resolves snapshot/limits/required/`requires_central` via `RuleSetResolver`; creates `marks` rows with frozen `max_value/min_value/is_required`; calls `markUsed`; sheet creation itself writes no audit entry (only mark events do).
- [x] T032 [US1] `app/Services/Marks/MarkWriter.php`: server order = permission/scope -> `MarksPeriodGate` -> shape+limits -> editability -> short IMMEDIATE transaction (version-checked `UPDATE ... WHERE version=?`, `MarksAuditor->recordMany` with the 7 fields per changed cell, sheet touch) wrapped by `BusyRetry`; `batch_uuid` idempotency via `last_batch_uuid`; cap 200 cells/request; all-or-nothing.
- [x] T033 [P] [US1] `app/Http/Requests/Marks/SaveMarksRequest.php`, `CreateSheetRequest.php`.
- [x] T034 [US1] `app/Http/Controllers/Api/Marks/MarkSheetController.php` (`index`, `store`, `show` incl. derived preview via `RuleEngine::evaluate`, per-cell `editable`) and `MarkEntryController::save`; routes `GET/POST /sheets`, `GET /sheets/{id}`, `POST /sheets/{id}/marks` with permissions `marks.view` / `marks.enter` (diploma `marks.enter_diploma`).
- [x] T035 [US1] Blade + Alpine sheet entry `resources/views/marks/sheet.blade.php` (RTL; dirty-cell tracking, debounced save, 409 highlight + refresh, derived totals read-only).
- [x] T036 [US1] Error mapping (typed exceptions -> 422/409/423/503, envelope with both `success` and `status`) in `app/Exceptions/Marks/*` and handler registration.

**Checkpoint**: US1 independently demonstrable (quickstart 4a, 4b, 4g).

---

## Phase 4: User Story 2 - Entry modes, absence, cheating (P1)

**Goal**: by-subject, by-student, by-group with identical validation, plus G / cheating / explicit zero.
**Independent test**: same data entered through three modes yields identical stored values.

### Tests first

- [x] T037 [P] [US2] `tests/Feature/Marks/AbsenceAndCheatingTest.php`: `ABSENT_UNEXCUSED` keeps `raw_value` NULL and counts toward the student's absence counter; `ABSENT_EXCUSED` flagged and excluded from the blocking counter (treatment is 005's); `CHEATING` stores NULL and the engine treats it as 0 while the marker stays visible in sheet and audit; explicit `0` accepted; EMPTY blocks approval later; invalid status string rejected.
- [x] T038 [P] [US2] `tests/Feature/Marks/EntryModesTest.php`: by-subject (`POST /sheets/{id}/marks`), by-student (`POST /marks/by-student`, several sheets, one transaction), by-group (`GET /sheets/{id}?group=` section/department filter then save) produce identical stored rows, versions, and audit entries (US2.4).
- [x] T039 [P] [US2] `tests/Feature/Marks/BatchAtomicityTest.php`: one invalid cell => nothing saved; simulated connection loss/replay with same `batch_uuid` => applied once, one audit set; busy exhaustion => 503 `retry_later`, nothing half-written; period closing mid-save => rejected, other sheets unaffected (edge cases).
- [x] T040 [P] [US2] `tests/Feature/Marks/RosterSyncTest.php`: `POST /sheets/{id}/sync-roster` adds late enrollments, transferred/suspended become `EXCLUDED` keeping value and row, idempotent, EXCLUDED rows never block approval.
- [x] T041 [P] [US2] `tests/Feature/Marks/MarksBranchIsolation_ModesTest.php` for `POST /marks/by-student`, `POST /sheets/{id}/sync-roster`.

### Implementation

- [x] T042 [US2] Extend `MarkWriter` with entry-status handling (VALUE/ABSENT_*/CHEATING/EMPTY transitions, value nulling rules) in `app/Services/Marks/MarkWriter.php`.
- [x] T043 [US2] `MarkEntryController::saveByStudent` + route `POST /marks/by-student` (enrollments across sheets, all-or-nothing, same writer) in `app/Http/Controllers/Api/Marks/MarkEntryController.php`.
- [x] T044 [P] [US2] Group filter on `show` (section/department/cohort param) in `MarkSheetController` and Alpine mode switcher in `resources/views/marks/sheet.blade.php`.
- [x] T045 [US2] `SheetFactory::syncRoster` + `POST /sheets/{id}/sync-roster` (permission `marks.enter`).
- [x] T046 [P] [US2] Student-mode Blade `resources/views/marks/by-student.blade.php`.

---

## Phase 5: User Story 3 - Review print and branch final approval (P1)

**Goal**: print the review sheet, branch final approval locks the sheet; incomplete sheets are refused.
**Independent test**: complete sheet locks; incomplete returns the missing list.

### Tests first

- [x] T047 [P] [US3] `tests/Feature/Marks/SheetStateMachineTest.php`: every legal transition (`draft -> branch_approved`, `branch_approved -> central_approved`, `branch_approved -> returned`, `returned -> branch_approved`, `central_approved` + unlock => re-approval) and every illegal one (e.g. `draft -> central_approved`, edit while `branch_approved`) rejected; `requires_central=false` is final at `branch_approved`; each transition writes a `mark_approval_events` row + audit in one transaction; stale `version` => 409; audit failure rolls the transition back.
- [x] T048 [P] [US3] `tests/Feature/Marks/ApproveBranchTest.php`: required empty cell => 422 `incomplete_sheet` with `missing:[{enrollment_id,name}]` (US3.1, SC-003); blind student computer cell not required; EXCLUDED ignored; period closed => 422; edit after approval => 423 `locked` with unlock hint (US3.4); coursework sheet and exam sheet approve independently (US3.5); another branch's user 404; user lacking `marks.approve_branch` 403.
- [x] T049 [P] [US3] `tests/Feature/Marks/ReviewPrintTest.php`: payload has course, round, period, branch, year, teacher, raw values only with G / cheating markers, signature lines and stamp slot (US3.2, FR-011); printed signatory names come from the server payload of the existing official-signatories service, never from admin-only `adminSettings`; branch isolation 404.

### Implementation

- [x] T050 [US3] `app/Services/Marks/SheetStateMachine.php` (only writer of `mark_sheets.status`; `version` check; `mark_approval_events` + `MarksAuditor` in one transaction; dispatches `SheetBranchApproved`).
- [x] T051 [US3] `app/Http/Controllers/Api/Marks/SheetApprovalController.php`: `POST /sheets/{id}/approve-branch` (`{version}`, `marks.approve_branch`), missing-list builder.
- [x] T052 [US3] `app/Services/Marks/SheetReviewPrintBuilder.php` + `GET /sheets/{id}/review-print` (`marks.view`) + `resources/views/marks/review-print.blade.php` (CSS `@page`, raw values only).
- [x] T053 [P] [US3] Locked-cell UI states and approve button with missing-students dialog in `resources/views/marks/sheet.blade.php`.
- [x] T054 [P] [US3] `app/Services/Marks/MarkReader.php` (`approvedMarksFor(int $enrollmentId, ?string $round): array`, approved-state only) and `MarkSheet::isApproved()` (`branch_approved` when `!requires_central`, `central_approved` otherwise), consumed by 005.

---

## Phase 6: User Story 4 - Central approval queue (P1)

**Goal**: HQ queue of branch-approved sheets that need central approval; approve or return with reason.

### Tests first

- [x] T055 [P] [US4] `tests/Feature/Marks/CentralQueueTest.php`: S2 sheet appears with branch/course/branch-approval date, S1 sheet absent (D5), diploma always present, branch user 403 (US4.5), IMPORT-source sheets never appear (INTEGRATION 4.7).
- [x] T056 [P] [US4] `tests/Feature/Marks/CentralApproveReturnTest.php`: approve -> `central_approved` with actor audited (US4.2); return needs non-empty reason else 422, sheet becomes editable by branch with audited path (US4.3); `{version}` conflict 409; `SheetCentralApproved` / `SheetReturned` events fired once; approver without `marks.approve_central` 403; IT role 403.
- [x] T057 [P] [US4] `tests/Feature/Marks/MarksBranchIsolation_CentralTest.php` for `/central/*` (HQ-only: branch roles 403; HQ sees all branches via explicit `withoutGlobalScopes` only behind the permission).

### Implementation

- [x] T058 [US4] Extend `SheetStateMachine` with `centralApprove` / `return`; `app/Http/Controllers/Api/Marks/CentralApprovalController.php`: `GET /central/queue`, `POST /central/sheets/{id}/approve`, `POST /central/sheets/{id}/return`.
- [x] T059 [P] [US4] `resources/views/marks/central-queue.blade.php` (filters by branch/level/period; return dialog with mandatory reason).

---

## Phase 7: User Story 5 - Single-cell unlock request (P2)

**Goal**: electronic unlock request for one student x subject, decided only by the studies & exams office director, opening that cell alone, re-locked on re-approval.

### Tests first

- [x] T060 [P] [US5] `tests/Feature/Marks/UnlockFlowTest.php`: request with the five fields gets `UR-YYYY-nnnnnn` (via `SerialNumberAllocator`) status PENDING (US5.1); approval by holder of `marks.unlock_decide` only (branch manager 403, even of the student's own branch, US5.2); approval creates serial `AD-YYYY-nnnnnn` via `AdministrativeRequestService::decide()` and returns `decision_number`; GRADE_UNLOCK registry entry has `decide_permission = marks.unlock_decide`, `enabled_in_ui=false`; reject needs notes and opens nothing (US5.6); requester can cancel while PENDING; frozen/centrally-approved sheet follows the same path (US5.7).
- [x] T061 [P] [US5] `tests/Feature/Marks/UnlockSingleCellTest.php` (SC-004): after approval only `marks.unlock_request_id` cell is editable, all sibling cells and other students stay 423; edit + `POST /sheets/{id}/reapprove` relocks, request `CONSUMED` via `consume()`, `CELL_RELOCKED`/`SHEET_REAPPROVED` audited with old/new, request no. and approver (US5.4); centrally-approved sheet with `requires_central` returns to the central queue with `reapproval=true` (US5.5); reapproval refused while an unlocked cell was neither saved nor confirmed.
- [x] T062 [P] [US5] `tests/Feature/Marks/UnlockDuplicateAndEventsTest.php`: second open request for the same cell => 422 (`uk_unlock_open`, FR-022) but other cells of the same student allowed; `MarkChangedAfterApproval` and `UnlockCycleCompleted` dispatched with INTEGRATION payloads; `createFromAppeal(appealId, markId, requestedValue, reason)` sets `origin_type=APPEAL`; IMPORT-source sheets are changed only through this path; SC-009: decision-to-active latency measured < 1 min in test.
- [x] T063 [P] [US5] `tests/Feature/Marks/MarksBranchIsolation_UnlockTest.php` for all `/unlock-requests*` routes (branch lists own only; director lists all; foreign id 404).

### Implementation

- [x] T064 [US5] Register `GRADE_UNLOCK` in 002's `config/admin_requests.php` (`decide_permission = marks.unlock_decide`, `enabled_in_ui=false`) and add `AdministrativeRequest::TYPE_GRADE_UNLOCK`.
- [x] T065 [US5] `app/Services/Marks/UnlockService.php` (+ `UnlockRequestService::createFromAppeal`): creates `administrative_requests` row directly (not `submit()`), `open_key` handling, decide via `AdministrativeRequestService::decide()` with unique-violation retry for `AD-` numbers, sets/clears `marks.unlock_request_id`, consume on re-lock, dispatches events, audits `UNLOCK_*`.
- [x] T066 [US5] `app/Http/Controllers/Api/Marks/UnlockRequestController.php` (`index`, `store`, `decide`, `cancel`) + routes `POST/GET /unlock-requests`, `POST /unlock-requests/{id}/decide|cancel`; `POST /sheets/{id}/reapprove` in `SheetApprovalController`.
- [x] T067 [US5] Make `MarkWriter` editability rule `status in {draft,returned} OR unlock_request_id IS NOT NULL` and dispatch `MarkChangedAfterApproval` when an approved cell changes.
- [x] T068 [P] [US5] Unlock inbox + request dialog `resources/views/marks/unlock-requests.blade.php` and cell action in the sheet view.

---

## Phase 8: User Story 6 - Central diploma entry, seat numbers, confidential numbers (P2)

### Tests first

- [x] T069 [P] [US6] `tests/Feature/Marks/SeatNumberTest.php`: branch generate is idempotent (second click changes nothing, US6.1); new student gets next sequence only; unique per `(year, scope, branch_key, level)`; forced unique collision (pre-inserted row / injected `UniqueConstraintViolationException`) retried up to 5 times via `SerialNumberAllocator::issueInt`, no `lockForUpdate`; two branches concurrently => no duplicates; central diploma numbers unique for the whole year and visible in branch sheets after `send-central` (US6.2, FR-027); Arabic-name ordering only on first run; mirror `student_enrollments.seat_number` written by the generator only; pattern PUT 422 once `locked_at` set; branch user cannot call `generate-central`.
- [x] T070 [P] [US6] `tests/Feature/Marks/DiplomaEntryTest.php`: branch user entering `DIPLOMA_EXAM` => 403 (US6.4); holder of `marks.enter_diploma` (DIR/HQX) saves with same validation, absence and audit, then central approval (US6.5).
- [x] T071 [P] [US6] `tests/Feature/Marks/ConfidentialNumberTest.php`: only `marks.confidential_manage` reads/enters; branch user 403 and the value never appears in any branch payload (US6.3); duplicate code in a year 422; no auto-generation endpoint (Q-004a); blind sheet mode shows the code instead of the name for the committee only; `CONFIDENTIAL_SET` audited.
- [x] T072 [P] [US6] `tests/Feature/Marks/MarksBranchIsolation_SeatsTest.php` for `/seats/*`, `/confidential*`.

### Implementation

- [x] T073 [US6] `app/Services/Marks/SeatNumberGenerator.php` (pattern tokens `{branch_code}{level}{year}{seq:N}{section}`, branch code from `branches.exam_center_code`, one IMMEDIATE transaction per (branch, level), `issueInt`, `SEAT_ISSUED` via `recordMany`, mirror to `student_enrollments.seat_number`).
- [x] T074 [US6] `app/Http/Controllers/Api/Marks/SeatNumberController.php`: `POST /seats/generate` (`marks.seats_branch`), `POST /seats/generate-central`, `POST /seats/send-central`, `GET/PUT /seats/pattern` (`marks.seats_central`; branch read `marks.seats_branch`).
- [x] T075 [P] [US6] `app/Http/Controllers/Api/Marks/ConfidentialNumberController.php` (`PUT /confidential/{enrollment}`, `GET /confidential`).
- [x] T076 [P] [US6] Diploma central entry + seats + confidential UI `resources/views/marks/diploma.blade.php`, `seats.blade.php`.

---

## Phase 9: User Story 7 - Entry only inside an open period (P2)

### Tests first

- [x] T077 [P] [US7] `tests/Feature/Marks/PeriodGatingTest.php`: closed period => 422 `period_closed` showing the end date (US7.1, SC-002 100%); inside window passes; exception for branch A opens A only (US7.2); applies to create, save, approve (each of the 10 `period_key`s covered by a data-driven case); approval after expiry blocked; mid-save expiry rejected without losing other sheets; `super_admin` bypass writes `PERIOD_OVERRIDE_USED`; no `AssessmentPeriod` symbol exists.
- [x] T078 [P] [US7] `tests/Feature/Marks/SecondRoundCellsTest.php`: with a fake `SheetRosterResolver` returning failed-subject pairs, only those cells exist/open when `SECOND_ROUND` is open (US7.3, FR-010); real binding is 005's.

### Implementation

- [x] T079 [US7] Wire `MarksPeriodGate` into `SheetFactory`, `MarkWriter` and `SheetStateMachine` (pass `levelOrder`; central actions are not branch-window gated unless the rule set says so) and expose `window_closes_at` on `GET /sheets/{id}`.
- [x] T080 [P] [US7] Period banner/countdown in `resources/views/marks/sheet.blade.php`.

---

## Phase 10: User Story 8 - Protected, complete audit (P2)

### Tests first

- [ ] T081 [P] [US8] `tests/Feature/Marks/AuditFieldsTest.php` (SC-005): each of the 13 event types writes actor, second-precision time, entity `enrollment:{id}/subject:{id}/sheet:{id}`, old, new, reason, request no., approver; draft edit has no request/approver, unlocked edit carries unlock reason + `UR-` + approver (US8.1/8.2); one entry per changed cell via `recordMany` with a contiguous `chain_seq` block and shared timestamp; unchanged cells yield none.
- [ ] T082 [P] [US8] `tests/Feature/Marks/AuditFailureRollbackTest.php` (US8.3): `MarksAuditor` test double throws on save / approve / return / unlock decide / seat issue / reapprove => mark values, sheet status, request status and seat rows unchanged and the user gets a clear error; no `SystemAuditTrail::log()` call in `app/Services/Marks` (static check).
- [ ] T083 [P] [US8] `tests/Feature/Marks/AuditChainTamperTest.php`: tamper one marks audit row in a test DB => `php artisan audit:verify-chain` reports the break (100% of simulated cases); audit rows survive deleting/unlocking marks (no cascade).
- [ ] T084 [P] [US8] `tests/Feature/Marks/AuditHistoryEndpointTest.php`: `GET /audit?enrollment=&subject=&sheet=` needs `marks.audit_view`; shows who changed, when, who approved (FR-025); other branch 404; branch roles without permission 403.

### Implementation

- [ ] T085 [US8] `app/Http/Controllers/Api/Marks/MarksAuditController.php` + route `GET /audit` (reads 001 audit store through a read-only query class `app/Services/Marks/MarkHistoryQuery.php`).
- [ ] T086 [P] [US8] History drawer in `resources/views/marks/sheet.blade.php` (visible only with `marks.audit_view`).
- [ ] T087 [US8] Audit review: confirm every write path in `app/Services/Marks/*` uses `MarksAuditor` inside the business transaction (checklist in PR; T082 enforces).

---

## Phase 11: User Story 9 - Legacy coexistence and the 23-branch load gate (P3)

### Tests first

- [x] T088 [P] [US9] `tests/Feature/Marks/LegacyCoexistenceTest.php`: legacy tables byte-identical after all 004 migrations (SC-007); `GET /legacy/years` and `/legacy/grades?year=&branch=` are SELECT-only (`LegacyGradeReader`), branch-scoped, labelled with the owning system (`academic_year_grade_systems`); legacy write routes remain under closed module `grading` (still 423); LEGACY year shows read-only banner, MARKS year new UI (US9.3).
- [x] T089 [P] [US9] `tests/Feature/Marks/MarksRouteInventoryTest.php`: enumerates every `/api/v1/marks/*` route and fails if any lacks `module.closed:marks_entry` or a `permission:` middleware, or has no isolation test registered (Constitution III); asserts no bulk-upload route exists (Q-004b).

### Implementation

- [x] T090 [US9] `app/Services/Marks/LegacyGradeReader.php` + `app/Http/Controllers/Api/Marks/LegacyGradesController.php` (`GET /legacy/years`, `/legacy/grades`), mapping per data-model "Legacy mapping" (derived legacy columns never mapped).
- [x] T091 [P] [US9] Write the reconciliation/ownership plan `specs/004-grade-entry-approval/legacy-ownership-plan.md` (year -> system table, how legacy grades are displayed, when a year may switch, FR-033).
- [ ] T092 [US9] Load harness `tests/Load/marks_load.php` + `tests/Load/README.md` + `tests/Load/seed_load_fixtures.php`: fixtures 23 branches x 500 enrollments x 3 levels x 12 subjects, 46 real sessions, `curl_multi`/`Http::pool`, run against a restored-backup copy under FrankenPHP with production config; not part of the default suite.
- [ ] T093 [US9] Implement scenarios in the harness with the gate thresholds (release blockers): **S1 sustained** 46 users x 10 min -> p95 save <= 1.5 s, p99 <= 3 s, 0% errors, busy retries <= 2% of requests; **S2 burst** 46 x 60-cell saves x 10 rounds -> p95 <= 5 s (SC-006), max <= 10 s, 0 lost/partial writes; **S3 mixed** (S1 + 23 branch approvals + 5 central + 10 seat generations of 500 + 5 unlock decisions) -> 0 duplicate seats, consistent approvals, p95 <= 5 s; **S4 conflict** (2 users x same 20 cells) -> exactly one winner per cell, loser 409 with current value, 0 silent overwrites; **S5 audit failure** (5% injected) -> failed saves leave 0 changed marks; approve/lock <= 2 s; seat generation of 500 <= 10 s.
- [ ] T094 [US9] Oracle + report in the harness: client-side ledger compared to 100% of cells; `audit:verify-chain` must pass; `COUNT(audit entries) == changed cells`; seat uniqueness; p50/p95/p99, retry counts, WAL size; report saved to `specs/004-grade-entry-approval/load-report-<date>.md` and attached to the release record. Re-run on any change to `MarkWriter` or the auditor.
- [ ] T095 [US9] Execute the load test on a restored prod backup copy and record pass/fail; failure to meet S2 after tuning triggers the documented PostgreSQL decision gate (plan R5.7), not a release.

---

## Phase 12: Polish and release

- [ ] T096 [P] Full-suite run `php artisan test --filter=Marks` plus the existing suite; fix regressions in `RolePermissionMatrixTest` / `BranchManagerPermissionsTest`.
- [ ] T097 Migration rehearsal (plan section "Migration rehearsal") on a restored prod backup: baseline counts + SHA-256 for `grade_batches, student_grades, grade_logs, system_audit_trails, students, courses`; `migrate --pretend`, `migrate` twice, < 30 s; hashes identical; permissions on `super_admin`; `audit:verify-chain` passes; rollback rehearsal (restore backup, old release boots). Keep report with the release.
- [ ] T098 [P] Add changelog version **2.9.0** to `database/seeders/SystemChangelogSeeder.php` (Arabic entry for grade entry & approval, module closed by default); one version per feature.
- [ ] T099 [P] Add SOP entries to `resources/views/dashboard/sections/procedures.blade.php`: sheet entry and the three modes, branch final approval, central approval/return, unlock request (director only, single cell), seat numbers, confidential numbers, opening the module (GM only after acceptance).
- [ ] T100 Make `tests/Feature/ReleaseVersionAndSopTest.php` pass for 2.9.0 (latest published version shown in sidebar; SOP present).
- [ ] T101 [P] Acceptance/open checklist `specs/004-grade-entry-approval/release-checklist.md`: gate G4 items (003 live, `FeatureSwitch` test green, load test report, >= 1 PUBLISHED rule version for the target year to OPEN, module stays closed until the GM opens it after acceptance, verified predeploy backup).
- [ ] T102 Run `quickstart.md` end to end on the restored copy (steps 1-8), including the manual SC-001 timing (40-student sheet entered, saved and review-printed in < 10 min) and SC-009.

---

## Dependencies and execution order

```
Phase 1 Setup
  -> Phase 2 Foundational (T005-T008 tests -> T009-T024)       [BLOCKS all stories]
       -> US1 (T025-T036)  MVP
            -> US2 (T037-T046)            needs MarkWriter/SheetFactory from US1
            -> US3 (T047-T054)            needs US1 (sheets/marks)
                 -> US4 (T055-T059)       needs US3 state machine
                 -> US5 (T060-T068)       needs US3 (lock) + US4 (central requeue)
            -> US7 (T077-T080)            needs US1 writer (gate class itself is T022)
            -> US6 (T069-T076)            needs US1 writer; diploma central approval needs US4
            -> US8 (T081-T087)            audit tests need US1 writer, US3, US5 paths
       -> US9 (T088-T095)                 legacy part needs only Foundational; load gate needs US1-US6
  -> Polish (T096-T102)
```

Cross-feature: 005 consumes `MarkReader`, `MarkSheet::isApproved`, `SheetRosterResolver`, `UnlockRequestService::createFromAppeal` and the events (T019, T030, T054, T065, T067); 006-008 only need the feature switch (T016). Order of the release train: 003 live -> 004 dark -> 005.

## Parallel opportunities

- Phase 2: T005-T008 together; T015/T016/T019/T020/T021/T022/T024 are independent files.
- Inside each story all `[P]` test tasks can be written in parallel; models/migrations T009-T014 are sequential only where one FK needs another table.
- After US1 + US3: US4, US6 (seats part), US7 and US9-legacy can proceed on different developers; US5 waits for US4 re-queue.
- T098, T099, T101 are independent of code tasks.

## MVP

Setup + Foundational + **US1** (+ US3 if the pilot must also lock sheets) delivers a demonstrable vertical slice: open sheet, enter raw marks within limits, optimistic concurrency, module closed by default. Because Principle VI forbids use of un-approved marks, the **smallest releasable increment is US1 + US2 + US3 + US4** (P1 stories) with the module still closed; US5-US9 follow before acceptance/opening (SC-004, SC-006 are acceptance gates).

## Counts

| Phase | Tasks |
|---|---|
| 1 Setup | 4 (T001-T004) |
| 2 Foundational | 20 (T005-T024) |
| 3 US1 | 12 (T025-T036) |
| 4 US2 | 10 (T037-T046) |
| 5 US3 | 8 (T047-T054) |
| 6 US4 | 5 (T055-T059) |
| 7 US5 | 9 (T060-T068) |
| 8 US6 | 8 (T069-T076) |
| 9 US7 | 4 (T077-T080) |
| 10 US8 | 7 (T081-T087) |
| 11 US9 | 8 (T088-T095) |
| 12 Polish | 7 (T096-T102) |
| **Total** | **102** |
