> **Aligned with INTEGRATION.md** (2026-11-06) - `YearOutcomeEvaluator` -> `EnrollmentProgressionEvaluator` (pure mapper over 003's `LevelResult`; pass/fail/absence/eligibility are NOT re-derived); `RuleEngine::evaluate`; `EnrollmentLedger::createFollowUp` (not `EnrollmentService`); events `CentralResultsApproved` (003 class), `BranchResultsFinalized`, `ResultsChanged`; round vocabulary FIRST/SECOND/SPECIAL/SUPPLEMENTARY(+FINAL); `NEXT_YEAR_TYPE_CHANGE`; enrollment vocabulary = `annual_status` (`ENROLLED` active, `voided_at` instead of CANCELLED); routes under `/api/v1`; owns `ResultGate` and `ResultsReadModel`; changelog 2.10.0; migrations `2026_12_10_*`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: النتائج والأدوار والطعون والإعلان والترحيل السنوي (Results, Rounds & Promotion)

**Branch**: `005-results-rounds-promotion` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification (Clarifications Session 2026-11-06: Q-005a exceptional years per-year setting, default 1 then Intisab; Q-005b Intisab age 19 for new registrations only; Q-003b no automatic recompute after a new rule-set version — explicit central request with preview).

## Summary

Derive results from **approved** marks (004) using the pure 003 `RuleEngine` and a pure `EnrollmentProgressionEvaluator` driven by the `YearPolicy` snapshot (absence limit D4, excused absence D12, round-2 failure D3, exceptional years Q-005a). Results are derived tables (`subject_results`, `enrollment_results`) that store `rule_set_version_id` + `inputs_hash` and can always be recomputed; changing an approved result needs a central recompute run with preview (Q-003b). Rounds 2/special/supplementary reuse 004 mark sheets via the `round` field and a `RoundAssignment` roster. A single `ResultGate` service enforces announcement/central-approval gates for lists, certificates, documents and rollover. Appeals are validated against rule-set limits and can only change marks through 004 `UnlockRequest` (`origin_type=APPEAL`). Suspension, resumption, withdrawal, exceptional year and enrollment-type change are `EnrollmentChangeRequest`s that ride the existing `AdministrativeRequest` / `AdministrativeDecision` (serial `AD-…`) and take effect only after approval. Annual rollover is a per-branch, idempotent, resumable, chunked `RolloverRun` that **creates** new `StudentEnrollment` rows (never overwrites), produces a reconciliation report, and replaces the legacy `executeStudentProgression`. Year closing freezes the year's rule set and derived data.

## Technical Context

**Language/Version**: PHP 8.5, Laravel 12 (FrankenPHP prod)

**Primary Dependencies**: 003 (`RuleEngine`, `YearPolicy`, `StudentEnrollment`, `EnrollmentLedger`, rule-set freeze), 004 (`MarkReader`, `SheetRosterResolver`, `UnlockRequestService`), 001 (`AuditLedger`, backup verification), existing `AdministrativeRequestService`, `BranchNotice`, `EnterpriseBackupService`

**Storage**: SQLite WAL (IMMEDIATE tx, busy_timeout 15 s); portable SQL only

**Testing**: PHPUnit feature + unit (evaluator is pure → table-driven tests across two years' policies), gate tests per path, rollover idempotency/interruption tests, isolation tests, performance test (500-enrollment branch rollover < 5 min, target < 60 s)

**Project Type**: Laravel monolith

**Performance Goals**: branch results computation (500 × 12) ≤ 60 s chunked; rollover of 500 enrollments ≤ 60 s typical / SC-005 hard limit 5 min; each write transaction ≤ ~200 ms

**Constraints**: no hard deletes; no overwrite of enrollments; every gate in one service; no automatic recompute of approved results; offline out of scope

**Scale/Scope**: 23 branches, ≈ 500 enrollments/branch/year, ≈ 12 subjects; ≈ 12 new tables, ≈ 30 endpoints

## Constitution Check (v1.0.0)

| Principle | Gate | How 005 satisfies it |
|---|---|---|
| I Zero Data Loss | no hard delete / additive / restrictOnDelete | Rollover only INSERTs `student_enrollments` (+ `rollover_items`); source enrollment fingerprint verified unchanged (SC-011); results are upserted but every change is audited (old→new) and old outcomes recoverable from audit; withdrawal/suspension are status changes; year closing/reopen are append-only events; legacy `executeStudentProgression` made unreachable by a guard, not deleted |
| II Per-year rules | no hard-coded academic values | Absence thresholds, excused-absence routing, round-2 failure action, exceptional-year limit, appeal limits/deadline, Intisab age, supplementary switch all read from the `YearPolicy` snapshot bound to the result's `rule_set_version_id`; the evaluator receives the snapshot as an argument; closing freezes the version |
| III Branch isolation | BranchScope + endpoint tests | `RoundAssignment`, `ResultRelease`, `Appeal`, `EnrollmentChangeRequest`, `RolloverRun/Item`, `EnrollmentResult/SubjectResult` use `BelongsToBranch`; HQ endpoints behind central permissions; isolation matrix in contracts |
| IV Audit | 7 fields, append-only, fails the action | `RESULT_*`, `RELEASE_*`, `APPEAL_*`, `ENROLLMENT_CHANGE_*`, `ROLLOVER_*`, `YEAR_*` events through 001 `AuditLedger` inside the same tx; per-chunk `recordMany` |
| V System computes | users never type results | no endpoint accepts a result value; only decisions/requests; derived columns carry `inputs_hash` and are recomputable |
| VI Staged approval | docs & promotion blocked until central approval; serial decisions | `ResultGate` single choke point (lists, certificates, documents, rollover); every central-approval request issues `AD-YYYY-nnnnnn`; effect only after approval |
| VII Test/release | tests, changelog, SOP, load/perf | rollover performance + interruption tests; changelog + SOP tasks; migration rehearsal on restored backup |
| VIII Portability | no SQLite-specific SQL | status strings, unique indexes, chunked ORM operations, no `INSERT OR IGNORE` (catch unique violations) |

**Complexity Tracking**: `EnrollmentProgressionEvaluator` is added beside 003's per-subject engine (see research R2); justified because year-level decisions (D3/D4/D12/Q-005a) must be pure and testable independent of DB.

## Project Structure

### Documentation (this feature)

```text
specs/005-results-rounds-promotion/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── results-api.md        # HTTP endpoints, permissions, gate matrix
│   └── internal-services.md  # 003/004/001 contracts, gate + rollover service contracts
└── tasks.md                  # /speckit-tasks
```

### Source Code (repository root)

```text
app/Models/Results/      SubjectResult, EnrollmentResult, RoundAssignment(+Subject), ResultRelease,
                         ResultRecomputeRun, Appeal(+Subject), EnrollmentChangeRequest,
                         RolloverRun, RolloverItem, YearClosingEvent
app/Services/Results/    ResultComputationService, EnrollmentProgressionEvaluator (pure), RoundAssignmentService,
                         ResultGate, ReleaseService, AppealService, RecomputePreviewService
app/Services/Enrollment/ EnrollmentChangeService (adapter over AdministrativeRequestService)
app/Services/Rollover/   RolloverPlanner, RolloverExecutor, ReconciliationReporter, RolloverGate
app/Console/Commands/    rollover:run, rollover:warn-overdue, results:recompute
app/Http/Controllers/Api/Results/ ...
database/migrations/     additive, see data-model.md
tests/Feature/Results/, tests/Unit/EnrollmentProgressionEvaluatorTest.php, tests/Feature/Rollover/
```

**Structure Decision**: new namespaces; touched existing files limited to (a) `AdministrativeRequest` constants + `canDecide` branches, (b) a guard making `SettingsController::executeStudentProgression` / `previewStudentProgression` return 410 while `rollover_v2` is enabled (code kept), (c) hooks calling `RolloverGate::assertStudentMovable()` from student update/transfer/type-change endpoints. Module key `results_rollover` closed by default.

## Phases

1. **Computation**: evaluator + computation service + staleness (`inputs_hash`) + audit; 100% table-driven tests (two years' policies).
2. **Rounds**: RoundAssignment, roster resolver for 004, special/supplementary switches.
3. **Release/gates**: ResultRelease states, ResultGate everywhere (lists, certificates endpoints stubs for 006, rollover), announcement + deadline.
4. **Appeals** → unlock integration → single-enrollment recompute.
5. **Enrollment changes** (exceptional year, suspension/resume, withdrawal, type change) via administrative decisions.
6. **Rollover**: planner/dry-run, executor, reconciliation, overdue warnings, movement gate, legacy guard.
7. **Closing & recompute runs** (Q-003b), freezing, reopen; docs, changelog, SOP, rehearsal.

## Risks (top)

| # | Risk | Mitigation |
|---|---|---|
| R-1 | Rollover is the most data-dangerous action | dry-run preview, verified backup precondition (< 24 h), insert-only, unique links, per-item savepoints, fingerprint check, rehearsal on restored backup, reconcile report must balance before status COMPLETED |
| R-2 | 003 engine may not return year-level decisions / YearPolicy key names differ | pure `EnrollmentProgressionEvaluator` isolates; alignment list in research R10 |
| R-3 | Ambiguity of appeal deadline counting ("3 calendar days") | store computed `appeal_deadline_at`, display it, counting rule is the YearPolicy setting `appeals.day_counting` (ANNOUNCEMENT_IS_DAY_1 / NEXT_DAY / WORKING_DAYS; client C-3 - chosen later in settings, seeded ANNOUNCEMENT_IS_DAY_1 as editable draft) |
| R-4 | Round-2 roster correctness (wrong students/subjects) | assignment computed only from approved round-1 results; roster shows reason; recompute cancels (never deletes) assignments |
| R-5 | Movement gate may block legitimate admin work if rollover stalls | per-student exceptions via central decision; branch-level override only by `rollover.override` with audit |
| R-6 | Legacy data lacks `student_enrollments` for old years (no previous-year chain) | consecutive-fail logic reads `enrollment_results` only; for pre-system years 007 imports results; until then rule is "unknown → not blocked, flagged" |
| R-7 | Concurrent central approval + branch edits | 004 `version` checks; compute uses only approved marks and stamps `inputs_hash` |

## Rollback

* Module `results_rollover` closed → routes 403; legacy rollover remains guarded (still disabled) — **do not** re-enable legacy as a rollback.
* Rollover rollback is a *reversal*, not a delete: `rollover:revert {run}` available only before the target year has any marks/results; it marks target enrollments `CANCELLED` (status) and items `REVERTED`, writes audit; otherwise restore the pre-run backup (taken and hash-verified before the run) on a maintenance window.
* Results are recomputable: a bad compute is fixed by redeploying the evaluator and running a recompute run (preview → approval).
* Code rollback: previous release ignores the additive tables.

## Migration rehearsal (mandatory before release)

1. Restore the latest prod backup to an isolated copy; baseline counts + SHA-256 of ordered dumps for `students`, `student_enrollments` (when 003 is in), `grade_batches`, `student_grades`, `administrative_requests`, `administrative_decisions`, `system_audit_trails`; `PRAGMA integrity_check`, `foreign_key_check`.
2. `migrate --pretend`, `migrate` twice (idempotent), seeds-in-migration checked; permissions/roles present; baseline hashes unchanged.
3. Generate synthetic year data on the copy (500 enrollments per branch for 3 branches): compute → approve → announce → rollover dry-run → rollover → reconcile; kill the process mid-run (SIGKILL) and resume; run twice to prove no duplicate enrollments; measure time.
4. Verify SC-011: fingerprints of all source enrollments identical before/after; reconciliation identity holds.
5. Rehearse rollback: `rollover:revert` before activity; and full restore of the pre-run backup.
6. Record results with the release.
