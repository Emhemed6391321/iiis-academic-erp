# Quickstart & Verification: Registration Fixes

Prereq: 001 merged and migrated. Local: `php artisan migrate`, seed the dev DB, log in as the Tripoli branch-manager test account (reuse the existing QA account from memory, do not create another) and as the GM.

## 1. Automated tests (`php artisan test --filter=Registration`)

New suite `tests/Feature/Registration/`:

| Test class | Covers | Spec |
|---|---|---|
| `BirthDateDefaultsTest` | blade/JS contain no `'2006-01-01'` default (static scan of `scripts.blade.php`); API with blank/whitespace/future/1890 date -> 422; manual `2006-01-01` accepted; existing student untouched | US1, FR-001..003 |
| `RegistrationRequirementsSettingTest` | seeded defaults equal FR-013/014; resolver per category (LIBYAN, NO_NATIONAL_ID, OTHER, studied_abroad, blind); admin edit changes both resolve endpoint and server validation; unknown flag rejected; ledger entry with reason | FR-011..014 |
| `RegistrationServerValidationTest` | API-direct submit with each step incomplete -> 422 + `errors_by_step`; missing mandatory doc -> no student, no number; STUDENT_CREATION_BLOCKED logged; mother name < 3 words | FR-005..007, SC-002 |
| `RegistrationDraftTest` | create/update/stale 409/files/resume/convert/discard; branch isolation; files stored in vault; requirements changed between save and submit are applied | FR-008/009 |
| `RegistrationRoutingTest` | each reason alone and combined (age, non-Libyan, level 2, level 3, late with closed/disabled/missing window); super_admin window override; NO_RULE stays validation error | FR-015, US3.1 |
| `ExceptionalRegistrationFlowTest` | 409 EXCEPTIONAL_REQUIRED persists nothing; exceptional submit creates PENDING_HQ student without number + one request with all reasons; missing guardian file/justification -> 422; duplicate identity (pending request or existing student) -> 409; HQ approve -> ENROLLED_ACTIVE + number + decision + BranchNotice in one transaction; reject -> `REJECTED_REVISION`, data kept, notice with reason, decision; resubmit; request field removed from form | US3, FR-016..023 |
| `LegacyRequestNumberTest` | typed `admission_request_id` works only for legacy unconsumed requests while the flag is on, consumed once | edge |
| `AdminDecisionTypesTest` | one test per type (AGE, GRADE_LEVEL, LATE, NON_LIBYAN, CORE_DATA, ENROLLMENT_TYPE, ENROLLMENT_STATUS, TRANSFER, EXCEPTIONAL_YEAR, CORRECTION): approve + reject produce a decision with `decision_type`, student, branch; effect not applied before approval | US4, FR-024..028 |
| `DecisionNumberingConcurrencyTest` | 100 decisions via multiple PDO connections on a file DB: unique, gap-free; collision injection triggers retry; failed transaction leaves no hole except documented rollback | SC-005 |
| `DecisionImmutabilityTest` | Eloquent update/delete, builder update, raw `DB::table` update (trigger) all fail; lookup by number from HQ and by owning branch; foreign branch 404 | US4.8..10 |
| `TransferDecisionHookTest` | 4-stage transfer: decision issued at HQ final approval and on rejection at stage 2/3; student moved only after approval; rows `workflow_managed` | US4.1 |
| `StudyTypeAndStatusDecisionTest` | branch user direct `change-study-type` -> 403 USE_REQUEST_FLOW; request workflow final approval issues decision; HQ direct change issues decision | US4.2, US6.1 |
| `CentralQueuePermissionTest` | per-type `can_decide`; strictest-decider rule; age exception remains director-only (`AgeExceptionDirectorOnlyTest` unchanged and green); matrix edit grants/revokes; types endpoint hides disabled types from creation | US6, FR-036/037 |
| `CoreDataLockTest` | branch edit of core field -> 422 CORE_DATA_LOCKED; phone/address edit passes; request -> HQ diff view -> partial approval applies only approved fields; identity collision -> 422 and request stays pending; reject keeps data; HQ direct edit needs reason and yields decision + ledger old/new | US7, SC-008 |
| `ComputerExemptionTest` | blind without report -> approval blocked; blind + report -> `computer_exempt=true`, only computer; non-blind + report -> false; health change via core-data approval removes exemption; flag not mass-assignable | US8, SC-009 |
| `BranchApprovePermissionTest` | migration grants `students.approve_branch` to all `students.create` roles; user without it saves draft only (flag on) and the API refuses; ordinary Libyan registration needs no central request and issues number immediately | US9, SC-003 |
| `DeadlineAlertsTest` | `Carbon::setTestNow` over days: 7/3/1/close for two branches; no duplicates on re-run; extension re-arms; late scheduler resume sends one notice; disabled/undated windows silent; banner endpoint | US5, SC-006 |
| `RejectedRegistrationRetentionTest` | rejected student retained permanently, still listed with status «مرفوض», never deleted/archived/hidden; no archive command exists; students with numbers untouched | FR-022, Constitution I |
| `EnrolledScopeTest` | `PENDING_HQ`/`REJECTED_REVISION` students absent from registry stats, dashboard counters, attendance sheets | FR-022 |
| `AcademicNumberRetryTest` | forced collision on `academic_number` retries and succeeds; identity collision still reports duplicate identity (distinguished by index name) | concurrency |
| `Registration*BranchIsolationTest` | drafts, draft files, requests, request files, decisions, banners: other-branch user 404/empty; central sees all | Constitution III |
| `RegistrationMigrationsTest` | migrations idempotent when run twice; permissions + role created; `super_admin` has all new permissions; backfill idempotent; settings not overwritten on re-seed | Constitution I |

