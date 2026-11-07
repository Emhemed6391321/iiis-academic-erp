# Tasks: Registration Fixes (Axis 1) — 002

**Input**: `specs/002-registration-fixes/` (spec.md, plan.md, research.md, data-model.md, contracts/http-endpoints.md, contracts/admin-request-types.md, quickstart.md) + `docs/studies-exams/INTEGRATION.md` (authoritative; wins on conflict).
**Prerequisites / gate G2**: 001 (v2.6.0) LIVE in production — `AuditLedger`, `SerialNumberAllocator`, `AppendOnlyGuard`/`AppendOnly`, branch scopes on `AdministrativeRequest`/`StudentDocument`, `DeletionGuard`, `iiis:predeploy-backup`, `iiis:rehearse-migration` — and at least one verified `PREDEPLOY` backup exists. Changelog version **2.7.0**. Migration window `2026_11_12_*` (7 migrations). Flag `registration.enforce_branch_approval_permission` stays `0` at release.
**Tests**: REQUIRED (Constitution VII). Test tasks precede implementation and must be seen failing first. Every new endpoint gets an other-branch denial test (Constitution III).
**Format**: `- [ ] Txxx [P?] [USn?] description with exact path`. `[P]` = different files, no dependency on an unfinished task. Each task fits one focused session (<= ~2 h).
**Naming (INTEGRATION)**: service is `RegistrationEnrollmentService` (never `StudentEnrollmentService`); 002 CREATES role `hq_studies_exams_office_director` (+ `job_positions` row `ROLE_HQ_STUDIES_EXAMS_OFFICE_DIRECTOR`); NO permissions `admin_requests.decide.grade_unlock`/`.results_approval` (GRADE_UNLOCK decides with `marks.unlock_decide`, RESULTS_APPROVAL with `results.approve_release`, both owned by 004/005); audit via `App\Services\Audit\AuditLedger`; numbers via `App\Services\Safety\SerialNumberAllocator`; verify command is `audit:verify-chain`.

---

## Phase 1: Setup & release gate

- [ ] T001 (SERVER PART OPEN - local checks + copy rehearsal recorded in release-checklist.md) Gate check G2 (record in `docs/ops/release-checklist.md`): confirm 001 v2.6.0 is live (`SystemChangelogSeeder` shows 2.6.0; `php artisan list | grep -E "predeploy|rehearse|audit:verify-chain"`), `audit:verify-chain` exit 0 on prod, and a `backups_ledger` row `kind=PREDEPLOY` exists. Do not start implementation merges to `main` before this holds (implementation may proceed on a branch).
- [x] T002 [P] Create test scaffolding `tests/Feature/Registration/` with shared helpers (`RegistrationTestCase`): branch manager (reuse the existing Tripoli QA account pattern, do not create another), second-branch user, GM (`super_admin`), `hq_studies_exams_office_director` user, factories/seeders for Student/AdministrativeRequest/OperationalWindow, `Storage::fake` for the vault, file-based SQLite helper from 001 (`tests/Feature/Safety` trait) for concurrency tests.
- [x] T003 [P] Capture the green baseline of tests that will be modified: run `php artisan test --filter="NonLibyanRegistration|MandatoryDocumentsByStatus|StudentApprovalCompleteness|AdmissionDocumentsAndModules|TimeWindowEnforcement|OperationalWindowGovernance|AdministrativeApproval|AgeExceptionDirectorOnly|RolePermissionMatrix|BranchManagerPermissions|ApiRoutesSmoke|FrontendApiContract|AlpineStateContract"` and note failures that pre-exist (so regressions are distinguishable).
- [x] T004 [P] Append the 002 event types to `config/audit.php` (001 owns the file; append only): `STUDENT_REGISTERED`, `REGISTRATION_ROUTED_EXCEPTIONAL`, `STUDENT_CREATION_BLOCKED`, `REGISTRATION_REQUIREMENTS_CHANGED` (reason required), `CORE_DATA_CHANGED` (reason + approver + request_no required), `ADMIN_REQUEST_SUBMITTED`, `ADMIN_DECISION_ISSUED` (request_no + approver), `DEADLINE_ALERT_SENT`.

---

## Phase 2: Foundational (BLOCKS all user stories)

**Tests first**

- [x] T005 [P] Write failing `tests/Feature/Registration/RegistrationMigrationsTest.php`: the 7 migrations are idempotent when run twice; `super_admin` holds every new permission; role `hq_studies_exams_office_director` + its `job_positions` row exist and no existing role `name` changed; no `admin_requests.decide.grade_unlock|results_approval` row exists; `students.approve_branch` granted to every role holding `students.create` at migration time; backfill is idempotent and sets `payload.backfilled=true`; seeded settings are not overwritten on re-seed; pre-existing rows in `students`, `administrative_requests`, `administrative_decisions`, `student_documents` unchanged (Constitution I).
- [x] T006 [P] Write failing `tests/Feature/Registration/DecisionNumberingConcurrencyTest.php` (file DB via 001 trait): 100 decisions across multiple PDO connections -> 100 unique gap-free `AD-YYYY-NNNNNN`; forced collision triggers retry; failed transaction leaves no hole except documented rollback; request numbers `REQ-YYYY-NNNNNN` the same (FR-025, SC-005).
- [x] T007 [P] Write failing `tests/Feature/Registration/DecisionImmutabilityTest.php`: Eloquent update/delete, builder update, raw `DB::table` update (trigger) on `administrative_decisions` all fail; correction only by a later decision with `supersedes_decision_id`; foreign branch cannot read a decision (404) (FR-026, US4.8).
- [x] T008 [P] Write failing `tests/Feature/Registration/AcademicNumberRetryTest.php`: forced collision on `academic_number` is retried and succeeds; identity collision (`national_id`/`administrative_number`/`passport_number`) still reports duplicate identity — the two are distinguished by violated index name (research §12).
- [x] T009 [P] Write failing `tests/Feature/Registration/RegistrationEnrollmentServiceTest.php`: `RegistrationEnrollmentService::enroll()` re-checks blockers, issues the number with retry, sets `ENROLLED_ACTIVE`, `approved_by`, syncs `computer_exempt`, runs in the caller's transaction; behaviour identical to the extracted `approveByHq` logic (regression guard).

**Migrations (additive, guarded, in the data-model order)**

