---
description: "Task list for 007-historical-import (changelog 2.12.0)"
---

# Tasks: استيراد الطلبة والدرجات التاريخية (2015-2027)

**Input**: `specs/007-historical-import/` (spec, plan, research, data-model, contracts/{routes,artisan,templates,validation-codes}.md, quickstart) + `docs/studies-exams/INTEGRATION.md` (AUTHORITATIVE).
**Prerequisites**: 001 (AuditLedger, backup accessor `BackupLedger::latestVerified()`, DeletionGuard, SerialNumberAllocator for `IMP-`), 003 (subjects incl. `kind='LEGACY'`/`equivalent_subject_id`, `student_enrollments`, rule sets, `RuleEngine::evaluate`), 004 (`mark_sheets` with `source`, `marks`, `FeatureSwitch`), 005 (`enrollment_results`/`subject_results` with `source`). 006 is NOT required.
**Tests**: REQUIRED (Constitution VII); test tasks precede implementation.
**Name rules (INTEGRATION.md wins)**: API prefix `/api/v1/import` (not `/api/import`); results tables are `enrollment_results` + `subject_results` (no table `results`; research R10/R8 wording is retired); engine = `RuleEngine::evaluate(RuleSetSnapshot, StudentMarks, EvaluationContext)`; imported sheets `mark_sheets.source='IMPORT'` with `status='central_approved'` and `*_approved_by NULL`; 007 OWNS all provenance columns (`import_batch_id`, `import_row_id` unique, `import_voided_at`) on `students, student_enrollments, mark_sheets, marks, enrollment_results, subject_results`; rounds `FIRST|SECOND|SPECIAL|SUPPLEMENTARY`; `annual_status` vocabulary (`ENROLLED`, ...); enrollment `source='IMPORT'`; audit command `audit:verify-chain`; envelope `{success,status,message,data?,errors?,code?}`; module `historical_import` closed by default (423 `MODULE_CLOSED`); event `HistoricalImportExecuted(batchId, academicYearIds[], branchIds[])` after each executed AND rolled-back batch. Audit granularity per chunk is client-confirmation item C-1.

## Format: `- [ ] T### [P?] [US?] Description with exact path`
Migrations: `database/migrations/2027_01_05_0000NN_*.php`, additive, `hasTable/hasColumn` guarded, `down()` refuses with data.

---

## Phase 0: Task zero - production checks (before any code)

- [ ] T001 VPS checks (read-only, record results as an appendix "R3 results" in `specs/007-historical-import/research.md`): (a) `systemctl list-units | grep -i -E "queue|worker"` and whether the Laravel scheduler cron runs (O-1) - 007 must NOT depend on a worker either way; (b) `/usr/local/bin/frankenphp php-cli -m | grep -E "zip|xmlreader"` (hard requirement, gate G7); (c) effective `upload_max_filesize`, `post_max_size`, `max_execution_time`, `memory_limit` in the FrankenPHP/Caddy PHP config for the web path and for CLI; (d) `df -h` free disk >= 3x the SQLite file size plus WAL headroom; (e) timezone and whether `systemd-run` is usable by the deploy user. Decide: if `post_max_size` is small, large files go through the inbox folder `storage/app/private/imports/inbox/` (T049).
- [ ] T002 [P] Confirm upstream contracts against the REAL 003/004/005 data models (data-model section 6): `subjects` columns (`official_code`, `kind`, `equivalent_subject_id`), `student_enrollments` columns, `mark_sheets.source`, `marks.raw_value/entry_status`, `enrollment_results.source`/nullable `rule_set_version_id`. Newly created `students` rows (including students who studied in several institutes) get the `branch_id` of their LATEST enrollment in the file (client N-4); the history keeps the institute per year in `student_enrollments.branch_id`. Record mismatches in `specs/007-historical-import/research.md` (new section "R14 contract check"); fix names in later tasks instead of guessing.

---

## Phase 1: Setup

