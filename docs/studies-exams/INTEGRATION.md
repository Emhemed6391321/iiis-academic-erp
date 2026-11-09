# INTEGRATION.md — Cross-feature contracts for specs 001–008

**Date**: 2026-11-06 | **Constitution**: v1.0.0 | **Status**: single source of truth. If a plan, data-model, research or contract file disagrees with this file, THIS FILE WINS and the other file must be patched (see §10 for what was already patched).

Scope: `specs/001-safety-foundation` … `specs/008-reports-statistics`. Business precedence stays: signed PDF (2026-11-03) > Word minutes; decisions D1–D14 and Q-xxx in `analysis/00_consolidated.md` are not re-opened here.

---

## 1. Feature map, versions, migration windows

| # | Feature | Changelog version | Migration filename window | Module switch (default closed) | API prefix (all under `/api/v1`) |
|---|---|---|---|---|---|
| 001 | safety-foundation | 2.6.0 | `2026_11_10_*` | – (infrastructure) | (`/qr/*`, existing endpoints change) |
| 002 | registration-fixes | 2.7.0 | `2026_11_12_*` | – (permission-gated) | existing (`/students`, `/admin-requests`, `/registration-drafts`, `/settings/registration-requirements`) |
| 003 | academic-structure-rules | **2.8.0** (was 2.6.0 – collided with 001) | **`2026_11_20_0000NN_*`** (was `2026_11_07`, which sorted before 001/002) | – (permission-gated, FR-074) | `/academic/*` |
| 004 | grade-entry-approval | 2.9.0 | `2026_12_01_*` | `marks_entry` | **`/marks/*`** (was `/api/marks`) |
| 005 | results-rounds-promotion | 2.10.0 | `2026_12_10_*` | `results_rollover` | `/results/*`, `/rounds/*`, `/releases/*`, `/appeals/*`, `/enrollment-changes/*`, `/rollover/*`, `/recompute-runs/*` |
| 006 | official-documents | 2.11.0 | `2026_12_20_*` | `official_documents` | `/documents/*` (+ web `/verify/{uuid}`) |
| 007 | historical-import | 2.12.0 | `2027_01_05_*` | `historical_import` | **`/import/*`** (was `/api/import`) |
| 008 | reports-statistics | 2.13.0 | `2027_01_15_*` | `reports_statistics` | `/reports/*` |

Rules: one version per feature (never two features in one version); every release adds the `SystemChangelogSeeder` entry and SOP entries (Constitution VII). Response envelope for all NEW controllers: `{ "success": bool, "status": "success"|"error", "message": "…", "data"?: …, "errors"?: …, "code"?: "…" }` (both `success` and `status` always present, as in 001). Module closed = HTTP 423 `MODULE_CLOSED` (existing behaviour).

---

## 2. Shared building blocks — exactly one owner each

| Block | Owner | Namespace / name (FINAL) | Consumers | Notes |
|---|---|---|---|---|
| Throwing audit service | **001** | `App\Services\Audit\AuditLedger`, DTO `App\Services\Audit\AuditRecord` | 002, 003, 004, 005, 006, 007, 008 | API below. `SystemAuditTrail::log()` stays best-effort for informational events only. 003's `AcademicAudit` and 004's `MarksAuditor` are thin *domain facades/test seams* over `AuditLedger`; they MUST NOT implement their own writer, and 003's temporary `SystemAuditTrail::log` adapter is dropped (003 is gated behind 001). |
| Serial / sequence allocation | **001** | `App\Services\Safety\SerialNumberAllocator` | 002 (`AD-`, `REQ-`), 004 (`UR-`, seat sequence), 005 (`AP-`, `EC-`), 006 (document serials), 007 (`IMP-`) | API below. 006's own class of the same name is renamed `DocumentSerialAssigner` and calls 001's allocator. |
| Deletion refusal | **001** | `App\Services\Safety\DeletionGuard` + `config/deletion_guard.php` | all | Later features APPEND registry rows (table, fk, label) in their own PR: 003 (`student_enrollments`, `rule_sets`, `subjects`), 004 (`mark_sheets`, `marks`), 005 (`enrollment_results`), 006 (`issued_documents`), 007 (`legacy_study_numbers`). |
| Append-only guard | **001** | `App\Services\Safety\AppendOnlyGuard`, trait `App\Models\Concerns\AppendOnly` | 002 (decisions), 003/004/005/006 event tables | Sole place with SQLite trigger DDL. |
| Local QR | **001** | `App\Services\Qr\LocalQrService` (`svg(string $payload, int $size = 240, string $ecc = 'M'): string`, `dataUri(...)`) — package `bacon/bacon-qr-code` added ONLY by 001 | 002 (optional decision print), 006 | 006's `QrCodeService` is removed; 006 injects `LocalQrService`. |
| PDF renderer | **006** | `App\Services\Pdf\PdfRenderer` (`fromHtml(string $html, array $options = []): string` bytes; `available(): bool`) — package `mpdf/mpdf` added ONLY by 006. `Documents\Renderers\DocumentRenderer` (MpdfRenderer / HtmlSnapshotRenderer) is 006-internal and wraps `PdfRenderer`. | 008 (Exporters\PdfExporter) | 008 hides PDF export when `PdfRenderer::available()` is false, so 008 may technically ship before 006 (xlsx only). |
| Feature (module) switch | **004** (first closed module) | `App\Support\Modules\FeatureSwitch` + `config/feature_modules.php` + 1-line change in `ModuleClosedMiddleware` (`|| FeatureSwitch::isClosed($module)`) | 004–008 | Needed because the current middleware only checks the code constant `ModuleStateController::CLOSED_MODULES`, so a new key is **open by default** (fail-open — critical finding K-4). `CLOSED_MODULES` and `ShieldedFeatureMiddleware` are NOT edited by anyone. State in `administrative_settings` key `modules.feature_switches` (JSON map, default closed), toggled by `super_admin` only via `PUT /api/v1/system/feature-switches/{key}` with reason, audited (`FEATURE_SWITCH_CHANGED`). |
| Rule engine (pure) | **003** | `App\Domain\Rules\Engine\RuleEngine::evaluate(RuleSetSnapshot, StudentMarks, EvaluationContext): LevelResult` and `evaluateSubject(...)` | 004 (preview), 005, 007 (parallel calc) | Names `RulesEngine::compute`, `RuleSetVersionSnapshot`, `YearPolicySnapshot` in 004/005/007 are retired → `RuleEngine::evaluate`, `RuleSetSnapshot`, `RuleSetSnapshot->policy` (`YearPolicy`). |
| Rule set resolution | **003** | `App\Services\Academic\RuleSetResolver`: `effectiveFor(int $academicYearId): RuleSetSnapshot`, `limitsFor(RuleSetSnapshot, int $subjectId, string $enrollmentType, string $component): ?MarkLimits`, `requiresCentral(RuleSetSnapshot, string $periodKey, string $round, int $levelOrder): bool` | 004 | 004's `RuleResolver` interface is retired (kept only as a test seam bound to this class). |
| Period availability | **003** | `App\Services\Academic\PeriodAvailabilityService::isOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?CarbonInterface $at = null): bool` (includes branch extensions) | 004 | There is **no** `AssessmentPeriod` class/table. "Assessment period" = row of `operational_windows` identified by `(academic_year_id, period_key)`. |
| Enrollment ledger | **003** | `App\Services\Academic\EnrollmentLedger` (create / changeStatus / void / `createFollowUp` / `createForRegistration`) | 002 (hook), 004, 005, 007 | `EnrollmentService` (005) is retired → `EnrollmentLedger`. 002's registration service is renamed `RegistrationEnrollmentService` (see §4.1). |
| Central-approval gate | **005** | `App\Services\Results\ResultGate` (+ middleware `result.gate:<capability>`) | 006 (`OFFICIAL_DOCUMENTS`), 008 (`PASS_FAIL_LISTS`, `SUCCESS_SHEETS`) | 006 `IssuanceGate` and 008 lists MUST call it; neither re-implements "is it approved". |
| Results read model | **005** | `App\Contracts\Results\ResultsReadModel` (impl. `EloquentResultsReadModel`) | 006, 008 | 006's `ResultsReader` and 008's `ResultsSource` are retired; they inject this. Methods: `centralApproved(int $enrollmentId, string $round): bool`; `forDocument(int $enrollmentId, string $round): ResultView`; `slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable<ResultRow>`; `subjectRows(...)`. `ResultRow` = `enrollment_id, academic_year_id, branch_id, study_level_id, round, gender, enrollment_type, is_blind, percentage, exam_total, band_code, stat_outcome (PASSED|FAILED|ABSENT|ABSENT_EXCUSED|TRANSFERRED|PENDING), approval_state (PRELIMINARY|APPROVED), source, updated_at`. `stat_outcome` and `approval_state` are derived once, in 005 (PRELIMINARY = release `BRANCH_READY`; APPROVED = `CENTRAL_APPROVED`/`ANNOUNCED`). |
| Administrative requests / decisions | **002** | `config/admin_requests.php` registry (`decide_permission` per type), `AdministrativeRequestService`, `DecisionIssuer` | 004 (`GRADE_UNLOCK`), 005 (`RESULTS_APPROVAL`, enrollment-change types) | A feature that adds a type owns its decide permission (§3). |
| Backup record accessor | **001** | `BackupLedger::latestVerified(): ?{id,path,sha256,taken_at}` (ledger `kind` column) | 005 (rollover precondition ≤ 24 h), 007 (≤ 1 h) | |
| Historical-import provenance columns | **007** | single migration adds `import_batch_id`, `import_row_id` (unique), `import_voided_at` to `students`, `student_enrollments`, `mark_sheets`, `marks`, `enrollment_results`, `subject_results` (all `hasColumn`-guarded) + trait `HasImportProvenance` applied by 007 to those models | – | 003/004/005 do NOT add these columns. |