- [x] T010 Create `database/migrations/2026_11_12_000001_create_registration_drafts_tables.php`: `registration_drafts` and `registration_draft_files` (`draft_id` FK `restrictOnDelete`), indexes per data-model §1; `hasTable` guards.
- [x] T011 Create `database/migrations/2026_11_12_000002_extend_administrative_requests_and_decisions.php`: new columns on `administrative_requests` (`request_no` UNIQUE + backfill `REQ-<year>-<id padded>`, `student_id`, `reasons`, `payload`, `source_type/source_id` UNIQUE with `request_type`, `workflow_managed`, `notified_at`), new table `administrative_request_files` (`request_id` FK `restrictOnDelete`), `administrative_decisions` columns (`decision_type`, `student_id`, `branch_id`, `supersedes_decision_id`, `reasons`); PHP-chunk backfill of existing decisions BEFORE creating triggers `trg_decision_no_update/no_delete` through `AppendOnlyGuard`; all `hasColumn/hasIndex` guarded.
- [x] T012 Create `database/migrations/2026_11_12_000003_add_registration_permissions_and_roles.php`: insert (`insertOrIgnore`) `students.approve_branch`, `admin_requests.view_central`, `admin_requests.decide.age_exception`, and the 8 `admin_requests.decide.{grade_level,late_registration,non_libyan,core_data_change,enrollment_type_change,enrollment_status_change,transfer,exceptional_year}`; attach ALL to `super_admin` in the same migration; grants per INTEGRATION §3.2 (approve_branch -> every role holding `students.create`; view_central + 8 decides -> GLOBAL roles holding `students.approve_hq` + the new role; `age_exception` -> `super_admin` only); `firstOrCreate` role `hq_studies_exams_office_director` (display "مدير مكتب الدراسة والامتحانات", `GLOBAL_SCOPE`) with its `job_positions` row (pattern of `2026_10_17_000001`). Never rename existing roles. (Exactly 11 new permission codes; no `grade_unlock`/`results_approval`.)
- [x] T013 [P] Create `database/migrations/2026_11_12_000004_add_computer_exemption_and_study_origin_to_students.php` (`computer_exempt` bool default false, `computer_exempt_at`, `studied_abroad` bool default false; `academic_status` index only if missing).
- [x] T014 [P] Create `database/migrations/2026_11_12_000005_create_deadline_alerts_table.php` (UNIQUE `uq_deadline_alert (window_id, branch_id, threshold_days, effective_end_at)`, index `(branch_id, sent_at)`; no FK to windows).
- [x] T015 [P] Create `database/migrations/2026_11_12_000006_seed_registration_settings.php`: `insertOrIgnore` the 6 `administrative_settings` keys of data-model §6 (`registration.requirements` per research §2, `core_fields`, `deadline_alert_days` [7,3,1], `deadline_alerts_enabled`, `legacy_request_number_enabled` 1, `enforce_branch_approval_permission` 0).
- [x] T016 Create `database/migrations/2026_11_12_000007_backfill_pending_registration_requests.php`: for each `PENDING_HQ` student without a request insert `NON_LIBYAN_REGISTRATION` (nationality_category `OTHER`) or `LEGACY_REGISTRATION_REVIEW`, `requested_by=NULL`, fixed justification text, `payload.backfilled=true`, `request_no` via allocator-compatible format; idempotent; makes T005 pass together with T010-T015.

**Models and shared services**