### Existing tests to update (not regressions)
- `NonLibyanRegistrationTest` – purge tests (L269-333, L418) rewritten to "retained + REJECTED_REVISION + decision"; draft/submit tests move to the request path.
- `MandatoryDocumentsByStatusTest`, `StudentApprovalCompletenessTest`, `AdmissionDocumentsAndModulesTest`, `TimeWindowEnforcementTest` (REGISTRATION window now routes to exceptional instead of 403), `OperationalWindowGovernanceTest` (same), `AdministrativeApprovalTest`, `AgeExceptionDirectorOnlyTest` (must remain green), `RolePermissionMatrixTest` / `BranchManagerPermissionsTest` (permission totals), `ApiRoutesSmokeTest`, `FrontendApiContractTest`, `AlpineStateContractTest`.
- `ReleaseVersionAndSopTest` requires v2.7.0 + `SOP-REG-01..05` entries (registration wizard, exceptional registration, core-data change, deadline alerts, decision lookup/print).

## 2. Manual API checks (curl / Postman, session cookie + CSRF)

1. `POST /api/v1/students` with `birth_date` blank -> 422. With `2030-01-01` -> 422.
2. Same with a Libyan, age 16, level 1, open window -> 201 with `academic_number`.
3. Same with `nationality_category=OTHER` -> 409 `EXCEPTIONAL_REQUIRED` (reasons: non-Libyan); `select count(*) from students` unchanged.
4. `POST /students/exceptional-registration` with files -> 201 `PENDING_HQ`; as GM `POST /admin-requests/{id}/decide {"outcome":"APPROVED"}` -> student `ENROLLED_ACTIVE`, number present, `GET /admin-decisions/AD-…` returns text; branch notices contain the number.
5. Try the same decide again -> 422 already decided; try `PUT /students/{id}` with a changed `birth_date` as branch manager -> 422 `CORE_DATA_LOCKED`.

## 3. Manual UI / Playwright script (browser MCP)

