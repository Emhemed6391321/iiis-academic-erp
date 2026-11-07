---

description: "Task list for 003-academic-structure-rules (v2.8.0)"
---

# Tasks: الهيكل الأكاديمي ومحرك القواعد لكل عام دراسي

**Input**: `specs/003-academic-structure-rules/` (spec.md, plan.md, research.md, data-model.md, contracts/*, quickstart.md) + `docs/studies-exams/INTEGRATION.md` (**wins on conflict**).
**Prerequisites**: 001 (2.6.0) and 002 (2.7.0) released. 003 = changelog **2.8.0**, migrations **`2026_11_20_0000NN_*`** (13 files, numbering fixed by data-model §4.1), module switch: none (permission-gated, FR-074).
**Tests**: REQUIRED (Constitution VII; spec FR-076/SC-012). Within every phase, test tasks come first and MUST fail before the implementation task they cover.
**Canonical names (INTEGRATION.md)**: `AuditLedger` (001) behind facade `AcademicAudit`; `RuleEngine::evaluate`, `RuleSetSnapshot` (+`->policy` = `YearPolicy`), `RuleSetResolver`, `PeriodAvailabilityService`, `EnrollmentLedger` (`createForRegistration`, `createFollowUp`, `changeStatus`, `void`), `RegistrationEnrollmentService` (002), `CentralResultsApproved`, `YearCloseGuard`. There is NO `AssessmentPeriod` class/table (a period = `operational_windows` row by `period_key`) and NO `BranchExamCode` class (`branches.exam_center_code`). 003 creates ONLY role `hq_documents_unit_head`; role `hq_studies_exams_office_director` belongs to 002 (`2026_11_12_000003`) and is only ATTACHED here.

## Format: `[ID] [P?] [Story] Description` — `[P]` = different files, no dependency on an incomplete task.

## Path conventions (Laravel monolith)
`app/Domain/Rules/**` (pure) · `app/Services/Academic/**` · `app/Models/**` · `app/Http/Controllers/Api/Academic/**` · `routes/api.php` · `database/migrations/2026_11_20_0000NN_*.php` · `database/data/academic/**` · `resources/views/dashboard/sections/**` · `resources/views/dashboard/modals/academic_scripts.blade.php` · `tests/Unit/Rules/**` · `tests/Feature/Academic/**` · `tests/Fixtures/academic/**`.

---

## Phase 1: Setup

- [x] T001 Gate check (no code): confirm in the working tree that 001 (`App\Services\Audit\AuditLedger`, `AuditRecord`, `App\Services\Safety\DeletionGuard` + `config/deletion_guard.php`, `AppendOnlyGuard`) and 002 (migration `2026_11_12_000003_add_registration_permissions_and_roles` creating `hq_studies_exams_office_director`; `RegistrationEnrollmentService`) exist; if either is missing STOP (deploy gates G1/G3, INTEGRATION §7). Record result in `specs/003-academic-structure-rules/checklists/prereq-gate.md`.
- [x] T002 Create skeleton directories/namespaces: `app/Domain/Rules/{Support,Snapshot,Input,Result,Engine,Validation}`, `app/Services/Academic`, `app/Http/Controllers/Api/Academic`, `database/data/academic`, `tests/Unit/Rules`, `tests/Feature/Academic`, `tests/Fixtures/academic/{rulesets,marks,expected}`.
- [x] T003 [P] Create `config/academic.php` (non-academic knobs only: backfill chunk size 200, `enrollment_ledger_on_promotion` default true, nightly-backfill window; NO marks/limits/percentages).
- [x] T004 [P] Create test support `tests/Support/AcademicTestCase.php` (migrates, seeds roles/permissions incl. 002 director role, creates Branch A/B, users: super_admin, director, hq_exams_director, branch_manager A/B, branch_exams_officer, hq_it_office, hq_student_affairs, documents head) and `tests/Support/DbSnapshot.php` (row count + sha256 of ordered rows per table, used by SC-006/SC-008 tests and the rehearsal command).
- [x] T005 [P] Register the audit event types listed in `contracts/audit-and-events.md` §1 in `config/audit.php` (+ `tests/Feature/Academic/AuditEventRegistryTest.php` asserting every event type used by 003 exists in the config).

---

## Phase 2: Foundational (blocks all stories)

### 2a Audit facade
- [x] T006 Write `tests/Feature/Academic/AcademicAuditTest.php`: `AcademicAudit::record()` delegates to `AuditLedger::record`/`recordMany` with the seven fields (actor, time, entity, old, new, reason, request_no/approver), throws `AuditWriteFailedException` and rolls back the surrounding transaction; asserts the class holds no own writer/insert (reflection: no `DB::`/`SystemAuditTrail`).
- [x] T007 Implement `app/Services/Academic/AcademicAudit.php` + `app/Services/Academic/AcademicAuditEvent.php` (thin facade/test seam over 001 `AuditLedger`; reason-required rules per event table; FR-068/069/070).

### 2b Permissions and roles (migration 13)
- [x] T008 Write `tests/Feature/Academic/StudiesExamsRolesAndPermissionsMigrationTest.php`: 9 permissions (`academic_years.manage, periods.manage, catalog.manage, rules.view, rules.edit, rules.publish, rules.impact_preview, branch_exam_codes.manage, enrollments.view`) exist; `super_admin` holds all (same migration); role `hq_documents_unit_head` + job position `ROLE_HQ_DOCUMENTS_UNIT_HEAD` created; director role is NOT created here and migration fails (`firstOrFail`) if 002's role is absent; matrix per `contracts/permissions.md` + INTEGRATION §3.2 (DIR all 9; HQX `rules.view|edit|enrollments.view`; BM/BEO `rules.view|enrollments.view`; DOC `enrollments.view`+existing `reports.print_official`; SAF `enrollments.view`; IT none); no existing `roles.name` changed; pre/post snapshot of every pre-existing role's permission set is identical (insert-only, risk R-10); migration is idempotent on second run.
- [x] T009 Implement migration `database/migrations/2026_11_20_000013_add_studies_exams_roles_and_permissions.php` (guarded `hasTable`, insert-only, attaches to DIR via `Role::where('name', …)->firstOrFail()`, `down()` no-op).
- [x] T010 [P] Mirror the same roles/permissions/attachments in `database/seeders/AcademicSystemSeeder.php` (test/dev DBs run migrations before seeding) and register permission labels wherever the permission catalogue is listed (module `academic`).
- [x] T011 Update `tests/Feature/RolePermissionMatrixTest.php` and `tests/Feature/BranchManagerPermissionsTest.php` for the 9 new permissions (counts and expected sets); both must pass unchanged elsewhere.

### 2c Review items (migration 01)
- [x] T012 Write `tests/Feature/Academic/AcademicReviewItemTest.php`: unique logical key `(kind, entity_type, entity_id)` is idempotent (second record = no new row), `deleting` throws, resolve sets `resolved_at/by/note`, all 8 `kind` values accepted.
- [x] T013 Implement migration `2026_11_20_000001_create_academic_review_items_table.php`, `app/Models/AcademicReviewItem.php`, `app/Services/Academic/ReviewItemRecorder.php` (idempotent `record(kind, entityType, entityId, detail)`).

### 2d Pure rule engine (`App\Domain\Rules`) — tests first
- [x] T014 [P] Write structural test `tests/Unit/Rules/NoDatabaseAccessInEngineTest.php` (G20a): scan every file under `app/Domain/Rules`; fail on `use Illuminate\…`, `App\Models\…`, `App\Services\…`, and on calls `DB::`, `now(`, `config(`, `request(`, `Carbon::now`, `Auth::`; also assert engine classes run with the application container NOT booted (extends `PHPUnit\Framework\TestCase`).
- [x] T015 [P] Write `tests/Unit/Rules/NoHardcodedAcademicNumbersTest.php` (G20b / SC-002): token-scan `app/Domain/Rules` for numeric literals other than 0, 1, 100, 10000 and declared scale constants; whitelist only inside `Support/Decimal.php`/`Rounding.php` scale constants.
- [x] T016 [P] Create golden fixtures in `tests/Fixtures/academic/`: `rulesets/y2015_16.json`, `y2017_18.json`, `y2018_plus.json`, `y2018_plus_computer40.json`; `marks/transcript_2023_24_round2.json` (48,48,50,48,40,23,29,42,41,43,49,56 as `total_only`), `marks/transcript_2023_24_split.json`; `expected/*.json` (reason codes, not texts). Values from `data-model.md` §4.3 / quickstart §2.
- [x] T017 [P] Write `tests/Unit/Rules/PolicyAndSubjectRuleSchemaTest.php`: `contracts/year-policy.schema.json` and `contracts/subject-rule.schema.json` parse; every fixture ruleset and the policy sample in `data-model.md` §3.1 validate through `PolicyShapeValidator`; the canonical INTEGRATION §4.2 keys exist (`registration_age.intisab_min_age`, `appeals.day_counting`, `central_approval.required_period_keys`, `enrollment_changes.suspension_window_days`, `reports.top_students_count`, `reports.tie_mode` (default DENSE, C-2), `appeals.day_counting` (3 values, C-3), `second_round.absence_limit_by_type`, `second_round.excused_absence_treatment`, `repeat.max_consecutive_by_type`, `supplementary.*`) and retired keys (`registration_age.REGULAR.max_age`, flat `absence_limit_regular`) are rejected as `UNKNOWN_POLICY_KEY`.
- [x] T018 [P] Write `tests/Unit/Rules/GoldenTranscriptTest.php` — G1 (reference transcript: total 51700 of 88000, `percent_bp` 5875 "58.75", band ACCEPTABLE, `EXAM_SPLIT_UNKNOWN`, outcome PASSED; every `LevelResult` carries `rule_set_version_id` + `content_hash` — FR-039), G2 (split variant, effective exam-min 19/10), G5 (2017-18: 11 subjects, total_max 96000), G18 (determinism: two runs and shuffled input order give byte-identical JSON).
- [x] T019 [P] Write `tests/Unit/Rules/GoldenThresholdsTest.php` — G3 (computer 49/80; 35 passes at min 32, fails at 40), G4 (2015-16 Usul al-Fiqh 79/160 fails `TOTAL_MIN_NOT_MET`, 80 passes, total_max 112000), G6 (levels 1–2 two semesters: year 24/56=80, exam-min 22 on summed exams, 21 fails `EXAM_MIN_NOT_MET`).
- [x] T020 [P] Write `tests/Unit/Rules/GoldenRaiseAndRoundingTest.php` — G7 (raise on subject total 39/40 raised, 38 not, second round without `raise_in_second_round` → `RAISE_NOT_APPLICABLE_ROUND`), G8 (raise on exam-min 18/19 vs 17), G8b (C-12, `raise_scope=SUBJECT_TOTAL_AND_EXAM_MIN`: exam one mark below the 40% exam minimum while subject total also short by ≤N → both raised, `RAISED_SUBJECT_TOTAL`+`RAISED_EXAM_MIN` traced, subject passes; exam two marks below → `RAISE_DEFICIT_TOO_LARGE`; first and second round both apply unless the year's `raise_in_second_round=false`), G9 (39.5 → 40 `ROUNDED_HALF_UP`; `total_rounding=NONE` fails).
- [x] T021 [P] Write `tests/Unit/Rules/GoldenExemptionAbsenceTest.php` — G10 (blind exemption of computer: total_max 80000, percent on 800; without report `EXEMPT_REJECTED_NO_REPORT`), G11 (absence limit 4 then 3 changes `blocks_second_round` with no code change), G12 (excused absence → SECOND_ROUND_ELIGIBLE vs SPECIAL_EXAM_ELIGIBLE), G13 (`fail_outcome` both values).
- [x] T022 [P] Write `tests/Unit/Rules/GoldenEnrollmentTypeAndBandsTest.php` — G14 (INTISAB coursework 0 / exam = max, independent of REGULAR), G15 (band boundaries 49.99/50/64.99/65/74.99/75/84.99/85/100 by cross-multiplication), G16 (`BANDS_NOT_COVERING` for gap / first bound ≠ 0), plus validator error table: `MIN_GT_MAX, NEGATIVE_VALUE, SPLIT_SUM_MISMATCH, EXAM_MIN_GT_EXAM_MAX, EXAM_MIN_PERCENT_REQUIRED, TERMS_SUM_MISMATCH, LEVEL_TOTAL_MISMATCH, RULE_MISSING_FOR_ENROLLMENT_TYPE, ABSENCE_LIMIT_INVALID, APPEALS_INVALID, SUBJECT_MISSING` each with Arabic message and cell `path` (FR-049..054); warnings `LEVEL_HAS_NO_RULES` etc. do not block (Q-003a).
- [x] T023 [P] Write `tests/Unit/Rules/LegacyEquivalenceDocTest.php` (G19, informational): documents the intended rounding difference vs `LibyanOfficialGradingEngine` for levels 1–2 (22.4 → 22); marked `@group informational`.
- [x] T024 Implement `app/Domain/Rules/Support/{Decimal,Rational,Rounding}.php` (integer arithmetic, mark×100, bp scale; HALF_UP/NEAREST/UP/DOWN/NONE).
- [x] T025 [P] Implement `app/Domain/Rules/Snapshot/{RuleSetSnapshot,SubjectRuleSnapshot,TermRule,GradeBand}.php` and `YearPolicy` (+ nested value objects, canonical keys per INTEGRATION §4.2; `RuleSetSnapshot->policy` is `YearPolicy`).
- [x] T026 [P] Implement `app/Domain/Rules/Input/{StudentMarks,SubjectMarks,TermMarks,EvaluationContext}.php` (`round` ∈ FIRST|SECOND|SPECIAL|SUPPLEMENTARY).
- [x] T027 [P] Implement `app/Domain/Rules/Result/{SubjectResult,LevelResult,TraceStep,Reason}.php` (Reason enum = codes in `contracts/rule-engine.md`; `LevelResult.outcome` ∈ PASSED|SECOND_ROUND_ELIGIBLE|NOT_ELIGIBLE_ABSENCE|REPEAT_YEAR|SPECIAL_EXAM_ELIGIBLE|INCOMPLETE).
- [x] T028 Implement `app/Domain/Rules/Engine/SubjectEvaluator.php` (9-step per-subject order: validation, exemption, absence/cheating, terms merge `SUM_TERMS`, total rounding, exam-min NONE|PERCENT|ABSOLUTE, pass conditions, raise (`raise_scope` incl. `SUBJECT_TOTAL_AND_EXAM_MIN` per C-12: total and 40% exam-min deficits each <=N are raised together), verdict + trace). Makes T019/T020 green.
- [x] T029 [P] Implement `app/Domain/Rules/Engine/BandResolver.php` and `EligibilityEvaluator.php` (percent, band, `overall_pass`, absence vs `absence_limit_by_type`, excused treatment, failed-subject cap, `fail_outcome`, `overall_raise`). Makes T021/T022 green.
- [x] T030 Implement `app/Domain/Rules/Engine/RuleEngine.php` (`evaluate(RuleSetSnapshot, StudentMarks, EvaluationContext): LevelResult` and `evaluateSubject(...)`; never throws on student input; missing rule → INCOMPLETE + `RULE_MISSING`). Makes T018 + T014/T015 green.
- [x] T031 Implement `app/Domain/Rules/Validation/{RuleSetValidator,PolicyShapeValidator,Violation}.php` (ERROR|WARNING, `path`, `code`, `message_ar`; hand-written, no composer package). Makes T017/T022 green.
- [x] T032 Run `php artisan test --filter=Rules` and confirm G1–G16, G18, G20 pass with no DB connection; fix defects (checkpoint — no later phase starts on a red engine).

**Checkpoint**: engine + validator + facade + permissions + review-item service are green.

---

## Phase 3: User Story 1 — Academic years with editable Hijri/Gregorian labels (P1) — MVP slice

**Goal**: one unified lifecycle DRAFT→ACTIVE→CLOSED, exactly one ACTIVE, editable labels, 13 seeded years.
**Independent test**: create / relabel / activate / close a year; one ACTIVE always; every gate reads the same state.

### Tests (write first)
- [x] T033 [P] [US1] `tests/Feature/Academic/AcademicYearLifecycleMigrationTest.php`: conversion table (research §R6) incl. anomalies (two current years, `status=ACTIVE` with `is_current=0` → DRAFT + `AMBIGUOUS_YEAR_STATE`, `code='27'`/`name='2027-2026'` → `label_gregorian` NULL + `YEAR_LABEL_INVALID`), legacy columns never dropped, existing `name`/`code` untouched, idempotent re-run.
- [x] T034 [P] [US1] `tests/Feature/Academic/SeedHistoricalYearsTest.php`: years 2015-2016…2027-2028 present incl. missing 2018-2019, `is_historical=1`, `lifecycle=CLOSED` (future → DRAFT), proposed Hijri labels with `label_hijri_is_proposed`, existing rows not modified, second run adds 0.
- [x] T035 [P] [US1] `tests/Feature/Academic/AcademicYearLifecycleServiceTest.php`: activate B closes A in ONE transaction; exactly one ACTIVE; mirror columns (`is_current/is_locked/status`) always consistent; CLOSED→ACTIVE rejected; audit failure rolls back; `reason` required for relabel/close (FR-069); duplicate `label_gregorian` rejected; legacy `SettingsController::createYear/activateYear/lockYear/updateYear` routes still work and now go through the service (swallowed audit `catch` removed); `YearCloseGuard` default no-op and a bound guard can veto close.
- [x] T036 [P] [US1] `tests/Feature/Academic/AcademicYearEndpointsTest.php`: every route of `contracts/api.md` "الأعوام" → 403 without `academic_years.manage` (read: `windows.view|academic_years.manage`), 200 with, envelope `{success,status,message,data?,errors?,code?}`, `DELETE` of year with references → 409 with counts (FR-005), branch user cannot write, foreign-branch read leaks nothing.

### Implementation
- [x] T037 [US1] Migration `2026_11_20_000002_extend_academic_years_with_lifecycle_and_labels.php` (`lifecycle`, `label_gregorian` unique nullable, `label_hijri`, `label_hijri_is_proposed`, `is_historical`; backfill per conversion table via UPDATE on NEW columns only; review items).
- [x] T038 [US1] Data files `database/data/academic/years.php`, `hijri_labels.php` + migration `2026_11_20_000003_seed_historical_academic_years.php` (insert-if-missing by `label_gregorian`/`code`).
- [ ] T039 [US1] `app/Models/AcademicYear.php`: `lifecycle` constants, `scopeSelectable()` (excludes `is_historical` CLOSED from pickers), label validation (two consecutive years), `current()` reads unified state.
- [x] T040 [US1] `app/Services/Academic/AcademicYearLifecycleService.php` (sole writer of year state + mirror, IMMEDIATE short tx, consults `app/Contracts/Academic/YearCloseGuard.php` with `NullYearCloseGuard` default binding in a service provider).
- [x] T041 [US1] Refactor `app/Http/Controllers/Api/SettingsController.php` year methods (create/activate/lock/update) to call the service; remove swallowed audit `catch`.
- [x] T042 [US1] Inventory pass (risk R-7): grep every query that fills year pickers (`AcademicYear::all()` etc.), switch to `selectable()`; record the list in `specs/003-academic-structure-rules/checklists/year-selector-inventory.md`; add a regression assertion in `AcademicYearEndpointsTest`.
- [x] T043 [US1] `app/Http/Controllers/Api/Academic/AcademicYearController.php` + routes in `routes/api.php` (`GET/POST /academic/years`, `PATCH …/labels`, `POST …/activate`, `POST …/close`, `DELETE …`), permission middleware, **no** `module.closed`/Shielded group.
- [x] T044 [US1] Extend `StudyYearDeletionService` so year deletion returns the Arabic reason + reference counts (enrollments, rule sets, periods, grades) instead of a raw FK error (FR-005). `config/deletion_guard.php` rows (append only, 001 registry) are added by the task that creates each table: `subjects` in T053, `rule_sets` in T074, `student_enrollments` in T107.
- [ ] T045 [P] [US1] UI: `resources/views/dashboard/sections/academic_years.blade.php` + Alpine component in `resources/views/dashboard/modals/academic_scripts.blade.php` (list, relabel with reason, activate with confirm, close).

**Checkpoint**: US1 independently demonstrable.

---

## Phase 4: User Story 3 — Stable subject catalog and sections (P1)

(Ordered before US2/US4 because rule packs and period seeding depend on it.)

### Tests (write first)
- [x] T046 [P] [US3] `tests/Feature/Academic/SubjectCatalogSeedTest.php`: 36 official subjects (codes 1101..1112, 2101..2112, 3101..3112) + legacy `LEG-*` without official code; rename identity rule (Quran "وأحكامه"→"وأحكام التجويد", Usul "وقواعده"→"أصول الفقه") keeps `subject_id`; Fiqh Muqaran absent from 2020-2021, present in 2016-2017; historical `subject_year_names`; `SEED_ASSUMPTION` review item for the identity rule; idempotent re-run.
- [x] T047 [P] [US3] `tests/Feature/Academic/CourseSubjectLinkTest.php`: `courses.subject_id` linking is additive — before/after `DbSnapshot` of `courses`, `student_grades` identical except the new column; ambiguous/unmatched → `COURSE_SUBJECT_*` review items, never linked; orphan check = 0; `duplicateCourses` copies `subject_id`; `CourseController::store` auto-links.
- [x] T048 [P] [US3] `tests/Feature/Academic/SubjectCatalogEndpointsTest.php`: every route in `contracts/api.md` "الكتالوج والشُّعب" → 403/200 per `catalog.manage` (read `rules.view|catalog.manage`), review-item routes permission by kind, section add/disable without code change (section code 1 default), delete of subject/section in use blocked (409, deactivate allowed), branch user read-only, audit rows written.

### Implementation
- [x] T049 [US3] Migration `2026_11_20_000004_add_section_code_to_departments.php` (`section_code` unique nullable; set 1 only where `code='DAWAH_USUL_ALDIN'`, else review item).
- [x] T050 [US3] Data file `database/data/academic/subjects.php` (36 + legacy + `names_by_year`) and migration `2026_11_20_000005_create_subject_catalog_tables.php` (`subjects`, `subject_year_names`, restrict FKs, idempotent seed).
- [x] T051 [US3] Migration `2026_11_20_000006_add_subject_id_to_courses_and_link.php` (nullable indexed `subject_id`, no FK; prefix+level map then normalized-name match; review items).
- [x] T052 [P] [US3] Models `app/Models/Subject.php`, `SubjectYearName.php` (delete guards).
- [x] T053 [US3] `app/Services/Academic/SubjectCatalogService.php` (create/update/deactivate/name-per-year/equivalent link/section CRUD/manual course link; usage counting for FR-021) + append `subjects` (and `departments` section usage) rows to `config/deletion_guard.php`.
- [x] T054 [US3] `app/Http/Controllers/Api/Academic/SubjectCatalogController.php` + routes; wire `CourseController::store` auto-link and `duplicateCourses` `subject_id` copy.
- [ ] T055 [P] [US3] UI: `sections/subject_catalog.blade.php` + Alpine in `academic_scripts.blade.php`.

---

## Phase 5: User Story 2 — Ten assessment periods and branch extensions (P1)

### Tests (write first)
- [x] T056 [P] [US2] `tests/Feature/Academic/PeriodAvailabilityServiceTest.php`: `isOpen(periodKey, branchId, academicYearId, levelOrder, at)` for all ten keys; `level_scope` ALL/L12/L3; branch extension opens only that branch; expired extension closed; visible < 1 s after save (SC-009).
- [x] T057 [P] [US2] `tests/Feature/Academic/AssessmentPeriodEndpointsTest.php`: routes of `contracts/api.md` "الفترات العشر" → 403/200 (`periods.manage`; extension also `windows.grant_exception`), close-before-open rejected, copy with year shift, extension requires reason and audits `PERIOD_EXTENDED_FOR_BRANCH`, revoke audits, branch user sees only their branch's extensions (404 on foreign window exception id), non-director cannot edit dates.
- [x] T058 [P] [US2] `tests/Feature/Academic/OperationalWindowCoexistenceTest.php`: legacy `S1_FINAL`/`S2_FINAL`/`S2_FINAL_EXAM` resolve to `S1_EXAM`/`S2_EXAM`; duplicate mapping leaves second row keyless + `WINDOW_KEY_CONFLICT`; `window_type` never modified; existing `OperationalWindowGovernanceTest` and `TimeWindowEnforcementTest` run UNMODIFIED and pass; `check.window:S1_FINAL` still works.

### Implementation
- [x] T059 [US2] Migration `2026_11_20_000009_extend_operational_windows_with_periods.php` (`period_key`, `level_scope`, `sort_order`, unique `(academic_year_id, period_key)`, legacy key mapping, review items).
- [x] T060 [US2] `app/Models/OperationalWindow.php`: `PERIOD_KEYS` declarative constant (10 keys), `provisionPeriodsForYear($yearId)` (ten disabled rows, skips existing); `OperationalWindowException` gets `BelongsToBranch`.
- [x] T061 [US2] Extend `CheckOperationalWindow` middleware lookup (`window_type = X` OR `period_key = alias(X)`), no behaviour change for existing callers.
- [x] T062 [US2] `app/Services/Academic/AssessmentPeriodService.php` (set dates, copy from year with shift, extend/revoke per branch with audit) and `app/Services/Academic/PeriodAvailabilityService.php` (signature per INTEGRATION §2).
- [x] T063 [US2] `app/Http/Controllers/Api/Academic/AssessmentPeriodController.php` + routes incl. `GET /academic/periods/availability`; provision periods on year creation (hook in `AcademicYearLifecycleService::create`).
- [ ] T064 [P] [US2] UI: `sections/assessment_periods.blade.php` + Alpine.

---

## Phase 6: User Story 4 — Versioned rule set per year: copy, publish, freeze (P1)

### Tests (write first)
- [x] T065 [P] [US4] `tests/Feature/Academic/RuleSetMigrationTest.php`: tables/indexes/restrict FKs of data-model §2.4–2.6, 2.9; unique `(rule_set_id, version_no)`, unique rule key; idempotent.
- [x] T066 [P] [US4] `tests/Feature/Academic/RuleSetVersionLifecycleTest.php`: copy from previous year/version leaves source untouched (hash before/after); draft edit audited with old/new; publish blocked on any validator ERROR (SC-010); publish stores snapshot + SHA-256; direct edit of PUBLISHED rejected; amend creates version n+1 with mandatory reason and old stays effective until the new is published; withdraw only if unused and not FROZEN, reason required; FROZEN immutable (SC-005, 0 successful writes incl. via service); concurrent edit → 409 `STALE_ROW_VERSION`; `first_used_at` via `markUsed`.
- [x] T067 [P] [US4] `tests/Feature/Academic/CentralResultsApprovedFreezeTest.php`: event with full payload (`academicYearId, approvalRef, approvedBy, approvedAt, ?studyYearId, ?branchId, ?round, ?releaseId`) freezes the effective PUBLISHED version and audits `RULE_VERSION_FROZEN`; second dispatch idempotent; no effective version → exception logged; later version requires reason.
- [x] T068 [P] [US4] `tests/Feature/Academic/RuleSetResolverTest.php`: `effectiveFor` returns snapshot and verifies `content_hash` (tampered row → error), throws `NoEffectiveRuleSet`; `limitsFor(...)` returns `MarkLimits|null`; `requiresCentral` true for `S2_EXAM, DIPLOMA_FINAL, SECOND_ROUND, SECOND_ROUND_DIPLOMA` from `policy.central_approval.required_period_keys` and always true for level-3 diploma sheets; canonical hash stable under key reordering.
- [x] T069 [P] [US4] `tests/Feature/Academic/RuleSetEndpointsTest.php`: routes "حزم القواعد" → `rules.view|edit|publish` matrix (edit without publish cannot publish — US10-3), 404 on foreign ids, branch user read-only, `compare?a=&b=` value-by-value diff incl. added/removed/changed, print view FR-048, `rules:verify` command detects direct-SQL tampering (R-5), no public freeze endpoint exists.
- [x] T070 [P] [US4] `tests/Feature/Academic/PeriodActivationRequiresPublishedRulesTest.php`: activating a non-REGISTRATION period for a year without effective version is rejected with Arabic message (US4-5); REGISTRATION exempt.

### Implementation
- [x] T071 [US4] Migration `2026_11_20_000007_create_rule_set_tables.php` (`rule_sets`, `rule_set_versions`, `subject_rules`, `rule_simulation_cases`; string statuses; json; restrict FKs).
- [x] T072 [P] [US4] Models `RuleSet`, `RuleSetVersion`, `SubjectRule` (saving/deleting guards: only DRAFT mutable via service; `row_version` bump/check), `RuleSimulationCase`.
- [x] T073 [US4] `app/Services/Academic/RuleSetSnapshotBuilder.php` (rows → `RuleSetSnapshot` + canonical SHA-256).
- [x] T074 [US4] `app/Services/Academic/RuleSetVersionService.php` (create blank/copy, amend, publish via `RuleSetValidator`, withdraw, freeze, `markUsed`) — all writes through `AcademicAudit` in one transaction; append `rule_sets` row to `config/deletion_guard.php`.
- [x] T075 [US4] `app/Services/Academic/RuleSetResolver.php` (+ `MarkLimits`, `NoEffectiveRuleSet`) per INTEGRATION §2.
- [x] T076 [P] [US4] `app/Services/Academic/RuleSetComparer.php` (flat-key diff).
- [x] T077 [US4] `app/Events/CentralResultsApproved.php` + `app/Listeners/FreezeRuleSetOnCentralApproval.php` (register in `EventServiceProvider`/auto-discovery; defined here, dispatched by 005).
- [x] T078 [US4] Console command `rules:verify` (rebuild snapshots, compare hash) in `app/Console/Commands/RulesVerify.php`.
- [x] T079 [US4] Wire the period-activation guard (T070) into `AssessmentPeriodService` using `RuleSetResolver::hasEffective`.
- [x] T080 [US4] `app/Http/Controllers/Api/Academic/RuleSetController.php` + routes (`GET rule-sets`, `POST rule-sets/{year}/versions`, `GET rule-versions/{id}`, `POST validate|publish|withdraw`, `GET print`, `GET compare`).
- [ ] T081 [P] [US4] UI: `sections/rule_sets.blade.php` (versions list, status, publish/withdraw) + `rule_compare.blade.php` + Alpine.

---

## Phase 7: User Story 5 — Subject rules per level and enrollment type; seeded packs (P1)

### Tests (write first)
- [x] T082 [P] [US5] `tests/Feature/Academic/SubjectRulesBatchSaveTest.php`: `PUT rule-versions/{id}/rules` ≤100 per batch, whole batch rejected on any error, `row_version` conflict 409, validation errors 422 with Arabic `path` per cell (FR-054), `DELETE …/rules/{rule}` only on DRAFT, audit `RULES_CHANGED` lists (rule, field, old, new), level with no rules and no expected total publishes with `LEVEL_HAS_NO_RULES` warning (Q-003a), REGULAR and INTISAB stored independently, subject absent in a year does not appear for that level.
- [x] T083 [P] [US5] `tests/Feature/Academic/RulePackSeedTest.php`: 13 DRAFT rule sets/versions (2015-16,2016-17 ← pack 2015 (13 subjects, level 3 only, total 112000); 2017-18 ← pack 2017 (11, 96000); 2018-19…2027-28 ← pack 2018+ (3×12)); nothing auto-PUBLISHED; INTISAB rows coursework 0/exam = max flagged `SEED_ASSUMPTION`; computer/English min 32 seeded per year per subject (no global value, C-7), `raise_scope=SUBJECT_TOTAL_AND_EXAM_MIN` with N=1 and `raise_in_second_round=true` (C-12); `excused_absence_treatment=SECOND_ROUND`, `absence_limit_by_type={REGULAR:4,INTISAB:3}`, `appeals.day_counting=ANNOUNCEMENT_IS_DAY_1` (editable draft, C-3), `intisab_min_age` 22 before 2026-2027 and 19 from 2026-2027 flagged for review; reference simulation case «كشف 2023-2024 المرجعي» seeded; idempotent.
- [x] T084 [P] [US5] `tests/Feature/Academic/GoldenSeedParityTest.php` (G17): snapshot hash of each seeded pack equals the corresponding `tests/Fixtures/academic/rulesets/*.json` canonical hash.
- [x] T085 [P] [US5] `tests/Feature/Academic/Sc001UiOnlyEntryTest.php`: enter the three Excel packs (2015-16, 2017-18, 2018+) into blank versions ONLY through the HTTP rules endpoints (no seeder, no code change) → validate passes with 0 errors and the engine reproduces 517/880 = 58.75% «مقبول» on the 2018+ pack (SC-001).

### Implementation
- [x] T086 [US5] Data files `database/data/academic/rulepack_2015.php`, `rulepack_2017.php`, `rulepack_2018plus.php` (typed values only; policy block per `data-model.md` §3.1 with canonical INTEGRATION keys).
- [x] T087 [US5] `app/Services/Academic/RulePackSeeder.php` + migration `2026_11_20_000008_seed_rule_set_drafts.php` (13 rule sets, version 1 DRAFT, review items for every uncertain value, one summary audit entry `ACADEMIC_SEED_APPLIED`, calls seeder idempotently).
- [x] T088 [US5] Batch rule save/delete in `RuleSetVersionService` (or `RuleBatchService`) + endpoints `PUT …/rules`, `DELETE …/rules/{rule}` in `RuleSetController`.
- [ ] T089 [P] [US5] UI: `sections/rule_editor.blade.php` (grid subject × field per level and enrollment type, live Arabic validation by cell, print overview FR-048) + Alpine.

---

## Phase 8: User Story 6 — Year-level policy (P1)

### Tests (write first)
- [x] T090 [P] [US6] `tests/Feature/Academic/YearPolicyEndpointTest.php`: `PUT rule-versions/{id}/policy` (draft only, `row_version`) persists per year independently — absence limit 4 for one year / 3 for another (`second_round.absence_limit_by_type`); excused treatment SECOND_ROUND|SPECIAL_EXAM; `fail_outcome` both values; repeat limits and `exceptional_year`; blind exemption + medical report; `appeals.{max_subjects,deadline_days,day_counting,failed_only}`; `supplementary.enabled` default false + `max_subjects`; band gap/overlap rejected (`BANDS_NOT_COVERING`); non-integer/negative limits rejected; unknown/retired keys rejected; `expected_totals` per level optional; audit `RULE_POLICY_CHANGED` with diff.
- [x] T091 [P] [US6] `tests/Feature/Academic/PolicyChangesEngineOutputTest.php`: changing a policy value in a draft changes `SimulationService` output immediately (SC-002 second half), using the engine through the service.

### Implementation
- [x] T092 [US6] Policy endpoint + service method in `RuleSetVersionService::updatePolicy` + controller route; validation via `PolicyShapeValidator` + `RuleSetValidator`.
- [ ] T093a [P] [US6] Settings UI for `appeals.day_counting` (C-3): selector with ANNOUNCEMENT_IS_DAY_1 / NEXT_DAY / WORKING_DAYS inside the appeals section of the year-policy form in `sections/rule_editor.blade.php` (and the central settings page entry that links to it); draft-only, `row_version`, audit with reason; seeded ANNOUNCEMENT_IS_DAY_1 as editable draft, no default enforced in code; schema `year-policy.schema.json` accepts the 3 values; test in `YearPolicyEndpointTest` (each value persists, unknown value -> 422).
- [ ] T093 [P] [US6] UI: policy form in `sections/rule_editor.blade.php` (bands editor with computed "to", absence/exemption/appeals/repeat/supplementary/age sections).

---

## Phase 9: User Story 7 — Preview and simulation; impact preview (P2)

### Tests (write first)
- [x] T094 [P] [US7] `tests/Feature/Academic/SimulationServiceTest.php`: no write — query counter shows 0 INSERT/UPDATE outside the audit ledger (and none for simulation itself); per-subject result with status/reason/raise/total/percent/band/eligibility (FR-065); `?compare_with=` returns both results side by side; 12 subjects computed in < 3 s (SC-011); named cases CRUD (`rules.edit` write, `is_golden` undeletable) and `POST simulation-cases/{id}/run {version_id}`; reference case yields 517/880.
- [x] T095 [P] [US7] `tests/Feature/Academic/RuleImpactPreviewTest.php`: with a fake `MarkSetProvider` from fixtures, two versions → affected list (subjects/overall verdict change), zero writes, publishing a new version changes no stored result (Q-003b/FR-078); without a bound provider the endpoint returns `501 NOT_AVAILABLE_YET`; requires `rules.impact_preview`.
- [x] T096 [P] [US7] `tests/Feature/Academic/SimulationEndpointsTest.php`: permissions (`rules.view` simulate; branch users may simulate but cannot save cases), validation errors 422.

### Implementation
- [x] T097 [US7] `app/Services/Academic/SimulationService.php`.
- [x] T098 [P] [US7] `app/Contracts/Academic/MarkSetProvider.php` + `app/Services/Academic/RuleImpactPreviewService.php`.
- [x] T099 [US7] `app/Http/Controllers/Api/Academic/RuleSimulationController.php` + routes (`simulate`, `simulation-cases`, `impact-preview`).
- [ ] T100 [P] [US7] UI: `sections/rule_simulator.blade.php` + Alpine (paste marks, side-by-side compare, saved cases).

---

## Phase 10: User Story 8 — Enrollment ledger, backfill and hooks (P2)

### Tests (write first)
- [x] T101 [P] [US8] `tests/Feature/Academic/EnrollmentLedgerTest.php`: second active row for same student+year rejected (`active_slot`); void then recreate allowed; duplicate seat in (year, branch, level) rejected; immutable `student_id, academic_year_id, study_year_id, branch_id, enrollment_type`; no delete (exception); `changeStatus` writes `enrollment_status_changes` (append-only via `AppendOnly`) + audit with mandatory reason; `annual_status` vocabulary and `source` vocabulary (`BACKFILL|PROMOTION|MANUAL|REGISTRATION|IMPORT`); `StudentEnrollment::active()` = `ENROLLED` and not voided; `BelongsToBranch` scope (branch A user sees none of B).
- [x] T102 [P] [US8] `tests/Feature/Academic/EnrollmentBackfillTest.php`: SC-006 — active student with known level+branch gets one row for the current year (or the registered year when known), nothing in `students` changes (`DbSnapshot` before/after), second run creates 0, `--dry-run` prints counts only, `--since=` limits scope, NEW_DRAFT/PENDING_HQ/REJECTED_REVISION/GRADUATED/EXPELLED/TRANSFERRED skipped and reported, missing branch/level/year → `BACKFILL_EXCEPTION`, batches ≤200 each in its own short transaction, one summary audit `ENROLLMENT_BACKFILL_RUN`.
- [x] T103 [P] [US8] `tests/Feature/Academic/EnrollmentFollowUpTest.php`: SC-007 — legacy `SettingsController::executeStudentProgression` run leaves TWO rows (old kept, new with `previous_enrollment_id`, `source=PROMOTION`); `createFollowUp` signature per INTEGRATION §4.1; flag `academic.enrollment_ledger_on_promotion` off ⇒ no ledger writes and no legacy behaviour change; legacy `students.current_study_year_id/enrolled_academic_year_id` sync only behind the flag; hook failure rolls back that student's step inside its transaction.
- [x] T104 [P] [US8] `tests/Feature/Academic/CreateForRegistrationHookTest.php`: after 002's `RegistrationEnrollmentService` registers/approves a student, exactly one `student_enrollments` row (`source=REGISTRATION`, branch/level/type as at registration) exists in the SAME transaction; repeat call idempotent; failure rolls back the registration; guarded call is a no-op if the table is absent; `enrollments:backfill --since` nightly safety net picks up a student created while the hook was off (K-9).
- [x] T105 [P] [US8] `tests/Feature/Academic/EnrollmentEndpointsTest.php`: `GET /academic/enrollments`, `GET /academic/students/{student}/enrollments`, `GET /academic/enrollments/review` → 403 without `enrollments.view`, branch user sees own branch only, foreign student → 404 (not 403), review list central only; no write endpoints exist.

### Implementation
- [x] T106 [US8] Migration `2026_11_20_000010_create_student_enrollments_tables.php` (`student_enrollments` with `annual_status`, `source`, `previous_enrollment_id`, `active_slot`, `voided_*`, `status_changed_at`, `is_exceptional_year` default false, `created_by_decision_id` null, unique `uq_enrollment_student_year_active`, unique `uq_enrollment_seat`, index `(branch_id, academic_year_id)`; `enrollment_status_changes`; restrict FKs; guarded).
- [x] T107 [P] [US8] Models `app/Models/StudentEnrollment.php` (`BelongsToBranch`, immutability, `active()` scope), `EnrollmentStatusChange.php` (`AppendOnly`); append `student_enrollments` row to `config/deletion_guard.php` if not done in T044.
- [x] T108 [US8] `app/Services/Academic/EnrollmentLedger.php` (`create`, `createForRegistration(Student)`, `createFollowUp(...)`, `changeStatus(...)`, `void(...)`), all through `AcademicAudit`.
- [x] T109 [US8] `app/Services/Academic/EnrollmentBackfillService.php` + command `enrollments:backfill {--dry-run} {--since=}` in `app/Console/Commands/EnrollmentsBackfill.php`; schedule the nightly `--since` run in `routes/console.php`.
- [x] T110 [US8] Migration `2026_11_20_000011_backfill_student_enrollments.php` (calls the same service, chunked, summary audit; seeds `academic.enrollment_ledger_on_promotion` setting).
- [x] T111 [US8] Hook `EnrollmentLedger::createForRegistration` into 002's `app/Services/Registration/RegistrationEnrollmentService.php` (one guarded call, same transaction; path per 002's final location).
- [x] T112 [US8] Hook `EnrollmentLedger::createFollowUp` into `SettingsController::executeStudentProgression` after each `$student->update(...)`, inside its transaction and behind the flag; decision logic untouched. (`recordPromotion` is retired — INTEGRATION §4.1.)
- [x] T113 [US8] `app/Http/Controllers/Api/Academic/EnrollmentController.php` + routes (read-only).
- [ ] T114 [P] [US8] UI: `sections/enrollments_ledger.blade.php` + Alpine.
- [x] T115 [P] [US8] Commands `academic:snapshot-counts --out=` and `academic:diff-counts before after` (row count + sha256 per protected table; allowed-diff list per `plan.md` rehearsal step 4) in `app/Console/Commands/`, with a unit test `tests/Feature/Academic/SnapshotCountsCommandsTest.php` proving a tampered `students` row is flagged.

---

## Phase 11: User Story 10 — Roles, permissions UI behaviour (P2)

- [ ] T116 [P] [US10] `tests/Feature/Academic/AcademicPermissionsUiTest.php`: sidebar group «الهيكل الأكاديمي والقواعد» visible by `hasPermission()`; branch manager/officer see rules and enrollments read-only (no edit/publish controls rendered), `hq_exams_director` edits but cannot publish (US10-3), `hq_it_office` sees nothing, documents head sees enrollments only; nothing placed under the locked `study_and_exams` «قريباً» section.
- [ ] T117 [US10] Sidebar group and permission-conditional controls in the dashboard layout views; update `AlpineStateContractTest`, `FrontendApiContractTest`, `ApiRoutesSmokeTest` for the new `/api/v1/academic/*` routes and Alpine component.

---

## Phase 12: User Story 9 — Branch exam codes 201..320 (P3)

### Tests (write first)
- [x] T118 [P] [US9] `tests/Feature/Academic/BranchExamCodeTest.php`: range 201..320 enforced in PHP, unique when present, null allowed, duplicate → 422, `branches.code` never touched, change audited `BRANCH_EXAM_CODE_CHANGED`; seed matches only 1:1 normalized names and never overwrites a non-empty value; Tripoli/Gharb and test branches stay empty with `BRANCH_CODE_UNMATCHED`; branch list shows «بلا رمز امتحاني» warning; re-run = 0 changes; routes need `branch_exam_codes.manage` (read `branches.view`), branch manager cannot write.

### Implementation
- [x] T119 [US9] Data file `database/data/academic/branch_exam_codes.php` (23 official rows) + migration `2026_11_20_000012_add_exam_center_code_to_branches.php`.
- [x] T120 [US9] `app/Services/Academic/BranchExamCodeService.php` (normalize, match 1:1, assign, report) + `BranchExamCodeController` + routes (`GET/PUT /academic/branch-exam-codes`); UI warning in the branches list view.

---

## Phase 13: Polish, release gates and rehearsal

- [ ] T121 [P] Commands `academic:verify-links` (orphan `courses.subject_id`=0, mirror = `lifecycle`, one ACTIVE year, snapshot+hash on every PUBLISHED/FROZEN version, no open non-REGISTRATION period without effective version) and `academic:review-report` in `app/Console/Commands/`; feature test `tests/Feature/Academic/VerifyLinksCommandTest.php`.
- [ ] T122 [P] `tests/Feature/Academic/ModuleCoexistenceTest.php` (FR-074): authorized user gets 200 on `/api/v1/academic/*` while `/grades/sheet` and `/exams/pending-batches` stay 423; `ModuleStateController::CLOSED_MODULES` unchanged; no route in the academic group carries `module.closed` or Shielded middleware.
- [ ] T123 [P] `tests/Feature/Academic/RouteWalkPermissionAndIsolationTest.php`: iterate all routes registered under `academic/` — each declares a specific permission middleware; each route is hit as (a) user without permission → 403, (b) other-branch user → no foreign data / 404 (FR-076, SC-012).
- [ ] T124 [P] Performance checks `tests/Feature/Academic/PerformanceBudgetTest.php`: validate+publish < 2 s, availability query < 100 ms, backfill ≥ 500 rows/s at 200 per batch (skipped on CI via group).
- [ ] T132 [P] `tests/Feature/Academic/MigrationsAreAdditiveAndPortableTest.php` (FR-075, Constitution I/VIII): scan the 13 `2026_11_20_*` files — every `Schema::create/table` is wrapped in `hasTable`/`hasColumn`, no `dropColumn/drop/truncate/delete()` on existing tables, no `->enum(`, no `PRAGMA`/`INSERT OR IGNORE`/`sqlite_`/trigger DDL (only 001's `AppendOnlyGuard` owns triggers), new FKs to academic records are `restrictOnDelete`; run `migrate` twice and assert the second run changes nothing; file names sort after 002's `2026_11_12_*`.
- [ ] T133 [P] `tests/Feature/Academic/AuditCoverageTest.php` (SC-004/FR-068): spy on `AuditLedger` and drive every mutating endpoint/service of 003 (year, labels, periods, extensions, subjects, names, course link, exam code, rule versions, policy, rules, publish, withdraw, freeze, enrollment create/status/void, backfill summary); assert one audit record per change with old/new/reason where the table in `contracts/audit-and-events.md` requires it; assert a forced `AuditWriteFailedException` rolls the business change back (FR-070).
- [ ] T125 Full existing suite regression: `php artisan test` (RolePermissionMatrix, BranchManagerPermissions, ReleaseVersionAndSop, Alpine/Frontend contracts, ApiRoutesSmoke, OperationalWindow*, TimeWindowEnforcement) green; fix only 003-caused failures.
- [ ] T126 Release metadata (Constitution VII): add version **2.8.0** to `database/seeders/SystemChangelogSeeder.php` (after 2.7.0; description of academic structure and rules) and bump any version constant the sidebar reads.
- [ ] T127 Add SOP entries to `resources/views/dashboard/sections/procedures.blade.php`: years and labels; period dates and branch extension; catalog and sections; create/copy/publish rule set; policy settings; simulation and impact preview; review items; branch exam codes; enrollment ledger and backfill; rollback (restore the 001 backup, never `migrate:rollback`).
- [ ] T128 Make `tests/Feature/ReleaseVersionAndSopTest.php` pass for 2.8.0 (update its expected version/SOP anchors if it pins them).
- [ ] T129 Migration rehearsal on a restored production backup (gate; uses 001's `iiis:rehearse-migration` / restore command — exact name from 001): `academic:snapshot-counts --out=before.json` → `migrate --force` timing each of the 13 migrations (each < 30 s, backfill < 60 s) → `academic:snapshot-counts --out=after.json` → `academic:diff-counts` (only `academic_years`, `roles`, `permissions`, `role_permissions`, `job_positions`, `operational_windows` new columns, new tables may differ; `students, student_grades, grade_batches, grade_logs, courses, branches, users` count+hash identical = SC-008) → run `migrate` again and `enrollments:backfill` (0 created) and branch-code seed (0 change) → `academic:verify-links`, `rules:verify`, `academic:review-report` reviewed by hand. Save outputs under `specs/003-academic-structure-rules/checklists/rehearsal-YYYYMMDD.md`.
- [ ] T130 Manual quickstart scenario §4 (super admin + branch manager) incl. SC-003 stopwatch (copy 2025-26 → 2026-27, edit 5 values, publish ≤ 10 min) and SC-009; record results.
- [ ] T131 Deploy-gate checklist `specs/003-academic-structure-rules/checklists/release-gates.md`: 001 live with a fresh verified `PREDEPLOY` backup, 002 live (director role present, gate G3), rehearsal passed, no pack published automatically, `registration.enforce_branch_approval_permission` untouched, scheduler running (O-1), legacy rollover not to be run between 003 and 005 without the flag (K-10), deploy outside peak hours (R-3).

---

## Dependencies and execution order

```
Phase 1 (T001-T005)
  └─> Phase 2 Foundational
        2a audit facade (T006-T007)  ─┐
        2b perms migration 13 (T008-T011) ─┤  (needs 002 role)
        2c review items (T012-T013)  ─┤
        2d engine (T014-T032; T024 → T025-T027 → T028-T031 → T030 → T032) ─┘
         ├─> US1 years (P3)  ─┐
         ├─> US3 catalog (P4) ─┼─> (US3 needs years for names; US1 first)
         │                     ├─> US2 periods (P5; needs US1; activation guard needs US4 → T079)
         │                     ├─> US4 rule sets (P6; needs US1, US3, engine)
         │                     │      └─> US5 rules + seed (P7) ─> US6 policy (P8) ─> US7 simulation (P9)
         │                     └─> US8 enrollments (P10; needs US1; hook T111 needs 002; independent of US4-7)
         ├─> US10 UI/permissions (P11; after US1-US4 screens exist)
         └─> US9 branch codes (P12; independent, only needs Foundational + review items)
Phase 13 Polish (after all desired stories)
```
Migration ORDER on disk is by filename 01..13 regardless of implementation order; no migration may depend on a later number (data-model §4.1). Migration 08 needs 03 and 05 data; 06 needs 05; 11 needs 10; 13 needs 002.

## Parallel opportunities
- Foundational: T014-T023 (all test files) in parallel; T025/T026/T027 in parallel after T024; T029 parallel with T028.
- After Foundational: US8 (enrollments), US9 (branch codes) and the US1→US3 chain can run in parallel by different developers; US2 and US4 start once US1+US3 land.
- Within each story all `[P]` test files are independent; models marked [P] are independent of services.
- Never parallel: tasks that edit `routes/api.php`, `SettingsController.php`, `academic_scripts.blade.php`, `SystemChangelogSeeder.php` (serialize or merge carefully).

## MVP
**MVP = Setup + Foundational + US1 (years) + US3 (catalog) + US4 (rule-set lifecycle, resolver, freeze) + US5 (rules + seeded DRAFT packs)** — enough for 004 to consume `RuleSetResolver`, and proves SC-001/002/005/010 with the golden suite. US2 (periods) and US8 (enrollments + `createForRegistration`) are ALSO required before 004 can open (INTEGRATION §6: 004 needs 003 migrations 05, 07, 09, 10) — so the shippable 003 release is all P1 plus US8; US7, US9, US10 UI polish may slip within the same release if tests are green.

## Counts
Setup 5 · Foundational 27 (T006-T032) · US1 13 · US3 10 · US2 9 · US4 17 · US5 8 · US6 4 · US7 7 · US8 15 · US10 2 · US9 3 · Polish 13 (T121-T133; T132/T133 listed before T125) = **133 tasks**.