- [x] T017 [P] Create models `app/Models/RegistrationDraft.php` and `RegistrationDraftFile.php` (`BelongsToBranch` on draft, JSON casts), `AdministrativeRequestFile.php`, `DeadlineAlert.php` (`BelongsToBranch`).
- [x] T018 Modify `app/Models/AdministrativeRequest.php` (type constants, casts `reasons`/`payload`, relations `student`/`files`/`decision`) and `app/Models/AdministrativeDecision.php` (`AppendOnly` trait from 001, new columns fillable, `addGlobalScope(new BranchScope)` on `branch_id` as a READ scope only - do NOT use the auto-filling `BelongsToBranch` creator hook because HQ users have no branch; NULL-branch legacy decisions stay visible to central users only). Makes T007 pass with T011.
- [x] T019 [P] Modify `app/Models/Student.php`: `studied_abroad` fillable, `computer_exempt` NOT fillable (set via `forceFill` only), `scopeEnrolled()` (`academic_status = ENROLLED_ACTIVE`), casts.
- [x] T020 Create `config/admin_requests.php` (types per contracts/admin-request-types.md: `AGE_EXCEPTION, GRADE_LEVEL_ENROLLMENT, LATE_REGISTRATION, NON_LIBYAN_REGISTRATION, LEGACY_REGISTRATION_REVIEW, CORE_DATA_CHANGE, ENROLLMENT_TYPE_CHANGE, ENROLLMENT_STATUS_CHANGE, TRANSFER, EXCEPTIONAL_YEAR, DECISION_CORRECTION`, plus `GRADE_UNLOCK` (`decide_permission = marks.unlock_decide`, `enabled_in_ui=false`) and `RESULTS_APPROVAL` (`results.approve_release`, `enabled_in_ui=false`) as disabled placeholders) and `app/Services/AdminRequests/RequestTypeRegistry.php`. The registry must not require the 004/005 permissions to exist at boot.
- [x] T021 Create handlers `app/Services/AdminRequests/Handlers/NullHandler.php` and `DecisionOnlyHandler.php` and `app/Services/AdminRequests/DecisionIssuer.php` (`issue($type, $source, $outcome, $actor, $notes)` inserts an already-decided `workflow_managed` request + decision in the caller's transaction, unique per source).
- [x] T022 Modify `app/Services/AdministrativeRequestService.php`: generic `submit()`, handler-based `decide()` (single transaction: handler effect + decision + ledger + `BranchNotice`), `nextDecisionNumber()`/request numbers via `SerialNumberAllocator::issue` (remove `lockForUpdate` reliance), `canDecide()` strictest-decider rule (holder of `decide_permission` for EVERY reason; AGE_EXCEPTION legacy DIR_GEN clause kept as OR), `issueDirectDecision()`, all ledger writes via `AuditLedger::record()` (fail-loud). Makes T006 pass; `AgeExceptionDirectorOnlyTest` must stay green.
- [x] T023 Modify `app/Services/AcademicNumberGeneratorService.php` to retry through `SerialNumberAllocator` on unique violation and distinguish index names in `StudentController::isUniqueViolation` (~L1892-1904). Makes T008 pass.
- [x] T024 Create `app/Services/Registration/RegistrationEnrollmentService.php` (`enroll(Student, User, ?int $decisionId)`) by extracting `StudentController::approveByHq` (~L1463) logic; `approveByHq` now delegates. (003 later adds one guarded call to `EnrollmentLedger::createForRegistration()` inside it — leave a clearly named single extension point, no 003 code here.) Makes T009 pass.
- [x] T025 Update permission-count assertions in `tests/Feature/RolePermissionMatrixTest.php` and `tests/Feature/BranchManagerPermissionsTest.php` to the new totals (+11 codes, extended not weakened); add assertions for the role, `job_positions` row and the matrix grants.

**Checkpoint F2**: migrations, registry, decision numbering and enrollment service exist; T005-T009 green.

---

## Phase 3: User Story 1 — remove default birth date/place (P1) — FR-001..003, SC-001

**Independent test**: `BirthDateDefaultsTest` green; manual form check.

- [x] T026 [P] [US1] Write failing `tests/Feature/Registration/BirthDateDefaultsTest.php`: static scan — `resources/views/dashboard/modals/scripts.blade.php` has no `'2006-01-01'` default for `birth_date`/`birth_place`; `POST /students` with blank/whitespace/null/future/`1890-01-01` date or blank place -> 422; manual `2006-01-01` accepted; existing student payload unchanged after the deploy (FR-003).
- [x] T027 [US1] Fix `resources/views/dashboard/modals/scripts.blade.php`: blank `birth_date` (L807, L887, L1785) and `birth_place`; edit-modal fallback at L1997 must return `''` instead of inventing `'2006-01-01'` (display only; never persisted); add placeholder text in `resources/views/dashboard/sections/students.blade.php` (placeholder not value).
- [x] T028 [US1] Server validation in `app/Http/Controllers/Api/StudentController.php` (`store`/`update`) or its FormRequest: trim, `required` non-blank `birth_date` and `birth_place`, `before_or_equal:today`, lower bound 1900-01-01, Arabic messages. Makes T026 pass.

---

## Phase 4: User Story 2 — sequential 5-step wizard with data-driven requirements (P1) — FR-004..014, SC-002, SC-003

**Independent test**: `RegistrationRequirementsSettingTest`, `RegistrationServerValidationTest`, `RegistrationDraftTest` green + Playwright script (quickstart §3 steps 1-5, 8, 11).

**Tests first**

- [x] T029 [P] [US2] Write failing `tests/Feature/Registration/RegistrationRequirementsSettingTest.php`: seeded defaults equal FR-013/FR-014 lists (C-4: `phone` and `guardian_phone` seeded `required:true`; a registration without them -> 422; editable in settings; C-5: `BASIC_EDUCATION_CERT` required for non-Libyans, `EQUIVALENCY_CERT` if studied abroad); resolver per category (LIBYAN, NO_NATIONAL_ID, OTHER, `studied_abroad`, blind); admin edit changes both `/resolve` and server validation; unknown field/doc/flag -> 422; a category left without an identity key -> 422; `REGISTRATION_REQUIREMENTS_CHANGED` ledger row with old/new/reason (>=5 chars); core-fields GET/PUT (FR-011..014, FR-042 settings part).
- [x] T030 [P] [US2] Write failing `tests/Feature/Registration/RegistrationServerValidationTest.php`: API-direct submit with each step incomplete -> 422 + `errors_by_step`; missing mandatory document -> no student, no number, `STUDENT_CREATION_BLOCKED` logged; `mother_name` < 3 words rejected; requirements changed between draft save and submit are applied (FR-005..007, SC-002).
- [x] T031 [P] [US2] Write failing `tests/Feature/Registration/RegistrationDraftTest.php`: create/update, stale `updated_at` -> 409 `DRAFT_STALE`, file upload (vault only, content-sniffed -> `FILE_REJECTED`), resume list, convert, discard (status only, no deletion), duplicate-identity warning non-blocking, one failed file upload does not lose the other draft data (FR-008/009, edge case).
- [x] T032 [P] [US2] Write failing `tests/Feature/Registration/RegistrationDraftBranchIsolationTest.php` and `RegistrationRequirementsBranchIsolationTest.php`: drafts, draft files, resolve endpoint with foreign `branch_id` — other-branch user 404/empty; central sees all; non-`admin_settings.manage` user cannot PUT settings (403).

**Implementation**

- [x] T033 [US2] Create `app/Services/Registration/RegistrationRequirementsRepository.php` (load/validate/save, ledger via `AuditLedger` with reason) and `RegistrationRequirementResolver.php` (single source for UI and server: fields by step, documents by category/studied_abroad/blind).
- [x] T034 [US2] Modify `app/Services/StudentDocumentService.php`: `requiredTypesFor()` delegates to the resolver; add `DOCUMENT_TYPES` keys needed by FR-014 (`BIRTH_CERT_COLOR`, `PASSPORT_COPY`, `RESIDENCE_COPY`, `PREP_CERT_FORM`, `EQUIVALENCY_CERT`, `DISABILITY_MEDICAL_REP` reuse existing keys where present); size/type rule stays 10 MB pdf/jpg/png (`MAX_BYTES`).
- [x] T035 [P] [US2] Create `app/Services/Registration/RegistrationDraftService.php` and `app/Http/Controllers/Api/RegistrationDraftController.php` (endpoints contracts §B; files stored in vault BEFORE the DB transaction with cleanup list).
- [x] T036 [US2] Create `app/Http/Controllers/Api/RegistrationRequirementController.php` (`GET /students/registration-requirements`, `POST .../resolve`, `GET|PUT /settings/registration-requirements`, `GET|PUT /settings/registration-core-fields`) and register routes in `routes/api.php` with permissions per contracts §A.
- [x] T037 [US2] Create `app/Services/Registration/RegistrationSubmissionService.php::validate()` (all steps in one pass, per-field errors with step numbers, `MISSING_DOCUMENTS`, `BLIND_REPORT_REQUIRED`) and use it from `StudentController::store`; add `draft_id` handling (merge draft files, mark `CONVERTED`). Enrollment/exceptional branching is added in US3. Makes T029/T030/T031 pass.
- [x] T038 [P] [US2] Create `public/js/registration-wizard.js` (mixin `window.registrationWizardMixin()`, namespaced state `regWizard`, `stepComplete(n)`, `maxUnlocked`, `regGoStep` with `tabindex=-1` + keydown guard, autosave every 20 s, draft resume, server error mapping to fields, fail-closed message when module missing).
- [x] T039 [P] [US2] Create Blade partials `resources/views/dashboard/partials/registration_stepper.blade.php`, `registration_footer.blade.php`, `registration_drafts.blade.php`, `admin_requirements_editor.blade.php`; include the editor in `resources/views/dashboard/sections/admin_settings.blade.php`.
- [x] T040 [US2] Integrate in `resources/views/dashboard/modals/scripts.blade.php` (single mixin line, `openCreateStudentModal()` calls `regInit()`, `submitCreateStudent()` -> `regSubmit()`), `resources/views/dashboard/sections/students.blade.php` (replace stepper/footer with the includes) and `resources/views/dashboard/partials/head.blade.php` (load `registration-wizard.js` with `filemtime` before the dashboard script). Property-path bindings only so `AlpineStateContractTest` stays green.
- [x] T041 [US2] Run `php artisan test --filter="AlpineStateContract|FrontendApiContract|ApiRoutesSmoke"` and fix; update `MandatoryDocumentsByStatusTest`, `StudentApprovalCompletenessTest`, `AdmissionDocumentsAndModulesTest` for resolver-driven requirements.
- [ ] T042 [US2] Playwright/manual script (quickstart §3 steps 1-5, 8, 11): locked steps not focusable, keyboard/DevTools bypass snaps back, clearing a step-1 field re-locks 2-5, approve button only on step 5 with missing-documents list, draft resume, requirement toggle without deploy; time a normal registration (SC-003 < 6 min). Attach trace to the release PR. — NOT RUN (needs a browser session on a local server; gating logic covered by tests/js core test + RegistrationWizardMarkupTest).

---

**US1/US2 browser review (coordinator, 2026-11-06)** — real browser (Playwright) on a COPY of the dev DB, logged in as the Tripoli branch-manager QA account: birth date empty with placeholder; steps 2-5 disabled and clicking step 4 stays on step 1; step 1 complete ⇒ next enabled ⇒ step 2 (phones mandatory per C-4); editing an existing student keeps its stored birth date/place; 0 console errors. DEFECT FOUND+FIXED: on steps 1-4 the disabled «الخطوة التالية» gave no explanation (missing list existed only on step 5) — added `data-reg-step-missing` list of the current step's gaps in `registration_footer.blade.php` + markup test. Behaviour changes to confirm with the client: medical report now required only for blind students (was any disability; matches the signed minutes); mother's name must be three words on new registrations (minutes: «اسم الأم الثلاثي»).

**Client decisions review note (agent, 2026-11-07, R-2)**: the three-word rule for the mother's name is removed everywhere: server (`RegistrationSubmissionService`), requirements defaults and loading (`RegistrationRequirementsRepository`, retired `min_words` is dropped on load and refused from a client), wizard JS, the data-quality label, the seed migration and the 2.7.0 changelog text. The name stays mandatory. Tests: `MotherNameRuleTest`, `RegistrationServerValidationTest::test_mother_name_is_mandatory_and_has_no_word_count_r2`, `tests/js/registration-wizard.core.test.cjs`. Source: `docs/studies-exams/INTEGRATION.md` section 12.

---

## Phase 5: User Story 3 — exceptional registration inside the form (P1) — FR-015..023

**Independent test**: `ExceptionalRegistrationFlowTest` + `RegistrationRoutingTest` green; quickstart §2 items 3-5.

**Tests first**

- [x] T043 [P] [US3] Write failing `tests/Feature/Registration/RegistrationRoutingTest.php`: each reason alone and combined (age `BELOW_MIN/ABOVE_MAX`, non-Libyan, level 2, level 3, late with closed/disabled/missing REGISTRATION window); `NO_RULE` stays a validation error; `super_admin` window override audited; combined reasons listed in precedence order (FR-015, US3.1).
- [x] T044 [P] [US3] Write failing `tests/Feature/Registration/ExceptionalRegistrationFlowTest.php`: `POST /students` -> 409 `EXCEPTIONAL_REQUIRED` persisting nothing; exceptional submit creates `PENDING_HQ` student without number + ONE request with all reasons; missing guardian file/justification (<10 chars) -> 422; duplicate identity (pending request or existing student) -> 409; HQ approve -> `ENROLLED_ACTIVE` + number + decision `AD-…` + `BranchNotice` in ONE transaction; consumed once (second approve 422); approval after the REGISTRATION window closed or the academic year changed still enrolls per the decision and records the year stored in the request (spec edge case); reject -> `REJECTED_REVISION`, data kept, notice with reason, decision; resubmit creates a new request; request field removed from the form (FR-016..023, SC-004).
- [x] T045 [P] [US3] Write failing `tests/Feature/Registration/LegacyRequestNumberTest.php`: typed `admission_request_id` accepted only for legacy approved unconsumed requests without `student_id` while `registration.legacy_request_number_enabled=1`; consumed once; rejected when flag is 0.
- [x] T046 [P] [US3] Write failing `tests/Feature/Registration/RejectedRegistrationRetentionTest.php` (rejected student retained; rejected student stays permanently visible with status «مرفوض» (never deleted/archived/hidden, C-6); no archive command exists; numbered students untouched) and `EnrolledScopeTest.php` (`PENDING_HQ`/`REJECTED_REVISION` absent from registry stats, dashboard counters, attendance rosters) (FR-022, Constitution I).
- [x] T047 [P] [US3] Write failing `tests/Feature/Registration/ExceptionalRegistrationBranchIsolationTest.php`: exceptional endpoints, `resubmit-exceptional`, request files, `GET /admin-requests/{id}` — other-branch user 404; central sees all (US3.9).

**Implementation**

- [x] T048 [US3] Create `app/Services/Registration/RegistrationRoutingService.php::reasons()` (precedence `NON_LIBYAN_REGISTRATION, GRADE_LEVEL_ENROLLMENT, AGE_EXCEPTION, LATE_REGISTRATION`; reuses `AdmissionRulesService` and `OperationalWindow::isOpenForBranch`). Makes T043 pass.
- [x] T049 [US3] Extend `RegistrationSubmissionService` with the enroll-or-409 decision and `submitExceptional()` (one transaction: student `PENDING_HQ`, vault documents, `GUARDIAN_REQUEST` file, one `administrative_requests` row with `reasons`/`payload`, ledger `REGISTRATION_ROUTED_EXCEPTIONAL`; duplicate-identity pre-check; rollback cleanup of vault files).
- [x] T050 [US3] Create `app/Http/Controllers/Api/ExceptionalRegistrationController.php` (`POST /students/exceptional-registration`, `POST /students/{student}/resubmit-exceptional`), routes in `routes/api.php`, and REMOVE `check.window:REGISTRATION` from `POST /students` (late registration now routes to the exceptional path; super_admin override preserved).
- [x] T051 [US3] Create `app/Services/AdminRequests/Handlers/ExceptionalRegistrationHandler.php` (`onApproved` -> `RegistrationEnrollmentService::enroll` in the same transaction as the decision + `BranchNotice` with number; `onRejected` -> `REJECTED_REVISION` + notice with reason; single-use consumption) and wire it for `AGE_EXCEPTION`, `GRADE_LEVEL_ENROLLMENT`, `LATE_REGISTRATION`, `NON_LIBYAN_REGISTRATION`, `LEGACY_REGISTRATION_REVIEW` in `config/admin_requests.php`.
- [x] T052 [US3] Modify `app/Http/Controllers/Api/StudentController.php`: `store()` delegates to the submission service (201 / 409 `EXCEPTIONAL_REQUIRED` / 422 / 409 `DUPLICATE_IDENTITY`); `submitToHq` (~L1413) creates the `NON_LIBYAN_REGISTRATION` request idempotently for `OTHER`; `approveByHq` (~L1463)/`rejectByHq` (~L1539) return 422 `USE_ADMIN_REQUEST_DECISION` when an open request exists; remove `rejectAndPurgeNonLibyan` (~L1620, hard delete — K-2) and use status + decision instead; `admission_request_id` honoured only per the legacy flag.
- [x] T053 [REMOVED by client decision C-6] No archive job: rejected registrations are never archived or hidden; do not create `ArchiveRejectedRegistrations` nor schedule it.
- [x] T054 [US3] Adopt `Student::scopeEnrolled()` in registry stats, dashboard counters and rosters (`app/Http/Controllers/Api/StudentRegistryReportController.php`, `HQDashboardController.php`, `StudentAttendanceController.php`) — audit each query (FR-022). Makes T046 pass.
- [x] T055 [P] [US3] UI: create `resources/views/dashboard/partials/registration_review.blade.php` (step-5 summary, blockers, exceptional panel with reasons, guardian-request upload, justification, "طلب تسجيل استثنائي" button) and delete the manual `admission_request_id` block from `resources/views/dashboard/sections/students.blade.php` (~L725-732); extend `public/js/registration-wizard.js` with exceptional submit/resubmit.
- [x] T056 [US3] Rewrite affected existing tests: `tests/Feature/NonLibyanRegistrationTest.php` (purge tests ~L269-333, L418 -> retained + `REJECTED_REVISION` + decision), `TimeWindowEnforcementTest.php` and `OperationalWindowGovernanceTest.php` (REGISTRATION window now routes to exceptional instead of 403; all three window states covered), `AdministrativeApprovalTest.php`.

---

**US3 review (coordinator, 2026-11-07)**: agent triage of the 37 failures accepted (intended changes rewritten with FR comments; 3 real regressions fixed in code: AdmissionAgeRule TypeError on missing study_type, window refusals no longer audited, routing before mandatory-docs check). DEFECT FOUND+FIXED: the HQ «pending registrations» screen still calls `approve-hq`/`reject-hq`, and migration 000007 opens a request for every PENDING_HQ file — the agent's 422 `USE_ADMIN_REQUEST_DECISION` would have frozen HQ approvals right after the deploy. Now the legacy buttons delegate to `AdministrativeRequestService::decide()` on the open request (same `canDecide` permission rule → 403 without the type's decide permission; numbered decision; reject requires a reason and keeps the file per C-6). Tests: `test_legacy_hq_buttons_delegate_to_the_open_request_decision`, `test_legacy_reject_button_delegates_and_keeps_the_file`, `test_legacy_button_without_the_decide_permission_is_refused`. T055 browser run DONE (2026-11-07, Playwright on a copy DB): branch manager fills all 5 steps for a Libyan aged 36 → real «اعتماد» click → 409 → panel «تعذر التسجيل المباشر» with reason (age 36 > 18) → justification + guardian PDF → «طلب تسجيل استثنائي» → student PENDING_HQ with REQ-2026-000002 + 2 documents; GM via the legacy pending-registrations function `decideNonLibyan(…,'approve-hq')` → toast «رقم القرار AD-2026-000001» → student ENROLLED_ACTIVE with number 1260006, request APPROVED, branch notice created. Only console error = the expected 409 status line.