Setup: `php artisan serve`, login as the branch manager account.
1. Open **تسجيل طالب جديد**. Verify: birth date empty, birth place empty, steps 2–5 disabled (greyed, not focusable by Tab; clicking/Enter does nothing).
2. Fill step 1 required fields only partially -> "التالي" stays disabled and step tab 2 stays locked; complete -> step 2 unlocks and nothing beyond.
3. Clear a required step-1 field while on step 3 -> steps 2.. are re-locked (spec scenario 2.5), error shown next to the field in Arabic.
4. Via DevTools console try `Alpine.$data(document.documentElement).createStudentModal.activeTab='documents'` — the render guard must snap back (`regGoStep` is enforced by a watcher `x-effect` that resets to `maxUnlocked`).
5. Reach step 5 with a document missing -> the approve button is visible only on step 5 but disabled with the missing-list; attach all -> enabled.
6. Choose a non-Libyan category: required document list switches (passport, residence, birth cert); approve -> panel "تعذر التسجيل المباشر" with reasons + "طلب تسجيل استثنائي"; upload guardian request, write a reason, submit -> toast with request number; file appears under HQ queue.
7. Log in as GM -> الطلبات المركزية -> filter by type -> open request -> approve -> branch manager sees notice with the academic number.
8. Close the modal mid-way (step 3), open **مسوداتي**, resume: values and uploaded photo/documents restored.
9. Edit an enrolled student's birth date as branch manager -> blocked message with **طلب تعديل بيانات** button; submit request with proof; GM sees old/new side by side, approves one field.
10. Blind student: health step -> choose بصرية; approve without report blocked; with report -> student shows "معفى من الحاسوب".
11. Admin Settings -> متطلبات التسجيل: toggle `phone` to required; reopen the wizard -> step 2 requires it without redeploy.
12. Deadline banner: set REGISTRATION window end to tomorrow -> banner "ينتهي غداً" on the branch dashboard; set to past -> new registration routes to late-registration reason.
Record a short screen capture or Playwright trace in the release PR.

## 4. Performance / concurrency checks

- `php artisan test --filter=DecisionNumberingConcurrencyTest` and `AcademicNumberRetryTest` (file-based SQLite).
- Manual: 20 simultaneous `POST /students` (k6/`ab` with unique identities) on a staging copy -> 20 unique academic numbers, zero 5xx; record `busy_timeout` waits in logs.
- Resolve endpoint p95 < 100 ms on the VPS (`ab -n 200 -c 5`).

## 5. Release steps

1. Add v2.7.0 entries to `SystemChangelogSeeder` (`requires_migration: true`) and `SOP-REG-*` entries to `procedures.blade.php`; add the signatory document code for administrative decisions to `OfficialSignatoriesSeeder` (idempotent).
2. Run **migration rehearsal on the latest production snapshot** (001 command): `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders --keep --json`. Acceptance (see plan Risks): 7 migrations applied; only additive deltas; `administrative_requests` growth equals pending-student backfill; legacy unconsumed requests count recorded; audit chain intact.
3. `.\deploy.ps1 -msg "v2.7.0: registration fixes" -PullBackup` (pre-deploy backup + rehearsal run automatically).
4. Post-deploy smoke on production: GM login, requirements screen loads, open wizard, create a draft (discard it), `GET /admin-decisions` returns, `php artisan windows:send-deadline-alerts --dry-run` lists expected banners without sending.
5. Within one week: review `registration.legacy_request_number_enabled` usage (count of requests accepted through the legacy field = 0 -> set to 0) and `registration.enforce_branch_approval_permission` (set to 1 after the matrix review).

## 6. Rollback

- UI: remove the three `@include`s and the mixin line (old tabs return); defaults fix stays.
- Behaviour switches without deploy: `registration.enforce_branch_approval_permission=0`, `registration.legacy_request_number_enabled=1`; restore previous requirements JSON from the ledger old-value of `REGISTRATION_REQUIREMENTS_CHANGED`.
- Route: re-add `check.window:REGISTRATION` to `POST /students` to restore the hard 403 for late registration.
- Data: migrations are additive (tables/columns remain); backfilled requests are identifiable by `payload.backfilled`. Full restore only from the 001 pre-deploy snapshot (`docs/ops/restore-runbook.md`).
