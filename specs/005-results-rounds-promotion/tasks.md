---
description: "Task list for 005-results-rounds-promotion (derived results, rounds, release gates, appeals, enrollment changes, insert-only rollover, year close)"
---

# Tasks: النتائج والأدوار والطعون والإعلان والترحيل السنوي (Results, Rounds & Promotion)

**Input**: `specs/005-results-rounds-promotion/` (spec.md, plan.md, research.md, data-model.md, contracts/results-api.md, contracts/internal-services.md, quickstart.md) and the authoritative `docs/studies-exams/INTEGRATION.md` (wins on any naming conflict; see analysis.md for the drift list).
**Release**: changelog **2.10.0** | migrations `2026_12_10_*` | module key `results_rollover` (closed by default via 004's `FeatureSwitch`) | API under `/api/v1` (`/results/*`, `/rounds/*`, `/releases/*`, `/appeals/*`, `/enrollment-changes/*`, `/rollover/*`, `/recompute-runs/*`) | envelope `{success,status,message,data?,errors?,code?}` | module closed = HTTP 423 `MODULE_CLOSED`.
**Tests**: REQUIRED. In every phase the test tasks come first and MUST fail before implementation starts.

## Format: `[ID] [P?] [Story] Description with exact path`

- **[P]** = different files, no dependency on an unfinished task in the same phase.
- **[USn]** = user story of spec.md (US1 compute, US2 rounds, US3 release/gates, US4 appeals, US5 exceptional/suspension/withdrawal, US6 enrollment-type change, US7 rollover + year close).
- Hard prerequisites (gate G5): 001 (`AuditLedger::record/recordMany`, `SerialNumberAllocator`, `BackupLedger::latestVerified()`, `AppendOnlyGuard`, `DeletionGuard`), 002 (`config/admin_requests.php`, `AdministrativeRequestService`, DIR role), 003 (`RuleEngine::evaluate`, `RuleSetSnapshot->policy`, `RuleSetResolver`, `EnrollmentLedger::createFollowUp/changeStatus/void`, `CentralResultsApproved`, `AcademicYearLifecycleService`, `YearCloseGuard`, `freezeVersion/freezeYear`, `student_enrollments` incl. `is_exceptional_year`, `created_by_decision_id`), 004 live (`MarkReader`, `SheetRosterResolver`, `UnlockRequestService::createFromAppeal`, events, `FeatureSwitch`).
- 005 never re-derives pass/fail/absence blocking/round eligibility: `RuleEngine::evaluate` (003) decides them; `EnrollmentProgressionEvaluator` only maps `LevelResult` + `EnrollmentFacts` + `YearPolicy` to `enrollment_results.outcome` (INTEGRATION 4.3).
- Decision kinds without a dedicated registry type (release approval, recompute approval, rollover run decision, year close/reopen) use the registered type `RESULTS_APPROVAL` with `payload.kind` (`RELEASE|RECOMPUTE|ROLLOVER|YEAR_CLOSE|YEAR_REOPEN`); the specific permission (`results.approve_release`, `results.recompute_approve`, `rollover.run`, `year.close`) is enforced by the 005 controller before calling `decide()` (see analysis A-07).

---

## Phase 1: Setup

- [x] T001 Create folders: `app/Models/Results/`, `app/Services/Results/`, `app/Services/Enrollment/`, `app/Services/Rollover/`, `app/Contracts/Results/`, `app/Http/Controllers/Api/Results/`, `app/Http/Controllers/Api/Rollover/`, `app/Http/Requests/Results/`, `resources/views/results/`, `tests/Feature/Results/`, `tests/Feature/Rollover/`, `tests/Unit/Results/`.
- [x] T002 Write `tests/Feature/Results/PrerequisiteContractsTest.php` (reflection): 001/002/003/004 symbols above exist with INTEGRATION signatures (`EnrollmentLedger::createFollowUp(StudentEnrollment, int, string, int, array)`, `RuleEngine::evaluate`, `CentralResultsApproved` payload incl. `?studyYearId,?branchId,?round,?releaseId`, `MarkReader::approvedMarksFor`, `BackupLedger::latestVerified`, `YearCloseGuard`, `FeatureSwitch`); fails with "gate G5 not met".
- [x] T003 [P] Test base + fixtures `tests/Feature/Results/ResultsTestCase.php` and `database/factories/Results/*`: two academic years with different `YearPolicy` (absence limit `{REGULAR:4,INTISAB:3}` vs 3, `excused_absence_treatment` SECOND_ROUND vs SPECIAL_EXAM, `fail_outcome`, `appeals{max_subjects:3,deadline_days:3,day_counting}`, `supplementary`, `repeat`, `registration_age.intisab_min_age` 22 vs 19), branch A/B with 6 enrollments each (all pass, one fail, 4 unexcused absences, excused absence, fail in round 2, level-3 pass), approved 004 sheets via factories, users per permission, DIR/HQX/BM/BEO roles. Reuse the existing Tripoli branch_manager QA account for manual checks.
- [x] T004 [P] Register 005 audit event types in `config/audit.php`: `RESULT_COMPUTED, RESULT_STALE, RESULT_RECOMPUTED, RECOMPUTE_APPROVED, RELEASE_BRANCH_READY, RELEASE_CENTRAL_APPROVED, RELEASE_ANNOUNCED, ROUND_ASSIGNED, ROUND_ASSIGNMENT_CANCELLED, APPEAL_FILED, APPEAL_REVIEWED, APPEAL_DECIDED, ENROLLMENT_CHANGE_REQUESTED, ENROLLMENT_CHANGE_APPROVED, ENROLLMENT_CHANGE_REJECTED, ENROLLMENT_CHANGE_APPLIED, ROLLOVER_PLANNED, ROLLOVER_STARTED, ROLLOVER_ITEM_DONE, ROLLOVER_ITEM_ERROR, ROLLOVER_COMPLETED, ROLLOVER_REVERTED, YEAR_CLOSED, YEAR_REOPENED`.
- [x] T005 [P] Pre-flight snapshot script `tests/Support/Fingerprint.php` (ordered-dump SHA-256 of `students`, `student_enrollments`, `grade_batches`, `student_grades`, `administrative_requests`, `administrative_decisions`, `system_audit_trails`) reused by migration, rollover and rehearsal tests (SC-011, SC-007-style checks).

---

## Phase 2: Foundational (blocks every story)

### Tests first

- [x] T006 [P] `tests/Feature/Results/ResultsMigrationsTest.php`: idempotent twice-run (`hasTable/hasColumn`), all FKs `restrictOnDelete`, unique indexes (`enrollment_results (enrollment_id, round)`, `subject_results (enrollment_id, subject_id, round)`, `result_releases (branch_id, academic_year_id, round)`, `appeals.appeal_number`/`open_key`, `enrollment_change_requests.request_number`/`open_key`/`suspension_once_key`, `rollover_runs (branch_id, from_year_id, to_year_id)`, `rollover_items.source_enrollment_id`/`target_enrollment_id`), `rule_set_version_id/engine_version/inputs_hash` NULLABLE and `source` default `COMPUTED` on both result tables, `down()` refuses with rows, the 17 permissions exist and are attached to `super_admin` in the same migration, `rollover_v2` setting seeded, fingerprint of existing tables unchanged, no change to `student_enrollments` columns.
- [x] T007 [P] `tests/Feature/Results/ResultsPermissionMatrixTest.php`: the 17 codes (`results.view/compute/request_release/approve_release/announce`, `appeals.file/review/decide`, `enrollment_changes.request/apply_suspension/decide`, `rollover.plan/run/override`, `year.close`, `results.recompute_request/recompute_approve`) with INTEGRATION default roles (BM, BEO, DIR, HQX); `hq_it_office` holds none; `results.rollover_override` / `results.close_year` do NOT exist (typos).
- [x] T008 [P] `tests/Feature/Results/ResultsPortabilityTest.php`: static scan of `app/Services/Results|Enrollment|Rollover`, `app/Models/Results`, 2026_12_10 migrations for `INSERT OR`, `json_extract`, `PRAGMA`, `lockForUpdate`, enums/CHECK; unique violations are caught, never ignored by SQL.
- [x] T009 [P] `tests/Feature/Results/ResultsModelGuardsTest.php`: `year_closing_events` append-only (no update/delete); all branch-owned models (`SubjectResult, EnrollmentResult, RoundAssignment, ResultRelease, Appeal, EnrollmentChangeRequest, RolloverRun, RolloverItem`) use `BelongsToBranch`; DeletionGuard refuses deleting results/enrollment rows.

### Implementation

- [x] T010 `database/migrations/2026_12_10_000001_create_results_tables.php`: `subject_results`, `enrollment_results` per data-model (+ `source`, nullable `rule_set_version_id/engine_version/inputs_hash`, `round` column with FIRST|SECOND|SPECIAL|SUPPLEMENTARY|FINAL).
- [x] T011 `database/migrations/2026_12_10_000002_create_rounds_and_releases_tables.php`: `round_assignments`, `round_assignment_subjects`, `result_releases`.
- [x] T012 `database/migrations/2026_12_10_000003_create_appeals_tables.php`: `appeals` (`open_key`), `appeal_subjects`.
- [x] T013 `database/migrations/2026_12_10_000004_create_enrollment_change_requests_table.php` (`open_key`, `suspension_once_key`, `payload` json, `administrative_request_id` restrict).
- [x] T014 `database/migrations/2026_12_10_000005_create_rollover_tables.php`: `rollover_runs`, `rollover_items` (unique `source_enrollment_id`, unique `target_enrollment_id`, `source_fingerprint`).
- [x] T015 `database/migrations/2026_12_10_000006_create_recompute_and_year_closing_tables.php`: `result_recompute_runs`, `year_closing_events` + AppendOnlyGuard triggers (001 helper).
- [x] T016 `database/migrations/2026_12_10_000007_seed_results_permissions_and_settings.php`: 17 permissions -> `super_admin` + INTEGRATION default roles (`Role::where('name','hq_studies_exams_office_director')->firstOrFail()`; optional roles skip with a log line); seeds setting `rollover_v2 = 1`.
- [x] T017 [P] Models in `app/Models/Results/`: `SubjectResult, EnrollmentResult, RoundAssignment, RoundAssignmentSubject, ResultRelease, ResultRecomputeRun, Appeal, AppealSubject, EnrollmentChangeRequest, RolloverRun, RolloverItem, YearClosingEvent` (string status consts, `BelongsToBranch` on branch-owned, `AppendOnly` on `YearClosingEvent`).
- [x] T018 [P] Events in `app/Events/`: `ResultsComputed(academicYearId, branchId, round, enrollmentIds[])`, `BranchResultsFinalized(academicYearId, branchId, round, releaseId, studyLevelIds[])`, `ResultsChanged(academicYearId, branchId, ?studyLevelId, round, enrollmentIds[], cause)`, `ReleaseAnnounced`, `RolloverCompleted(runId)`, `YearClosed(academicYearId)`. `CentralResultsApproved` is 003's class and is only dispatched here.
- [x] T019 Register request types in 002's `config/admin_requests.php` + constants in `app/Models/AdministrativeRequest.php`: `RESULTS_APPROVAL` (`decide_permission = results.approve_release`), `ENROLLMENT_SUSPENSION`, `ENROLLMENT_RESUME`, `FILE_WITHDRAWAL`, `NEXT_YEAR_TYPE_CHANGE` (`decide_permission = enrollment_changes.decide`); `EXCEPTIONAL_YEAR` stays 002's type (`admin_requests.decide.exceptional_year`) and 005 supplies its handler. Decision numbers keep unique-violation retry through 001's allocator.
- [x] T020 [P] `app/Contracts/Results/ResultsReadModel.php` (INTEGRATION 2: `centralApproved`, `forDocument`, `slice`, `subjectRows`; `ResultRow` fields incl. `source`, `stat_outcome`, `approval_state`) and binding to `app/Services/Results/EloquentResultsReadModel.php` in `app/Providers/AppServiceProvider.php` (implementation in US1/US3).
- [x] T021 Route skeleton in `routes/api.php` under `/api/v1` with `auth`, `module.closed:results_rollover`, per-route `permission:<code>`.
- [x] T022 [P] Append 005 rows to 001's `config/deletion_guard.php`: `enrollment_results`, `subject_results`, `rollover_items`, `appeals`.
- [x] T023 [P] `app/Services/Results/Dto/` value objects: `AbsenceFacts`, `EnrollmentFacts` (previous enrollments' results, `is_exceptional_year`, level order, `annual_status`), `YearOutcome` (outcome, reasons[], round_assignments[], consecutive_fails), `Incomplete`, `ComputeReport`.
- [x] T024 Update `tests/Feature/RolePermissionMatrixTest.php` and `tests/Feature/BranchManagerPermissionsTest.php` for the 17 new codes.

**Checkpoint**: migrations idempotent, module closed on a clean DB, no change to existing table fingerprints.

---

## Phase 3: User Story 1 - Compute results with the rule engine (P1) MVP

**Goal**: derived, recomputable, snapshot-bound results; nobody types a result; Q-003b recompute with preview.

### Tests first

- [x] T025 [P] [US1] `tests/Unit/Results/EnrollmentProgressionEvaluatorTest.php` (table-driven, DB-free, two years' policies): `PASSED & level<3 -> PROMOTED`, `PASSED & level 3 -> GRADUATED`, `SECOND_ROUND_ELIGIBLE -> SECOND_ROUND`, `SPECIAL_EXAM_ELIGIBLE -> SPECIAL_EXAM`, `NOT_ELIGIBLE_ABSENCE | REPEAT_YEAR -> REPEAT`, `INCOMPLETE -> not stored`; consecutive fails count; Intisab-conversion / exceptional-year suggestion from `repeat.*`; the evaluator never reads absence or pass/fail itself (feeding contradictory facts does not change the `LevelResult` mapping).
- [x] T026 [P] [US1] `tests/Feature/Results/ResultComputationTest.php`: uses approved marks only (`MarkReader`), calls `RuleEngine::evaluate`, stores `rule_set_version_id`, `engine_version`, `inputs_hash`, per-subject outcome/percentage/grade band and raise/rounding detail (US1.1/1.2); old year recomputed with its own rule set (US1.3, FR-004); unapproved sheet => no final row and `incomplete:[{enrollment_id, missing_subjects}]` (US1.4, FR-002); blind student computed on 11 subjects (US1.5); idempotent upsert with audit old->new; no endpoint accepts a result value (route inventory assertion, Principle V).
- [x] T027 [P] [US1] `tests/Feature/Results/ResultStalenessTest.php`: `MarkChangedAfterApproval` flips rows to `STALE` + `RESULT_STALE` audit; `SheetCentralApproved` triggers an attempt to compute; recompute restores `COMPUTED`; `inputs_hash` changes with marks/absences/type/exemptions/policy hash.
- [x] T028 [P] [US1] `tests/Feature/Results/PolicyDrivenResultsTest.php` (SC-001/SC-002): changing only the `YearPolicy` data (absence limit 4->3, excused treatment, fail_outcome) changes computed decisions with no code change, over >= 2 years and every configurable rule.
- [x] T029 [P] [US1] `tests/Feature/Results/ResultsReadModelTest.php`: `centralApproved`, `forDocument`, `slice`, `subjectRows`; `stat_outcome` (PASSED|FAILED|ABSENT|ABSENT_EXCUSED|TRANSFERRED|PENDING) and `approval_state` (PRELIMINARY while release `BRANCH_READY`, APPROVED for `CENTRAL_APPROVED|ANNOUNCED`) derived once here; `source` carried; imported rows with NULL version/hash readable.
- [x] T030 [P] [US1] `tests/Feature/Results/RecomputeRunTest.php` (Q-003b): no automatic recompute on a new rule version; `POST /recompute-runs` creates a PREVIEWED run with before/after counts and per-branch breakdown; approve needs `results.recompute_approve` and a `RESULTS_APPROVAL` decision (payload kind RECOMPUTE); apply is chunked, updates `rule_set_version_id`, audits old/new per enrollment, dispatches `ResultsChanged(cause=RECOMPUTE)`; no scheduler/listener can start one; closed year rejected; request vs approve permissions separated.
- [x] T031 [P] [US1] `tests/Feature/Results/ResultsListingTest.php` + `ResultsIsolationTest.php`: `GET /results` returns `consecutive_fails` (UI colour flag, FR-033/SC-008), filters by level/outcome; for `/results/compute`, `/results`, `/results/enrollments/{id}`, `/recompute-runs*`: own branch ok, foreign branch 404, missing permission 403, module closed 423.

### Implementation

- [x] T032 [US1] `app/Services/Results/EnrollmentProgressionEvaluator.php` (pure mapper, no DB, never re-derives pass/fail/absence/eligibility).
- [x] T033 [US1] `app/Services/Results/ResultComputationService.php` (`computeForEnrollment`, `computeBranch` in chunks of 50 per IMMEDIATE tx, `AuditLedger::recordMany` per chunk, builds `StudentMarks` from `MarkReader`, `inputs_hash` canonicalisation) + `app/Services/Results/YearPolicyReader.php` (reads `RuleSetSnapshot->policy` canonical paths only).
- [x] T034 [US1] Listeners `app/Listeners/Results/MarkChangedAfterApprovalListener.php`, `SheetCentralApprovedListener.php` (idempotent) registered in `app/Providers/EventServiceProvider.php`.
- [x] T035 [US1] `app/Http/Controllers/Api/Results/ResultController.php`: `POST /results/compute`, `GET /results`, `GET /results/enrollments/{id}` (+ `consecutive_fails`).
- [x] T036 [US1] `app/Services/Results/EloquentResultsReadModel.php` implementation (T029).
- [x] T037 [US1] `app/Services/Results/RecomputePreviewService.php` + `app/Http/Controllers/Api/Results/RecomputeRunController.php` (`POST /recompute-runs`, `/recompute-runs/{id}/approve`, `/apply`) + CLI `app/Console/Commands/ResultsRecompute.php` (`results:recompute {run}`).
- [x] T038 [P] [US1] Blade results list + enrollment detail with consecutive-fail colouring `resources/views/results/index.blade.php`, `show.blade.php`.

**Checkpoint**: a branch's approved marks produce reproducible results; MVP slice.

---

## Phase 4: User Story 2 - Second round, special exam, supplementary (P1)

### Tests first

- [ ] T039 [P] [US2] `tests/Feature/Results/RoundAssignmentTest.php`: assignments computed only from approved FIRST results; reasons `FAILED|EXCUSED_ABSENCE|POLICY_SUPPLEMENTARY`; absence 4 blocks round 2 for REGULAR, 3 blocks INTISAB (US2.1/2.2, same code with changed setting); excused absence routes to SECOND or SPECIAL per policy (US2.3/2.4); `PROPOSED -> CONFIRMED` via `POST /rounds/assignments/confirm`; recompute cancels (status `CANCELLED`) never deletes and keeps marks flagged.
- [ ] T040 [P] [US2] `tests/Feature/Results/RoundSheetRosterTest.php`: `RoundSheetRosterResolver` bound over 004's interface returns exactly confirmed (enrollment, subject) pairs; a SECOND/SPECIAL sheet created through 004 has marks only for those subjects (004 FR-010); SPECIAL sheet follows 004 approval path (central by rule); SUPPLEMENTARY sheet impossible while `supplementary.enabled=false`, and when enabled respects `supplementary.max_subjects` (US2.6).
- [ ] T041 [P] [US2] `tests/Feature/Results/SecondRoundOutcomeTest.php`: computing round `SECOND` with `second_round.fail_outcome` default (`REPEAT_YEAR_ANY_FAIL`) => REPEAT; alternative values change the outcome (US2.5, D3); consolidated `FINAL` row written for rollover; absence counter respects `ABSENT_EXCUSED` vs `ABSENT_UNEXCUSED` from 004 marks.
- [ ] T042 [P] [US2] `tests/Feature/Results/RoundsIsolationTest.php` for `/rounds/assignments*`.

### Implementation

- [ ] T043 [US2] `app/Services/Results/RoundAssignmentService.php` (propose from `LevelResult` + evaluator, confirm, cancel on recompute, audit `ROUND_ASSIGNED/ROUND_ASSIGNMENT_CANCELLED`).
- [ ] T044 [US2] `app/Services/Results/RoundSheetRosterResolver.php` + container binding replacing 004's default for non-FIRST rounds.
- [ ] T045 [US2] Extend `ResultComputationService` for rounds SECOND/SPECIAL/SUPPLEMENTARY and the `FINAL` consolidated row.
- [ ] T046 [US2] `app/Http/Controllers/Api/Results/RoundAssignmentController.php` (`GET /rounds/assignments`, `POST /rounds/assignments/confirm`, `results.compute`) + Blade `resources/views/results/rounds.blade.php`.

---

## Phase 5: User Story 3 - Release states, announcement and the central-approval gate (P1)

### Tests first

- [ ] T047 [P] [US3] `tests/Feature/Results/ResultGateMatrixTest.php` (SC-003): 6 capabilities (`GENERAL_SHEET, PASS_FAIL_LISTS, SUCCESS_SHEETS, OFFICIAL_DOCUMENTS, ROLLOVER, APPEAL_FILING`) x 4 states (`NONE, BRANCH_READY, CENTRAL_APPROVED, ANNOUNCED`) x own/foreign branch: allow/deny exactly per data-model; `gate_denied` 422 payload `{capability, release_state, required_state}`; `APPEAL_FILING` also denied after the deadline; `ResultGate::allows/assert` callable by 006/008 (contract test with a stub consumer).
- [ ] T048 [P] [US3] `tests/Feature/Results/ReleaseFlowTest.php`: `POST /releases/request` needs all required sheets approved (`BRANCH_READY`, fires `BranchResultsFinalized`); general sheet delivered at BRANCH_READY while lists/success sheets are 403/422 (US3.1); `approve-central` (`results.approve_release`) closes observations, freezes the rule-set version (`freezeVersion`), issues `AD-` decision (type `RESULTS_APPROVAL`, kind RELEASE), dispatches 003's `CentralResultsApproved` with `academicYearId, approvalRef, approvedBy, approvedAt, studyYearId, branchId, round, releaseId`; announce only by `results.announce` after central approval, sets `announced_at/by`, `appeal_deadline_at`, snapshots `appeal_days/max_subjects` (US3.4); forward-only, no skipping; foreign-branch approve 404.
- [ ] T049 [P] [US3] `tests/Feature/Results/AppealDeadlineCountingTest.php`: `appeals.day_counting` `ANNOUNCEMENT_IS_DAY_1` (seeded editable draft, C-3) vs `NEXT_DAY` vs `WORKING_DAYS` (skips non-working days) produce different `appeal_deadline_at`, no hard-coded default in code; stored value is displayed; policy of that year governs.
- [ ] T050 [P] [US3] `tests/Feature/Results/ReleaseIsolationTest.php` for every `/releases/*` route (own ok / foreign 404 / no permission 403 / module closed 423); central board HQ-only.

### Implementation

- [ ] T051 [US3] `app/Services/Results/ResultGate.php` (`allows/assert`, `GateDenied`) + middleware `app/Http/Middleware/ResultGateMiddleware.php` alias `result.gate:<capability>` registered in `bootstrap/app.php`.
- [ ] T052 [US3] `app/Services/Results/ReleaseService.php` (`request`, `approveCentral`, `announce`; each transition in one IMMEDIATE transaction with `AuditLedger`, events `BranchResultsFinalized`, `CentralResultsApproved`, `ReleaseAnnounced`, `ResultsChanged` where relevant; marks results `APPROVED`).
- [ ] T053 [US3] `app/Http/Controllers/Api/Results/ReleaseController.php`: `POST /releases/request`, `GET /releases/general-sheet`, `GET /releases/lists`, `GET /releases/success-sheets`, `POST /releases/{id}/approve-central`, `POST /releases/{id}/announce`, `GET /releases/central-board` (list payloads are JSON from `ResultsReadModel`; printing/PDF is 006).
- [ ] T054 [P] [US3] Blade central board + branch release page `resources/views/results/releases.blade.php`.

---

## Phase 6: User Story 4 - Appeals (P2)

### Tests first

- [ ] T055 [P] [US4] `tests/Feature/Results/AppealFilingTest.php`: day-4 filing rejected `deadline_passed` (US4.1); 4th subject rejected `limit_exceeded`, first 3 accepted (US4.2); passed subject `not_failed_subject` (US4.3); release must be ANNOUNCED for that round; round FIRST or SECOND; one open appeal per (enrollment, round) (`open_key`); other year with other limits judged by its own policy (US4.6); number `AP-YYYY-nnnnnn` via `SerialNumberAllocator`, concurrent filing no duplicate.
- [ ] T056 [P] [US4] `tests/Feature/Results/AppealReviewTest.php`: three-way comparison per subject (inside vs outside paper, system vs paper, system vs teacher sheet); report upload content-validated, stored in the private vault, never public; statuses `FILED -> UNDER_REVIEW -> ESCALATED -> DECIDED`; reaches central board (US4.4); `appeals.review` vs `appeals.decide` separation.
- [ ] T057 [P] [US4] `tests/Feature/Results/AppealCorrectionTest.php` (SC-004): `CORRECTION` calls `UnlockRequestService::createFromAppeal` (origin APPEAL) and never updates marks directly (US4.5, FR-019); after `UnlockCycleCompleted` the single-enrollment recompute runs with the SAME rule-set version, audited, `ResultsChanged(cause=APPEAL|UNLOCK)`, lists refreshed; result after announcement but before rollover is corrected and audited.
- [ ] T058 [P] [US4] `tests/Feature/Results/AppealsIsolationTest.php` for `/appeals*`.

### Implementation

- [ ] T059 [US4] `app/Services/Results/AppealService.php` (validation, review, report, decide, unlock hook, listener for `UnlockCycleCompleted`).
- [ ] T060 [US4] `app/Http/Controllers/Api/Results/AppealController.php`: `POST /appeals` (`appeals.file` + `result.gate:APPEAL_FILING`), `PUT /appeals/{id}/review`, `POST /appeals/{id}/submit-report`, `POST /appeals/{id}/decide`.
- [ ] T061 [P] [US4] Blade appeal form + review sheet `resources/views/results/appeals.blade.php`.

---

## Phase 7: User Story 5 - Exceptional year, suspension, resume, withdrawal (P2)

### Tests first

- [ ] T062 [P] [US5] `tests/Feature/Results/EnrollmentChangeWorkflowTest.php`: submit -> `PENDING_HQ` -> `decide` issues `AD-` and still no effect -> `apply` creates/changes enrollment and consumes the approval (single use); no effect before approval for every type (US5.6, FR-025); decision permission per type: SUSPENSION/RESUME/WITHDRAWAL/NEXT_YEAR_TYPE_CHANGE need `enrollment_changes.decide`, EXCEPTIONAL_YEAR needs `admin_requests.decide.exceptional_year`; concurrent decisions yield unique numbers (SC-010).
- [ ] T063 [P] [US5] `tests/Feature/Results/ExceptionalYearTest.php`: only for a REGULAR student who failed in the second year; approval creates a new enrollment with `is_exceptional_year=true`, `created_by_decision_id`, `source=PROMOTION` via `EnrollmentLedger::createFollowUp` (US5.1); count and `then=CONVERT_TO_INTISAB` from `repeat.exceptional_year`; student invisible next year before approval.
- [ ] T064 [P] [US5] `tests/Feature/Results/SuspensionResumeWithdrawalTest.php`: suspension only inside `enrollment_changes.suspension_window_days` of year start else 422 (US5.2); branch exams head performs the final application after HQ approval; `annual_status=SUSPENDED` via `EnrollmentLedger::changeStatus`; year not counted toward the max; second suspension 422 (`suspension_once_key`, US5.3); resume creates a new enrollment at the SAME level (US5.4); withdrawal of REGULAR => `DISCONTINUED` with reason, INTISAB unaffected (US5.5); request rejected while the student's result is under review (open appeal) or previous-year rollover incomplete (`RolloverGate`); duplicate open request 422 (`open_key`).
- [ ] T065 [P] [US5] `tests/Feature/Results/EnrollmentChangesIsolationTest.php` for `/enrollment-changes*`.

### Implementation

- [ ] T066 [US5] `app/Services/Enrollment/EnrollmentChangeService.php` (`submit/decide/apply`, adapter over `AdministrativeRequestService`, creates `administrative_requests` row directly, `consume()` on apply, `EnrollmentLedger` for all enrollment writes).
- [ ] T067 [US5] `app/Http/Controllers/Api/Results/EnrollmentChangeController.php`: `POST /enrollment-changes`, `POST /{id}/decide`, `POST /{id}/apply`, `GET /enrollment-changes`, `GET /enrollment-changes/suggested`.
- [ ] T068 [P] [US5] Blade request forms/inbox `resources/views/results/enrollment-changes.blade.php`.

---

## Phase 8: User Story 6 - Enrollment-type change and Intisab age (P2)

### Tests first

- [ ] T069 [P] [US6] `tests/Feature/Results/TypeChangeTest.php`: planner creates `SUGGESTED` `NEXT_YEAR_TYPE_CHANGE` (`origin=AUTO_SUGGESTED`) after two consecutive fails / two dropouts / fail+dropout WITHOUT age check (US6.1, FR-026); nothing changes until branch submits and HQ approves (no silent blocking); manual REGULAR->INTISAB and INTISAB->REGULAR need approval + `AD-`, previous type kept in history (US6.3/6.4); request refused while previous-year rollover incomplete (US6.5); Intisab enrollment is created anew each year by rollover (FR-029, see analysis A-10).
- [ ] T070 [P] [US6] `tests/Feature/Results/IntisabAgeRuleTest.php` (Q-005b): `registration_age.intisab_min_age` read from the TARGET year's policy: 19-year-old accepted in a year with 19, rejected in a year with 22 unless central exception (US6.2); existing enrollments never re-evaluated; `AdmissionRulesService` (002) now reads the target-year policy.
- [ ] T071 [P] [US6] `tests/Feature/Results/TypeChangeIsolationTest.php` (suggested list scoped to branch).

### Implementation

- [ ] T072 [US6] Auto-suggestion producer in `app/Services/Rollover/RolloverPlanner.php` hook `SuggestTypeChange` + manual conversion in `EnrollmentChangeService::NEXT_YEAR_TYPE_CHANGE` handler (creates the next-year enrollment through `EnrollmentLedger::createFollowUp` with the new type).
- [ ] T073 [US6] Modify `app/Services/AdmissionRulesService.php` (002) to read `registration_age.intisab_min_age` from the target academic year's `YearPolicy` (fallback to current behaviour when no PUBLISHED policy), with its existing tests kept green.

---

## Phase 9: User Story 7 - Annual rollover, reconciliation, movement gate, year close (P1)

**Goal**: insert-only, idempotent, resumable per-branch rollover with reconciliation, and year closing.
**Independent test**: approved branch rolls over; killed mid-run and resumed with no duplicates; reconciliation balances; sources unchanged.

### Tests first

- [ ] T074 [P] [US7] `tests/Feature/Rollover/RolloverPlannerTest.php`: dry run is read-only except `rollover_items`; outcome matrix PROMOTE / REPEAT / GRADUATE (no new enrollment) / BLOCKED / EXCEPTIONAL / RESUME / DEFER; BLOCKED reasons `NOT_CENTRAL_APPROVED, INCOMPLETE, OPEN_APPEAL, PENDING_CHANGE_REQUEST, TWO_CONSECUTIVE_FAILS` (unless an approved EXCEPTIONAL_YEAR decision, US7.2/7.3), `DROPOUT`; unknown history for pre-system years => not blocked and flagged (C-17); central approval absent => whole branch refused (US7.4, FR-015).
- [ ] T075 [P] [US7] `tests/Feature/Rollover/RolloverExecutorTest.php`: per item `EnrollmentLedger::createFollowUp` (INSERT only, `previous_enrollment_id`, `source=PROMOTION`); source rows keep every immutable field (`tests/Support/Fingerprint.php`) and only `annual_status` moves through `EnrollmentLedger::changeStatus` to `PROMOTED|HELD_BACK|FAILED|GRADUATED` (fingerprint excludes status columns, see analysis A-05); chunks of 25 per IMMEDIATE tx; one item error => savepoint rollback, status ERROR, run continues (FR-039); `retry` handles one student (US edge case); `exceptional` creates `is_exceptional_year` enrollment; unique violation on `uq_enrollment_student_year_active` or `rollover_items.source_enrollment_id` treated as done only after verifying the existing target matches.
- [ ] T076 [P] [US7] `tests/Feature/Rollover/RolloverIdempotencyResumeTest.php` (FR-038): run twice => 0 duplicate enrollments, same counts; an injected exception/process-abort between chunks leaves a consistent state and `advance` resumes from PENDING items only; two parallel `advance` calls on one run do not double-create; a 500-enrollment fixture finishes < 5 min (SC-005) with typical target < 60 s (asserted in `RolloverPerformanceTest`).
- [ ] T077 [P] [US7] `tests/Feature/Rollover/RolloverStartPreconditionsTest.php`: `start` needs `ResultGate ROLLOVER` true, `BackupLedger::latestVerified()` <= 24 h (path, sha256, taken_at stored on the run; older/missing => 422 `blocked`), target year exists and not closed, no other RUNNING run for the branch, `rollover.run` permission, decision `RESULTS_APPROVAL` kind ROLLOVER recorded; `cancel` only before any DONE item; `pause/advance` bounded to ~4 s per call.
- [ ] T078 [P] [US7] `tests/Feature/Rollover/ReconciliationTest.php` (SC-006/SC-011): identity `source_total = promoted + repeated + graduated + exceptional + resumed + deferred + blocked + errors + skipped`; cross-check with `enrollment_results`; targets = promoted + repeated + exceptional + resumed; no student with two enrollments in `to_year`; `COMPLETED` only when it balances and errors = 0 else `COMPLETED_WITH_ERRORS`; an injected discrepancy is highlighted; report stored on the run and printable.
- [ ] T079 [P] [US7] `tests/Feature/Rollover/RolloverGateMovementTest.php` (SC-009, FR-036): `RolloverGate::assertStudentMovable` called from `StudentController` update/transfer/enrollment-type endpoints rejects any movement for a student whose previous-year enrollment has no DONE item; terminal states (graduated, withdrawn) ignored; per-student exception via central decision; branch-level bypass only with `rollover.override`, audited.
- [ ] T080 [P] [US7] `tests/Feature/Rollover/OverdueWarningTest.php`: `rollover:warn-overdue` creates one `BranchNotice` per overdue branch per day (`last_warned_at`), none for COMPLETED, HQ `GET /rollover/overdue` lists them (US7.6); one branch late does not affect another.
- [ ] T081 [P] [US7] `tests/Feature/Rollover/LegacyRolloverGuardTest.php`: with `rollover_v2=1`, `POST /settings/progression/execute` (`SettingsController::executeStudentProgression`) returns **410** and mutates nothing; code is not deleted; with the flag off the old behaviour is reachable (documented as unsupported, K-10).
- [ ] T082 [P] [US7] `tests/Feature/Rollover/RolloverRevertTest.php`: `revert` (`rollover.override`) only before any marks/results exist in the target year; voids target enrollments (`voided_at`, `void_reason`; never deletes), items `REVERTED`, source statuses restored, audited; refused otherwise.
- [ ] T083 [P] [US7] `tests/Feature/Rollover/YearCloseTest.php`: close needs every branch run COMPLETED or a central decision listing exceptions (`basis ALL_ROLLED|CENTRAL_DECISION`); delegates the lifecycle write to `AcademicYearLifecycleService` (003) and 005 binds `YearCloseGuard`; closed year: rule-set frozen, new compute/recompute rejected, rollover FROM it refused, 004 refuses creating new sheets (existing edits only via unlock); reopen needs `year.close` + reason + decision and appends an event; `year_closing_events` append-only; nothing deleted (US7.8).
- [ ] T084 [P] [US7] `tests/Feature/Rollover/RolloverIsolationTest.php`: every `/rollover/*` route: own branch ok (BM only own branch for plan/run), foreign 404, no permission 403, IT role 403, module closed 423.
- [ ] T085 [P] [US7] `tests/Feature/Rollover/ConsecutiveFailFlagTest.php` (SC-007/SC-008): 100% of students failing two consecutive years carry `consecutive_fails=2` in branch and central lists and are never rolled without an approved exceptional decision.

### Implementation

- [ ] T086 [US7] `app/Services/Rollover/RolloverPlanner.php` (read-only dry run, writes `rollover_items`, fingerprints) and `app/Services/Rollover/RolloverGate.php`.
- [ ] T087 [US7] `app/Services/Rollover/RolloverExecutor.php` (`advance($run, $maxMillis = 4000)`, chunk 25, savepoint per item, `recordMany` per chunk, SQLite busy retry via the shared `app/Support/Database/BusyRetry.php` created by 004 T021).
- [ ] T088 [US7] `app/Services/Rollover/ReconciliationReporter.php` (identity, cross-checks, fingerprint verification, printable view).
- [ ] T089 [US7] `app/Http/Controllers/Api/Rollover/RolloverController.php`: `POST /rollover/runs`, `GET /rollover/runs/{id}`, `/items`, `POST /start|/advance|/pause|/cancel`, `POST /rollover/items/{id}/retry|/exceptional`, `GET /rollover/runs/{id}/reconciliation`, `POST /rollover/runs/{id}/revert`, `GET /rollover/overdue`.
- [ ] T090 [US7] `app/Http/Controllers/Api/Rollover/YearCloseController.php`: `POST /rollover/years/{id}/close|reopen` + `app/Services/Rollover/YearCloseGuardImpl.php` bound to 003's `YearCloseGuard` + `YearClosingEvent` writes.
- [ ] T091 [P] [US7] Commands `app/Console/Commands/RolloverRun.php` (`rollover:run {run}`), `RolloverWarnOverdue.php`, scheduled daily in `routes/console.php` (no queue worker dependency, O-1).
- [ ] T092 [US7] Hooks calling `RolloverGate::assertStudentMovable()` in `app/Http/Controllers/Api/StudentController.php` (update, transfer, enrollment-type change paths) without changing other behaviour.
- [ ] T093 [US7] Guard `SettingsController::executeStudentProgression` (`app/Http/Controllers/Api/SettingsController.php`, route `/settings/progression/execute`) to return 410 while `rollover_v2` is on (a `previewStudentProgression` route, if present, likewise); code kept.
- [ ] T094 [US7] 004 cross-feature: make 004's `SheetFactory` refuse new sheets for a CLOSED year via 003 lifecycle state (one guarded call + test in `tests/Feature/Marks/`), or record as a 004 follow-up if 004 is already released.
- [ ] T095 [P] [US7] Blade rollover console (plan, progress, blocked list with reasons, two-consecutive-fail rows coloured, reconciliation print, overdue board) `resources/views/results/rollover.blade.php`.
- [ ] T096 [US7] `tests/Feature/Rollover/RolloverPerformanceTest.php` (500 enrollments, assert < 5 min hard, log time against the 60 s target).

---

## Phase 10: Polish, rehearsal and release

- [ ] T097 [P] Route inventory test `tests/Feature/Results/ResultsRouteInventoryTest.php`: every new route has `module.closed:results_rollover` and a `permission:` (or `result.gate:`) middleware and an isolation test; no route accepts a result value.
- [ ] T098 [P] Re-verify `specs/005-results-rounds-promotion/quickstart.md` still matches the shipped routes (`/api/v1/...` paths were already patched, analysis A-12) and that `--filter="Results|Rollover"` runs the suite.
- [ ] T099 Migration rehearsal (plan section) on a restored prod backup: baseline fingerprints + `PRAGMA integrity_check`/`foreign_key_check`; `migrate --pretend`, `migrate` twice; permissions on `super_admin`; fingerprints unchanged; report kept with the release.
- [ ] T100 **Rollover kill-and-resume rehearsal** on the restored prod backup copy: synthetic data (3 branches x 500 enrollments): compute -> approve -> announce -> dry run -> start; `SIGKILL` the process mid-run, then run again; assert no duplicate enrollments, resume from PENDING, reconciliation balances, source fingerprints identical (SC-011), second branch unaffected, time recorded (< 5 min hard, < 60 s target); then rehearse `rollover:revert` before activity and a full restore of the pre-run backup. Save report `specs/005-results-rounds-promotion/rehearsal-report-<date>.md`.
- [ ] T101 Backup-accessor test: rollover refuses without a verified backup <= 24 h and records `backup_ref/backup_sha256/backup_verified_at` (covered by T077; run against a real 001 ledger row in the rehearsal).
- [ ] T102 [P] Add changelog version **2.10.0** to `database/seeders/SystemChangelogSeeder.php`.
- [ ] T103 [P] Add SOP entries to `resources/views/dashboard/sections/procedures.blade.php`: computing results, rounds, release/central approval/announcement, appeals, enrollment-change requests, rollover (backup first, dry run, advance, resume, reconciliation), year close/reopen, the legacy rollover being disabled (410) and the ops rule for the 003-to-005 window.
- [ ] T104 Make `tests/Feature/ReleaseVersionAndSopTest.php` pass for 2.10.0.
- [ ] T105 [P] Release checklist `specs/005-results-rounds-promotion/release-checklist.md` (gate G5: 004 live, rollover rehearsal incl. SIGKILL/resume done, legacy-guard test green, backup accessor test green, module stays closed until GM opens it after acceptance; open items for the client: C-3 appeal day counting, C-10/C-11 excused-absence route and absence limits, C-13 Intisab age effective year, C-17 pre-system consecutive-fail history).
- [ ] T106 Full suite `php artisan test` + `--filter="Results|Rollover"`; execute `quickstart.md` steps 1-13 on the restored copy.
- [ ] T107 [P] [US7] `tests/Feature/Rollover/IntisabRenewalTest.php` (FR-029, N-2): rollover of an INTISAB student creates a next-year enrollment with `annual_status=PROVISIONAL` (not counted as enrolled, not in active rosters); branch `POST /rollover/intisab/{enrollment}/confirm` (inside the registration window only, own branch only, foreign 404) sets ENROLLED; at window close `rollover:close-intisab-renewal` sets every still-PROVISIONAL enrollment to `DISCONTINUED` with reason `INTISAB_RENEWAL_UNCONFIRMED` (dropout for that year, feeds the two-dropouts rule of FR-026); idempotent; audited; REGULAR students unaffected.
- [ ] T108 [US7] Implement Intisab renewal: `RolloverExecutor` writes `PROVISIONAL` for INTISAB follow-ups; `app/Services/Rollover/IntisabRenewalService.php` (`confirm`, `closeWindow`); controller route `POST /rollover/intisab/{enrollment}/confirm` (reuse an existing branch permission, no new code unless the matrix test T007 is extended) and bulk confirm list in the branch rollover console; command `app/Console/Commands/CloseIntisabRenewal.php` scheduled daily after the registration window end; Blade list of pending renewals in `resources/views/results/rollover.blade.php`.

---

## Dependencies and execution order

```
Setup (T001-T005)
 -> Foundational (T006-T024)                                 [BLOCKS all]
     -> US1 compute (T025-T038)  MVP
         -> US2 rounds (T039-T046)        needs US1 service + 004 roster seam
         -> US3 release/gates (T047-T054) needs US1 results (+ 004 approvals)
              -> US4 appeals (T055-T061)  needs US3 (ANNOUNCED) + 004 unlock
              -> US7 rollover (T074-T096) needs US1+US3 (+US2 FINAL rows), 003 ledger, 001 backup
         -> US5 changes (T062-T068)       needs RolloverGate stub (T086) for the movement rule; decisions via T019
              -> US6 type change (T069-T073) needs US5 service + planner (T086)
 -> Polish (T097-T106)
```

- T086 (RolloverGate/Planner) is required by US5/US6 rules; implement `RolloverGate` first (small) or stub it in Foundational test doubles.
- 006 consumes `ResultGate`, `ResultsReadModel`, `ResultsChanged`; 008 consumes `ResultsReadModel`, `BranchResultsFinalized`, `CentralResultsApproved`, `HistoricalImportExecuted` (007). Ship order: 004 -> 005 -> 006/007/008.

## Parallel opportunities

- Foundational tests T006-T009 together; models, events, DTOs, read-model contract (T017, T018, T020, T022, T023) are independent files.
- After US1: US2, US3 can run in parallel; after US3: US4 and US7 planner/executor can run in parallel with US5.
- All `[P]` test tasks within a phase are parallel; T102/T103/T105 are independent of code.

## MVP

Setup + Foundational + **US1** (derived results, staleness, read model). The first releasable increment (module still closed) is **US1 + US2 + US3 + US7** (the four P1 stories: results, rounds, central gate, rollover with year close); US4-US6 (P2) follow before module opening. Rollover must not be opened before T100 passes.

## Counts

| Phase | Tasks |
|---|---|
| 1 Setup | 5 (T001-T005) |
| 2 Foundational | 19 (T006-T024) |
| 3 US1 | 14 (T025-T038) |
| 4 US2 | 8 (T039-T046) |
| 5 US3 | 8 (T047-T054) |
| 6 US4 | 7 (T055-T061) |
| 7 US5 | 7 (T062-T068) |
| 8 US6 | 5 (T069-T073) |
| 9 US7 | 23 (T074-T096) |
| 10 Polish | 10 (T097-T106) |
| 11 Client N-2 | 2 (T107-T108) |
| **Total** | **108** |