## Phase 6: User Story 4 — numbered administrative decisions for all types (P1) — FR-024..028, SC-005

**Independent test**: `AdminDecisionTypesTest`, `TransferDecisionHookTest`, `StudyTypeAndStatusDecisionTest` green.

- [x] T057 [P] [US4] Write failing `tests/Feature/Registration/AdminDecisionTypesTest.php`: one case per type (AGE, GRADE_LEVEL, LATE, NON_LIBYAN, CORE_DATA, ENROLLMENT_TYPE, ENROLLMENT_STATUS, TRANSFER, EXCEPTIONAL_YEAR, DECISION_CORRECTION): approve and reject each produce a decision with `decision_type`, `student_id`, `branch_id`, number unique; effect not applied before approval (FR-024/027); every decision writes an `AuditLedger` row with `request_no` and approver (FR-028).
- [x] T058 [P] [US4] Write failing `tests/Feature/Registration/TransferDecisionHookTest.php`: 4-stage transfer — decision issued at HQ final approval and on rejection at stage 2/3 (same transaction as the outcome); student moved only after approval; rows `workflow_managed` with unique `(source_type, source_id)`.
- [x] T059 [P] [US4] Write failing `tests/Feature/Registration/StudyTypeAndStatusDecisionTest.php`: branch user direct `change-study-type`/`change-placement`/`change-status` -> 403 `USE_REQUEST_FLOW`; request-workflow final approval issues a decision; HQ direct change issues a direct decision (US4.2, US6.1).
- [x] T060 [P] [US4] Write failing `tests/Feature/Registration/AdminDecisionLookupTest.php`: `GET /admin-decisions?number=` from HQ and from the owning branch (renders text, number, date, issuer, printable payload with server-provided signatories), foreign branch 404, search by number returns request + student (US4.9/4.10).
- [x] T061 [US4] Hook `DecisionIssuer` into `app/Services/StudentTransferWorkflow.php` (`approveHQFinal` and every rejection) and `app/Http/Controllers/Api/StudentWorkflowController.php` (`handleStatusAction`/`handleSystemAction` final outcomes). Makes T058 pass.
- [x] T062 [US4] Modify `app/Http/Controllers/Api/StudentFileController.php` (`changeStudyType`, `changeAcademicPlacement`, `changeStatus`): non-central -> 403 `USE_REQUEST_FLOW` with `flow` pointer; central applies via `AdministrativeRequestService::issueDirectDecision()` and returns `decision`. Makes T059 pass.
- [x] T063 [P] [US4] Create `app/Http/Controllers/Api/AdministrativeDecisionController.php` (`GET /admin-decisions`, `GET /admin-decisions/{number}` with rendered Arabic body and optional `qr_svg` via 001 `LocalQrService`), no PUT/PATCH/DELETE routes; add routes in `routes/api.php`. Signatory names/titles come from the server (`AdminSettingsService::getSignatoriesFor('administrative_decision')`), never from the client.
- [x] T064 [P] [US4] Add the `administrative_decision` document code to `database/seeders/OfficialSignatoriesSeeder.php` (idempotent) and a test asserting the print payload carries server signatories.
- [x] T065 [US4] Handlers for `EXCEPTIONAL_YEAR` (decision only; effect consumed later by 005 via `consumed_at`) and `DECISION_CORRECTION` (`payload.supersedes_decision_id` stored on the decision); register in `config/admin_requests.php`. Makes T057 pass.

