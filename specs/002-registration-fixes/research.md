> **Aligned with INTEGRATION.md** (2026-11-06) - `StudentEnrollmentService` renamed `RegistrationEnrollmentService`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Research: Registration Fixes (Axis 1)

Findings are from reading the code at `b6a5dc4` (references `file:line`). 002 assumes 001 is merged (AuditLedger, SerialNumberAllocator, branch scopes, vault).

## 1. Defaults and server validation (US1)

- `birth_date: '2006-01-01'` appears at `scripts.blade.php` L807 (initial state), L887 (edit modal initial state) and L1785 (`openCreateStudentModal`). `birth_place` already defaults to `''` and the placeholder "مثال: طرابلس المركز" is only a placeholder (`students.blade.php:764`). Fix = three literals -> `''`.
- Server: `StudentController::store` already has `'birth_date' => ['required','date', new AdmissionAgeRule(...)]` and `'birth_place' => 'required|string|max:100'` (L158-160). Laravel's `TrimStrings` + `ConvertEmptyStringsToNull` make blank/whitespace -> `null` -> `required` fails (FR-002 partially holds). Gaps: no `before_or_equal:today`, and `AdmissionAgeRule` accepts any plausible date. Decision: add `before_or_equal:today` and `after:1900-01-01` (portable, no custom class), keep the age rule. The edit path (`update()` L360-366) gets the same bounds. A manually typed `2006-01-01` stays valid (FR spec scenario 6).
- Existing students are untouched (no data migration).

## 2. Registration requirements as data (US2, FR-011..014)

**Current hard-coding**: server required fields in `store()` validation (L145-186) and `StudentDocumentService::APPROVAL_REQUIRED_FIELDS` (L91-106); required documents in `StudentDocumentService::requiredTypesFor()` (L64-76); client slots in `docSlots`/`docSlotsFor()` (`scripts.blade.php` ~L3675). Three places that must agree.

**Decision**: one JSON document in `administrative_settings` (`key=registration.requirements`, group `registration`, type `json`), read through `RegistrationRequirementsRepository` (cached by `AdminSettingsService`, cleared on save), resolved by `RegistrationRequirementResolver::resolve(ResolveContext)`:

```json
{
  "version": 1,
  "steps": {"1":"personal","2":"academic","3":"photo_sig","4":"health","5":"documents"},
  "fields": [
    {"key":"first_name","step":1,"required":true},
    {"key":"mother_name","step":1,"required":true,"rules":{"min_words":3}},
    {"key":"national_id","step":1,"required":true,"when":{"nationality_category":["LIBYAN"]},"rules":{"digits":12}},
    {"key":"administrative_number","step":1,"required":true,"when":{"nationality_category":["LIBYAN_NO_NATIONAL_ID"]}},
    {"key":"passport_number","step":1,"required":true,"when":{"nationality_category":["OTHER"]}},
    {"key":"birth_date","step":1,"required":true}, {"key":"birth_place","step":1,"required":true},
    {"key":"gender","step":1,"required":true}, {"key":"nationality","step":1,"required":true},
    {"key":"department_id","step":2,"required":true}, {"key":"study_type","step":2,"required":true},
    {"key":"current_study_year_id","step":2,"required":true},
    {"key":"health_status","step":4,"required":true},
    {"key":"phone","step":2,"required":true}, {"key":"guardian_phone","step":2,"required":true}
  ],
  "documents": [
    {"type":"BIRTH_CERT","required":true,"when":{"nationality_category":["LIBYAN","LIBYAN_NO_NATIONAL_ID"]}},
    {"type":"FOREIGN_BIRTH_CERT","required":true,"when":{"nationality_category":["OTHER"]}},
    {"type":"PASSPORT_COPY","required":true,"when":{"nationality_category":["OTHER"]}},
    {"type":"RESIDENCE_PERMIT","required":true,"when":{"nationality_category":["OTHER"]}},
    {"type":"BASIC_EDUCATION_CERT","required":true,"when":{"studied_abroad":[false]}},
    {"type":"EQUIVALENCY_CERT","required":true,"when":{"studied_abroad":[true]}},
    {"type":"DISABILITY_MEDICAL_REP","required":true,"when":{"blind":[true]}},
    {"type":"PERSONAL_PHOTO","required":false}, {"type":"HEALTH_CERT","required":false}, {"type":"OTHER","required":false}
  ]
}
```
`when` uses a closed vocabulary of *context flags* computed from the input, not arbitrary code: `nationality_category`, `studied_abroad` (new `students.studied_abroad` boolean + a checkbox in step 2), `blind` (= `has_disability` and `disability_type` in `Student::BLIND_DISABILITY_LABELS`, today the single option "بصرية / كف بصر"), `has_disability`, `study_type`, `level_order`. Unknown keys fail validation on save.

