> **Aligned with INTEGRATION.md** (2026-11-06) - R12 open items are resolved in INTEGRATION.md (names: `RuleEngine::evaluate`, `PeriodAvailabilityService::isOpen`, `annual_status`, `AuditLedger::recordMany`, `audit:verify-chain`). See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Research & Decisions — 004 Grade Entry & Staged Approval

Findings come from reading the code (not assumptions). Each decision: Decision / Rationale / Alternatives.

## Code findings that drive the design

| Finding (file) | Consequence |
|---|---|
| `FastGradeEntryController::getGradeSheet` defaults `branch_id=1`, falls back to students of **all branches** when the branch has none ("demo preview"), creates `GradeBatch` via `firstOrCreate(batch_code)` keyed to *course* and *semester* only (no round, no period) | Not reusable; violates Principle III. New stack, legacy left closed |
| `saveBatchGrades` locks rows with `lockForUpdate()` (no-op on SQLite), throws bare `\Exception` (HTTP 500-ish), checks the window of the **current** academic year only, limits from `courses.max_*` columns (hard to version) | Limits come from the sheet's rule-set version; typed exceptions → 422/409 |
| `ForensicGradeLoggerService::logChange` writes `grade_logs` (no request no., no approver; `grade_logs` cascades on student delete) | Replace with `AuditLedger` entries (7 fields) |
| `SystemAuditTrail::log()` wraps `create` in `try/catch(Throwable) { return null; }` | Silent failure — forbidden for grade actions (IV). Must use a throwing API (001) |
| `SystemAuditTrail` hash chain reads "latest canonical row" for every insert | Global serialization point; benign inside one IMMEDIATE transaction, but dictates batching (R3) |
| `ExamApprovalController` only has `getPendingBatches` / `rejectBatch` using `GradeBatch` statuses `SUBMITTED_TO_HQ/HQ_APPROVED/HQ_REJECTED/FINAL_ARCHIVED` | Different state vocabulary; map in legacy view only |
| `CheckOperationalWindow` / `OperationalWindow::isOpenForBranch($branchId)` supports per-branch exceptions; super_admin bypass audited | Reuse via 003 `PeriodAvailabilityService` (built on `operational_windows.period_key`); keep the audited super-admin override |
| `AdministrativeRequestService::decide()` issues `AD-YYYY-nnnnnn` inside a transaction; `nextDecisionNumber` uses `max()+1` + unique index on `decision_number`; `canDecide` is type-based; `submit()` duplicate check is identity-based | Reuse `decide()` for unlock approvals via a new request type; wrap decision-number creation in unique-violation retry (constitution: unique index + retry) |
| `config/database.php`: SQLite `busy_timeout=15000`, `journal_mode=WAL`, `transaction_mode=IMMEDIATE` | The concurrency baseline already exists; plan relies on it and adds app-level retry |
| `ModuleStateController::CLOSED_MODULES = ['study_and_exams','grading','transcripts','batch_print']` | Legacy stays closed; add module `marks_entry` toggled from DB setting (verify exact registration point in tasks) |

## R1 — Sheet granularity and phases
**Decision**: one `mark_sheets` row per `(branch, academic_year, study_level, subject, assessment_period, round)`. Because 003 splits the ten periods into coursework-entry and exam-entry windows per term, FR-013's two independent branch approvals (after coursework, after exam) fall out naturally as two sheets, each with its own state. `component` (`COURSEWORK|EXAM|PERIOD|DIPLOMA_EXAM`) is denormalised from the period kind for queries/UI.
**Rationale**: no extra "phase" state machine; per-period window gating is trivial; unique key is simple.
**Alternatives**: one sheet per subject with two approval flags — rejected (complex partial-lock rules, ambiguous window checks).

## R2 — One mark per cell
**Decision**: `marks` holds one row per `(mark_sheet_id, enrollment_id)` with `raw_value` + `entry_status` (`EMPTY|VALUE|ABSENT_EXCUSED|ABSENT_UNEXCUSED|CHEATING`). No derived columns. Applicability (`is_required`) and limits (`max_value`,`min_value`) are resolved at row creation from the sheet's rule-set version and the enrollment type/exemptions, then stored on the row (frozen with the version; avoids per-save rule lookups).
**Rationale**: enrollment-type-dependent maxima (intisab) and blind-student exemption are per row; Principle V enforced structurally.
**Alternatives**: wide row per student with many columns (the legacy design) — rejected: it embeds term structure in schema, the thing 003 makes data.

## R3 — Audit inside the transaction, batched
**Decision**: audit rows are written in the same DB transaction as the mark change through a `MarksAuditor` interface. Production binding = 001 `AuditLedger` (`record`, `recordMany`); `MarksAuditor` is only a test seam. `recordMany` reads the chain head once, hashes N entries in memory, bulk-inserts. One entry **per changed cell** (7 fields: actor, second-precision timestamp, entity `{enrollment, subject, sheet}`, old, new, reason, request_no + approver). Unchanged cells produce no entry.
**Rationale**: atomic "no audit ⇒ no grade" (US8-3); one chain-head read instead of N keeps lock time ≈ O(1) reads + 1 bulk insert.
**Alternatives**: one aggregate audit row per save (loses per-cell history FR-025); async audit queue (violates "failure fails action"). No per-entry fallback exists (INTEGRATION 2.1): 001 ships `recordMany` (gate G4); the sustained-profile cap (≤ 60 cells/save) plus UI debounce stays as tuning.