---

## Phase 7: User Story 6 — nine central-approval cases through the request path (P1) — FR-034..038, SC-007

**Independent test**: `CentralQueuePermissionTest` + central list isolation tests green; `AgeExceptionDirectorOnlyTest` green.

- [x] T066 [P] [US6] Write failing `tests/Feature/Registration/CentralQueuePermissionTest.php`: `can_decide` per type and strictest-decider rule for multi-reason requests; AGE_EXCEPTION remains director/super_admin only; matrix edit grants/revokes without deploy (D6); `GET /admin-requests/types` hides disabled types from creation and lists `GRADE_UNLOCK`/`RESULTS_APPROVAL` as `enabled_in_ui=false`; `POST /admin-requests` rejects workflow-managed/disabled types; decide on workflow-managed -> `422 WORKFLOW_MANAGED`; `DECIDE_NOT_ALLOWED` lists required permissions (FR-036/037/038).
- [x] T067 [P] [US6] Write failing `tests/Feature/Registration/CentralQueueBranchIsolationTest.php`: `GET /admin-requests`, `/admin-requests/central`, `/admin-requests/{id}`, `/admin-requests/types`, `/admin-requests/{id}/decide`, `POST /admin-requests` — branch user sees/decides only own branch (foreign id 404), central requires `admin_requests.view_central`, filters by type/branch/status/date/q work (FR-035); SC-007 audit: no direct branch path executes a central case before approval.
- [ ] T068 [US6] Modify `app/Http/Controllers/Api/AdministrativeRequestController.php`: `types`, `index` filters (`type,status,branch_id,from,to,q,page`), `central`, `show` (student, payload, `diff`, files, decision), `store` (new types + files, `student_id` validated against caller branch, only `enabled_in_ui` and non-workflow types), `decide` via registry/handlers with per-type `can_decide`; routes in `routes/api.php`. Makes T066/T067 pass.
- [x] T069 [P] [US6] Create `public/js/central-requests.js` (queue filters, detail with old/new diff, decide with notes, print) and modify `resources/views/dashboard/sections/student_workflow.blade.php` to host the central queue; include the script in `partials/head.blade.php`.
- [x] T070 [US6] Coverage review for the 9 cases of Appendix A: write `tests/Feature/Registration/CentralApprovalRoutingMatrixTest.php` asserting each of cases 1-6 and 8 is blocked/routed from the branch path (cases 7 and 9 only assert the registered disabled types) — SC-007 evidence.