**Defaults seeded** match FR-013/014. Two deliberate readings are recorded under "Decisions to confirm" (§14): phone fields optional per FR-013's "وما سواها اختياري", and `BASIC_EDUCATION_CERT` kept required for non-Libyans as in v2.5.8 unless `studied_abroad` swaps it for `EQUIVALENCY_CERT`.

**One source of truth, no duplicated JS logic**: the wizard calls `POST /students/registration-requirements/resolve` with the context flags (debounced 250 ms on change of category / study type / level / disability / studied_abroad) and renders `fields[]`/`documents[]` from the response. The server-side `RegistrationSubmissionService` calls the *same* resolver, so UI and server cannot drift. `StudentDocumentService::requiredTypesFor()` and `approvalBlockers()` delegate to the resolver (also used by HQ approval and the pending-registrations list), which keeps `MandatoryDocumentsByStatusTest` meaningful: its expectations are updated to the seeded defaults.

New document types are added to `StudentDocument::DOCUMENT_TYPES` (string column, no migration): `EQUIVALENCY_CERT`, `GUARDIAN_REQUEST`.

Editing: `GET/PUT /api/v1/settings/registration-requirements` (`admin_settings.manage`); validation rejects removing the identity fields of a category entirely (at least one identity key must be required per category), logs old/new via `AuditLedger` (`REGISTRATION_REQUIREMENTS_CHANGED`, reason required). Existing drafts are re-evaluated at submit (spec edge case).

## 3. Wizard gating (US2)

Definitions
- Step 1..5 = personal, academic, photo_sig, health, documents (current tab ids kept: `personal, academic, photo_sig, health, documents`).
- `stepComplete(n)` = every resolved field with `step==n && required` is non-blank and passes its inline rules (digits/min_words), plus step-specific rules: step 3 requires photo+signature only if configured as required fields `profile_photo`/`signature` (not required by FR-013, so optional by default); step 5 requires every required document attached.
- `maxUnlocked` = first incomplete step index (1-based); steps `<= maxUnlocked` are enabled. Recomputed on every `x-model` change (single reactive getter `regWizard.maxUnlocked`), so clearing a required field on step 1 re-locks 2..5 (spec scenario 5).
- Gating enforced three ways: `disabled` attribute on locked step buttons, `tabindex="-1"` + `@keydown` guard in `regGoStep()`, and the "Next" button disabled until the current step is complete. The old "Next" blindly calling `getNextRegTab` is replaced.
- The approve button ("اعتماد التسجيل وتوليد رقم القيد") renders only when `activeStep==5`; enabled only when `allComplete && !submitting && can('students.approve_branch')`. When the user lacks the permission the review panel shows "حفظ كمسودة" only (US9.2).
- Inline field errors: `regWizard.errors[key]` set from client checks and from server `errors` (422) mapped by field key (FR-010).

Server (authoritative): `RegistrationSubmissionService::validate()` evaluates *all* steps in one pass and returns per-field errors with their step number; a skipped step cannot reach enrollment because there is no server-side "current step" state to trust.

## 4. Drafts (FR-008, US2 edge)

- Table `registration_drafts` (branch-scoped, `created_by`, `status` DRAFT|CONVERTED|DISCARDED, `current_step`, `payload` JSON of text fields only, `identity_key` normalised identity for duplicate warnings) + `registration_draft_files` (slot, vault path, hash).
- Autosave: client PUTs the payload on step change and every 20 s while dirty (ETag via `updated_at` to prevent last-writer-wins overwrites by a second tab -> 409 `DRAFT_STALE`). Files upload immediately to `POST /registration-drafts/{id}/files` (content-sniffed vault storage); the photo/signature canvas data URIs are uploaded as files (`PHOTO`, `SIGNATURE`) rather than kept in JSON.
- Resume: "مسوداتي" list (`GET /registration-drafts`), open -> payload + file list with signed URLs.
- Submit with `draft_id`: `RegistrationSubmissionService` merges draft files with multipart files, creates `StudentDocument` rows that point at the already-stored vault paths (no re-encryption), marks the draft `CONVERTED` with `student_id` in the same transaction.
- Draft contains personal data: branch scope, vault storage, listed in 001's deletion registry as non-academic (can be discarded; files kept until a purge job of DISCARDED > 30 days, which is allowed because drafts are not academic records).
- A new template does not retro-apply: drafts hold values, requirements are evaluated live.

