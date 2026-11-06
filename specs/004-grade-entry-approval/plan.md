> **Aligned with INTEGRATION.md** (2026-11-06) - API prefix `/api/v1/marks`; audit via `AuditLedger::record/recordMany` directly (no per-entry fallback; `MarksAuditor` is only a test seam); engine = `RuleEngine::evaluate`; periods = `operational_windows.period_key` via `PeriodAvailabilityService` (no `AssessmentPeriod`); this feature owns `FeatureSwitch` (module keys default CLOSED, fixes fail-open `module.closed`); director role is created by 002; changelog 2.9.0; migrations `2026_12_01_*`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: رصد الدرجات والاعتماد المرحلي وفك الاعتماد (Grade Entry & Staged Approval)

**Branch**: `004-grade-entry-approval` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/004-grade-entry-approval/spec.md` (Clarifications Session 2026-11-06: Q-004a seat-number format configurable; Q-004b no bulk Excel entry).

## Summary

Build a new, parallel grade-entry stack keyed to `StudentEnrollment` (003): `mark_sheets` (one per branch × year × level × subject × assessment period × round) holding `marks` (raw values only). A sheet moves `draft → branch_approved (locked) → central_approved` (central step only when the rule-set version says so), with `returned` for central send-back. After lock, a single cell (student × subject) is opened only by an approved `UnlockRequest` (director of the studies & exams office), re-entered, and re-locked by re-approval. Every write is validated against limits resolved from the sheet's frozen `rule_set_version_id`, gated by the 003 assessment period (branch exceptions included), protected by optimistic concurrency (`marks.version`), executed in short IMMEDIATE transactions with an in-transaction, hash-chained audit write (failure aborts the save). Seat numbers use a per-year configurable pattern with unique-index + retry. Legacy `grade_batches` / `student_grades` / `grade_logs` are left byte-for-byte untouched and become a read-only view; no destructive migration. Delivery is gated by a documented 23-branch concurrent load test.

## Technical Context

**Language/Version**: PHP 8.5 (prod FrankenPHP v1.13.3 / PHP 8.5.12), Laravel 12

**Primary Dependencies**: Laravel Eloquent, Blade + Alpine.js, PHPUnit; 003 `RuleEngine` (pure), 003 `PeriodAvailabilityService` gate, 001 `AuditLedger` (protected, hash-chained, throws on failure), existing `AdministrativeRequestService` / `AdministrativeDecision`

**Storage**: SQLite (WAL, `busy_timeout` 15000, `transaction_mode=IMMEDIATE` already set in `config/database.php`); code must stay portable to PostgreSQL (Principle VIII)

**Testing**: PHPUnit feature tests (state machine, permissions, branch isolation per endpoint, concurrency, audit-failure rollback, seat uniqueness); load test harness (see research.md R6) run on a restored prod backup copy

**Target Platform**: Linux VPS, FrankenPHP, Arabic RTL UI

**Project Type**: Laravel monolith (web + JSON API under `/api/v1/marks`)

**Performance Goals**: sheet save (≤ 60 cells) p95 ≤ 1.5 s sustained, ≤ 5 s under simultaneous burst (SC-006); approve/lock ≤ 2 s; seat generation for a 500-enrollment branch ≤ 10 s

**Constraints**: single SQLite writer → write transactions ≤ ~150 ms; no raw-SQL SQLite features; no hard deletes; module closed until acceptance; derived values never typed

**Scale/Scope**: 23 branches × (manager + exams officer) = 46 concurrent enterers; ~500 enrollments/branch; ~12 subjects/level; ≈ 3 levels → ≈ 400 sheets/branch/period group; ≈ 25 new endpoints, ≈ 6 new tables

## Constitution Check (v1.0.0)

*GATE: passes before Phase 0; re-checked after Phase 1 design — all pass, one dependency risk (see IV).*

| Principle | Gate | How 004 satisfies it |
|---|---|---|
| I Zero Data Loss | No hard delete; additive migrations; `restrictOnDelete` | All new FKs `restrictOnDelete`; no delete endpoints; roster exits use `roster_state=EXCLUDED`; legacy tables untouched (FR-032); `hasTable/hasColumn` guards; permissions seeded in migration; deploy backup (001) precedes migrate |
| II Configurable rules | No hard-coded academic values | Limits (max/min), "requires central", phase split come from `rule_set_version_id` on the sheet; the legacy `LibyanOfficialGradingEngine` constants (0.40/0.50) are NOT reused |
| III Branch isolation | `BranchScope` + test per endpoint | `MarkSheet`, `Mark`, `UnlockRequest`, `SeatNumber` use `BelongsToBranch`; HQ endpoints use explicit `withoutGlobalScopes` only behind central permissions; isolation feature test per route (contracts/marks-api.md matrix). Fixes legacy `getGradeSheet` demo fallback which leaks other branches' students |
| IV Protected audit | 7 fields, append-only, failure fails action | Audit written inside the same transaction through 001 `AuditLedger` (throws). NOT `SystemAuditTrail::log()` (it swallows exceptions and returns null — would violate IV). **Dependency**: 001 provides `record()` + `recordMany()` (INTEGRATION section 2.1) |
| V System computes | Only raw marks entered | `marks.raw_value` + `entry_status` only; no derived column exists in the schema; totals/grades shown via `RuleEngine::evaluate` on read |
| VI Staged approval | lock → central → unlock by director | State machine in data-model.md; unlock approval limited by dedicated permission; approval produces serial `AD-YYYY-nnnnnn` administrative decision |
| VII Test/release | Feature tests, load test, changelog+SOP | Load test (R6) is a release blocker; `SystemChangelogSeeder` version + `procedures.blade.php` SOP entries listed in tasks |
| VIII Portability | No SQLite-only SQL; string statuses | String status columns validated in PHP; "open-key" unique trick instead of partial indexes; no `INSERT OR`, no `json_extract` |

**Complexity Tracking**: none required (no violation). Added tables are justified in research.md R1/R2.

## Project Structure

### Documentation (this feature)

```text
specs/004-grade-entry-approval/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── marks-api.md          # HTTP endpoints, permissions, errors, isolation matrix
│   └── internal-services.md  # cross-feature contracts (003/001/005) + events
└── tasks.md                  # created by /speckit-tasks
```

### Source Code (repository root)

```text
app/Models/Marks/            MarkSheet, Mark, UnlockRequest, SeatNumber, SeatNumberPattern,
                             ConfidentialNumber, AcademicYearGradeSystem