**US4/US6 review note (agent, 2026-11-07)**: ticked T057, T058, T060, T061, T063-T067 and T069 only where a passing test proves them. Still open, needs a client decision or further work:
- T059 and T062, branch direct change of study type, placement or status -> `403 USE_REQUEST_FLOW`: NOT implemented. The buttons `sfChangeStatus`/`sfChangeStudyType` are live for any user holding `CHANGE_STUDENT_STATUS`; a 403 there would be a new error to an existing button, which the batch-3 rule forbids. Today every direct central change now also carries a numbered decision (additive `decision` field), so no branch path is numbered-free. Client to decide: block branch direct changes (plan) or keep them with a decision (current).
- T062 change-placement: no decision issued. No type in FR-024's list covers placement; client to name the type or confirm none.
- T068: multipart attachments on `POST /admin-requests` are not implemented (no test). Everything else in T068 is.
- T070: case 3 (core-data edit after approval) needs T078 (US7); the matrix test covers cases 1, 2, 4 (default role), 5, 6, 7, 8, 9.

**Client decisions review note (agent, 2026-11-07, R-3/R-5)**: T059 and T062 are ticked for the decided scope. R-3: a branch `change-status` or `change-study-type` returns `403 USE_REQUEST_FLOW` with `flow` and `central_request` (the body `POST /student-workflow/submit` takes). The buttons `sfChangeStatus` and `sfChangeStudyType` file that central request with the typed reason and show «رُفع الطلب (رقم …) للإدارة العامة». HQ still decides directly with a numbered decision. Not routed: placement (R-4: no decision type, stays direct, so T059/T062 are proven for status and study type only). Statuses with no central track (GRADUATED, EXPELLED, TRANSFERRED, NEW_DRAFT, PENDING_HQ) return `central_request: null` with a message; they are not filed. R-5: a TRANSFER decision stores `counterparty_branch_id` (migration `2026_11_12_000008`, legacy rows back-filled) and the receiving branch sees it in lookup and print; a third branch still gets 404. Tests: `BranchChangeRequestFlowTest`, `BranchChangeRequestUiMarkupTest`, `TransferDecisionVisibilityTest`, `StudyTypeAndStatusDecisionTest`.
- Fixed in passing: `AdministrativeRequestService::submit()` with only a `student_id` matched every pending request of that type (empty identity); it now uses the student's identity.

---

## Phase 8: User Story 5 — deadline alerts (P2) — FR-029..033, SC-006

**Independent test**: `DeadlineAlertsTest` green; banner visible in manual check.

- [x] T071 [P] [US5] Write failing `tests/Feature/Registration/DeadlineAlertsTest.php` (`Carbon::setTestNow` stepping 7/3/1/close for two branches): no duplicates on re-run; extension re-arms (new `effective_end_at`); late scheduler resume sends one notice (older thresholds `SKIPPED`); disabled/undated windows silent (US5.7); thresholds editable and disable switch; alert text on close states that the system is closed and the institute director bears responsibility; banner endpoint computed live; recipients = branch notice visible to director and exams head (FR-029..033, SC-006).
- [x] T072 [P] [US5] Write failing `tests/Feature/Registration/DeadlineBannerBranchIsolationTest.php`: `GET /deadline-banners`, `GET|PUT /settings/deadline-alerts` — branch user sees own branch only (`?branch_id=` honoured for central only), `windows.manage` required for PUT (days 1..10, <= 6 items).
- [x] T073 [US5] Create `app/Services/Alerts/DeadlineAlertService.php` (algorithm of research §10) and `app/Console/Commands/SendDeadlineAlerts.php` (`windows:send-deadline-alerts {--dry-run}`, hourly `withoutOverlapping` in `routes/console.php`; depends only on the scheduler, never on a queue worker — INTEGRATION O-3). Makes T071 pass.
- [x] T074 [P] [US5] Create `app/Http/Controllers/Api/DeadlineBannerController.php` (`GET /deadline-banners`, `GET|PUT /settings/deadline-alerts`), routes, and `resources/views/dashboard/partials/deadline_banner.blade.php` included at the top of the dashboard section (client-side dismiss only).
- [x] T075 [US5] Verify the US5.4 link: closing REGISTRATION window + new level-1 registration routes to `LATE_REGISTRATION` (cross-test in `RegistrationRoutingTest`, T043) and add a dry-run note to the SOP in T089.

---

## Phase 9: User Story 7 — core-data edits only through HQ after approval (P2) — FR-039..043, SC-008

**Independent test**: `CoreDataLockTest` green; quickstart §3 step 9.

- [x] T076 [P] [US7] Write failing `tests/Feature/Registration/CoreDataLockTest.php`: branch edit of a core field on an approved student -> 422 `CORE_DATA_LOCKED` with `request_endpoint`; phone/address edit passes; request with changes/reason(>=10)/proof -> HQ diff view -> partial approval (`approved_fields`) applies only those fields; identity collision at approval -> 422 `DUPLICATE_IDENTITY` and request stays pending; reject keeps data + notice; `NO_EFFECTIVE_CHANGE`/`NOT_CORE_FIELD`/`PENDING_REQUEST_EXISTS`; HQ direct edit requires `reason` and yields decision + ledger old/new/reason/request_no/approver; core-field list editable (FR-042) (SC-008).
- [x] T077 [P] [US7] Write failing `tests/Feature/Registration/CoreDataBranchIsolationTest.php`: `POST|GET /students/{id}/core-change-requests` other-branch -> 404; user lacking `students.approve_branch` cannot submit a core change request.
- [x] T078 [US7] Create `app/Services/Registration/CoreDataGuard.php` (`assertEditable(Student, array $incoming, User)`; approved = status not in NEW_DRAFT/REJECTED_REVISION/PENDING_HQ or `approved_at` set) and call it from `StudentController::update` (central path requires `reason` and uses `issueDirectDecision('CORE_DATA_CHANGE')` + `AuditLedger` old/new).
- [x] T079 [US7] Create `app/Http/Controllers/Api/CoreDataChangeController.php` (`POST|GET /students/{student}/core-change-requests`, proof files <= 5 to the vault) and `app/Services/AdminRequests/Handlers/CoreDataChangeHandler.php` (identity re-check via `validatedIdentity()` logic, apply only `approved_fields`, status-history `DATA_UPDATE`, ledger `CORE_DATA_CHANGED`, exemption sync hook, notice). Makes T076 pass.
- [x] T080 [P] [US7] UI (server and markup tests green in `CoreDataUiMarkupTest`; the browser pass of the lock box and the request form is NOT run yet): add the "طلب تعديل بيانات" button/modal to the edit-student modal footer in `resources/views/dashboard/sections/students.blade.php` + handling of `CORE_DATA_LOCKED` in `scripts.blade.php`; old/new side-by-side in the central detail (`central-requests.js`).