## R4 — Optimistic concurrency
**Decision**: `marks.version` (unsigned int). Client sends `expected_version` per cell. In the transaction: `UPDATE marks SET …, version = version + 1 WHERE id=? AND version=?`; zero affected rows ⇒ conflict. The whole batch is all-or-nothing (FR-034): any conflict ⇒ rollback, HTTP 409 with current server value/version per conflicting cell so the UI highlights and refreshes ("first writer wins, second is told", Edge Case 1). `marks.last_batch_uuid` makes an identical retry idempotent (network loss after commit). Sheet state transitions use `mark_sheets.version` the same way (prevents approve racing a late edit).
**Alternatives**: pessimistic row locks — `lockForUpdate()` is a no-op on SQLite and unportable behaviour; last-write-wins — forbidden by spec.

## R5 — SQLite write contention strategy
1. **Read/validate outside the write transaction**: auth, permission, branch scope, period gate, shape validation, limit checks use WAL snapshot reads (non-blocking).
2. **Short IMMEDIATE transaction** (global default): re-check sheet state+version, version-checked UPDATEs for changed cells only, `recordMany` audit, one sheet `touch`. Target hold time ≤ 100–150 ms for 60 cells. No external calls or print rendering inside.
3. **Batch per sheet**: UI sends dirty cells for one sheet (debounced; "save" button), cap 200 cells/request. By-student mode spans several sheets in one request but is still one short tx.
4. **Retry**: catch busy/locked (`SQLITE_BUSY` code 5/6, message contains "database is locked") → up to 3 replays, jittered back-off 50/150/400 ms; replays are safe due to R4 idempotency. After exhaustion: HTTP 503 `retry_later` with nothing half-written.
5. **No hot counters**: no per-branch counter rows; sequence numbers (unlock request no., seat sequence) rely on unique indexes + retry (constitution), not row locks.
6. **Page loads are reads only** (sheet GET must not create rows when the user lacks `marks.enter`; creation is an explicit POST).
7. **Escape hatch**: if the load test fails after tuning, trigger = p95 burst > 5 s with fallback auditor off → decision gate to move to PostgreSQL (code is portable by Principle VIII). Not planned for 004.
**Alternatives**: write queue / single writer worker (adds infra, async UX conflicts with "failure fails action"); separate audit DB file (breaks atomicity).

## R6 — Load test design (release gate)
Harness: `tests/Load/marks_load.php` (PHP, `curl_multi` or Laravel `Http::pool`) against the **restored-backup copy** served by FrankenPHP with production config (`busy_timeout`, WAL, same worker count). Fixtures: 23 branches, each 500 enrollments, 3 levels, 12 subjects; sheets pre-generated for the active periods; users: 2 per branch (46) with real sessions.

| Scenario | Load | Pass thresholds |
|---|---|---|
| S1 sustained | 46 users, each loops {GET sheet, edit 40 cells, save} every 20–40 s for 10 min | p95 save ≤ 1.5 s, p99 ≤ 3 s, error rate 0%, 0 surfaced busy errors (retries allowed, count logged ≤ 2% of requests) |
| S2 burst | all 46 users `POST` a 60-cell save at t0, repeated 10 rounds | p95 ≤ 5 s (SC-006), max ≤ 10 s, 0 lost/partial writes |
| S3 mixed ops | S1 + 23 branch approvals + 5 central approvals + 10 seat generations (500 each) + 5 unlock decisions | seat duplicates = 0; all approvals consistent; p95 ≤ 5 s |
| S4 conflict | 2 users per sheet edit the same 20 cells simultaneously | exactly 1 winner per cell; loser gets 409 with current value; 0 silent overwrites |
| S5 audit failure | inject `MarksAuditor` exception in 5% of saves | those saves leave 0 changed marks (checked by oracle) |

Oracle after every scenario: recompute expected final state from a client-side ledger; compare 100% of cells; run `audit:verify-chain`; assert `COUNT(audit entries)` equals the number of changed cells; assert unique seat numbers; record p50/p95/p99, retry counts, `PRAGMA wal_checkpoint` size. Report stored with the release. Re-run on every change to MarkWriter/auditor.