## 5. Routing and the exceptional path (US3, US6)

`RegistrationRoutingService::reasons(array $input, User $user, int $branchId): array` returns request types in precedence order `NON_LIBYAN_REGISTRATION, GRADE_LEVEL_ENROLLMENT, AGE_EXCEPTION, LATE_REGISTRATION`:

| Reason | Trigger (existing code reused) |
|---|---|
| `AGE_EXCEPTION` | `AdmissionRulesService::evaluate()` result `BELOW_MIN`/`ABOVE_MAX` (`NO_RULE` stays a validation error: configuration problem, not exceptional) |
| `NON_LIBYAN_REGISTRATION` | `nationality_category === 'OTHER'` |
| `GRADE_LEVEL_ENROLLMENT` | `StudyYear.level_order >= 2` |
| `LATE_REGISTRATION` | level 1 and `OperationalWindow(REGISTRATION)` not open for the branch (`isOpenForBranch`), including missing/disabled windows; skipped for `super_admin` (audited override, same as `CheckOperationalWindow`) |

Flow
1. `POST /students` (existing endpoint, now delegating to the submission service): validate -> compute reasons. Empty -> enroll exactly as today (Libyan auto-approve by the creating branch user, number via allocator, 201). Non-empty -> **409** `{code:'EXCEPTIONAL_REQUIRED', reasons:[{type,label,detail}], message}`; nothing is persisted (spec: "no registration number is generated").
2. User presses "طلب تسجيل استثنائي" -> `POST /students/exceptional-registration` (multipart: same fields + files + `guardian_request` file + `justification`): one transaction creates the `Student` (`academic_status='PENDING_HQ'`, `academic_number=null`, `approved_by=null`), vault documents, `GUARDIAN_REQUEST` file, one `AdministrativeRequest` (`request_type`= first reason, `reasons`=all, `student_id`, `payload`), and a ledger row. Duplicate protection comes from the existing unique indexes on `national_id/administrative_number/passport_number` plus the service's pending-duplicate check (spec scenario 8).
3. HQ decides at `POST /admin-requests/{id}/decide` -> `ExceptionalRegistrationHandler::onApproved` calls `RegistrationEnrollmentService::enroll()` (blockers re-check, number generation with retry, `ENROLLED_ACTIVE`, `approved_by` = decider, `computer_exempt` sync) in the **same transaction** as the decision insert, then `BranchNotice::notify(branch, "تمت الموافقة…", number)`. `onRejected`: student -> `REJECTED_REVISION`, notice with the reason; data kept.
4. `POST /students/{id}/resubmit-exceptional` re-opens a rejected file as a new request (previous rejected request stays as history).

Why a `Student` row and not a payload blob: documents, photo, signature, health data and duplicate-identity checks already exist for students; storing them as a request payload would duplicate the vault/document code and the HQ pending list (`pendingRegistrations`, L1699) already shows `PENDING_HQ` students with documents. Exclusion from enrolled lists/stats (FR-022): add `Student::scopeEnrolled()` (`academic_status = ENROLLED_ACTIVE`) and use it in registry stats/dashboard counters (audit task: `StudentRegistryReportController`, `HQDashboardController`, `StudentAttendanceController` rosters); test asserts a `PENDING_HQ` student is absent from registry stats and attendance sheets.

Consolidation of the old non-Libyan path: the old flow `NEW_DRAFT -> upload docs -> submit-hq -> approve-hq` is superseded; `submit-hq` for `OTHER` (kept for API compatibility) now creates the same administrative request. Backfill migration `…_000007` creates `NON_LIBYAN_REGISTRATION` requests (marked `payload.backfilled=true`) for existing `PENDING_HQ` students lacking one so there is a single path. `approve-hq`/`reject-hq` on a student that has a pending request returns 422 `USE_ADMIN_REQUEST_DECISION`; legacy Libyan files in `PENDING_HQ` without a request (returned/resubmitted files) keep the old endpoints until backfilled.

Atomicity & SQLite: all file storage (vault) happens **before** the DB transaction; the transaction only inserts rows (short IMMEDIATE write lock); on rollback, stored vault files are deleted by a `finally` cleanup list.

## 6. Request registry, decisions, numbering (US4, US6)