---

**US7 browser review (coordinator, 2026-11-07)** — Playwright on a COPY DB as the Tripoli branch manager: edit enrolled student 1260006, change first name, real save → edit modal stays open with banner + box «البيانات الأساسية مقفلة بعد الاعتماد» naming the changed field («الاسم الأول»), reason field, proofs picker, button «طلب تعديل بيانات» → request REQ-2026-000003 type CORE_DATA_CHANGE PENDING_HQ with old/new values; name unchanged before approval. Non-core edit (phone) saves directly and closes the modal. Full suite 842 passed (flaky streaming-memory test fixed to measure real usage).

**Client decisions review note (agent, 2026-11-07, R-6)**: a branch save of an approved student that mixes core and non-core fields saves the non-core fields and files ONE `CORE_DATA_CHANGE` request for the core fields in the same transaction. The response carries `core_request` and one message with the request number. A core change by a branch without a reason is refused as `REASON_REQUIRED` (`request_flow: true`) before anything is written; a pending core request refuses the whole save (`409 PENDING_REQUEST_EXISTS`). The lock box offers «حفظ التعديل وطلب تعديل البيانات». HQ is unchanged (direct, numbered decision). Known gap: proof files cannot be attached in this one-action save; `POST /core-change-requests` still accepts proofs, but the branch UI no longer reaches it. Tests: `CoreChangeMixedSaveTest`; `CoreDataLockTest` and `CentralApprovalRoutingMatrixTest::case_3` rewritten to the decided behaviour.

---

## Phase 10: User Story 8 — blind computer exemption (P2) — FR-044..047, SC-009

- [x] T081 [P] [US8] Write failing `tests/Feature/Registration/ComputerExemptionTest.php`: blind without report -> approval blocked (`BLIND_REPORT_REQUIRED`); blind + report -> `computer_exempt=true` (computer only, no other subject flag); non-blind + report -> false; health change via core-data approval removes the exemption (US8.4); flag not mass-assignable; report visible only to authorized branch users (001 vault) (FR-044..047, SC-009).
- [x] T082 [US8] Create `app/Services/Registration/ComputerExemptionService.php::sync(Student)` (`has_disability` + blind label + `StudentDocument(DISABILITY_MEDICAL_REP)`; `forceFill`, `computer_exempt_at`) and call it from enrollment, document upload/delete (`StudentDocumentService`), `CoreDataChangeHandler` and `StudentController::update` (HQ). Makes T081 pass.
- [x] T083 [P] [US8] UI: show "معفى من الحاسوب" on the student file (`resources/views/dashboard/sections/students.blade.php`) and the blind-report-required message in the wizard review partial.

---

## Phase 11: User Story 9 — branch approval permission & ordinary flow (P3) — SC-003

- [x] T084 [P] [US9] Write failing `tests/Feature/Registration/BranchApprovePermissionTest.php`: migration granted `students.approve_branch` to all `students.create` roles; with `registration.enforce_branch_approval_permission=1` a user without it saves drafts only and `POST /students` returns 403 `APPROVAL_NOT_ALLOWED`; flag 0 (release default) keeps today's behaviour; ordinary Libyan level-1 in-window registration enrolls immediately with no central request and writes an audit row with actor and time (US9.1/9.3).
- [x] T085 [US9] Enforce the flag in `RegistrationSubmissionService` (permission check before enroll) and hide the approve button in `public/js/registration-wizard.js` when the user lacks the permission (draft-save only). Makes T084 pass.

---

**US5/US7/US8/US9 review note (agent, 2026-11-07)**: ticked T070-T079 and T081-T085 only where a passing test proves them (`DeadlineAlertsTest`, `DeadlineBannerBranchIsolationTest`, `CoreDataLockTest`, `CoreDataBranchIsolationTest`, `ComputerExemptionTest`, `BranchApprovePermissionTest`, `CoreDataUiMarkupTest`, `CentralApprovalRoutingMatrixTest::case_3...`). T080 stays open: the browser pass is not run. Decisions for the client: (1) a blind student's medical report must be a signed PDF (enforced on new uploads; older JPG reports block approval until re-uploaded); (2) a branch edit that mixes core and non-core fields is refused as a whole (422 CORE_DATA_LOCKED) so nothing is half-saved; (3) partial approval (`approved_fields`) is available through the API only, the central queue approves every requested field; (4) `study_type` changes through `change-study-type` and the study-type workflow are still outside `CoreDataGuard` (T062 decision still open); (5) the alert cron line is documented in `docs/ops/release-checklist.md` and NOT installed; closing notices are sent only within 7 days of the end (no notices for old windows).

## Phase 12: Polish, release 2.7.0 and ops gates