## R7 — Unlock via AdministrativeRequest / Decision
**Decision**: `unlock_requests` is the domain record (own `request_number` `UR-YYYY-nnnnnn`, unique + retry). On submit also create an `administrative_requests` row (new type constant `GRADE_UNLOCK`, status PENDING, branch, justification = reason, identity from the student) **directly** (not `submit()` — its duplicate check is identity-based and would wrongly block multiple cells for one student). On decide, call `AdministrativeRequestService::decide()` so a serial `AD-…` decision exists (Principle VI). `canDecide` is extended: for `GRADE_UNLOCK` only users with permission `marks.unlock_decide` (role `hq_studies_exams_office_director`, `super_admin`) — **not** the generic `hasGlobalAccessScope()`.
One open request per cell: `unlock_requests.open_key = mark_id` while status ∈ {PENDING, APPROVED}, NULL otherwise, unique index (works on SQLite and PostgreSQL; NULLs not unique-conflicting).
**Cell reopening**: approval sets `marks.unlock_request_id`; editable(cell) = sheet.status ∈ {draft, returned} OR cell.unlock_request_id ≠ NULL. Re-approval (branch "اعتماد نهائي") requires every open cell to have been saved at least once or explicitly confirmed unchanged, then clears `unlock_request_id`, sets request `CONSUMED` (+`AdministrativeRequestService::consume()`), and if the sheet had been centrally approved and its rules require central approval it returns to the central queue flagged `reapproval=true`.

## R8 — Seat numbers (Q-004a)
**Decision**: per-year `seat_number_patterns` (scope BRANCH or CENTRAL). Tokens: `{branch_code}` (003 `branches.exam_center_code` 201..320), `{level}`, `{year}`, `{seq:N}` (zero-padded), optional `{section}`. Default BRANCH pattern `{branch_code}{level}{seq:3}`; default CENTRAL (diploma) `{level}{seq:5}` style set by the office. Generation orders unnumbered enrollments by normalised Arabic name (diacritics/hamza folded, `Collator('ar')` when intl is present, else code-point fold) and continues sequence after the current max of the same (year, scope, branch/level key) so existing numbers never change; later-added students get the next numbers (documented consequence: alphabetical only at first run). One IMMEDIATE tx per (branch, level) with unique index `uk_seat (academic_year_id, scope, branch_key, seat_number)` and `uk_seat_enrollment (enrollment_id, scope)`; on unique violation re-read max and retry up to 5 times. A pattern is editable until the first number of that (year, scope) is issued, then locked (change = new year policy decision via central permission with audit; existing numbers kept).
Confidential numbers: **entered** by the central diploma committee (Q-004a), unique per year (`uk_conf_year_code`), never exposed to branch roles (separate permission + no branch relation in API); blind-entry sheet mode shows confidential number instead of name for the committee.
The enrollment's `seat_number` column (003) is a denormalised copy written in the same tx; `seat_numbers` is the source of truth.

## R9 — Coexistence with legacy tables
**Decision**: legacy tables untouched (no ALTER, no UPDATE, no DELETE; the new migrations never reference them except read-only mapping code). Add `academic_year_grade_systems(academic_year_id unique, system LEGACY|MARKS, …)`; initial backfill (idempotent, in migration): years with ≥1 `grade_batches` row → `LEGACY`; others `MARKS`; opening the year in the UI shows a banner and read-only legacy grid for LEGACY years. No data copy into `marks` (historical grades come via 007 into the same `marks` model with `source=IMPORT`). Mapping doc in data-model.md §Legacy mapping. Legacy write routes stay under `module.closed:grading`.

## R10 — Print review sheet
Blade print view (browser print, CSS `@page`), server-built payload: subject, round, period, branch, year, teacher, rows with **raw values only** and ABSENT/CHEAT markers, signature lines (teacher, department head, manager) and stamp slot. Printed names come from the server-side official-signatories payload (never from admin-only `adminSettings` in the client; see memory "official forms read server signatories"). PDF/QR is 006's job.

## R11 — Permissions (new, seeded to super_admin in the same migration)
`marks.view`, `marks.enter`, `marks.enter_diploma`, `marks.approve_branch`, `marks.approve_central`, `marks.unlock_request`, `marks.unlock_decide`, `marks.seats_branch`, `marks.seats_central`, `marks.confidential_manage`, `marks.audit_view`. Default attachments: `branch_manager` + `branch_exams_officer` → view/enter/approve_branch/unlock_request/seats_branch (D6, editable in the matrix); `hq_studies_exams_office_director` (created by 002) → all central ones incl. unlock_decide; `hq_exams_director` → approve_central, enter_diploma, view. Existing `grades.*` permissions untouched.

## R12 — Open items for cross-plan alignment
1. 003: exact names — `student_enrollments` columns (`branch_id`, `study_year_id`, `enrollment_type`, `seat_number`, `status`), `AssessmentPeriod::isOpenForBranch()`, `RulesEngine::compute()` I/O shape, `BranchExamCode`.
2. 001: `AuditLedger::record/recordMany` signature and `audit:verify-chain` command name (resolved: signatures in INTEGRATION.md section 2.1).
3. 003 `RuleSetVersion` must expose "requires central approval for (level, term, round)" and "limits for (subject, enrollment type)" through a read-only resolver used only at sheet/row creation.