app/Services/Marks/          SheetFactory (lazy create + roster sync), MarkWriter (validate+save),
                             SheetStateMachine, UnlockService, SeatNumberGenerator,
                             LegacyGradeReader, SheetReviewPrintBuilder
app/Contracts/Marks/         SheetRosterResolver (005 binds round-specific impl)
app/Http/Controllers/Api/Marks/  MarkSheetController, MarkEntryController, SheetApprovalController,
                             CentralApprovalController, UnlockRequestController, SeatNumberController,
                             ConfidentialNumberController, LegacyGradesController
app/Http/Requests/Marks/     SaveMarksRequest, ...
database/migrations/         2026_12_01_* additive (see data-model.md)
resources/views/marks/       sheet entry (Alpine), review-print, central queue, unlock inbox
tests/Feature/Marks/         StateMachine, Concurrency, UnlockSingleCell, Isolation, Audit, Seats, Legacy
tests/Load/                  marks_load.php (+ README) -- not part of default suite
```

**Structure Decision**: namespaced `Marks` folders beside the existing code; no edits to `FastGradeEntryController`, `ExamApprovalController`, `LibyanOfficialGradingEngine`, `ForensicGradeLoggerService` except a one-line guard so legacy write routes stay closed (module `grading` remains in `CLOSED_MODULES`). The new feature registers module key `marks_entry` in `config/feature_modules.php` (default CLOSED, state in `administrative_settings` `modules.feature_switches`) and extends `ModuleClosedMiddleware` with `FeatureSwitch::isClosed()`; 004 owns this mechanism for 004-008.

## Phases

1. **Foundation** (needs 001/003 contracts): migrations, models, permissions, module switch (`FeatureSwitch` + `config/feature_modules.php`, one-line change in `ModuleClosedMiddleware`), `MarksAuditor` test seam bound to `AuditLedger`.
2. **Entry core**: SheetFactory, MarkWriter (3 entry modes over one writer), period gate, optimistic concurrency, UI.
3. **Approval**: branch approve (two-phase: coursework / exam sheets are separate by period), central queue, return.
4. **Unlock**: UnlockRequest + administrative decision adapter, single-cell open, re-lock.
5. **Seats & diploma**: pattern config, generator, central generation, confidential numbers, diploma central entry.
6. **Coexistence & load**: legacy ownership table + read-only view, mapping doc, load test, rehearsal on restored backup, changelog + SOP.

## Risks (top)

| # | Risk | Mitigation |
|---|---|---|
| R-A | SQLite single-writer queueing with 46 users + global audit hash chain serializes every write | short tx; validate before tx; `recordMany` one chain-head read per save; retry on busy; load test gate; documented PostgreSQL fallback trigger (research R5) |
| R-B | 001 `AuditLedger` not ready / lacks batch API | 001 is a hard gate (G4) and ships `recordMany`; `MarksAuditor` is only a test seam bound to `AuditLedger` (no fallback implementation) |
| R-C | 003 contract drift (names of period gate, rule lookup, `student_enrollments`) | internal-services.md pins required signatures; contract tests in 004 mock them; alignment checkpoint before tasks |
| R-D | Legacy students with no `student_enrollments` backfill | 004 never copies legacy grades; legacy view reads by `student_id`; historical import is 007 |
| R-E | Unlock flow reusing `AdministrativeRequest` whose duplicate check is identity-based | UnlockRequest owns uniqueness (`open_key`); AdministrativeRequest rows are created directly, not via `submit()` |
| R-F | Double-save / network retry creating duplicate audit rows | `batch_uuid` idempotency on marks + audit payload |

## Rollback

* Feature flag: module `marks_entry` closed → all new routes 423 `MODULE_CLOSED`; schema stays (empty/unused tables are harmless).
* Code rollback: redeploy previous release; new tables ignored by old code (additive only).
* Data rollback: only via the pre-migrate backup taken by deploy (001); never `migrate:rollback` in prod (down() refuses when tables hold rows).
* Mid-term: sheets already approved remain valid; a defective release is stopped by closing the module, not by deleting data. Corrections go through unlock requests.

## Migration rehearsal (mandatory before release)

1. Restore the newest prod backup (`EnterpriseBackupService` snapshot) into an isolated directory; point a scratch `.env` (`DB_DATABASE`) at it. Never run against the live file.
2. Record baseline: row counts + SHA-256 of ordered dumps for `grade_batches`, `student_grades`, `grade_logs`, `system_audit_trails`, `students`, `courses`; `PRAGMA integrity_check`, `foreign_key_check`.
3. `php artisan migrate --pretend`, then `migrate`; run twice to prove idempotency; time it (target < 30 s).
4. Re-take baseline; legacy hashes MUST be identical (SC-007); verify permissions seeded & attached to `super_admin`; verify the audit chain verification command still passes.
5. Run the load test against this copy (R6) and the full suite; keep the report with the release record.
6. Rehearse rollback: restore the backup over the copy, confirm old release boots.