- [ ] T086 [P] Concurrency/performance evidence (quickstart §4): `DecisionNumberingConcurrencyTest` + `AcademicNumberRetryTest` on a file DB; staging run of 20 simultaneous `POST /students` (unique identities) -> 20 unique numbers, zero 5xx; `ab -n 200 -c 5` on the resolve endpoint p95 < 100 ms; record in `docs/ops/release-checklist.md` (Constitution VII).
- [x] T087 [P] Write `tests/Feature/Registration/RegistrationConstitutionGuardTest.php`: no `->delete()`/`forceDelete` on `Student`/`StudentDocument` inside `app/Services/Registration` and registration controllers (static scan with allow-list), no `lockForUpdate` for numbering, every new FK uses `restrictOnDelete`, statuses are strings (no new `academic_status` value — only `NEW_DRAFT`, `PENDING_HQ`, `REJECTED_REVISION`, `ENROLLED_ACTIVE`).
- [x] T088 Add version `2.7.0` to `database/seeders/SystemChangelogSeeder.php` (`requires_migration: true`; Arabic entries: wizard, exceptional registration, numbered decisions, deadline alerts, core-data change, blind exemption, non-Libyan rejection no longer purges data).
- [x] T089 Add SOP entries `SOP-REG-01` (registration wizard + requirements editor), `SOP-REG-02` (exceptional registration and its HQ decision), `SOP-REG-03` (core-data change request), `SOP-REG-04` (deadline alerts + dry-run command), `SOP-REG-05` (decision lookup/print) to `resources/views/dashboard/sections/procedures.blade.php`; run `php artisan test --filter=ReleaseVersionAndSopTest` (must pass: codes unique, actions defined) — add the corresponding assertions to `tests/Feature/ReleaseVersionAndSopTest.php` (FR-048).
- [x] T090 Update remaining existing tests listed in quickstart (§1 "Existing tests to update") and run the full suite `php artisan test` green.
- [ ] T091 **Migration rehearsal on a restored production backup** (001 command; release gate): pull the latest `PREDEPLOY` snapshot to `storage/app/rehearsal/prod_copy.sqlite`; `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders --keep --json > rehearsal.json`. Accept only if: (a) exactly the 7 migrations of 002 apply, each < 30 s; (b) `students`, `administrative_requests`, `administrative_decisions`, `student_documents` counts do not decrease and `administrative_requests` grows by exactly the number of `PENDING_HQ` students lacking a request; (c) permission rows added = 11 and `role_permissions` for existing roles only grow; (d) `audit:verify-chain` intact; (e) a query lists approved-unconsumed requests lacking `student_id` (decides the fate of `registration.legacy_request_number_enabled`). Attach `rehearsal.json` to release notes.
- [ ] T092 Ops pre-check before deploy: gate G2 re-verified (T001: 001 live, one verified `PREDEPLOY` backup < 24 h old), free disk >= 3x DB, `registration.enforce_branch_approval_permission` confirmed `0` in the seed, composer lock unchanged (no new dependency), 2.6.0 audit chain verified on prod right before the deploy, support note for branches about the removed "رقم طلب الاعتماد" field.
- [ ] T093 Deploy 2.7.0: `.\deploy.ps1 -msg "v2.7.0: registration fixes" -PullBackup`; post-deploy smoke on production: GM login, requirements screen loads, open wizard and create then discard a draft, `GET /admin-decisions` returns, `php artisan windows:send-deadline-alerts --dry-run` lists expected banners without sending, `php artisan audit:verify-chain` exit 0, scheduler picked up the hourly alerts command (check next hour's log).
- [ ] T094 [P] Follow-up within one week (quickstart §5.5): review usage of `registration.legacy_request_number_enabled` (0 legacy uses -> set to 0) and the permission matrix, then set `registration.enforce_branch_approval_permission=1`; record the client decisions list (research §14, INTEGRATION C-4/C-5/C-6) in `docs/ops/release-checklist.md`.
- [x] T095 [P] Document rollback in `docs/ops/restore-runbook.md` (quickstart §6): remove the three `@include`s + mixin line, flags `enforce_branch_approval_permission=0` / `legacy_request_number_enabled=1`, re-add `check.window:REGISTRATION` to `POST /students`, backfilled requests identifiable by `payload.backfilled`.

---

## Dependencies & Execution Order

```
Phase 1 Setup/gate (T001-T004)
  └─► Phase 2 Foundational (T005-T025)  [BLOCKS all stories]
        ├─► US1 defaults (T026-T028)                                  (independent; can ship first)
        ├─► US2 wizard + requirements (T029-T042)  ◄ needs T033 resolver before US3/US8
        │     └─► US3 exceptional path (T043-T056)  ◄ needs T037 (submission service), T022, T024
        │            └─► US4 decisions for all types (T057-T065)  ◄ T021/T022; T065 handlers
        │                   └─► US6 central queue (T066-T070)
        ├─► US5 deadline alerts (T071-T075)   ◄ needs Phase 2 only (+T043 for the late link)
        ├─► US7 core-data lock (T076-T080)    ◄ needs T022, T033 (core fields), US6 detail UI optional
        ├─► US8 blind exemption (T081-T083)   ◄ needs T033 (blind document rule)
        └─► US9 approve permission (T084-T085) ◄ needs T037/T052 (submission service in use)
                          ▼
              Phase 12 Polish & release (T086-T095)
```
- Within a story: tests (red) -> models/services -> controllers/commands -> UI.
- `config/admin_requests.php` is edited by T020, T051, T065 — serialize those; `routes/api.php` by T036, T050, T063, T068, T074, T079 — serialize or merge carefully; `StudentController.php` by T028, T037, T052, T078, T082 — serialize (same file).
- `scripts.blade.php`/`students.blade.php`/`registration-wizard.js` touched by T027, T040, T055, T080, T083, T085 — serialize UI work.

### Parallel execution examples
- Phase 2: T005-T009 (five test files) in parallel; T013, T014, T015 migrations in parallel; T017 and T019 in parallel.
- After Phase 2: US1 (one developer), US2 (one developer on server side T033-T037, one on UI T038-T040), US5 (one developer) concurrently.
- US3 tests T043-T047 together; US4 tests T057-T060 together; US7/US8 tests together.

## Implementation Strategy

**MVP = Phase 1 + 2 + US1 + US2 + US3 + US4 + US6 (all P1)**: the signed-form blockers — no fake birth dates, enforced wizard, exceptional registration with automatic enrollment after HQ approval, numbered decisions for every type, central queue. US1 alone (T026-T028) is a tiny, independently shippable fix if the client wants it earlier (it needs no migration), but the release train still requires 001 first. P2 stories (US5 alerts, US7 core-data lock, US8 blind exemption) and P3 (US9) may be cut to 2.7.1 without blocking 003, EXCEPT that 003 needs migration `_000003` (role `hq_studies_exams_office_director`) and the registry (`config/admin_requests.php`) from Phase 2 — so Phase 2 is release-blocking for 003-008.

## FR / SC coverage matrix

| Requirement | Tasks |
|---|---|
| FR-001 | T026, T027 |
| FR-002 | T026, T028 |
| FR-003 | T026, T027 |
| FR-004 | T038, T039, T040, T042 |
| FR-005 | T030, T038 |
| FR-006 | T030, T037, T038, T085 |
| FR-007 | T030, T037 |
| FR-008, FR-009 | T031, T035, T038 |
| FR-010 | T038 (inline errors), T030 |
| FR-011 | T029, T033, T036 |
| FR-012 | T029, T033, T034 |
| FR-013, FR-014 | T015, T029 |
| FR-015 | T043, T048 |
| FR-016, FR-017 | T044, T049, T050, T055 |
| FR-018 | T044, T051 |
| FR-019 | T044, T051 |
| FR-020 | T044, T052, T055 |
| FR-021 | T044, T045, T051 |
| FR-022 | T046, T054 |
| FR-023 | T043, T050, T075 |
| FR-024 | T057, T061, T062, T065 |
| FR-025 | T006, T022 |
| FR-026 | T007, T018, T065 |
| FR-027 | T057, T058, T059 |
| FR-028 | T057, T022 |
| FR-029..033 | T071, T073, T074 |
| FR-034 | T070, T068 |
| FR-035 | T067, T068, T069 |
| FR-036, FR-037 | T066, T012, T020 |
| FR-038 | T066, T022 |
| FR-039, FR-040, FR-041, FR-043 | T076, T078, T079 |
| FR-042 | T029, T076 |
| FR-044..047 | T081, T082 |
| FR-048 | T012, T088, T089 (+ tests per FR above) |
| SC-001 | T026 |
| SC-002 | T030 |
| SC-003 | T042, T084 |
| SC-004 | T044 |
| SC-005 | T006, T086 |
| SC-006 | T071 |
| SC-007 | T070, T067 |
| SC-008 | T076 |
| SC-009 | T081 |
| SC-010 | T042 (usability check with pilot users; record result) |
| Constitution I/VII | T005, T087, T091, T089 |
| INTEGRATION §3 roles/permissions | T012, T025 |
| INTEGRATION §4.9 registry | T020, T066 |