- `config/admin_requests.php` maps `type -> {label, decide_permission, handler, requires_student, workflow_managed, enabled_in_ui, notice_template}`; `RequestTypeRegistry` exposes it (`GET /admin-requests/types`) so the list UI never hard-codes types (FR-037). Types: `AGE_EXCEPTION`, `GRADE_LEVEL_ENROLLMENT` (existing), `LATE_REGISTRATION`, `NON_LIBYAN_REGISTRATION`, `CORE_DATA_CHANGE`, `ENROLLMENT_TYPE_CHANGE`, `ENROLLMENT_STATUS_CHANGE`, `TRANSFER`, `EXCEPTIONAL_YEAR`, and disabled placeholders `GRADE_UNLOCK` (004), `RESULTS_APPROVAL` (005). `request_type` is `string(40)`, no enum, no migration for new names.
- Numbering: `AdministrativeRequestService::nextDecisionNumber()` uses `max()+lockForUpdate()` (L162-171), a no-op on SQLite that only works because of IMMEDIATE mode + the unique index, with no retry. Replace with `SerialNumberAllocator::issue('administrative_decisions','decision_number','AD-'.Y.'-',6, fn ($n)=>insert)`; request numbers `REQ-YYYY-NNNNNN` the same way. Test: 100 parallel-ish decisions on a file DB (multiple PDO connections issuing in a loop with forced collisions) produce 100 unique, gap-free numbers.
- `administrative_decisions.request_id` is UNIQUE -> one decision per request. Correction (FR-026) = a new request of the same student with `request_type` `DECISION_CORRECTION` whose decision carries `supersedes_decision_id`. Decisions get `decision_type`, `student_id`, `branch_id` (denormalised for lookups by number, spec scenario 10) and become immutable (001 AppendOnly + trigger).
- Combined reasons: one request, `request_type`=primary, `reasons`=list; `canDecide()` requires the decider to hold the decide-permission of **every** reason (age exception stays director-only; existing `DIR_GEN` position clause kept as OR for `AGE_EXCEPTION` to preserve `AgeExceptionDirectorOnlyTest`).
- Workflow-managed sources: existing transfer (4 stages), `EnrollmentStatusRequest`, `StudyTypeChangeRequest` keep their own screens. `DecisionIssuer::issue($type, $source, $outcome, $actor, $notes)` is called at their *final* outcome (`StudentTransferWorkflow::approveHQFinal`/reject at any stage, `StudentWorkflowController::handleStatusAction/handleSystemAction` when `final_status` becomes APPROVED/REJECTED) and inserts an already-decided `administrative_requests` row (`workflow_managed=true`, `source_type/source_id`, unique per source) plus the decision, inside the same transaction as the outcome. The central list therefore shows completed decisions for all types, while *pending* transfers/status/type requests remain in the student-workflow screen (documented limitation; a unified pending view is a later enhancement).
- Direct HQ actions (change study type / placement / status by a global user): `AdministrativeRequestService::issueDirectDecision()` creates the request as `APPROVED` with `decided_by = actor` and a decision in one transaction so every central effect has a number (SC-008). Branch users calling these endpoints get 403 `USE_REQUEST_FLOW` with a pointer to the request screen (US6 scenario 1).
- `EXCEPTIONAL_YEAR` (US4.4): decision-only (`handler=DecisionOnlyHandler`, effect consumed later by 005).

## 7. Permissions and roles (FR-036, US9, D6, D13)

New permission codes (module `requests`): `admin_requests.view_central`, `admin_requests.decide.age_exception`, `.grade_level`, `.late_registration`, `.non_libyan`, `.core_data_change`, `.enrollment_type_change`, `.enrollment_status_change`, `.transfer`, `.exceptional_year`. (INTEGRATION.md: NO `.grade_unlock`/`.results_approval` - those types decide with `marks.unlock_decide` (004) / `results.approve_release` (005).) Plus `students.approve_branch` (module `students`). Migration `…_000003`:
- inserts permissions with `insertOrIgnore`, attaches **all** to `super_admin` in the same migration;
- grants `students.approve_branch` to every role that currently holds `students.create` (behaviour-preserving);
- grants `admin_requests.view_central` and every `decide.*` **except** `age_exception` to every GLOBAL_SCOPE role that currently holds `students.approve_hq` (behaviour-preserving: today any HQ approver decides non-age types); `decide.age_exception` only to `super_admin`;
- creates role `hq_studies_exams_office_director` (scope `GLOBAL_SCOPE`, name per ROADMAP §2.3) with the decide permissions (except age) via `firstOrCreate`, plus its `job_positions` row following the pattern of `2026_10_17_000001`; 003-008 only ATTACH permissions to this role (INTEGRATION.md 3.1); 002 is its sole creator.
Existing role `name`s are never renamed. `RolePermissionMatrixTest`/`BranchManagerPermissionsTest` are extended, not weakened.