- [ ] T003 [P] Create `config/import.php`: `http_max_rows` 5000, `direct_parse_rows` 20000, `max_file_rows` 100000, `max_file_mb`, `allowed_hours` (20:00-06:00 Libya time), `chunk_default` 500, `chunk_marks` 1000, `chunk_min` 100, `chunk_max` 2000, `heartbeat_dead_seconds` 120, `inbox_path`, `spool_dir`, `numbering_year_label` (2026-2027), `wal_checkpoint_every_chunks` 50.
- [ ] T004 [P] Register module key `historical_import` in `config/feature_modules.php` if 004 has not (default closed) and create audit event types in `config/audit.php`: `IMPORT_UPLOADED, IMPORT_VALIDATED, IMPORT_CODE_CHANGED, IMPORT_APPROVED, IMPORT_REJECTED, IMPORT_STARTED, IMPORT_CHUNK_COMMITTED, IMPORT_CHUNK_FAILED, IMPORT_COMPLETED, IMPORT_ROLLED_BACK`.
- [ ] T005 [P] Register `legacy_study_numbers` (fk `student_id`) and all `import_*` tables in `config/deletion_guard.php` (001 registry; 007's row per INTEGRATION section 2).

---

## Phase 2: Foundational (blocks all stories)

### Tests first

- [ ] T006 [P] Write `tests/Feature/Import/MigrationsTest.php`: all 007 migrations idempotent; provenance columns present on the six tables with unique index on `import_row_id` and multiple NULLs allowed; migration FAILS loudly (message names the table) if 003/004/005 tables are absent; permissions exist on `super_admin` and `hq_it_office` (+ `import.view`, `import.discrepancies.review` on director); no existing data changed (row counts/hash before vs after).
- [ ] T007 [P] Write `tests/Feature/Import/ProvenanceScopeTest.php`: `HasImportProvenance` `NotVoided` scope hides voided rows on all six models without breaking `BranchScope`; `withoutGlobalScope(NotVoided::class)` finds them; full existing students/enrollments/marks suites still pass with the scope (regression run listed in T013).
- [ ] T008 [P] Write `tests/Feature/Import/XlsxStreamReaderTest.php`: streams a generated large xlsx to CSV spool with peak memory under 64 MB, handles shared strings, numeric dates (1900/1904), long numbers as text and flags scientific notation (E_SCI_NOTATION), normalises Arabic-Indic digits and zero-width spaces, skips empty rows, resumes by byte offset, accepts CSV UTF-8 with identical headers.
- [ ] T009 [P] Write `tests/Feature/Import/RunnerLockTest.php`: CAS lock in `import_runtime_locks`, second runner gets "lock taken" (exit 3 / HTTP 409), dead heartbeat (>120 s) is reclaimable, release on exception.
- [ ] T010 [P] Write `tests/Feature/Import/ImportAccessTest.php`: iterate EVERY route under `/api/v1/import` (data-driven from `Route::getRoutes()`), assert: unauthenticated 401, branch user 403 (even if granted the permission by mistake - central-role policy), user without the specific permission 403, closed module 423 `MODULE_CLOSED`, `hq_it_office` allowed. Extended as routes are added.

### Implementation

- [ ] T011 Create migration `database/migrations/2027_01_05_000001_create_import_tables.php`: `import_batches`, `import_rows` (unique `(import_batch_id, file_row_no)`), `import_issues`, `import_row_keys` (unique `(import_batch_id, natural_key)`), `import_code_maps`, `legacy_study_numbers` (number as string, unique `(student_id, number)`, index on `number`, `import_row_id` unique), `import_discrepancies`, `import_field_changes`, `import_runtime_locks` per data-model section 1; FKs `restrictOnDelete`; status columns are strings.
- [ ] T012 Create migration `database/migrations/2027_01_05_000002_add_import_provenance_columns.php`: `import_batch_id` (index), `import_row_id` (unique, nullable), `import_voided_at` (index) on `students, student_enrollments, mark_sheets, marks, enrollment_results, subject_results`, each `hasColumn`-guarded, no FK (SQLite); also add `students.birth_date` index if absent; pre-check that required upstream tables exist and throw a clear exception otherwise (INTEGRATION section 6: needs 003+004+005).
- [ ] T013 Create trait `app/Models/Concerns/HasImportProvenance.php` (global scope `NotVoided`, scope `imported()`) and apply it to `Student`, `StudentEnrollment`, `MarkSheet`, `Mark`, `EnrollmentResult`, `SubjectResult`; run the full existing feature suite and fix regressions (record result in the PR). Makes T007 pass.
- [ ] T014 Create migration `database/migrations/2027_01_05_000003_seed_import_code_maps.php`: idempotently seed `import_code_maps` for branches 201..320 (matched by exam code from 003 `branches.exam_center_code`; unmatched left inactive with note, C-16), subjects 1101..3112 (from 003 `subjects.official_code`), enrollment types (1 REGULAR, 2 INTISAB), gender (1/2), section (1), year table (academic/hijri/gregorian seeded with minutes' values, flagged for correction per the 2018-2019 gap and 1438-1440 shift).
- [ ] T015 Create migration `database/migrations/2027_01_05_000004_add_import_permissions.php`: `import.view, import.upload, import.codes.manage, import.matches.resolve, import.approve, import.execute, import.rollback, import.discrepancies.review` -> `hq_it_office` (all), `hq_studies_exams_office_director` (`import.view`, `import.discrepancies.review`; role must exist or migration fails, gate G3), all -> `super_admin`; update `RolePermissionMatrixTest` expected counts.
- [ ] T016 [P] Create models `app/Models/Import/{ImportBatch,ImportRow,ImportIssue,ImportCodeMap,LegacyStudyNumber,ImportDiscrepancy,ImportFieldChange}.php` (status vocabularies validated in PHP; `ImportBatch` state machine uploaded->parsing->parsed->validating->validated->needs_review->approved->executing<->failed->executed->rolling_back->rolled_back, rejected from any state before approved; `public_no` `IMP-YYYY-NNNN` via 001 `SerialNumberAllocator::issue`).
- [ ] T017 Create `app/Services/Import/XlsxStreamReader.php` and `app/Services/Import/SpoolFile.php` (ZipArchive::getStream + XMLReader, shared strings array with a 200k cap and temp-table fallback, CSV spool with byte-offset cursor). Makes T008 pass.
- [ ] T018 Create `app/Services/Import/ImportRunner.php` skeleton: `runSlice(ImportBatch, int $budgetSec): SliceResult`, phase router, CAS lock + heartbeat, resume from `phase`/`cursor_row_id`, adaptive chunk size (double if <100 ms, halve if >400 ms within [100,2000]), `usleep` between chunks; phases are plugged by later stories. Makes T009 pass.
- [ ] T019 Register routes group `/api/v1/import` in `routes/api.php` with `module.closed:historical_import` + central-role policy `app/Policies/ImportPolicy.php` (rejects any user with a branch scope even if permitted) and empty controllers `app/Http/Controllers/Api/Import/{Batch,CodeMap,Template,Review}Controller.php`. Makes T010 pass for the routes defined so far.
- [ ] T020 [P] Create service `app/Services/Import/ImportAuditor.php` wrapping `AuditLedger::record` for batch/chunk events (range of `file_row_no`, count, sha256 of ids; chunk granularity per Complexity Tracking; APPROVED by the client as a documented exception to Constitution IV - C-1); a failed audit write fails the chunk (Constitution IV).

**Checkpoint**: T006-T010 green; empty batch can be created, parsed to spool and locked.

---

## Phase 3: User Story 1 - Official templates with code sheets (P1)

**Goal**: IT officer downloads three xlsx templates with instructions sheet, live code sheet and printed template version.
**Independent test**: download all three; columns and codes match stored tables; old template version accepted if compatible, rejected otherwise.

- [ ] T021 [P] [US1] Write `tests/Feature/Import/TemplatesTest.php`: three templates (`students, enrollments, marks`) with sheets `البيانات`/`تعليمات`/`الرموز`, header row exactly per `contracts/templates.md`, text format on long-number columns, template version cell; after adding a branch code a new download contains it; uploading an older compatible version is accepted, missing required column rejected before any processing naming the column; no total/percentage columns exist (Principle V).
- [ ] T022 [US1] Create `app/Services/Import/TemplateBuilder.php` (SimpleXLSXGen, RTL, hidden Arabic description row, code sheet from `import_code_maps`) and `TemplateController` endpoints `GET /api/v1/import/templates` and `GET /api/v1/import/templates/{type}/download` (permission `import.view`); append to `ImportAccessTest`.
- [ ] T023 [P] [US1] Create the import dashboard section `resources/views/dashboard/sections/import.blade.php` + independent script partial (templates list/download) and its sidebar entry (central, IT role only; hidden for branch users).

---

## Phase 4: User Story 2 - Editable code tables (P1)

**Goal**: IT officer edits/deactivates codes, links pre-2018 subjects to catalog entries, never deletes used codes.
**Independent test**: edit a code and re-validate a sample batch; deactivate a used code; no DELETE route exists.

- [ ] T024 [P] [US2] Write `tests/Feature/Import/CodeMapsTest.php`: add/edit/deactivate each `map_type`; a code used in any batch row cannot be deleted (no DELETE route at all) and deactivation is offered; each change writes `IMPORT_CODE_CHANGED` audit with old/new/reason (reason mandatory); historical subject names per year map to one catalog subject (FR-004); pre-2018 subject without code gets internal `H-xxxxx` code and `kind='LEGACY'` subject, optional `equivalent_subject_id` never affects results (Q-007c); bulk-link endpoint links observed historical names.
- [ ] T025 [US2] Implement `CodeMapController` (`GET/POST/PUT /code-maps[/{id}]`, `POST /code-maps/{id}/deactivate`, `POST /code-maps/bulk-link-subjects`) with `app/Services/Import/CodeMapService.php` (permission `import.codes.manage`, audited, creates LEGACY subjects via 003's catalog service, never via raw inserts if 003 provides a service); extend `ImportAccessTest`.
- [ ] T026 [P] [US2] Add code-tables UI (tabs per map type, year-table correction for the 2018-2019 gap and 1438-1440 shift, deactivate with reason) to `resources/views/dashboard/sections/import.blade.php`.

---

## Phase 5: User Story 3 - Staging upload and automatic validation (P1)

**Goal**: Upload writes only to staging; validation classifies every issue by code; live tables untouched.
**Independent test**: file with every error type -> all detected, no live-table change.

### Tests first

- [ ] T027 [P] [US3] Write `tests/Feature/Import/StagingIsolationTest.php`: row counts and key hashes of `students, student_enrollments, marks, mark_sheets, enrollment_results, subject_results, legacy_study_numbers` identical before and after upload+parse+validate (SC-001); duplicate file hash gives `W_DUP_FILE`.
- [ ] T028 [P] [US3] Write `tests/Feature/Import/ValidationCodesTest.php` with a fixture containing every code of `contracts/validation-codes.md` (E_TEMPLATE_VERSION, E_MISSING_COLUMN, E_SCI_NOTATION, E_TYPE, E_CODE_UNKNOWN per kind, E_SUBJECT_UNMAPPED, E_DUP_IN_FILE, E_DUP_LIVE, E_MARK_GT_MAX with message naming mark/max/rule version, E_IDENTITY_CONFLICT, E_NATIONAL_ID_FORMAT, E_ENROLLMENT_MISSING, E_FUTURE_YEAR/E_YEAR_ORDER, W_LEGACY_FORMAT, W_NO_RULESET, W_MISSING_SUBJECTS (per year pack: 13/11/12 subjects), W_NAME_DATE_MATCH, W_DUP_FILE, W_NO_ACADEMIC_NUMBER): 100% detected, zero false positives on clean rows (SC-002), Arabic message contains row, column, value, reason (FR-008); same student two enrollments in one year -> history conflict; edge cases: Arabic-Indic digits, leading zeros kept as text, imported 85 vs max 80 flagged only with a published/frozen rule set (no pack -> W_NO_RULESET not blocker).
- [ ] T029 [P] [US3] Write `tests/Feature/Import/UploadTest.php`: multipart upload and `inbox_file` registration create a batch (`parent_batch_id` null), original stored under `storage/app/private/imports/{batch_id}/` with sha256, <=20k rows parsed inline else waits for `import:run`, size/row limits (413/422), audit `IMPORT_UPLOADED`, permission `import.upload`, branch user 403.

### Implementation

- [ ] T030 [US3] Implement `BatchController@store/index/show` (`POST/GET /batches`, `GET /batches/{id}` with status, phase, counters, ETA and the ready-to-copy artisan command) and parse phase in `ImportRunner` (spool -> `import_rows` bulk insert, `row_hash`, `identity_key` normalisation, `years_json`).
- [ ] T031 [US3] Create `app/Services/Import/RowValidator.php` implementing the 6 stages of research R4 in order (structure, codes from in-memory maps, in-file duplicates via `import_row_keys`, live duplicates via `whereIn` batches of 1000, rule-year checks via `RuleSetResolver`/`RuleSetSnapshot->limitsFor`, completeness) writing `import_issues`; read-only on live tables. Makes T027/T028 pass.
- [ ] T032 [US3] Add validate phase to `ImportRunner` (cursor resume, batch counters `error_count/warning_count`, status `validated`/`needs_review`), `BatchController@rows` (`GET /batches/{id}/rows` with filters status,row_type,severity,code,match_status, paginated) and the upload/progress UI in `resources/views/dashboard/sections/import.blade.php`.
- [ ] T033 [US3] Create artisan command `app/Console/Commands/ImportRun.php` (`import:run {batch} [--until-done] [--max-minutes=240] [--sleep-ms=50] [--chunk=500] [--force-hours]`; exit codes 0/2/3/4 per `contracts/artisan.md`; refuses to start outside `import.allowed_hours` unless `--force-hours`) and `ImportStatus` (`import:status {batch}` with rows/s, ETA, WAL size) with `tests/Feature/Import/ImportRunCommandTest.php`.
- [ ] T034 [US3] Add the HTTP slice driver `POST /batches/{id}/run-slice` (permission `import.execute`, 15 s budget, 409 when rows > `import.http_max_rows`, 409 on lock, always allowed for small batches) in `BatchController` with `tests/Feature/Import/RunSliceTest.php` (small batch completes by repeated calls; large batch refused with the artisan command in the message; branch user 403).

---

## Phase 6: User Story 4 - Error report and corrected re-upload (P1)

**Goal**: Downloadable error/warning report; corrected file creates a linked child batch.
**Independent test**: report line count equals batch counters and cites original file row numbers.

- [ ] T035 [P] [US4] Write `tests/Feature/Import/ErrorReportTest.php`: xlsx report of 120 issues has 120 rows with original `file_row_no`, column, code, message, severity, sortable; `POST /batches/{id}/resubmit` creates a new batch with `parent_batch_id` and does not modify the parent or its rows.
- [ ] T036 [US4] Implement `GET /batches/{id}/issues/report` (SimpleXLSXGen, streamed in pages) and `POST /batches/{id}/resubmit` (reuses upload pipeline; permission `import.upload`/`import.view`); extend `ImportAccessTest`; add report/resubmit buttons to the batch UI.

---

## Phase 7: User Story 7 - Person matching with manual review (P1)

**Goal**: Every person is matched national id -> passport/admin no -> legacy number; conflicts hold for manual review; no auto-merge on fuzzy matches.
**Independent test**: file with existing, duplicate and conflicting people yields link, skip and hold.

### Tests first

- [ ] T037 [P] [US7] Write `tests/Feature/Import/StudentMatcherTest.php`: exact national id links (no new student); passport/admin number for non-Libyans; legacy number via `legacy_study_numbers` and `students.ministry_student_id`; national id of A with legacy number of B -> `E_IDENTITY_CONFLICT` hold; fuzzy name (normalised: diacritics, alef/ya/ta-marbuta, >=3 of 4 names, similarity >=0.90) + exact birth date -> ALWAYS `needs_review` never auto; same person repeated inside the file is grouped first; SC-004: 20% pre-existing students produce zero duplicates after execution.
- [ ] T038 [P] [US7] Write `tests/Feature/Import/MatchResolutionTest.php`: `GET /batches/{id}/matches` shows field differences; `POST .../matches/{row}/resolve` with `decision link|create|skip` and per-field `keep|overwrite`; live fields are never overwritten without an explicit per-field decision (FR-019), decisions recorded in `import_field_changes`; unresolved matches block approval (T044); permission `import.matches.resolve`; branch user 403; two concurrent batches touching the same student are refused (FR-016).

### Implementation

- [ ] T039 [US7] Create `app/Services/Import/StudentMatcher.php` (normalisation helpers, indexed `whereIn` lookups in batches, PHP similarity) setting `planned_action`, `match_status`, `matched_student_id` during validate phase.
- [ ] T040 [US7] Implement `ReviewController@matches/resolve` + `FieldDiffService` and the match-review UI (link / create new / skip, per-field keep/overwrite) in `resources/views/dashboard/sections/import.blade.php`.

---

## Phase 8: User Story 5 - Technical review and approval (P1)

**Goal**: IT approves/rejects with summary; blockers prevent approval; warnings need explicit acknowledgement.
**Independent test**: blocker batch cannot be approved; clean batch is approved with a seven-field audit entry.

- [ ] T041 [P] [US5] Write `tests/Feature/Import/ApprovalTest.php`: approve with blocker -> 422 with reason; unresolved matches -> 422; warnings require `ack_warnings`; approve requires `import.approve`; reject requires reason; audit entry has the seven fields (actor, second-precision time, entity, old status, new status, reason/note, request no `IMP-...`/approver); branch manager 403; approve refuses if `BackupLedger::latestVerified()` is older than 1 h or free disk < 3x DB (FR-016, R7); approval stores `backup_ledger_id` and `result_modes` per year (blocked per year without a published rule set when mode is `computed`: US9 scenario 3).
- [ ] T042 [US5] Implement `ReviewController@approve/reject` (`POST /batches/{id}/approve|reject`) and `app/Services/Import/BatchApprovalService.php` (summary counts: new students, matched, enrollments, marks, errors, warnings, discrepancies; capacity check for academic numbers under the 9999 prefix cap before approval, R12); extend `ImportAccessTest`; add summary + approval dialog to the UI.

---

## Phase 9: User Story 6 - Idempotent chunked execution with resume (P1)

**Goal**: After approval, writes run in short chunks, can be killed and resumed with zero duplicates.
**Independent test**: kill at 40%, resume, run twice; final counts equal a clean run.

### Tests first

- [ ] T043 [P] [US6] Write `tests/Feature/Import/ExecutionIdempotencyTest.php`: run twice -> second is "already executed" with no change; random kill (`--max-minutes` tiny + loop) then resume gives identical final counts (SC-003/SC-007: at most one chunk of progress lost); a chunk failing on a unique violation retries row by row inside a savepoint and marks the failing row; failure leaves previous chunks intact and batch `failed` with `failed_phase`/`last_error`; second concurrent `import:run` gets exit 3; execution refused without a valid `backup_ledger_id` within 1 h; dispatches `HistoricalImportExecuted` once on completion.
- [ ] T044 [P] [US6] Write `tests/Feature/Import/CommitterTest.php`: students created only for `create` rows and each carries `import_batch_id/import_row_id`; legacy numbers stored as text with leading zeros, multiple per student, unique `(student_id, number)`, first-seen year; enrollments created with `source='IMPORT'`, historical `branch_id` preserved even when the branch is inactive or the student later transferred (US10), `annual_status` mapped, unique `uq_enrollment_student_year_active` respected (conflict with an existing live 2026-2027 enrollment is flagged); mark sheets `source='IMPORT'`, `status='central_approved'`, approved_by NULL, nullable `rule_set_version_id`/`operational_window_id`, `period_key` from template term/column; `marks.raw_value + entry_status` only, bulk insert never via `MarkWriter`; official results stored in `enrollment_results`/`subject_results` with `source='IMPORTED_OFFICIAL'`; imported records are locked (edit only through 004 unlock request) (FR-031).

### Implementation

- [ ] T045 [US6] Create committers in `app/Services/Import/Committers/`: `StudentCommitter` (+ `LegacyNumberCommitter` for `legacy_study_numbers`), `EnrollmentCommitter` (through 003 `EnrollmentLedger` is NOT used for speed; bulk insert with `source='IMPORT'` per INTEGRATION 4.1, uniqueness handled with `insertOrIgnore`-equivalent portable logic and savepoint fallback), `MarkCommitter` (sheet per `(branch, year, level, subject, period_key, round)` + marks bulk insert in <=2000-row inserts), `ResultCommitter` (imported official results). Each chunk = one IMMEDIATE transaction updating `import_rows.status/live_table/live_id` in the same transaction; no SQLite-specific SQL (portability).
- [ ] T046 [US6] Implement execute phases in `ImportRunner` in fixed order (students, legacy, enrollments, marks, results, numbering, discrepancy), `cursor_row_id` resume, `committed_count`, per-chunk `ImportAuditor` entry, `usleep` between chunks, `wal_checkpoint(PASSIVE)` through an isolated adapter `app/Support/Database/WalCheckpoint.php` that no-ops unless `driver=sqlite`, and event `app/Events/HistoricalImportExecuted.php` (flat in `App\Events`) dispatched at the end.
- [ ] T047 [US6] Implement `ImportRunner` backup precondition (`BackupLedger::latestVerified()` age <= 1 h, size > 0, checksum present) and the dead-lock reclaim path; progress endpoint fields (phase, cursor, rows/s) in `GET /batches/{id}`; progress bar UI.

---

## Phase 10: User Story 8 - Permanent, searchable legacy study number (P1)

**Goal**: Legacy number is permanent, text, multi-valued, searchable, branch-isolated.
**Independent test**: import student with 307470001, search finds him in < 2 s with 300k rows; cannot be edited/deleted.

- [ ] T048 [P] [US8] Write `tests/Feature/Import/LegacyNumberSearchTest.php`: exact and prefix search via `GET /api/v1/import/students/search?legacy_number=` and the main students screen filter (permission `students.view`); results restricted by `BranchScope` (branch user never sees another branch's student; central sees all); two students with the same legacy number -> conflict flagged; multiple numbers shown with date/source on the student file; update/delete attempts rejected (no routes; `DeletionGuard`); `W_LEGACY_FORMAT` warns on non-9/8-digit without blocking; performance assertion < 2 s on a seeded 300k-row table (SC-008, group `load`).
- [ ] T049 [US8] Implement the search endpoint, add the legacy-number filter to the existing students list controller/screen, and show all legacy numbers (with date and source) in the student file view; add `inbox_file` listing endpoint `GET /api/v1/import/inbox` (permission `import.upload`) used by T029/T030; extend `ImportAccessTest`.

---

## Phase 11: User Story 9 - Historical results modes and discrepancy report (P2)

**Goal**: Official old results stored as issued; parallel computation with the year's own rule set produces a discrepancy list; optional computed mode per year.
**Independent test**: official 64.60 vs computed 64.55 flagged, official value untouched.

- [ ] T050 [P] [US9] Write `tests/Feature/Import/DiscrepancyTest.php`: `DiscrepancyAnalyzer` calls `RuleEngine::evaluate` with the historical year's `RuleSetSnapshot` (never the current year's), writes only `import_discrepancies` (kinds total, percentage, pass_fail, grade_band, overall_result, missing_subject), never changes `IMPORTED_OFFICIAL` results; year without published/frozen pack -> comparison skipped with "no rules" in the report and `computed` mode refused (FR-030); `computed` mode stores `source='COMPUTED'` rows alongside official ones; `review_status` open/accepted_official/escalated via `POST /discrepancies/{id}/review` (permission `import.discrepancies.review`, directors may view); xlsx comparison report lists 100% of flags (SC-012).
- [ ] T051 [US9] Create `app/Services/Import/DiscrepancyAnalyzer.php` and the discrepancy phase in `ImportRunner`; endpoints `GET /batches/{id}/discrepancies`, `GET /batches/{id}/discrepancies/report`, `POST /discrepancies/{id}/review`; extend `ImportAccessTest`; add comparison UI tab.

---

## Phase 12: User Story 10 - Historical institute per year (P2)

- [ ] T052 [P] [US10] Write `tests/Feature/Import/HistoricalBranchTest.php`: student studied at 307 then 306 -> earlier enrollments keep 307 and the `students.branch_id` is 306 (latest enrollment, N-4); closed institute kept via inactive code map with `W` warning; reading the history later still obeys `BranchScope` (a branch sees only enrollments of its own branch id). Implementation is covered by T045 (`EnrollmentCommitter`); this task only adds fixtures and fixes any gap found.

## Phase 13: User Story 11 - Batch rollback without deletes (P2)

**Goal**: Whole-batch logical rollback before use; nothing hard-deleted; non-imported data untouched.
**Independent test**: execute, rollback, counts and hashes match the pre-import snapshot (SC-009).

- [ ] T053 [P] [US11] Write `tests/Feature/Import/RollbackTest.php`: rollback sets `import_voided_at` in reverse order (numbering -> results -> marks -> enrollments -> legacy -> students), no row is DELETEd (assert via query log and row counts including voided), pre-existing linked student keeps data, `import_field_changes` reverted only when current value still equals the imported one else `revert_conflict=true`; blocked with listed usages when a mark was edited via unlock, a document was issued (006 `issued_documents`), a rollover ran, or a central approval/announcement used the data (FR-032); resumable and idempotent in chunks; academic number generated for a voided student stays reserved; `reason` mandatory; audit entry; event `HistoricalImportExecuted` dispatched after rollback; unlike count snapshot equality with the pre-execution snapshot.
- [ ] T054 [US11] Create `app/Services/Import/BatchRollbackService.php`, `app/Console/Commands/ImportRollback.php` (`import:rollback {batch} --reason= [--chunk=500]`), `POST /batches/{id}/rollback` (permission `import.rollback`, 422 with usage list), and the usage detector (`app/Services/Import/RollbackUsageDetector.php`, soft-checks tables of 004/005/006 by `hasTable`); extend `ImportAccessTest`; UI button with reason dialog.

## Phase 14: User Story 12 - New academic number policy (P2)

- [ ] T055 [P] [US12] Write `tests/Feature/Import/AcademicNumberPolicyTest.php`: student with a 2026-2027 enrollment gets a new academic number at execution via the existing `AcademicNumberGeneratorService` (gender + registration-year policy, 4-digit sequence); graduate/dropout from earlier years gets none (`W_NO_ACADEMIC_NUMBER`, identity = legacy number); no number generated during upload/validate (FR-023); sequence exhaustion at 9999 fails the chunk with a clear message and the earlier chunks stay (FR-024); unique collision retried up to 3 times.
- [ ] T056 [US12] Create `NumberingCommitter` (`app/Services/Import/Committers/NumberingCommitter.php`) using one short transaction per student; plug into the numbering phase (T046).

## Phase 15: User Story 13 - Audit and performance at scale (P2)

- [ ] T057 [P] [US13] Write `tests/Feature/Import/AuditCoverageTest.php`: every event (upload, validate, code change, approve, reject, start, chunk, fail, complete, rollback) has a seven-field protected entry; audit failure fails the action/chunk; `php artisan audit:verify-chain` passes after the suite (SC-010); `import:verify {batch}` recomputes per-chunk id hashes against the chain and compares `import_rows` counters with live tables; batches, rows, issue reports and original files are never deleted and stay downloadable (no DELETE routes, files kept; FR-038).
- [ ] T058 [US13] Create `app/Console/Commands/ImportVerify.php` (`import:verify {batch} [--snapshot]`; with `--snapshot` stores counts + key hashes of live tables for the rehearsal comparison).
- [ ] T059 [P] [US13] Create `app/Console/Commands/ImportPerfSeed.php` (`import:perf-seed --students= --marks= --seed= --out=`; refuses when `APP_ENV=production`; 20% pre-existing students, 2% scattered errors, 1% fuzzy matches; deterministic by seed) and `database/seeders/ImportFixtureSeeder.php` (small demo batch <=100 rows).
- [ ] T060 [US13] Write `tests/Load/ImportLoadTest.php` (group `load`, real WAL SQLite file, not `:memory:`): 500k mark rows + 50k students: convert >= 3,000 rows/s, validate >= 1,500 rows/s (<= 30 min hard cap SC-005, target <= 6 min), execute >= 300 rows/s (<= 60 min cap, target <= 28 min), rollback >= 600 rows/s, peak memory <= 256 MB CLI / 128 MB HTTP slice, chunk write lock <= 300 ms median; concurrent "user" process (insert a mark + list read) p95 <= 2x baseline (SC-006); write results to `docs/studies-exams/load-test-007.md`.
- [ ] T061 [US13] Run T060 on the reference server (not a laptop) with a restored copy; if targets are missed tune chunk bounds / indexes (EXPLAIN) and re-run; the recorded run is release gate G7.

---

## Phase 16: Polish and release

- [ ] T062 [P] Add SOP entries to `procedures.blade.php`: template use, code tables correction (year-table gaps), review/approval, running `import:run` with `systemd-run`, resume after failure, rollback rules, rehearsal procedure, "no execution inside working hours".
- [ ] T063 Add changelog **2.12.0** to `database/seeders/SystemChangelogSeeder.php`; make `ReleaseVersionAndSopTest` pass.
- [ ] T064 Rehearse the 4 migrations with `iiis:rehearse-migration` on a restored production copy (times, row counts untouched, provenance columns only added).
- [ ] T065 REHEARSAL on a restored production backup per `quickstart.md` section 3: snapshot (`import:verify --snapshot`), upload real files, fix errors, resolve matches, approve, run at night with `import:run --until-done`, measure rates/WAL size/page latency, `import:verify`, review discrepancies, full `import:rollback`, compare counts and hashes to the snapshot (must be identical, SC-009); IT officer signs the report. No production execution before this.
- [ ] T066 Usability check SC-011: IT officer (no developer) downloads a template, fixes a code error, re-uploads and finishes a <=1000-row batch within 30 minutes; record in `quickstart.md`.
- [ ] T067 Release gate G7 checklist: `zip`/`xmlreader` present on prod, upload limits known or inbox path used, free disk >= 3x DB, 500k load test recorded, module `historical_import` left CLOSED, year table corrected before first import, C-1 approved exception to Constitution IV (audit per chunk) recorded in the release notes.

---

## Dependencies and execution order

```
Phase 0 (T001-T002) -> Phase 1 -> Phase 2 (tests T006-T010, then T011-T020)
US1, US2 independent after Phase 2 (US3 needs code maps from T014/T025 only for validation, seed is enough)
US3 (staging+validate) -> US4 (report), US7 (matching, runs inside validate) -> US5 (approval) -> US6 (execution)
US8 needs US6 (data) but its search can be built after T045
US9 needs US6 (committers) ; US10 verified with US6 ; US11 needs US6 ; US12 plugs into US6 numbering phase ; US13 needs US6
Polish last; T065 rehearsal needs everything.
```
### Parallel examples
- Phase 2 tests T006-T010 in parallel; models T016 while migrations T011-T012 are written.
- US1 (T021-T023) and US2 (T024-T026) in parallel with each other and with US3 tests (T027-T029).
- US7 tests T037/T038 and US5 test T041 in parallel; US9 T050, US11 T053, US12 T055, US13 T057/T059 are all [P] once US6 exists.

## Implementation strategy

- **MVP = Phase 0-2 + US1, US3, US4, US7, US5, US6, US8, US2 (all P1)**: smallest usable slice is a small batch (<=5,000 rows, HTTP slice driver) from template -> staging -> validation -> match -> approve -> execute -> legacy-number search. Large-volume operation needs T033 (artisan) and, before any real run, T060/T061/T065.
- P2 (US9-US13) adds discrepancy report, rollback, numbering policy, verification and load evidence; rollback (US11) should be treated as required before the first PRODUCTION execution even though P2.
- Ship dark; execution only after rehearsal sign-off.
- Total tasks: 67 (Phase 0: 2, Setup: 3, Foundational: 15, US1: 3, US2: 3, US3: 8, US4: 2, US7: 4, US5: 2, US6: 5, US8: 2, US9: 2, US10: 1, US11: 2, US12: 2, US13: 5, Polish: 6).
