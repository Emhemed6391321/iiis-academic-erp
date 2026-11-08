---
description: "Task list for 008-reports-statistics (changelog 2.13.0)"
---

# Tasks: التقارير والإحصائيات (Reports & Statistics)

**Input**: `specs/008-reports-statistics/` (spec, plan, research, data-model, contracts/{http-api,catalog,export-format}.md, quickstart) + `docs/studies-exams/INTEGRATION.md` (AUTHORITATIVE).
**Prerequisites**: 005 live (`ResultsReadModel`, `ResultGate`, events `BranchResultsFinalized`, `CentralResultsApproved`(class by 003), `ResultsChanged`), 003 (levels, subjects, rule sets, `policy.reports.top_students_count`, `operational_windows`), 004 (`mark_sheets`/`marks`, `FeatureSwitch`). Best after 007 (history for the 10-year comparison); `HistoricalImportExecuted` is consumed if present. PDF export needs 006 `PdfRenderer`; 008 may ship xlsx-only without it.
**Tests**: REQUIRED (Constitution VII); tests precede implementation.
**Name rules (INTEGRATION.md wins)**: read results ONLY through `App\Contracts\Results\ResultsReadModel` (`slice(yearId, ?branchId, ?levelId, round)`, `subjectRows`, `ResultRow` incl. `stat_outcome` and `approval_state PRELIMINARY|APPROVED`); named lists use `ResultGate` capabilities (`PASS_FAIL_LISTS`, `SUCCESS_SHEETS`, `GENERAL_SHEET`); event `CentralResultsApproved` (not `ResultsCentrallyApproved`); "assessment period" = `operational_windows` `(academic_year_id, period_key)` (research R7 `assessment_periods` is retired); source indexes go on `enrollment_results`/`subject_results` (research R8 `results`/`result_lines` retired); rounds `FIRST|SECOND|SPECIAL|SUPPLEMENTARY`; permission codes per INTEGRATION catalog; `PdfRenderer` from 006 (`available()`); API under `/api/v1/reports`; envelope `{success,status,message,data?,errors?,code?}` (the contract's `data` shape is kept inside `data`); closed module 423 `MODULE_CLOSED`. No feature may depend on a queue worker: rebuild must run through `reports:rebuild-aggregates` from the scheduler. Aggregates are derived: NEVER DELETE rows (zero out stale keys).

## Format: `- [ ] T### [P?] [US?] Description with exact path`
Migrations: `database/migrations/2027_01_15_0000NN_*.php`, additive, guarded, FKs `restrictOnDelete`, `down()` refuses with data.

---

## Phase 1: Setup

- [x] T001 [P] Create `config/reports.php`: `cache_ttl` 600, `export_row_cap` 20000, `outlier_threshold` default 30, `tie_mode` default `DENSE` (C-2; overridden by 003 `policy.reports.tie_mode`), `periodic_due_days`, `rebuild_batch` 500, `bench_target_ms` thresholds (comparison 1500 internal / 10000 SC-001, branch 500/3000, export 20000).
- [x] T002 [P] Verify `config/feature_modules.php` contains `reports_statistics` (default closed; registered by 004) and append it if absent; add audit event types `REPORT_NAMED_LIST_EXPORTED`, `REPORT_SETTING_CHANGED` in `config/audit.php`.
- [x] T003 [P] Verify 003's YearPolicy schema already contains `reports.top_students_count` (INTEGRATION section 4.2, seed 10) in `specs/003-academic-structure-rules/contracts/year-policy.schema.json`; if the shipped 003 code lacks it, record the blocker in `specs/008-reports-statistics/research.md` (R11) and use `RuleSetResolver` default 10 meanwhile. Do not add the key from 008.

---

## Phase 2: Foundational (blocks all stories)

### Tests first

- [x] T004 [P] Write `tests/Feature/Reports/MigrationsTest.php`: migrations idempotent; tables and unique keys per data-model; additive source indexes exist (guarded with `Schema::hasIndex`) on `enrollment_results` and `subject_results`; permissions (12 `reports.*` codes) exist on `super_admin`; central roles (director, documents head for lists) and branch roles (BM/BEO without `comparison`, `view_preliminary`, `settings.manage`) per INTEGRATION section 3.2; `down()` refuses.
- [x] T005 [P] Write `tests/Feature/Reports/ReportsAccessTest.php`: data-driven over `Route::getRoutes()` for `/api/v1/reports/*`: 401 unauthenticated; 403 without the report's specific permission; 423 `MODULE_CLOSED` with the module closed; branch user passing another `branch_id` gets 403 or only own data (never other rows) - this is the per-endpoint foreign-branch test required by Constitution III (extended per report below).
- [x] T006 [P] Write `tests/Feature/Reports/AggregateBuilderTest.php`: small fixture via a fake `ResultsReadModel`: aggregates equal a manual count (SC-002); idempotent rebuild (same fingerprint -> no change, generation unchanged or bumped consistently); stale keys are zeroed not deleted (assert no DELETE in query log); blind (11 subjects) and INTISAB counted on actual subjects only; excused absence in `absent_excused_count` not failed; `is_partial` flag for imported partial data; `approval_state` PRELIMINARY vs APPROVED from `ResultRow.approval_state`; zero denominator stays NULL.
- [x] T007 [P] Write `tests/Feature/Reports/RebuildTriggersTest.php`: events `BranchResultsFinalized` -> slice PRELIMINARY, `CentralResultsApproved` -> APPROVED, `ResultsChanged` -> rebuild, `HistoricalImportExecuted` -> rebuild of `academicYearIds x branchIds` (imported years have no 005 events, so the listener creates the missing slice rows for every level and round returned by `ResultsReadModel`); with queue driver `sync` AND with no worker (listener only marks STALE and the command `reports:rebuild-aggregates --stale` completes the work); listeners idempotent; rebuild failure leaves slice `FAILED`/`STALE` and never breaks the approval request.

### Implementation

- [x] T008 Create migration `database/migrations/2027_01_15_000001_create_aggregate_tables.php`: `aggregate_slices` (unique `(academic_year_id, branch_id, study_level_id, round)`, `generation`, `source_fingerprint`, `approval_state`, `is_partial`, `status`, `built_at`), `result_aggregates`, `subject_result_aggregates` with natural unique keys and indexes exactly per data-model.
- [x] T009 Create migration `database/migrations/2027_01_15_000002_create_report_support_tables.php`: `report_settings` (unique `(key, academic_year_id)`), `report_runs` (append-only), `periodic_branch_reports` (unique `(branch_id, academic_year_id)`); seed default settings idempotently (`outlier_threshold` 30, `export_row_cap` 20000, `periodic_due_days`).
- [x] T010 Create migration `database/migrations/2027_01_15_000003_add_report_source_indexes.php`: additive indexes on 005 tables `enrollment_results (academic_year_id, branch_id, round, state/outcome ...)` and `subject_results (subject_id, academic_year_id)` per research R8 (use the real 005 column names confirmed in T011); guarded; no data change.
- [x] T011 Confirm the real 005 `ResultRow` and table columns used by indexes and write the confirmed mapping into `specs/008-reports-statistics/research.md` (R11 "source mapping"): `approval_state` values, `stat_outcome`, `band_code`, `source` (`COMPUTED|IMPORTED_OFFICIAL`; imported rows are `is_partial` candidates). Blocks T010 only for index columns.
- [x] T012 Create migration `database/migrations/2027_01_15_000004_add_reports_permissions.php`: `reports.stats.comparison, .gender, .subjects, .grades, .top_students, .lists, .admin, .periodic, .periodic.submit`, `reports.export`, `reports.view_preliminary`, `reports.settings.manage`; attach: central `hq_studies_exams_office_director` (all except `periodic.submit`), `hq_documents_unit_head` (`lists`, `export`) skipped with a log line if the role is absent, branch `branch_manager`/`branch_exams_officer` (`gender, subjects, grades, top_students, lists, admin, periodic, periodic.submit, export`; NOT `comparison`, `view_preliminary`, `settings.manage`), all to `super_admin`; update `RolePermissionMatrixTest`/`BranchManagerPermissionsTest` counts.
- [x] T013 [P] Create models `app/Models/AggregateSlice.php`, `ResultAggregate.php`, `SubjectResultAggregate.php`, `ReportSetting.php`, `ReportRun.php`, `PeriodicBranchReport.php` (`BelongsToBranch` on all branch-owned ones; `ReportRun` append-only via 001 `AppendOnly` trait); register `report_runs` in `config/deletion_guard.php` and the aggregate tables as derived (rebuildable) in a comment there.
- [x] T014 Create `app/Services/Reports/AggregateBuilder.php`: rebuild a slice `(year, branch, level, round)` reading only `ResultsReadModel::slice()` / `subjectRows()`, one grouping pass, upsert in batches of 500, zero keys not present, bump `generation`, compute `source_fingerprint` (count, max `updated_at`, `approval_state`), set `is_partial` for `source=IMPORTED_OFFICIAL` with missing subject rows; uses `withoutGlobalScopes()` explicitly (background context); no SQLite-specific SQL (no `strftime`, no `INSERT OR REPLACE`). Makes T006 pass.
- [x] T015 Create listener `app/Listeners/RefreshAggregatesOnApproval.php` handling `BranchResultsFinalized`, `CentralResultsApproved`, `ResultsChanged`, `HistoricalImportExecuted` (INTEGRATION 4.8 payloads): upsert slice rows as STALE then try an immediate in-process rebuild of that single slice inside try/catch; register in `app/Providers/EventServiceProvider.php`; optional `app/Jobs/RebuildAggregateSliceJob.php` (`ShouldBeUnique`) only as an extra driver. Makes T007 pass.
- [x] T016 Create `app/Console/Commands/ReportsRebuildAggregates.php` (`reports:rebuild-aggregates {--all} {--stale} {--years=} {--branches=}`; idempotent; exit non-zero on failed slices) and schedule `--stale` every 5 minutes and `--all` never (manual) in `routes/console.php` (works from the scheduler, O-1/O-3); document `queue:work` is NOT needed (quickstart section 1/6 wording superseded).
- [x] T017 Create `app/Console/Commands/ReportsVerifyAggregates.php` (`reports:verify-aggregates {--sample=} {--all}`: compare stored aggregates with a live recount through `ResultsReadModel`; any difference -> log + mark slice STALE + exit 1) and schedule nightly; test `tests/Feature/Reports/VerifyAggregatesCommandTest.php` (introduced corruption detected and repaired).
- [x] T018 Create report framework: `app/Services/Reports/ReportQuery.php` (interface `run(array $filters, User $user): ReportResult` returning columns/rows/totals/meta exactly as the contract), `app/Services/Reports/ReportRegistry.php` (code, permission, scope central/branch, `requires_gate` capability, filters), `ReportScope` helper enforcing branch isolation (branch user: `branch_id` forced to own; foreign id -> 403), cache wrapper with key `rep:{report}:{hash(filters,user_scope)}:{generation_max}` (no cache for named lists), `meta.approval{approved_branches, unapproved_branches, unapproved_names}`, `data_as_of`, `includes_preliminary`, `is_partial`.
- [x] T019 Register routes `/api/v1/reports/*` (GET only except settings/periodic) in `routes/api.php` with `module.closed:reports_statistics` and per-route permission middleware; create `app/Http/Controllers/Api/ReportController.php` (`catalog`, generic `show($code)` dispatching to the registry) and `ReportSettingController.php`; `GET /reports/catalog` lists only reports the user may run (SC-007). Makes T005 pass for defined routes.

**Checkpoint**: T004-T007 green; a slice rebuilds from events or from the scheduled command with no worker.

---

## Phase 3: User Story 1 - Pass/fail comparison across branches, subjects, years (P1) - MVP

**Goal**: Central user compares branches, subjects, years from approved results only, with note of unapproved branches and optional "preliminary".
**Independent test**: two branches x two years match a manual count; unapproved results excluded with a count note.

- [x] T020 [P] [US1] Write `tests/Feature/Reports/ComparisonReportsTest.php`: `comparison/branches`, `comparison/years` (difference vs previous year), `comparison/subjects` numbers equal manual counts; PRELIMINARY slices excluded from totals and shown only with `include_preliminary=1` + permission `reports.view_preliminary`, marked `state=PRELIMINARY` and excluded from official `totals` (Q-008a); `meta.approval.unapproved_branches` count/names present; `pct` null with `na:true` for zero denominator; branch user without `reports.stats.comparison` -> 403 (comparison is central only); branch isolation: a branch user cannot obtain other branches via filters.
- [x] T021 [US1] Implement `app/Services/Reports/Queries/ComparisonReport.php` (three variants) on `result_aggregates` / `subject_result_aggregates`; add routes `GET /reports/comparison/branches|years|subjects` (permission `reports.stats.comparison`); extend `ReportsAccessTest`.
- [x] T022 [P] [US1] Create the reports dashboard section `resources/views/dashboard/sections/reports.blade.php` + independent script partial (catalog list, filter bar for year/branch/level/subject/gender/enrollment type/round, table + simple chart, "آخر تحديث" and approval banner, "أولي" badge) and its sidebar entry; follows the existing Alpine pattern, not `scripts.blade.php`.

**Checkpoint**: MVP - comparison reports from approved aggregates.

---

## Phase 4: User Story 2 - Pass rates by institute and gender (P1)

- [x] T023 [P] [US2] Write `tests/Feature/Reports/GenderReportTest.php`: male/female/all per branch and grand total; invariant `sum(gender rows) == total` (SC-006); branch manager sees only own branch (foreign `branch_id` -> 403); central sees all.
- [x] T024 [US2] Implement `app/Services/Reports/Queries/GenderReport.php` and route `GET /reports/gender` (`reports.stats.gender`); extend `ReportsAccessTest` and `TotalsInvariantTest` (`tests/Feature/Reports/TotalsInvariantTest.php`, also used by US4).

---

## Phase 5: User Story 3 - Pass rate per subject, branch and overall (P1)

- [x] T025 [P] [US3] Write `tests/Feature/Reports/SubjectReportTest.php`: per subject entered/passed/failed/absent counts and rate equal manual counts from fixture marks; subject with zero entrants -> "لا ينطبق" (`na:true`) not 0%; excused absence not failed (setting from the year policy `second_round.excused_absence_treatment`); blind/INTISAB use actual subjects; central drill-down by branch; branch isolation.
- [x] T026 [US3] Implement `app/Services/Reports/Queries/SubjectReport.php` and route `GET /reports/subjects` (`reports.stats.subjects`).

---

## Phase 6: User Story 5 - Pass/fail/top lists with central-approval gate (P1)

**Goal**: Named lists are blocked for the branch until central approval; general result sheet allowed after branch final.
**Independent test**: before central approval -> 422 `NOT_CENTRALLY_APPROVED`; after -> list produced; general result allowed at branch-final.

### Tests first

- [x] T027 [P] [US5] Write `tests/Feature/Reports/ListsGateTest.php`: `lists/passed|failed` and `top-students` call `ResultGate::assert('PASS_FAIL_LISTS', branchId, yearId, round)` (mock to prove it is THE check, 008 never re-derives approval) -> 422 `NOT_CENTRALLY_APPROVED` with Arabic reason before approval (SC-003); `lists/general-result` uses capability `GENERAL_SHEET` (>= BRANCH_READY) so it is allowed after branch-final and before central approval; central user also bound by the gate for official lists; lists show only name + seat/academic number, never national id/address (FR-023); level/round/year metadata present; branch isolation with 404/403 per endpoint.
- [ ] T028 [P] [US5] Write `tests/Feature/Reports/NamedListAuditTest.php`: any export or print of passed/failed/top/zeros/absence-with-names creates `report_runs.is_named_list=true` plus an `AuditLedger` entry (`REPORT_NAMED_LIST_EXPORTED`: actor, filters, row count, format) BEFORE the file is streamed; audit failure -> no file (FR-022).

### Implementation

- [x] T029 [US5] Implement `app/Services/Reports/Queries/PassFailListReport.php` and `GeneralResultReport.php` (live, indexed, paginated <= 200) using `ResultsReadModel::slice()`; routes `GET /reports/lists/passed|failed|general-result` (`reports.stats.lists`); make `ReportRegistry` carry `requires_gate` and map errors from `GateDenied` to 422 `NOT_CENTRALLY_APPROVED`.
- [ ] T030 [US5] Implement `app/Services/Reports/NamedListAuditor.php` (writes `report_runs` + `AuditLedger::record` inside the request, called by the exporter and print view) and extend `ReportsAccessTest`.

---

## Phase 7: User Story 4 - Top students and grade-band distribution (P2)

**Goal**: Per-year configurable top-N (default 10 per level per institute) with DENSE ranking (1,2,2,3; C-2), first-round passers only; bands from the year's rule set summing to 100%.
**Independent test**: ties at the cut-off extend the list and the rule is printed; bands total 100.00.

- [ ] T031 [P] [US4] Write `tests/Feature/Reports/TopStudentsRankerTest.php` (pure unit): DENSE ranking 1,2,2,3 (C-2; NOT competition 1,2,2,4), all ties at the cut-off listed; order percentage desc then exam total desc; everyone with rank <= N included (list may exceed N); N read from `policy.reports.top_students_count` of the report's year (not hard-coded; default 10 only as data fallback); only `round=FIRST` and PASSED in an APPROVED slice; setting `tie_mode` honoured (alternatives COMPETITION / EXACT_N still selectable; default DENSE); no percentage re-rounding (uses stored value).
- [ ] T032 [P] [US4] Write `tests/Feature/Reports/GradeBandsReportTest.php`: bands come from the year's `grade_bands`; per institute counts and percentages sum to exactly 100.00 (SC-006, rounding residual assigned deterministically); `ABSENT/TRANSFERRED/PENDING` handled per `stat_outcome`; the tie-rule text appears in `meta.notes` for top students.
- [ ] T033 [US4] Create `app/Services/Reports/TopStudentsRanker.php` (PHP, portable) and queries `TopStudentsReport.php` (live, gate `PASS_FAIL_LISTS`) and `GradeBandReport.php` (aggregates); routes `GET /reports/top-students`, `GET /reports/grade-bands` (`reports.stats.top_students` / `reports.stats.grades`); extend `ReportsAccessTest`, `NamedListAuditTest` (top students is a named list).

---

## Phase 8: User Story 6 - Administrative reports (P2)

**Goal**: Absence, zeros, completion, outliers, student counts, struggling, post-promotion reconciliation.
**Independent test**: zero-marks report lists every zero with absence flag; completion shows % per branch.

- [ ] T034 [P] [US6] Write `tests/Feature/Reports/AdminReportsTest.php`: absence by subject/branch (names on drill-down only; named-list audit applies); zeros distinguish `entry_status ABSENT_*` from VALUE 0; completion per branch/subject/period (`operational_windows.period_key`, sheets entered vs branch/central approved); outliers `|mark% - avg_other%| > threshold` with threshold from `report_settings.outlier_threshold` (default 30, C-20), requires `branch_id`+`academic_year_id` else 422, processed in chunks; student counts/struggling/marks sheet lists; reconciliation compares year N pass/fail counts to year N+1 enrollments created by promotion and lists differences (FR-009); branch isolation on every endpoint; no early-warning report exists (FR-016: assert catalog has none).
- [ ] T035 [US6] Create `app/Services/Reports/Sources/MarksSource.php` (single adapter over 004 `mark_sheets`/`marks`/`entry_status`, no `MarkWriter`, read-only) and queries `AbsenceReport.php, ZeroMarksReport.php, CompletionReport.php, OutlierReport.php, StudentCountReport.php, StrugglingReport.php, PostPromotionReconciliation.php` in `app/Services/Reports/Queries/`.
- [ ] T036 [US6] Add routes `GET /reports/admin/absence|zeros|completion|outliers|student-counts|struggling` and `GET /reports/reconciliation/post-promotion` (`reports.stats.admin`; reconciliation central only) and extend `ReportsAccessTest`; add UI entries.

---

## Phase 9: User Story 7 - Branch periodic report (P2)

- [ ] T037 [P] [US7] Write `tests/Feature/Reports/PeriodicReportTest.php`: branch submits actual start date, partial/semester exams held, final-exam entrants, classes per stage (`POST/PUT /reports/periodic`, permission `reports.stats.periodic.submit`, own branch only, change audited); unregistered fields show "غير مسجل"; central sees all branches in one table with overdue marking by `periodic_due_days`; foreign branch write -> 403/404.
- [ ] T038 [US7] Implement `PeriodicBranchReportQuery`, controller methods and routes (`GET /reports/periodic` `reports.stats.periodic`; `POST/PUT /reports/periodic` `reports.stats.periodic.submit`) with `AuditLedger` on changes; add the branch form to the reports UI.

---

## Phase 10: User Story 8 - Export (Excel/PDF), filters, performance (P2)

**Goal**: Same numbers on screen/xlsx/pdf, scoped by branch, audited for named lists, fast on 10 years x 23 branches.
**Independent test**: exported file equals JSON; branch export contains no foreign rows; benchmark within targets.

### Tests first

- [ ] T039 [P] [US8] Write `tests/Feature/Reports/ExportParityTest.php`: for each report code `export?format=xlsx` content equals the screen `columns+rows+meta` (header rows: title, filters, generated at, user, data_as_of/approval); numbers are real numbers, percentages 2 decimals; filename pattern; `ROW_CAP_EXCEEDED` 422 above `export_row_cap`; branch user export has zero foreign rows (SC-004) for ALL report codes (data-driven); requires `reports.export` + the report's permission.
- [ ] T040 [P] [US8] Write `tests/Feature/Reports/PdfExportAvailabilityTest.php`: when `PdfRenderer::available()` is false the PDF option is not offered in `GET /reports/catalog` (`formats` excludes `pdf`) and `format=pdf` returns 422 `PDF_UNAVAILABLE`; when available, PDF bytes start with `%PDF` and A4 orientation follows column count (> 8 columns landscape); 008 never adds mpdf to composer (006 owns it).
- [ ] T041 [P] [US8] Write `tests/Feature/Reports/IndexUsageTest.php`: `EXPLAIN QUERY PLAN` (isolated in a sqlite-only test helper) shows the planned indexes used for the heavy queries (comparison, subject, passed list, top students).

### Implementation

- [ ] T042 [US8] Create `app/Services/Reports/Exporters/XlsxExporter.php` (SimpleXLSXGen `setRightToLeft(true)`, rows 1-5 metadata, totals row, sheet name <= 31 chars, per-branch sheets for central above cap) and `ExportController` method `GET /reports/{code}/export` (permission `reports.export` + report permission; named lists call `NamedListAuditor` first); builds from the SAME `ReportQuery::run` as the screen (SC-005).
- [ ] T043 [US8] Create `app/Services/Reports/Exporters/PdfExporter.php` (consumes 006 `App\Services\Pdf\PdfRenderer`, Blade views `resources/views/reports/pdf/*.blade.php` tables only, header "الإدارة العامة للمعاهد الدينية", footer with filters/generated-by/page n of N/tie or preliminary notes, repeated table header) and hide PDF in the catalog/UI when `PdfRenderer::available()` is false.
- [ ] T044 [P] [US8] Create dev-only `database/seeders/dev/ReportsLoadSeeder.php` (23 branches x 10 years x 3 levels x ~150 students x 12 subjects, realistic distribution ~75% pass / 3% absent; bulk `DB::table()->insert` in chunks of 1000; targets `database/perf.sqlite`; NOT in the deploy seeder whitelist) and `app/Console/Commands/ReportsBench.php` (`reports:bench`: refuses when `APP_ENV=production`; prints slice rebuild time, heaviest comparison, branch report, 500-name list, xlsx/pdf export, peak memory).
- [ ] T045 [US8] Write `tests/Feature/Reports/ReportsLoadTest.php` (group `perf`) and run `reports:bench` on `perf.sqlite`: comparison 10x23 < 10 s (internal target < 1.5 s), branch report < 3 s (< 0.5 s), export < 20 s, memory recorded; if exceeded, inspect T041 plans, add indexes, re-measure (decision gate D14); record reference numbers in `specs/008-reports-statistics/quickstart.md`.
- [ ] T046 [US8] Add export buttons (Excel/PDF, hidden when unavailable), filter bar polish and "آخر تحديث / حالة الاعتماد" display (FR-020) to `resources/views/dashboard/sections/reports.blade.php`; settings screen for `outlier_threshold` / `export_row_cap` / `periodic_due_days` using `GET/PUT /reports/settings` (`reports.settings.manage`, audited `REPORT_SETTING_CHANGED`) with `tests/Feature/Reports/ReportSettingsTest.php`.

---

## Phase 11: Polish and release

- [ ] T047 [P] Add SOP entries to `procedures.blade.php`: how to read "أولي" vs "معتمد", gate for lists, export audit, scheduler-driven rebuild (`reports:rebuild-aggregates --stale`, `reports:verify-aggregates`), what to do when aggregates look wrong, tie rule text.
- [ ] T048 Add changelog **2.13.0** to `database/seeders/SystemChangelogSeeder.php`; make `ReleaseVersionAndSopTest` pass.
- [x] T049 [P] Add `tests/Feature/Reports/ReadOnlyGuaranteeTest.php`: no report route performs writes to academic tables (query-log assertion: only `report_runs`, `aggregate_*`, `periodic_branch_reports`, `report_settings`, audit tables), and a static scan that Queries never call `ResultsReadModel`-bypassing tables for named results.
- [ ] T050 Rehearse migrations 2027_01_15_000001-000004 with `iiis:rehearse-migration` on a restored production copy (index creation time on large 005 tables measured), then `reports:rebuild-aggregates --all` timing and `reports:verify-aggregates --all` = zero differences (SC-002); record in `quickstart.md`.
- [ ] T051 Release gate G8: 005 live; `reports:bench` numbers recorded; aggregates verified against live counts; scheduler (O-1) running `--stale` every 5 minutes confirmed on the VPS; module `reports_statistics` left CLOSED; PDF shown only if 006 is live and spike passed; client answers on C-2 (tie style) and C-20 (outlier threshold) recorded.
- [ ] T052 Walk `quickstart.md` section 4 manual scenario (preliminary vs approved, central approval refresh in seconds, lists gate, named-list export audit, unlock -> rebuild, foreign-branch filter) and run `php artisan test --filter=Reports`.

---

## Dependencies and execution order

```
Phase 1 -> Phase 2 (tests T004-T007 first; T008-T009 -> T011 -> T010; T012; T013 -> T014 -> T015 -> T016-T017; T018 -> T019)
US1 (MVP) -> US2, US3 (parallel, share aggregates) ; US5 independent of aggregates (live) but needs T018/T030 auditor
US4 needs Phase 2 + T030 (named-list audit) ; US6 needs MarksSource (T035) ; US7 independent
US8 (export) needs at least one report per type; finalise after US1-US7
Polish last
```
- Priority order: P1 US1, US2, US3, US5; then P2 US4, US6, US7, US8.
- 007 is soft: until it ships the 10-year comparison simply has fewer years; PDF depends on 006 only through `PdfRenderer::available()`.

### Parallel examples
- Phase 2 tests T004-T007 together; models T013 alongside migrations.
- After T019: US1 (T020-T022), US2 (T023-T024), US3 (T025-T026), US5 tests (T027-T028) in parallel.
- US4 tests T031/T032, US6 test T034, US7 test T037, US8 tests T039-T041 are all [P].

## Implementation strategy

- **MVP = Phase 1-2 + US1** (aggregate engine + comparison reports + UI shell), then US2/US3/US5 (the other P1 items, including the central-approval gate) before opening the module to anyone; exports (US8) are required before acceptance because every report must be exportable (FR-018) but can ship xlsx-only first.
- Ship dark behind `reports_statistics`; PDF hidden until `PdfRenderer::available()`.
- Benchmark (T045) is the decision gate: if the aggregate strategy misses SC-001, tune indexes before adding features.
- Total tasks: 52 (Setup 3, Foundational 16, US1 3, US2 2, US3 2, US5 4, US4 3, US6 3, US7 2, US8 8, Polish 6).