## 8. Core-data lock (US7)

- "Approved" student = `academic_status` not in (`NEW_DRAFT`,`REJECTED_REVISION`,`PENDING_HQ`) or `approved_at` not null.
- `CoreDataGuard::assertEditable(Student, array $incoming, User)` compares incoming vs stored for keys in `registration.core_fields` (default per FR/US7: names, mother name, national/administrative/passport number, birth date/place, gender, nationality(+category), department (الشعبة), study_type (صفة القيد), health_status, has_disability, disability_type). Non-global users: if any core key would change -> 422 `{code:'CORE_DATA_LOCKED', fields:[...], request_endpoint}`; non-core keys (phone, address, guardian...) are saved as today. Global users edit directly but must send `reason` (>= 5 chars); the controller then calls `issueDirectDecision('CORE_DATA_CHANGE')` and a ledger entry with old/new.
- Branch manager flow: `POST /students/{id}/core-change-requests` with `changes{field:newValue}`, `reason`, proof files -> `administrative_requests(type=CORE_DATA_CHANGE, student_id, payload={changes:{field:{old,new}},…})`; HQ sees old/new side by side (`GET /admin-requests/{id}`); `CoreDataChangeHandler::onApproved` re-validates (identity uniqueness via the same logic as `validatedIdentity()` -> FR-043), applies only the approved fields (decider may untick fields: `approved_fields[]` in decide payload), writes status-history `DATA_UPDATE`, ledger entry (`CORE_DATA_CHANGED`: old, new, reason, `request_no`, approver), recomputes `computer_exempt` when health fields change (US8.4), notifies the branch. Rejected -> notice with reason, nothing changes.
- `update()` is also called by the edit modal for non-core fields; the modal is left as is but receives the 422 and shows the "طلب تعديل بيانات" button (small addition in the edit modal footer).

## 9. Blind computer exemption (US8)

`ComputerExemptionService::sync(Student)`: `exempt = has_disability && disability_type in BLIND labels && student has a StudentDocument(DISABILITY_MEDICAL_REP)`. Called from enrollment, document upload/delete, core-data approval and `StudentController::update` (HQ). Stored as `students.computer_exempt` (+ `computer_exempt_at`) read-only to users (not in `$fillable`, set via `forceFill` in the service). Enrollment is blocked (`approval blockers`) when `blind` and the report is missing: handled by the resolver (`DISABILITY_MEDICAL_REP` required when `blind`) - the same mechanism as every other required document. Non-blind + report -> no exemption (explicit test). Grade calculations are not touched (003-005 read the flag).

## 10. Deadline alerts (US5)

- Source: `operational_windows` rows (`is_active`, `start_at`, `end_at`) and `operational_window_exceptions` (`extended_until` per branch). Window-type drift (`S1_EXAM`, `S2_FINAL_EXAM`, `APPEALS`, `TRANSFERS` in the DB vs the model constants) is irrelevant because the alert iterates every active window and prints its `title`.
- Algorithm (command runs hourly, `withoutOverlapping`): for each active window with `start_at <= now`, for each active branch: `effective_end = max(end_at, max(extended_until for branch))`; skip when `effective_end <= now` unless inside the 2-hour close-notice grace; `days_left = ceil((effective_end - now)/1 day)`; thresholds from `registration.deadline_alert_days` (default [7,3,1]); the smallest threshold `t >= days_left` is "due"; insert into `deadline_alerts` with UNIQUE `(window_id, branch_id, threshold_days, effective_end_at)` (a duplicate-key insert = already sent -> no notice; a changed `effective_end_at` after an extension legitimately re-arms). Larger thresholds already crossed are inserted as `skipped` so a late scheduler resume sends one notice, not three. Close notice: when `now >= effective_end` and `threshold_days=0` row absent -> one `BranchNotice` stating that the system is closed and that the institute director bears responsibility (text from `CheckOperationalWindow` message).
- Recipients: `BranchNotice::notify(branch_id, …)` is branch-level, visible to every user of the branch (director and exams head both), per spec edge case (notice goes to the role, not a person).
- Banner: `GET /api/v1/deadline-banners` computes live from the same function (no table) and the dashboard partial renders one banner per open window within the largest threshold; dismiss is client-side only.
- Disabled/undated windows (`is_active=false`, `start_at == end_at` as created by `provisionMissingForYear`) are skipped (US5.7).
- Test uses `Carbon::setTestNow` stepping through days (7, 3, 1, 0) for two branches, one with an extension.