### 2.1 `AuditLedger` API (001 — authoritative)

```php
final class AuditRecord {
  public function __construct(
    public string  $eventType,            // must exist in config/audit.php
    public ?string $entityType = null,    // e.g. 'mark', 'rule_set_version'
    public string|int|null $entityId = null,
    public ?array  $old = null, public ?array $new = null,
    public ?string $reason = null,
    public ?string $requestNo = null,     // AD-/UR-/REQ- number
    public ?int    $approverId = null,
    public ?int    $actorId = null,       // null => Auth::id(); unauthenticated => AuditWriteFailedException
    public ?int    $branchId = null,
    public ?string $description = null,
    public array   $payload = [],
  ) {}
}
final class AuditLedger {
  public function record(AuditRecord $r): int;                 // returns audit entry id; throws AuditWriteFailedException
  /** @param AuditRecord[] $records  1..500 */
  public function recordMany(array $records): array;           // ids in order
  public function verify(string $connection = null, ?int $fromSeq = null): VerifyReport;
}
```
`recordMany` contract: ONE chain-head read, contiguous `chain_seq` block, all rows share one second-precision `created_at`, all-or-nothing, same unique-violation retry as `record` (≤ 5, re-reading the head), MUST be called inside the caller's business transaction (nested = savepoint), max 500 per call (SQLite variable limit). Audit failure fails the action (Constitution IV). 004's "fallback per-entry loop" is deleted; `audit:verify-chain` is the command name (004's `audit:verify` is wrong).

### 2.2 `SerialNumberAllocator` API (001 — authoritative)

```php
public function issue(string $table, string $column, string $prefix, int $padding, Closure $insert, int $attempts = 5): mixed; // 'AD-2026-000042'
public function issueInt(Closure $scopedQuery /* returns Builder */, string $column, Closure $insert, int $attempts = 5): mixed; // next int = max+1 in scope
public function withRetry(Closure $attempt, int $attempts = 5): mixed; // generic: retries on UniqueConstraintViolationException
```
`issueInt` is the form 006 (`(document_type_id, serial_year)` scope) and 004 (seat `sequence` per `(year, scope, branch_key, level)`) use. No `lockForUpdate`. 001 adds `issueInt`/`withRetry` to its plan (patched).

---

## 3. Roles and permissions

### 3.1 Roles (names never renamed; display names editable)

| Role `name` | Created by (ONE migration) | Others |
|---|---|---|
| `hq_studies_exams_office_director` (مدير مكتب الدراسة والامتحانات) | **002** `2026_11_12_000003_add_registration_permissions_and_roles` (+ its `job_positions` row `ROLE_HQ_STUDIES_EXAMS_OFFICE_DIRECTOR`) | 003, 004, 005, 006, 007, 008 only ATTACH permissions to it by name (`Role::where('name', …)->firstOrFail()`; a missing role means 002 was not released → deploy gate G3). 004's remark "created by 003" is wrong. |
| `hq_documents_unit_head` (رئيس وحدة الوثائق) | **003** `2026_11_20_000013_add_studies_exams_roles_and_permissions` (+ job position) | 006 attaches only. |
| `hq_exams_director`, `hq_it_office`, `branch_manager`, `branch_exams_officer`, `hq_student_affairs`, `super_admin` | existing | – |

`super_admin` receives every new permission in the SAME migration that creates it (Constitution III). Matrix is editable at runtime (D6). Tests that count permissions (`RolePermissionMatrixTest`, `BranchManagerPermissionsTest`) are updated by each feature that adds permissions.

### 3.2 Consolidated permission catalog (76 new codes; no duplicates; "SA" always included)

Role abbreviations: DIR = `hq_studies_exams_office_director`, HQX = `hq_exams_director`, DOC = `hq_documents_unit_head`, IT = `hq_it_office`, BM = `branch_manager`, BEO = `branch_exams_officer`, SAF = `hq_student_affairs`, GLB = GLOBAL roles that hold `students.approve_hq` today.

| Code | Owner | Default roles |
|---|---|---|
| `students.approve_branch` | 002 | every role holding `students.create` at migration time |
| `admin_requests.view_central` | 002 | GLB, DIR |
| `admin_requests.decide.age_exception` | 002 | SA only |
| `admin_requests.decide.grade_level` / `.late_registration` / `.non_libyan` / `.core_data_change` / `.enrollment_type_change` / `.enrollment_status_change` / `.transfer` / `.exceptional_year` (8) | 002 | GLB, DIR |
| ~~`admin_requests.decide.grade_unlock`~~, ~~`.results_approval`~~ | **removed** from 002 | replaced by `marks.unlock_decide` (004) and `results.approve_release` (005) via the registry's `decide_permission` |
| `academic_years.manage`, `periods.manage`, `catalog.manage`, `rules.publish`, `rules.impact_preview`, `branch_exam_codes.manage` | 003 | DIR |
| `rules.view` | 003 | DIR, HQX, BM, BEO |
| `rules.edit` | 003 | DIR, HQX |
| `enrollments.view` | 003 | DIR, HQX, DOC, BM, BEO, SAF |
| `marks.view` | 004 | DIR, HQX, BM, BEO |
| `marks.enter`, `marks.approve_branch`, `marks.unlock_request`, `marks.seats_branch` | 004 | BM, BEO (+DIR for approve/seats as needed) |
| `marks.enter_diploma` | 004 | DIR, HQX |
| `marks.approve_central`, `marks.unlock_decide`, `marks.seats_central`, `marks.confidential_manage`, `marks.audit_view` | 004 | DIR (`marks.approve_central` also HQX) |
| `results.view` | 005 | BM, BEO, DIR, HQX |
| `results.compute` | 005 | BEO (branch preview), DIR |
| `results.request_release`, `results.announce` | 005 | BM (+DIR) |
| `results.approve_release` | 005 | DIR, HQX |
| `appeals.file` | 005 | BM, BEO |
| `appeals.review` | 005 | BEO, DIR |
| `appeals.decide` | 005 | HQX, DIR |
| `enrollment_changes.request` | 005 | BM, BEO |
| `enrollment_changes.apply_suspension` | 005 | BEO |
| `enrollment_changes.decide` | 005 | DIR (registry `decide_permission` of SUSPENSION / RESUME / WITHDRAWAL / NEXT_YEAR_TYPE_CHANGE; `EXCEPTIONAL_YEAR` keeps 002's `admin_requests.decide.exceptional_year`) |
| `rollover.plan`, `rollover.run`, `rollover.override` (005's text `results.rollover_override` is a typo), `year.close`, `results.recompute_request`, `results.recompute_approve` | 005 | DIR (client decision 2026-11-10: the rollover stays with the general administration; BM holds neither) |
| `documents.issue_branch`, `documents.reprint` | 006 | BM, BEO |
| `documents.issue_central`, `documents.reissue` | 006 | DOC |
| `documents.approve_central`, `documents.revoke`, `documents.templates.manage`, `documents.archive.view` | 006 | DIR (`documents.archive.view` also DOC) |
| `import.view`, `import.upload`, `import.codes.manage`, `import.matches.resolve`, `import.approve`, `import.execute`, `import.rollback`, `import.discrepancies.review` | 007 | IT (all), DIR (`import.view`, `import.discrepancies.review`) |
| `reports.stats.comparison`, `.gender`, `.subjects`, `.grades`, `.top_students`, `.lists`, `.admin`, `.periodic`, `reports.stats.periodic.submit`, `reports.export`, `reports.view_preliminary`, `reports.settings.manage` | 008 | central: DIR, DOC (lists); branch: BM, BEO (own branch, no `comparison`, no `view_preliminary`, no `settings.manage`) |

Already existing and reused (not re-created): `windows.view`, `windows.manage`, `windows.grant_exception`, `students.create`, `students.approve_hq`, `admin_settings.view|manage`. Role-only permission checks for `hq_it_office`: IT never gets rules/marks write permissions (separation of duties).

---

## 4. Entities, names and shapes

### 4.1 Enrollment (`student_enrollments`, owner 003)

- Table/model: `student_enrollments` / `App\Models\StudentEnrollment` (`BelongsToBranch`). Status column is **`annual_status`** (004/005 text that says `status` means this column).
- Columns used across features: `student_id, academic_year_id, study_year_id (=level), branch_id, enrollment_type (REGULAR|INTISAB), department_id (section), seat_number, annual_status, source, previous_enrollment_id, active_slot, voided_at/by/void_reason, status_changed_at` **plus two columns added to 003** by this document: `is_exceptional_year boolean default false` and `created_by_decision_id unsignedBigInteger null` (administrative decision that caused creation – exceptional year, resume, import none). 004's `level` = `study_year_id`.
- Unique indexes (003, final): `uq_enrollment_student_year_active (student_id, academic_year_id, active_slot)` (active_slot = 1 for live rows, NULL when voided → allows void-and-recreate); `uq_enrollment_seat (academic_year_id, branch_id, study_year_id, seat_number)`. 005's `uk_enrollment_student_year` is this index; 005 never adds its own.
- `annual_status` vocabulary (single list): `ENROLLED` (the only "active roster" state: scope `StudentEnrollment::active()` = `annual_status='ENROLLED' AND voided_at IS NULL`; 005's `ACTIVE` ≡ `ENROLLED`), `SUSPENDED`, `DISCONTINUED` (dropout; 005 `WITHDRAWN` ≡ `DISCONTINUED` with a reason), `TRANSFERRED`, outcomes written by 005 only: `PROMOTED`, `HELD_BACK` (repeat), `FAILED`, `GRADUATED`. 005's `CANCELLED` (reverted rollover target) ≡ `voided_at` set. "Exceptional year" is NOT a status → `is_exceptional_year`.
- `source` vocabulary: `BACKFILL | PROMOTION | MANUAL | REGISTRATION | IMPORT`.
- Services (all in `EnrollmentLedger`): `createForRegistration(Student): StudentEnrollment` (source `REGISTRATION`), `createFollowUp(StudentEnrollment $source, int $studyYearId, string $enrollmentType, int $toAcademicYearId, array $opts = []): StudentEnrollment` (insert-only, sets `previous_enrollment_id`, `source=PROMOTION`, syncs legacy `students.current_study_year_id/enrolled_academic_year_id` behind flag `academic.enrollment_ledger_on_promotion`), `changeStatus(...)`, `void(...)`. 005's former `recordPromotion`/`EnrollmentService::createFollowUp` and 003's `recordPromotion()` collapse into `createFollowUp`.
- **Gap closed**: nothing created `student_enrollments` rows for registrations made AFTER 003's one-time backfill. Decision: 002 renames its extracted enrollment service to `RegistrationEnrollmentService` (the old name `StudentEnrollmentService` collided with the `StudentEnrollment` model/003 concepts); **003 adds one guarded call** `EnrollmentLedger::createForRegistration()` inside `RegistrationEnrollmentService` (same transaction), plus a nightly `enrollments:backfill --since` safety net. 007 creates its own rows with `source=IMPORT`.

### 4.2 Rule sets, snapshot, `YearPolicy` keys (owner 003)

- Tables: `rule_sets` (unique per year) → `rule_set_versions` (`status DRAFT|PUBLISHED|FROZEN`, `policy` JSON, `snapshot` JSON, `content_hash`) → `subject_rules`. Readers get a `RuleSetSnapshot` through `RuleSetResolver` only; nobody reads `subject_rules` rows directly (004 stores `rule_set_version_id` on sheets; 005 on results; 006 on snapshots; 007 on discrepancies).
- **YearPolicy canonical key map** (003's nested JSON wins; 005's flat names in its R10 are retired). Keys marked NEW are added to 003's schema by this alignment:

| 005 / 008 name used before | Canonical path in `policy` |
|---|---|
| `absence_limit_regular` / `_intisab` | `second_round.absence_limit_by_type.REGULAR` / `.INTISAB` |
| `excused_absence_route` | `second_round.excused_absence_treatment` (`SECOND_ROUND`\|`SPECIAL_EXAM`) |
| `round2_fail_action` | `second_round.fail_outcome` |
| `repeat_limit` | `repeat.max_consecutive_by_type` |
| `exceptional_years_max` / `exceptional_year_fail_action` | `repeat.exceptional_year.count` / `.then` |
| `appeal_max_subjects` / `appeal_days` | `appeals.max_subjects` / `appeals.deadline_days` |
| (day counting) | **NEW** `appeals.day_counting` = `ANNOUNCEMENT_IS_DAY_1` (seeded default, editable) \| `NEXT_DAY` \| `WORKING_DAYS` — superseded by §11 C-3 |
| `supplementary_enabled` / `_max_subjects` | `supplementary.enabled` / `.max_subjects` |
| `intisab_min_age` | **CHANGED** `registration_age.intisab_min_age` (int\|null; 22 for years before 2026-2027, 19 from 2026-2027). 003's old `registration_age.{REGULAR,INTISAB}.max_age` is removed (semantics were ambiguous). `AdmissionRulesService` (002) stays the live source until 005 makes it read the TARGET year's policy. |
| `suspension_window_days` | **NEW** `enrollment_changes.suspension_window_days` |
| `grade_bands` | `grade_bands` |
| 004 "requires central for (level, term, round)" | **NEW** `central_approval.required_period_keys: string[]` (seed: `S2_EXAM, DIPLOMA_FINAL, SECOND_ROUND, SECOND_ROUND_DIPLOMA`), plus rule "level 3 diploma sheets always central" inside `RuleSetResolver::requiresCentral` |
| 008 `reports.top_students.count` | **NEW** `reports.top_students_count` (int, seed 10) |

- Seeded defaults owned by 003 and reconciled here (005's spec text must be read against this): `excused_absence_treatment=SECOND_ROUND` (signed PDF p10; 005 spec says SPECIAL_EXAM — client confirmation C-13), `absence_limit_by_type={REGULAR:4, INTISAB:3}` (conflict C4: 4 vs 3), `fail_outcome=REPEAT_YEAR_ANY_FAIL`, `appeals={max_subjects:3, deadline_days:3, day_counting: ANNOUNCEMENT_IS_DAY_1}`, `repeat.exceptional_year={enabled:true,count:1,then:CONVERT_TO_INTISAB}`, `supplementary.enabled=false`. Every uncertain seed creates an `academic_review_items` row (`SEED_ASSUMPTION`); rule packs stay DRAFT until the office publishes.
- Freeze: `FreezeRuleSetOnCentralApproval` (003) listens to `CentralResultsApproved`. 005 exposes the `year.close` flow but delegates the lifecycle write to `AcademicYearLifecycleService` (003's sole writer of year state); 003's `POST /academic/years/{id}/close` consults a `YearCloseGuard` interface that 005 binds (all branches rolled over, or central decision). Before 005 ships the guard is a no-op.

### 4.3 Who computes the year-level outcome (decision: avoid duplication)

- **003 `RuleEngine` is the only place that decides pass/fail, absence blocking, round-2 / special-exam eligibility and repeat-year per `LevelResult`** (`outcome`: `PASSED | SECOND_ROUND_ELIGIBLE | NOT_ELIGIBLE_ABSENCE | REPEAT_YEAR | SPECIAL_EXAM_ELIGIBLE | INCOMPLETE`).
- 005's `YearOutcomeEvaluator` is **renamed `EnrollmentProgressionEvaluator`** and shrinks to a pure mapper that never re-derives pass/fail/absence/eligibility: input = `LevelResult` + `EnrollmentFacts` (previous enrollments' results, `is_exceptional_year`, level order, status) + `YearPolicy`; output = `enrollment_results.outcome` (`PASSED & level<3 → PROMOTED`, `PASSED & level 3 → GRADUATED`, `SECOND_ROUND_ELIGIBLE → SECOND_ROUND`, `SPECIAL_EXAM_ELIGIBLE → SPECIAL_EXAM`, `NOT_ELIGIBLE_ABSENCE|REPEAT_YEAR → REPEAT`, `INCOMPLETE → not stored`), `consecutive_fails`, and the *suggestion* of Intisab conversion/exceptional year (history-dependent facts the DB-free engine cannot know).
- 007's parallel computation calls `RuleEngine::evaluate` with the historical year's snapshot and writes only `import_discrepancies`.

### 4.4 Rounds vocabulary (one list everywhere)

`round ∈ FIRST | SECOND | SPECIAL | SUPPLEMENTARY` on `mark_sheets.round`, `subject_results.round`, `round_assignments.round`, `result_releases.round`, `issued_documents.round`, report filters, `EvaluationContext.round`. `enrollment_results.round` additionally allows `FINAL` (consolidated row used by rollover). 005's column `round_cycle` and values `ROUND1/ROUND2` are renamed to `round` and `FIRST/SECOND`.

### 4.5 Assessment periods

Source of truth = `operational_windows` extended by 003 (`period_key`, `level_scope`, `sort_order`); the 10 keys: `REGISTRATION, S1_COURSEWORK, P1_COURSEWORK, P2_COURSEWORK, S1_EXAM, S2_COURSEWORK, S2_EXAM, DIPLOMA_FINAL, SECOND_ROUND, SECOND_ROUND_DIPLOMA`. Extensions = `operational_window_exceptions`. `mark_sheets` (004) stores **`period_key`** (natural key, in the unique index) and **`operational_window_id` nullable** (null only for `source=IMPORT` sheets of historical years that have no window). 004's column `assessment_period_id` and table `assessment_periods` do not exist.

### 4.6 Results tables (owner 005; consumed by 006/007/008)

- `enrollment_results` (`branch_id, academic_year_id, enrollment_id, round, rule_set_version_id, engine_version, inputs_hash, state, outcome, unexcused_absences, percentage, grade_band, detail, …`) and `subject_results` (`enrollment_id, subject_id, round, rule_set_version_id, outcome, detail …`). There is no table named `results` (007's wording). Alignment changes to 005: `rule_set_version_id`, `engine_version`, `inputs_hash` become **nullable**, and a column **`source string(20) default 'COMPUTED'`** (`COMPUTED | IMPORTED_OFFICIAL`) is added to both tables (Q-007a: official old results are stored as issued; parallel computation stays in `import_discrepancies`).
- 006/008 read ONLY through `ResultsReadModel` (§2). 008's aggregate tables are derived and rebuildable.

### 4.7 `mark_sheets` / `marks` as consumed by 007 (historical import)

- 007 writes sheets/marks by bulk insert (never through `MarkWriter`, for speed) in the canonical 004 shape: one `mark_sheets` row per `(branch, year, level, subject, period_key, round)`; one `marks` row per `(sheet, enrollment)` with `raw_value` + `entry_status` (no derived columns).
- 004 adds to `mark_sheets`: **`source string(10) default 'ENTRY'`** (`ENTRY | IMPORT`); `rule_set_version_id` nullable only when `source='IMPORT'`; `operational_window_id` nullable only when `source='IMPORT'`. Imported sheets are created `status='central_approved'` with `*_approved_by NULL`, `reapproval=false`, never appear in the central queue or sheet-entry UI, are never editable; the only change path is 004's unlock request (single cell). `marks.max_value/min_value` may be NULL for imported marks.
- Template column → sheet mapping: coursework / exam / period columns map to `(subject_id, period_key, component)`; `SINGLE`-scheme years (2015–2018) use `S2_EXAM`+`S2_COURSEWORK` keys. Provenance columns are 007's (§2).

### 4.8 Events (owner / payload — final)

| Event | Defined by | Dispatched by | Payload | Listeners |
|---|---|---|---|---|
| `SheetBranchApproved`, `SheetCentralApproved`, `SheetReturned` | 004 | 004 | `sheetId, branchId, academicYearId, studyLevelId, subjectId, periodKey, round` | 005 (compute), 008 (completion report) |
| `MarkChangedAfterApproval` | 004 | 004 | `enrollmentId, subjectId, academicYearId, branchId, round` | 005 (→ `STALE`) |
| `UnlockCycleCompleted` | 004 | 004 | `unlockRequestId, markId, enrollmentId` | 005 (appeals) |
| `ResultsComputed` | 005 | 005 | `academicYearId, branchId, round, enrollmentIds[]` | – |
| `BranchResultsFinalized` (was 005 "BRANCH_READY") | 005 | 005 | `academicYearId, branchId, round, releaseId, studyLevelIds[]` | 008 (→ PRELIMINARY slice) |
| **`CentralResultsApproved`** (005's `ReleaseCentralApproved` and 008's `ResultsCentrallyApproved` are the same event) | **003** (class + freeze listener) | 005 (`approve-central`) | `academicYearId, approvalRef, approvedBy, approvedAt, ?studyYearId, ?branchId, ?round, ?releaseId` (last three added to 003's payload) | 003 (freeze), 006, 008 (→ APPROVED slice) |
| `ResultsChanged` | 005 | 005 (appeal correction, unlock re-approval, recompute run, correction) | `academicYearId, branchId, ?studyLevelId, round, enrollmentIds[], cause (APPEAL\|UNLOCK\|RECOMPUTE\|CORRECTION)` | 006 (`source_changed_at`; its `(enrollmentId, round)` form is replaced by this), 008 (rebuild) |
| `ReleaseAnnounced`, `RolloverCompleted(runId)`, `YearClosed(academicYearId)` | 005 | 005 | ids | 006, 008 |
| **`HistoricalImportExecuted`** (new; was missing) | 007 | 007 after each executed batch / rollback | `batchId, academicYearIds[], branchIds[]` | 008 (`reports:rebuild-aggregates --years`) |

All events are synchronous (`Event::dispatch`), listeners are idempotent. Event classes live in `App\Events` (flat, as 003 already does).

### 4.9 Administrative request types (registry in 002)

`AGE_EXCEPTION, GRADE_LEVEL_ENROLLMENT, LATE_REGISTRATION, NON_LIBYAN_REGISTRATION, LEGACY_REGISTRATION_REVIEW, CORE_DATA_CHANGE, ENROLLMENT_TYPE_CHANGE (workflow-managed, current-year), ENROLLMENT_STATUS_CHANGE, TRANSFER, EXCEPTIONAL_YEAR, DECISION_CORRECTION` (002); `GRADE_UNLOCK` (registered by 004, `decide_permission = marks.unlock_decide`, `enabled_in_ui=false`); `RESULTS_APPROVAL` (005, `results.approve_release`); `ENROLLMENT_SUSPENSION, ENROLLMENT_RESUME, FILE_WITHDRAWAL, NEXT_YEAR_TYPE_CHANGE` (005, `enrollment_changes.decide`). 005's `ENROLLMENT_TYPE_CHANGE` is renamed **`NEXT_YEAR_TYPE_CHANGE`** (it collided with 002's workflow-managed type of the same name); `EXCEPTIONAL_YEAR` stays 002's type and 005 supplies its handler.

### 4.10 Seat numbers

`seat_numbers` (004) is authoritative; `student_enrollments.seat_number` is a mirror written only by `SeatNumberGenerator` (latest issued; unique index per §4.1). Sequence part uses `SerialNumberAllocator::issueInt`. Branch exam code = `branches.exam_center_code` (003); there is no `BranchExamCode` class.

### 4.11 Response/permission conventions for scoped models

Every new branch-owned model uses `BelongsToBranch`; central reference tables (rule sets, subjects, document types) are protected by permission, not scope. Every endpoint has a foreign-branch test (404 for ids, 403 for permission).

---

## 5. Module gating and API conventions

1. 003 and 002 are **not** behind module switches (client requirement, FR-074); 003 routes sit outside `ShieldedFeatureMiddleware` and carry no `module.closed`. Their coexistence tests (legacy `/grades/sheet` still 423; `CLOSED_MODULES` constant unchanged) stay.
2. 004–008 use `module.closed:<key>` with keys `marks_entry, results_rollover, official_documents, historical_import, reports_statistics`; these are registered in `config/feature_modules.php` (default closed) by **004's** migration/provider; a test in 004 proves a new key is closed with no DB setting and that the legacy constant still works. Opening a key is a deliberate GM action after acceptance, not part of deployment.
3. Route prefixes per §1; all JSON routes live in `routes/api.php` under the existing `/api/v1` group (`auth`, `force.password_change`, `throttle:60,1`). Public verification `/verify/{uuid}` stays a web route (006).
4. Legacy tables/routes (`grade_batches`, `student_grades`, `courses`, `LibyanOfficialGradingEngine`, `executeStudentProgression`) are untouched until 005 guards the legacy rollover (410 while `rollover_v2` on).

---

## 6. Migration ordering and dependency graph

```
001 (11_10): 01 audit v2 cols+triggers ─┬─> every AuditLedger use (002..008)
             02 backups_ledger.kind ────┴─> 005 backup precondition, 007
             AppendOnlyGuard helper ─────> 002 mig02 (decision triggers), 003/004/005/006 event tables
002 (11_12): 02 admin requests/decisions ─> 004 (GRADE_UNLOCK), 005 (types)
             03 roles+perms (DIR role) ──> 003 mig13, 004 mig5, 005, 006, 007, 008 (attach)
003 (11_20): 02 year lifecycle/labels → 03 historical years → 04 section_code → 05 subjects → 06 courses.subject_id
             07 rule_set tables → 08 seed DRAFT packs → 09 operational_windows.period_key
             10 student_enrollments (+status changes) → 11 backfill → 12 branches.exam_center_code → 13 roles+perms (DOC role)
             05,07,09,10 ─> 004      07,10 ─> 005      05,10 ─> 006      03,05,10 ─> 007      03,05 ─> 008
004 (12_01): 01 mark_sheets/marks/events → 02 unlock_requests → 03 seats/confidential → 04 year grade systems → 05 perms → 06 seat patterns (needs 003 mig12)
             01,02 ─> 005 (appeal_subjects.unlock_request_id, MarkReader)   01 ─> 007 (imported sheets/marks)
005 (12_10): results/rounds/releases/appeals/enrollment-changes/rollover tables → perms
             enrollment_results, subject_results ─> 006 (runtime), 007 (provenance + source), 008 (read model + indexes)
006 (12_20): document tables (FK enrollment → 003), signatories override column, perms
007 (01_05): staging tables → provenance columns on 003/004/005 tables (needs all three) → perms → HistoricalImportExecuted
008 (01_15): aggregate tables (FK years/branches/levels/subjects) + additive indexes on 005 tables
```
Hard rules: no migration depends on a LATER one; all `down()` are no-ops/refuse when data exists; every migration guarded; rehearsal (`iiis:rehearse-migration`) on a restored prod copy before each release; permission-attach migrations tolerate a missing OPTIONAL role (e.g. DOC before 003) by skipping with a log line, but a missing DIR role fails (gate G3).

---

## 7. Release train and gates

Features ship dark (closed module / permission-gated) and are opened per acceptance. Order is strict:

| Step | Release | Can reach prod independently? | Gate to deploy (all must hold) |
|---|---|---|---|
| 1 | **001** 2.6.0 | Yes — first | Ops prerequisites O-1..O-3 (below); local rehearsal of 4 migrations on a restored prod copy; restore drill (SC-002) done once. |
| 2 | **002** 2.7.0 | Yes, after 001 | 001 live and one verified `PREDEPLOY` backup exists; rehearsal counts per 002 plan; `registration.enforce_branch_approval_permission` left `0`. |
| 3 | **003** 2.8.0 | Yes, after 001 + 002 | 001 live (AuditLedger, predeploy backup, rehearsal); 002 live (DIR role); 13 migrations rehearsed (each < 30 s, backfill < 60 s); no pack published automatically. |
| 4 | **004** 2.9.0 | Dark after 003 | 003 live; `FeatureSwitch` test green (new key closed); load test on restored copy passed (SC-006); to OPEN: ≥ 1 PUBLISHED rule version for the target year. |
| 5 | **005** 2.10.0 | Dark after 004 | 004 live; rollover rehearsal incl. SIGKILL/resume; legacy-rollover guard test; backup accessor test. |
| 6 | **006** 2.11.0 | Dark after 005 | 005 live; mPDF spike on the PRODUCTION binary (`frankenphp php-cli -m` must show mbstring/gd or the `html` renderer is used); fonts present; signatory data confirmed. |
| 7 | **007** 2.12.0 | Dark after 005 (006 not required) | 003+004+005 live; prod prerequisites `zip`, `xmlreader`, upload limits, free disk ≥ 3× DB; load test (500k rows) on a file DB. |
| 8 | **008** 2.13.0 | Dark after 005; best after 007 (10-year comparison needs history); PDF export needs 006 | 005 live; `reports:bench` on synthetic load; aggregates verified against live counts. |

Parallelism allowed: 006 and 007 may swap or run in parallel after 005. Never allowed: 003 before 001/002; 004+ before 003; any feature opened (module switched on) before its acceptance checklist.

**Ops prerequisites (owner 001, verified before step 1)**: O-1 the Laravel scheduler (`schedule:run` cron or equivalent) is confirmed running on the VPS (nightly backup 02:00, `audit:verify-chain` 03:30, 002 hourly alerts, 005 `rollover:warn-overdue`, 008 verify all depend on it); O-2 `composer` is installed on the VPS and `deploy.ps1` runs `composer install` when `composer.lock` changed (needed by 001 `bacon-qr-code`, 006 `mpdf`); O-3 decision on a queue worker: **no feature may depend on a worker for correctness** — 006 batch issuing and 008 slice rebuild must work with `dispatchSync`/artisan fallbacks (`documents:process-batch`, `reports:rebuild-aggregates`) and run from the scheduler; a systemd `iiis-queue.service` is optional.

---

## 8. Deviations / defaults needing client confirmation

| # | Item | Default chosen (where) | Why it needs the client |
|---|---|---|---|
| C-1 | One audit entry per import CHUNK (range + id hash) instead of per row (007) | 007 plan Complexity Tracking | Deviates from Constitution IV wording; per-row provenance + `import:verify` compensate |
| C-2 | Top-students ranking is competition style 1,2,2,4 and ties at the cut-off extend the list beyond N (008) | `TopStudentsRanker`, `tie_mode` setting | Client may expect dense ranking 1,2,2,3 or exactly N rows |
| C-3 | Appeal period "3 calendar days": announcement day = day 1 (005) | `appeals.day_counting` | Legal deadline interpretation |
| C-4 | Phone / guardian phone optional at registration (002 FR-013 literal reading) | seeded setting | Today they are required |
| C-5 | `BASIC_EDUCATION_CERT` required for non-Libyans (swapped for equivalency cert if studied abroad) (002) | seeded setting | Not in the signed list |
| C-6 | Combined-reason requests decided by the strictest holder; HQ may edit core data directly with reason; branch registrar keeps `students.approve_branch`; rejected files archived at 90 days, never deleted (002) | seeded | Practice confirmation |
| C-7 | Level 3 / level 1–2 Computer and English minimum **32** (minutes + sheet) vs **40** (Excel) (003) | 32, `SEED_ASSUMPTION` | Source conflict C6 |
| C-8 | Grade-3 coursework split between periods P1/P2 unknown → no per-period cap (003) | `terms` without caps | Missing data |
| C-9 | Intisab coursework = 0, exam = full mark in seeded packs (003) | DRAFT for review | Forms show no coursework (C15) |
| C-10 | Excused absence → SECOND_ROUND (signed PDF p10) vs SPECIAL_EXAM (005 spec / PDF p11) | `SECOND_ROUND` | Source conflict C5/D12 |
| C-11 | Absence limit blocking round 2: REGULAR 4, INTISAB 3 | seeded per year | Conflict C4 (4 vs 3) |
| C-12 | Raise (+1) default on subject total, not in second round (003) | `raise_scope=SUBJECT_TOTAL` | Conflict C14 |
| C-13 | Intisab minimum age 19 effective 2026-2027 only; earlier years 22 (003/005) | `registration_age.intisab_min_age` | Effective-date confirmation |
| C-14 | Semester minimums are informational; pass is judged on yearly total (003) | `terms.min_*` informational | Excel item 4 open |
| C-15 | Proposed Hijri labels for 1438–1440 (shifted in source) and added 2018-2019 row (003) | `label_hijri_is_proposed` | Official table conflicts (C12) |
| C-16 | Branch exam codes 201..320 matched by name; Tripoli/Gharb absent, 203 unused (003) | review report | C13 |
| C-17 | Consecutive-failure rule for pre-system years: unknown ⇒ not blocked, flagged until 007 imports history (005) | R-6 | Business impact |
| C-18 | Document signatories: 2 vs 3 for diploma; "قسم" vs "وحدة" naming (006) | editable `display_name`/slots | C16/C17 |
| C-19 | Printed layout approval of PDF samples (mPDF) or HTML-snapshot fallback (006) | spike gate | Visual sign-off |
| C-20 | Outlier threshold 30 percentage points (008) | `report_settings` | Business value |

---

## 9. Critical findings to surface

| # | Finding | Impact | Resolution / owner |
|---|---|---|---|
| K-1 | Nightly backup (`EnterpriseBackupService`) does not archive `storage/app/private` (the encrypted vault: photos, medical reports, signatures) | Sensitive files unrecoverable after disaster | Fixed inside 001 (research §2); until 001 is live, take a manual copy of the vault with every deploy. 006's archive dir is also under `storage/app/private` ⇒ covered once 001 ships. |
| K-2 | `StudentController::rejectAndPurgeNonLibyan` hard-deletes students | Violates Constitution I; live today | Replaced by status + archive in 002 (step 2); 001's guard does not cover it. |
| K-3 | `deploy.ps1` never runs `composer install` | A release that adds a dependency (001 bacon, 006 mpdf) 500s every request | 001 adds composer-on-lock-change; O-2. |
| K-4 | `ModuleClosedMiddleware` only checks the code constant ⇒ any NEW module key is OPEN by default | 004–008 would be reachable by everyone on first deploy | `FeatureSwitch` (004) + test; gate G4. |
| K-5 | `SystemAuditTrail::log()` swallows exceptions (66 call sites); `grade_logs` cascades on student delete; audit FKs `SET NULL` on user/branch delete would mutate hashed columns | Audit trail can silently lose/alter entries | 001 (`AuditLedger` throws; guard on users/branches). All features must use `AuditLedger`. |
| K-6 | `lockForUpdate()` is a no-op on SQLite | Duplicate serials under concurrency | Unique indexes + `SerialNumberAllocator` retry (001) used by everyone. |
| K-7 | No documented queue worker/cron on prod | 006 batch / 008 rebuild / scheduled alerts may never run | O-1/O-3; no feature depends on a worker. |
| K-8 | 003's migrations were dated `2026_11_07` (before 001/002) and 003 collided with 001 on changelog 2.6.0 | Wrong order on fresh DB; `ReleaseVersionAndSopTest` conflict | Renumbered (§1). |
| K-9 | Registrations after 003's one-time backfill create no `student_enrollments` row | 004 rosters would silently miss new students | `EnrollmentLedger::createForRegistration` hook (§4.1). |
| K-10 | Legacy `executeStudentProgression` replaces `current_study_year_id` and writes no ledger; still reachable until 005 | Ledger divergence after 003 | 003 flag `academic.enrollment_ledger_on_promotion` (default true); 005 guard returns 410; ops rule: do not run legacy rollover between 003 and 005 without the flag. |
| K-11 | Single SQLite writer + global hash-chain serialises all grade writes | Entry bursts of 46 users may stall | `recordMany` (one head read per save), short IMMEDIATE tx, mandatory load test (G4); PostgreSQL trigger documented (D14). |
| K-12 | `DOCUMENT_SIGNATURE_KEY` rotation breaks all document verification; mPDF on the static/`-gnu` FrankenPHP build may lack `gd`/`mbstring` | Verification outage / no PDFs | 006 SOP note + spike on prod binary + `html` renderer fallback. |
| K-13 | 11 historical years appear in `AcademicYear::all()` selectors | Wrong-year selection | `lifecycle=CLOSED`, `is_historical`, `scopeSelectable` inventory (003 R-7). |
| K-14 | Legacy `getGradeSheet` demo fallback exposes other branches' students | Cross-branch leak (module currently closed) | Stay closed (`grading` in `CLOSED_MODULES`); new stack is scoped (004). |

---

## 10. Change log (files edited by this alignment, 2026-11-06)

See the "Aligned with INTEGRATION.md" note at the top of each file. Edited files (relative to repo root):

- specs/001-safety-foundation/plan.md — added `recordMany`, `issueInt`/`withRetry`, ops prerequisites O-1..O-3
- specs/001-safety-foundation/research.md — SerialNumberAllocator/AuditLedger API additions
- specs/002-registration-fixes/plan.md — `StudentEnrollmentService` -> `RegistrationEnrollmentService`, role ownership, reserved perms dropped
- specs/002-registration-fixes/research.md — rename
- specs/002-registration-fixes/data-model.md — reserved permissions row removed, role ownership note
- specs/002-registration-fixes/contracts/http-endpoints.md — rename
- specs/002-registration-fixes/contracts/admin-request-types.md — rename; GRADE_UNLOCK/RESULTS_APPROVAL decide permissions; 005 types
- specs/003-academic-structure-rules/plan.md — migrations 2026_11_20, version 2.8.0, single role, audit facade
- specs/003-academic-structure-rules/data-model.md — migrations window, enrollment columns/vocab, policy sample keys, migration 13
- specs/003-academic-structure-rules/quickstart.md — migrations window, version
- specs/003-academic-structure-rules/contracts/permissions.md — migration name, director role owned by 002
- specs/003-academic-structure-rules/contracts/audit-and-events.md — event payload, resolver/period/ledger signatures
- specs/003-academic-structure-rules/contracts/rule-engine.md — year-level outcome ownership section
- specs/003-academic-structure-rules/contracts/api.md — envelope, YearCloseGuard, no AssessmentPeriod
- specs/003-academic-structure-rules/contracts/year-policy.schema.json — registration_age.intisab_min_age, central_approval, appeals.day_counting, enrollment_changes, reports
- specs/004-grade-entry-approval/plan.md — prefix, audit, engine/period names, FeatureSwitch ownership, changelog
- specs/004-grade-entry-approval/data-model.md — period_key/operational_window_id/source on mark_sheets, unique key, roster
- specs/004-grade-entry-approval/research.md — MarksAuditor seam, role creator, R12 resolved
- specs/004-grade-entry-approval/quickstart.md — prefix
- specs/004-grade-entry-approval/contracts/marks-api.md — prefix, period gate, audit call
- specs/004-grade-entry-approval/contracts/internal-services.md — rewritten with final names
- specs/005-results-rounds-promotion/plan.md — evaluator rename, engine/ledger/event names, round vocabulary, types
- specs/005-results-rounds-promotion/research.md — same renames; R10 resolved with YearPolicy key map
- specs/005-results-rounds-promotion/data-model.md — `round`, nullable/source columns, enrollment vocabulary
- specs/005-results-rounds-promotion/contracts/internal-services.md — renames, events, ResultsReadModel
- specs/005-results-rounds-promotion/contracts/results-api.md — prefix, year close path, renames
- specs/006-official-documents/plan.md — DocumentSerialAssigner, LocalQrService, deps, migrations window
- specs/006-official-documents/research.md — ResultsReadModel, no-worker fallback
- specs/006-official-documents/data-model.md — alignment note
- specs/006-official-documents/contracts/services.md — allocator rename, ResultsReadModel, StudentEnrollment
- specs/006-official-documents/contracts/http-api.md — ResultsChanged payload
- specs/007-historical-import/plan.md — RuleEngine, provenance owner, prefix, version
- specs/007-historical-import/data-model.md — provenance targets, mark_sheets source, results tables, event
- specs/007-historical-import/research.md — provenance targets
- specs/007-historical-import/contracts/routes.md — prefix /api/v1/import
- specs/008-reports-statistics/plan.md — ResultsReadModel, event rename, policy key, PdfRenderer, no-worker
- specs/008-reports-statistics/research.md — renames
- specs/008-reports-statistics/data-model.md — renames, events
- docs/studies-exams/INTEGRATION.md — created

Not touched (per instructions): app code, DB, git, CLAUDE.md, `.specify` scripts. `spec.md`, `tasks.md` and checklists were not edited; where a spec.md names a retired identifier (e.g. 004 spec `AssessmentPeriod`, 005 spec default for excused absence) this file wins.

## 11. Client resolutions of §8 items (session 2026-11-06) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| C-1 | ACCEPTED: one hash-chained audit entry per import chunk + per-row provenance + `import:verify`. Record as documented exception to Constitution IV. |
| C-2 | Dense ranking **1, 2, 2, 3** (NOT competition 1,2,2,4). Ties at cut-off still all listed. `tie_mode` default `DENSE`. |
| C-3 | Appeal day counting is a **setting** chosen later in the settings page (`appeals.day_counting`: ANNOUNCEMENT_IS_DAY_1 / NEXT_DAY / WORKING_DAYS). No default enforced in docs; seed ANNOUNCEMENT_IS_DAY_1 as editable draft. |
| C-4 | Phone and guardian phone **stay mandatory** (editable setting). |
| C-5 | `BASIC_EDUCATION_CERT` (or equivalency if studied abroad) **required** for non-Libyans (editable). |
| C-6 | Rejected non-Libyan files are **never deleted and never archived/hidden**: they stay visible permanently with status «مرفوض». Remove the 90-day archive behaviour. Other C-6 parts (strictest decider, HQ core-data edit with reason, registrar keeps approve_branch) stand as seeded defaults. |
| C-7 | Computer/English minimum is **per year per subject** in the rule set (no global value). Seed 32 in draft packs. |
| C-8 | Unchanged: no per-period cap for grade-3 coursework until data supplied. |
| C-9 | Intisab: exam = full subject mark, no coursework (confirmed). |
| C-10/C-11 | Per-year settings (D4/D12); seeds as in §8. |
| C-12 | Raise (+1) applies to the **subject total AND the final-exam minimum condition** (40% exam threshold). `raise_scope` = `SUBJECT_TOTAL_AND_EXAM_MIN`; rounds: both unless the year's setting says otherwise. |
| C-13 | Intisab age 19 for new registrations only from its adoption year (Q-005b). |
| C-14 | Semester minimums informational; pass judged on yearly total (confirmed). |
| C-15/C-16/C-18/C-19 | Data/visual items: editable in UI (Hijri labels, exam codes, signatory names/count, «قسم/وحدة»); PDF samples get client visual sign-off at 006 spike. |
| C-17 | Not blocked; flagged «تاريخ غير معروف» for review until history imported (confirmed). |
| C-20 | Outlier threshold setting, default 30 points (confirmed). |
| N-1 | Hotfix version **v2.5.9** standalone (vault backup), ships first. |
| N-2 | Intisab annual renewal: rollover creates a **provisional** INTISAB enrollment; the branch confirms renewal during the registration window; unconfirmed ⇒ counted as dropout (منقطع) for that year. |
| N-3 | `documents.reprint` also granted to `hq_documents_unit_head` for **central** documents (branch roles reprint branch documents). |
| N-4 | Imported students who studied in several institutes are assigned to the branch of their **latest enrollment**; history keeps the institute per year. |

## 12. Client resolutions — registration review (2026-11-07) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| R-1 | Medical report required for BLIND students only, PDF only — confirmed. |
| R-2 | Mother's name: NOT required to be three words. Keep it mandatory (as before 002) but drop the three-word rule (server + wizard + requirements). |
| R-3 | Branch direct change of enrollment status / study type: goes through a CENTRAL REQUEST as in the plan (T059/T062). The existing UI buttons must open/submit the request instead of failing (never a silent or raw error). |
| R-4 | Placement change: no decision type needed. |
| R-5 | Transfer decisions are visible to the RECEIVING branch as well as the sending branch. |
| R-6 | Branch edit mixing core and non-core fields after approval: save the non-core fields directly and send the core fields as a «طلب تعديل بيانات» request (one action, clear message). |
| R-7 | Document replacement deletes the replaced document — keep current behaviour. |
| R-8 | Decide rights for grade-2/3 requests: per permissions granted later in the matrix — keep current. |

## 13. Client resolutions — rule packs (003, 2026-11-07) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| P-1 | INTISAB seeded rules (coursework max 0, exam max = subject max) are confirmed as the starting pack. Still editable per year/subject. |
| P-2 | Computer / English minimum (32 vs 40): no global value; the head of studies & exams sets it per year (and per subject) in the rule editor. The seeded 32 stays a draft value with its review item. |
| P-3 | Appeals day counting (C-3): decided later by the user in the year policy. Seeded ANNOUNCEMENT_IS_DAY_1 remains an editable draft; no default enforced in code. |
| P-4 | Raise scope (exam-minimum condition, second round): set later by the user per year in the rule editor; nothing hard-coded. Seeded value stays a draft with its review item. |
| P-5 | Intisab minimum age (22 / 19 from 2026-2027): set later by the user per year in the year policy; seeded values stay drafts with review items. |
| P-6 | Open: actual subject lists of the 2015 and 2017 packs and the 5 legacy subjects (level/years); Hijri label rule (start−578 vs minutes table); placement wording/level scopes of the ten periods; legacy window key mapping. |
| P-7 | Editing year labels (Hijri/Gregorian) stays with `academic_years.manage` holders (GM, head of studies & exams office); `hq_exams_director` edits rules but not year labels — confirmed intended (2026-11-07). |

## 14. Client resolutions — grade entry (004, 2026-11-07) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| M-1 | HQ holders of `marks.approve_branch` (head of studies & exams office, super_admin) MAY give branch final approval to a sheet of ANY branch (not only their own). |
| M-2 | The blocking absence counter counts DAYS of unexcused absence (attendance days), not absent subject cells. |
| M-3 | Roster sync runs AUTOMATICALLY when an editable sheet is opened (the manual button may stay); a no-change sync writes nothing and audits nothing. |
| M-4 | Review-print signatories: department head + branch director — confirmed. |
| M-5 | First year on the new marks system (D-1): **2026-2027 (current year)**. It is switched to MARKS before `marks_entry` is opened, through the audited switch, only if it has no draft/submitted/rejected legacy batch. Earlier years stay LEGACY read-only (D-3: imported later by 007). Switch rules of legacy-ownership-plan.md (D-2) apply as written. |
| M-6 | Grade-3 per-period caps (C-8): set by the head of studies & exams per year and per subject in the rule editor (a rule field); nothing hard-coded. Until set, cells fall back to the coursework maximum and the validator warns. |
| M-7 | An APPROVED single-cell unlock lets the branch edit that one cell even after the period has closed (audited); other cells stay gated. |
| M-8 | A subject that belongs to one section (subjects.department_id set) has a roster of that section's students only; subjects without a section keep the whole level. |
| M-9 | Central diploma seat numbers: level 3; `{year}` = 2 digits — confirms current implementation. |
| M-10 | Branch managers get `marks.audit_view` for their own branch (isolation already enforced). |
| M-11 | Branch exam codes are entered manually from the branches screen (no fuzzy auto-matching). |
| M-12 | `academic.enrollment_ledger_on_promotion` is ON by default (supersedes the OFF seed). |
| M-13 | Second-round re-sit (005 US2): for the re-sat subject, TOTAL = coursework + second-round exam; the first-round exam mark is EXCLUDED from the total of that subject only, but it stays recorded and DISPLAYED (shown as excluded) in results, sheets and documents. Other subjects unchanged. |
| M-14 | Central results approval (005 US3 approve-central) is HQ-only: a branch-scoped user is refused (403) even if their role holds `results.approve_release`. |
| M-15 | A reopened year (005 US7 reopen) returns to ACTIVE (open for work), not DRAFT — subject to the one-current-year invariant of 003 (see implementation note in the reopen code/tests). |
| M-16 | A DISCONTINUED (dropout) student may NOT be rolled over by exceptional decision; the exceptional path stays limited to TWO_CONSECUTIVE_FAILS (confirms current behaviour). |
| M-17 | Appeals are allowed on SPECIAL and SUPPLEMENTARY rounds too (not only FIRST and SECOND). |
| M-18 | An unlock cycle that was NOT caused by an appeal also recomputes the stale result automatically and dispatches ResultsChanged (cause UNLOCK) — confirms current behaviour. |
| M-19 | Applied suspension / type change are recorded in the enrollment ledger ONLY; legacy `students.status` / `students.study_type` are NOT updated (confirms current behaviour). |
| M-20 | Intisab renewal (N-2, T107/T108): PROVISIONAL Intisab follow-ups must be confirmed within a number of days after rollover set per year in the year policy by the head of studies & exams (no default in code); unconfirmed after the window → treated as discontinued (via the ledger, audited), with a pending-renewals list for branch and HQ. |
| M-21 | REGULAR→INTISAB below the year's Intisab minimum age: allowed only with a written exception note decided by HQ (confirms current behaviour). |
| M-22 | Suspension window is judged at SUBMIT time; a late HQ approval does not penalise the student (confirms current behaviour). |
| M-23 | Intisab renewal window (M-20) is counted from the START of the new year's REGISTRATION period (003 assessment period key REGISTRATION of the target year), plus the policy's N days — one date for all branches. If that year's REGISTRATION period has no start date, nothing auto-expires and the pending list warns. |
| M-24 | HQ (head of studies & exams office / super_admin) may also confirm Intisab renewals for any branch, not only the branch itself. |

## 15. Client resolutions — historical import (007, 2026-11-08) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| H-1 | Old-file gender codes: 1 = male, 2 = female — confirmed. |
| H-2 | Old-file round codes: 1 = FIRST, 2 = SECOND, 3 = SPECIAL, 4 = SUPPLEMENTARY — confirmed. |
| H-3 | Absence flags A/B/C: meaning unknown to the client. Import keeps the raw flag for reference only; it must NOT drive any computation or status, and rows carrying a flag are reported for review. |
| H-4 | `birth_date` is REQUIRED in the students import file (missing = blocker). |
| H-5 | `import:run` from the CLI stays limited to the night window — confirmed. |
| H-6 | Hijri year labels rule: still open (client answers later). |
## 16. Client resolutions — official documents (006, 2026-11-08) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| V-1 | Public verification page shows the student's FULL name. |
| V-2 | The per-subject «الحالة» column stays on the pass form. |
| V-3 | Header texts and signature-slot titles are edited by the client from the settings screen; seeded values are placeholders. |
| V-4 | Hijri day offset +1 (matches the client's sample) — confirmed. |
| V-5 | DejaVu is accepted as the Arabic PDF font. |

## 17. Client resolutions — batch of 2026-11-08 (006/007/008) — AUTHORITATIVE

| Item | Resolution |
|---|---|
| K-1 | Operational sheets (seat-number list, printed mark sheet): PRINT ONLY, no archive row and no serial; each print is written to the audit log (who/when/what). |
| K-2 | Pass rate = passed ÷ (passed + failed). Absentees (excused or not) and transferred students are outside the denominator. |
| K-3 | Conduct certificate and student ID letter: the new issuance REPLACES the two legacy buttons as soon as the `official_documents` module is opened (no separate flag step). Legacy behaviour stays while the module is closed. |
| K-4 | Re-uploading a person after a batch rollback stays REJECTED for manual handling (no automatic revival of voided rows); the rejection message must say so clearly in Arabic. |
| K-5 | A student created by a historical import has a distinct academic status «مستورد» (IMPORTED), not GRADUATED. |
| K-6 | The import approver MAY be the same person who uploaded (`require_separate_approver` off). |
| K-7 | An unknown `official_result` text is a BLOCKER for that row. |
| K-8 | A blank annual status in an old file is stored as ENROLLED with a review WARNING. |
| K-9 | Reprints carry no «copy» mark (bytes identical to the archive). |
| K-10 | A written reason is REQUIRED to reprint a document (audited). |
| K-11 | Reissue stays with the central documents unit head for all documents. |
| K-12 | Documents needing three signatures (diploma transcript, diploma statement, and any FR-003 type): add a third slot whose title and name are set from the signatories settings. |