## 11. Rejected registrations (replaces purge)

`rejectAndPurgeNonLibyan` (StudentController L1620-1685) hard-deletes students, documents and verification rows - incompatible with Constitution I and with spec US3.5. Replace with status `REJECTED_REVISION` + decision + notice. Test `NonLibyanRegistrationTest::test_hq_rejection_purges_*` and `…audited_with_its_reason_but_without_personal_data` are rewritten: student and documents remain; ledger carries reason. `students:archive-rejected-registrations` (daily 04:00) sets `is_archived=true` (existing archive fields) for `REJECTED_REVISION` students without `academic_number` older than `registration.rejected_retention_days`; no deletion. 001's guard allows deleting such a numberless record manually only via the existing super-admin delete if nothing else references it.

## 12. Concurrency and numbers

`AcademicNumberGeneratorService::generate` relies on `lockForUpdate` (no-op) and the unique index; a collision surfaces as `QueryException` and `StudentController::store` maps every unique violation to "duplicate identity" (L1892-1904) - a misleading message for an academic-number collision. Wrap number generation + insert in `SerialNumberAllocator`-style retry (3 attempts) and distinguish the violated index by name in `isUniqueViolation` (identity indexes vs `students_academic_number_unique`).

## 13. Front-end integration details

- New `public/js/registration-wizard.js` is loaded in `partials/head.blade.php` *before* the inline dashboard script (needs `window.registrationWizardMixin` when `academicApp()` is evaluated); `asset('js/registration-wizard.js')."?v=".filemtime(...)` for cache busting. If the file fails to load the mixin is `undefined` and the wizard shows a fail-closed message ("تعذر تحميل معالج التسجيل، حدّث الصفحة") instead of falling back to ungated tabs.
- The mixin returns plain methods + `regWizard` state; `openCreateStudentModal()` (scripts L1766) calls `this.regInit()` at its end; `submitCreateStudent()` becomes `return this.regSubmit();`.
- Keep `createStudentModal.form` as the data object (other code and the camera/signature handlers write into it) so the module reads `this.createStudentModal.form` rather than introducing a parallel model.
- `docSlotsFor()`/`missingRequiredDocs()` remain for the *edit* modal; the create modal's document grid is driven by `regWizard.requirements.documents`.
- Playwright smoke script (quickstart §3) covers: locked steps, keyboard bypass attempt, re-lock after clearing a field, approve button visibility, exceptional panel, draft resume.

## 14. Decisions to confirm with the client (defaults chosen, editable without deploy)

1. RESOLVED (client C-4): `phone` / `guardian_phone` stay MANDATORY (as today in `store()` and `APPROVAL_REQUIRED_FIELDS`); seeded `required:true`, editable in Admin Settings.
2. RESOLVED (client C-5): v2.5.8 requires `BASIC_EDUCATION_CERT` from non-Libyans; FR-014 does not list it for them. Kept required (editable) unless `studied_abroad` (then `EQUIVALENCY_CERT`).
3. Combined-reason requests need the strictest decider (age exception director) - confirm this matches practice.
4. HQ users editing core data directly (with reason + numbered decision) rather than through a request - confirm.
5. Branch registrar keeps ability to finalise registrations (permission auto-granted); client may revoke in the matrix after go-live.
6. Rejected registrations are kept permanently and stay visible with status «مرفوض» (no deletion, no archive, no hiding - client decision C-6 supersedes the earlier 90-day archive).

## 15. Alternatives considered (summary)

- Draft = `students` row with `NEW_DRAFT`: rejected (pollutes registry; Libyan drafts would need `academic_status` semantics and nullable required columns).
- New `PENDING_CENTRAL` status: rejected, `academic_status` is an SQLite CHECK enum (needs table rebuild); reuse of `PENDING_HQ` is semantically right.
- Client-side duplicate of the resolver: rejected (drift); server resolve call is cheap.
- Unified pending list for transfers/status/type requests inside the new registry now: deferred; decision-only rows give numbering and a complete history without rewriting three working workflows.
- Per-type tables for request payloads: rejected (fragments the central queue).
