> **Aligned with INTEGRATION.md** (2026-11-06) - `StudentEnrollmentService` renamed `RegistrationEnrollmentService` (no clash with 003's `StudentEnrollment`/`EnrollmentLedger`; after 003 it also calls `EnrollmentLedger::createForRegistration()`); 002 owns role `hq_studies_exams_office_director` (migration `_000003`), others only attach; the reserved permissions `admin_requests.decide.grade_unlock`/`.results_approval` are dropped (types use the owning feature's permission via the registry); changelog 2.7.0. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: Registration Fixes (Axis 1)

**Branch**: `002-registration-fixes` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/002-registration-fixes/spec.md` (Clarifications session 2026-11-06 included). **Depends on** `001-safety-foundation` (AuditLedger, SerialNumberAllocator, branch scopes on `AdministrativeRequest`/`StudentDocument`/transfers, vault for the medical report, DeletionGuard).

## Summary

Nine user stories, delivered as server-first changes with a thin, isolated front-end layer:

1. **Defaults** (US1): blank the three `birth_date: '2006-01-01'` literals; server adds `before_or_equal:today`, trims and rejects the sentinel-less blanks (the server already requires both fields; the gap was the client default).
2. **Sequential 5-step wizard** (US2): requirement rules become *data* (`administrative_settings` JSON, editable in Admin Settings); one `RegistrationRequirementResolver` is the single source for UI and server; wizard gating lives in a new `public/js/registration-wizard.js` mixed into the existing Alpine component; the server re-validates everything on submit.
3. **Exceptional registration inside the form** (US3): `RegistrationRoutingService` computes all reasons (age, non-Libyan, level 2/3, late registration); a single `POST /students` call either enrolls or answers `409 EXCEPTIONAL_REQUIRED`; `POST /students/exceptional-registration` saves the full student as `PENDING_HQ` with a guardian-request file and creates **one** administrative request; HQ approval enrolls automatically through `RegistrationEnrollmentService` and notifies the branch. The manual "request number" field disappears.
4. **Numbered decisions for all types** (US4): generic type registry + handlers; decisions use `SerialNumberAllocator` (unique index + retry) and are immutable; transfer / status / study-type workflows keep their stages and issue the decision at the final step.
5. **Deadline alerts** (US5): `windows:send-deadline-alerts` + `deadline_alerts` idempotency table + dashboard banner; late registration converts to the exceptional path (US3).
6. **Central queue** (US6): type-filterable list for HQ with per-type decision permissions from the matrix.
7. **Core-data lock** (US7): `CoreDataGuard` blocks branch edits of approved students and routes them to a `CORE_DATA_CHANGE` request that HQ approves, applying only approved fields with identity re-check and ledger entry.
8. **Blind exemption** (US8): `ComputerExemptionService` derives `students.computer_exempt` from (blind + medical report); never typed by hand.
9. **Permissions** (US9): new `students.approve_branch`, default-granted to every role that has `students.create` today (no behaviour change; editable in the matrix).

### Front-end strategy for the 9.7k-line `scripts.blade.php` and 3.3k-line `students.blade.php` (justification)

| Option | Verdict |
|---|---|
| A. Edit inside `scripts.blade.php` only | rejected: gating, drafts, requirements fetch, exceptional panel would add ~600 lines to a file where "one JS syntax error breaks the whole dashboard" (05_codebase_workflows §7) and merge conflicts are constant |
| B. Extract the whole registration modal (650 lines of markup, ~500 lines of JS) to partials | rejected for this phase: large move-only diff, high regression risk for the edit modal that shares helpers (`docSlotsFor`, `handleDocUpload`, camera/signature code), no functional gain |
| **C. Surgical + isolated module (chosen)** | 3 one-line fixes in `scripts.blade.php` (defaults) + a single mix-in line `...(window.registrationWizardMixin ? window.registrationWizardMixin() : {})`; new logic in `public/js/registration-wizard.js` (pure functions, namespaced state `regWizard`, easy to test with Playwright/Node); markup changes in `students.blade.php` limited to replacing the 5 tab buttons and the footer with `@include`d partials and deleting the `admission_request_id` block; new UI (review panel, exceptional panel, drafts list, deadline banner, requirement editor) live in new partials |

Constraints honoured: `AlpineStateContractTest` only inspects *bare identifiers* in `x-show/x-if/x-text/x-html`; new markup uses property paths (`regWizard.canApprove`) so it does not need definitions inside Blade text. The old inline `submitCreateStudent()` stays as a thin wrapper that calls `regSubmit()` from the module and keeps the existing edit modal untouched.

## Technical Context

**Language/Version**: PHP ^8.2 (prod PHP 8.5.12), Laravel 12, Alpine.js 3 vendored (`public/js/alpine.min.js`), Tailwind 3 CLI, no build step for new JS (plain ES2019 file served from `public/js`).

**Primary Dependencies**: none new (uses 001's `bacon/bacon-qr-code` only indirectly for decision print QR - optional).

**Storage**: SQLite WAL (IMMEDIATE transactions); vault files via `SecureFileVaultService`; settings in `administrative_settings`.

**Testing**: PHPUnit feature tests (sqlite memory); Playwright (MCP) manual/E2E script for the wizard; no JS unit framework exists - pure functions in the module are exercised through Playwright `evaluate`.

**Target Platform**: same VPS/FrankenPHP as 001.

**Project Type**: Laravel monolith + Alpine dashboard.

**Performance Goals**: requirement resolve < 30 ms; draft autosave payload < 64 KB (files stored separately); concurrent decision issuance: 100 decisions in parallel without duplicates (SC-005); registration number generation with retry (no duplicate under 20 concurrent registrations).

**Constraints**: no hard deletes of students (rejected files archived, not purged); additive migrations; statuses as strings; `students.academic_status` is an enum-check column in SQLite, so **no new status value** is introduced (reuse `NEW_DRAFT`, `PENDING_HQ`, `REJECTED_REVISION`, `ENROLLED_ACTIVE`).

**Scale/Scope**: ~21 branches, hundreds of registrations per intake, <= 11 request types, ~25 new endpoints, 7 migrations, 4 new tables + extended 3.

## Constitution Check

*GATE: passed before Phase 0 research; re-checked after Phase 1 design (pass).*

| # | Principle | Result | Evidence / Justification |
|---|---|---|---|
| I | Zero Data Loss | PASS | `rejectAndPurgeNonLibyan` (hard delete) is replaced by status + auto-archive after retention (no delete). New FKs: `registration_draft_files.draft_id` and `administrative_request_files.request_id` use `restrictOnDelete`; drafts are discarded by status. Additive, guarded migrations; the backfill that links existing `PENDING_HQ` students to requests is idempotent. Files kept in the vault. |
| II | Per-Year Configurable Rules | PASS (scoped) | Requirement lists, core-field list, alert days, retention are data in settings, never in code defaults beyond seeded values. Age rules remain in `AdmissionRulesService` settings (unchanged); academic pass/fail rules are out of scope. |
| III | Branch Isolation & Least Privilege | PASS | New models `RegistrationDraft`, `DeadlineAlert` use `BelongsToBranch`; `AdministrativeRequest` scoped by 001; `administrative_request_files` reached only through the scoped request. New permissions (`students.approve_branch`, `admin_requests.view_central`, `admin_requests.decide.*`) created in migration `…_000003` and attached to `super_admin` in the same migration; new role `hq_studies_exams_office_director` added without renaming existing roles. Every new endpoint has a cross-branch test (matrix in quickstart). |
| IV | Protected Audit Trail | PASS | Every decision, core-data change, requirement/setting change, exceptional-request submission/decision and registration enrolment writes `AuditLedger::record()` inside the same transaction (actor, old/new, reason, `request_no`, approver); decisions are immutable (Model + builder + trigger). |
| V | System Computes, Humans Enter Raw Marks | PASS | `computer_exempt` is derived (health + report), not editable; no results are typed. |
| VI | Staged Approval Workflows | PASS | Nothing with central effect applies before approval: exceptional registration stays `PENDING_HQ` without number; core-data changes apply only on approval; study-type change by branch users is blocked from direct apply; each outcome carries a serial-numbered decision. Types for 004/005 registered but disabled. |
| VII | Test & Release Discipline | PASS | ~45 new feature tests (quickstart matrix), concurrency test for decisions, changelog v2.7.0 + SOP entries (registration wizard, exceptional registration, core-data change, deadline alerts, decision printing); `ReleaseVersionAndSopTest` stays green. Load/concurrency evidence documented. |
| VIII | Simplicity & Portability | PASS | String statuses, JSON text columns (portable), no SQLite-only SQL except 001's guarded trigger helper reused for decisions; reuses `AdministrativeRequestService`, `administrative_decisions`, `BranchNotice`, `OperationalWindow`, `StudentDocumentService`, vault; front-end additions isolated (justified above). |

## Project Structure

### Documentation (this feature)

```text
specs/002-registration-fixes/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── http-endpoints.md      # all new/changed endpoints
│   └── admin-request-types.md # type registry, payload schemas, handler effects, permissions
└── tasks.md                   # Phase 2 (/speckit-tasks) - NOT created here
```

### Source Code (repository root) — concrete files

```text
app/
├── Console/Commands/
│   ├── SendDeadlineAlerts.php                    # NEW  windows:send-deadline-alerts
│   └── ArchiveRejectedRegistrations.php          # NEW  students:archive-rejected-registrations
├── Http/Controllers/Api/
│   ├── StudentController.php                     # MOD  store() -> RegistrationSubmissionService; update() -> CoreDataGuard; approveByHq/rejectByHq -> RegistrationEnrollmentService + decision; remove rejectAndPurgeNonLibyan; destroy via 001 guard; getCard unaffected
│   ├── StudentFileController.php                 # MOD  changeStudyType/changeAcademicPlacement/changeStatus: branch users -> request path; HQ -> direct decision
│   ├── StudentWorkflowController.php             # MOD  hook DecisionIssuer at status/system/transfer final outcomes
│   ├── AdministrativeRequestController.php       # MOD  types, filters, show, store (new types + files), decide via registry
│   ├── AdministrativeDecisionController.php      # NEW  lookup by number, print payload
│   ├── RegistrationDraftController.php           # NEW  drafts + files
│   ├── RegistrationRequirementController.php     # NEW  show/resolve/save requirement settings
│   ├── CoreDataChangeController.php              # NEW  POST /students/{id}/core-change-requests
│   ├── ExceptionalRegistrationController.php     # NEW  POST /students/exceptional-registration, resubmit
│   └── DeadlineBannerController.php              # NEW  banners + alert settings
├── Models/
│   ├── RegistrationDraft.php, RegistrationDraftFile.php, AdministrativeRequestFile.php, DeadlineAlert.php   # NEW
│   ├── AdministrativeRequest.php                 # MOD  new type constants, casts (reasons, payload), relations (student, files)
│   ├── AdministrativeDecision.php                # MOD  AppendOnly trait, new columns
│   └── Student.php                               # MOD  fillable computer_exempt/studied_abroad; scopeEnrolled(); casts
├── Services/
│   ├── AdministrativeRequestService.php          # MOD  generic submit, handler-based decide, SerialNumberAllocator numbering, issueDirectDecision(), strictest-permission canDecide
│   ├── AcademicNumberGeneratorService.php        # MOD  retry via SerialNumberAllocator on unique violation
│   ├── StudentDocumentService.php                # MOD  requiredTypesFor() delegates to resolver; new DOCUMENT_TYPES keys
│   ├── Registration/
│   │   ├── RegistrationRequirementResolver.php   # NEW
│   │   ├── RegistrationRequirementsRepository.php# NEW  load/validate/save + audit
│   │   ├── RegistrationRoutingService.php        # NEW  reasons[]
│   │   ├── RegistrationSubmissionService.php     # NEW  validate -> enroll | exceptional
│   │   ├── RegistrationDraftService.php          # NEW
│   │   ├── RegistrationEnrollmentService.php          # NEW  extracted from approveByHq
│   │   ├── CoreDataGuard.php                     # NEW
│   │   └── ComputerExemptionService.php          # NEW
│   ├── AdminRequests/
│   │   ├── RequestTypeRegistry.php               # NEW  reads config/admin_requests.php
│   │   ├── DecisionIssuer.php                    # NEW  decision-only rows for workflow-managed sources
│   │   └── Handlers/{ExceptionalRegistrationHandler,CoreDataChangeHandler,DecisionOnlyHandler,NullHandler}.php  # NEW
│   ├── Alerts/DeadlineAlertService.php           # NEW
│   └── StudentTransferWorkflow.php               # MOD  call DecisionIssuer at approveHQFinal / any REJECTED
├── Http/Middleware/…                             # (no change; check.window:REGISTRATION removed from POST /students route)
config/admin_requests.php                         # NEW  type registry
database/migrations/
├── 2026_11_12_000001_create_registration_drafts_tables.php
├── 2026_11_12_000002_extend_administrative_requests_and_decisions.php   # + request files, triggers on decisions
├── 2026_11_12_000003_add_registration_permissions_and_roles.php
├── 2026_11_12_000004_add_computer_exemption_and_study_origin_to_students.php
├── 2026_11_12_000005_create_deadline_alerts_table.php
├── 2026_11_12_000006_seed_registration_settings.php
└── 2026_11_12_000007_backfill_pending_registration_requests.php
database/seeders/SystemChangelogSeeder.php        # MOD  v2.7.0
public/js/registration-wizard.js                  # NEW  mixin: stepper gating, requirements, drafts, submit, exceptional
public/js/central-requests.js                     # NEW  mixin: central queue filters/detail/decision/print
resources/views/dashboard/
├── modals/scripts.blade.php                      # MOD  3 default fixes, 1 mixin line (x2 for the two modules), submitCreateStudent -> regSubmit wrapper, remove missingRequiredDocs/docSlots use for create modal (server-driven)
├── sections/students.blade.php                   # MOD  replace stepper+footer with includes, delete admission_request_id block (L725-732)
├── sections/admin_settings.blade.php             # MOD  include requirement/alerts/core-fields editor
├── sections/student_workflow.blade.php           # MOD  central queue filters + detail (uses central-requests.js)
├── sections/procedures.blade.php                 # MOD  SOP-REG-01..05
├── partials/registration_stepper.blade.php       # NEW
├── partials/registration_footer.blade.php        # NEW
├── partials/registration_review.blade.php        # NEW  step-5 summary, blockers, exceptional panel
├── partials/registration_drafts.blade.php        # NEW
├── partials/deadline_banner.blade.php            # NEW  included at top of dashboard section
└── partials/admin_requirements_editor.blade.php  # NEW
routes/api.php                                    # MOD
routes/console.php                                # MOD  schedule alerts (hourly), archive job (daily 04:00)
tests/Feature/Registration/                       # NEW  see quickstart matrix
```

**Structure Decision**: keep the Laravel layout; group the new domain code under `Services/Registration`, `Services/AdminRequests`, `Services/Alerts`; define request types in `config/admin_requests.php` so 004/005 (and later types) are added by config + handler class without touching controllers or the list UI (FR-037).

## Complexity Tracking

| Addition | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| Two new draft tables | FR-008: drafts must hold files and survive logout; spec forbids browser-only drafts (D7) | Storing drafts as `students` rows would need nullable-everything and pollutes registry/stats (FR-022); localStorage violates D7 intent and loses files |
| `AdministrativeRequest` gets `payload`, `reasons`, `student_id`, `source_*` | Exceptional registration, multi-reason requests and decision-only rows for existing workflows | A new table per request type fragments the central queue (FR-035/037) |
| Per-type decision permissions (`admin_requests.decide.*`) | FR-036: matrix-driven, keep AGE_EXCEPTION director-only | One generic permission cannot express "age exception stays director-only" without code |
| Backfill migration linking `PENDING_HQ` students to requests | Avoid two parallel approval paths after release | Leaving legacy pending files on the old `approve-hq` path keeps decisions un-numbered |
| New JS module files | Isolate risk in a 9.7k-line component (see strategy table) | Inline edits increase blast radius of a syntax error |

## Risks & Rollback

| Risk | Impact | Mitigation | Rollback |
|---|---|---|---|
| Branch registrar loses ability to finish registrations if `students.approve_branch` were not auto-granted | Registration stops | Migration grants it to every role holding `students.create` at migration time; test asserts the grant; matrix remains editable | Re-grant via matrix; feature flag `registration.enforce_branch_approval_permission` (default off for first release, on later) |
| Requirement defaults diverge from today (phone fields optional per FR-013; non-Libyan `BASIC_EDUCATION_CERT` kept required as in v2.5.8 though FR-014 lists only birth cert/passport/residence) | Data quality / client expectation | Seeded values visible and editable in Admin Settings; listed under "Decisions to confirm" in research.md | Edit the setting (no deploy) |
| Removal of `check.window:REGISTRATION` from the route changes failure mode from 403 to routed exceptional request | Late registrations now accepted as requests | a closed, unconfigured or disabled REGISTRATION window for a level-1 student now routes to `LATE_REGISTRATION` instead of answering 403 (tests cover all three states; a ledger row records each routing) | Re-add middleware (single line) |
| Legacy unconsumed approved requests (typed `admission_request_id`) | Branch cannot use them after field removal | Server still honours them while `registration.legacy_request_number_enabled=1`; rehearsal counts them on the prod copy | Keep flag on |
| Concurrent registrations/decisions on one SQLite writer | Duplicate numbers / lock waits | Unique indexes + `SerialNumberAllocator` retry; short transactions (files stored before the transaction, DB writes inside) | n/a |
| Playwright-only E2E coverage for UI | Silent UI regressions | Contract tests (`AlpineStateContractTest`, `FrontendApiContractTest`) + scripted Playwright checklist in quickstart | Revert the three `@include`s to restore old tabs |
| Backfill creates requests for old pending students with unknown requester | Odd history rows | `requested_by` NULL, justification text fixed, `payload.backfilled=true` | Delete only rows with `payload.backfilled` (non-academic) |

**Migration rehearsal on a restored production backup** (001 command, mandatory before release): restore the latest pre-deploy snapshot into `storage/app/rehearsal/prod_copy.sqlite`; run `iiis:rehearse-migration --from-file=... --with-seeders`; accept only if (a) 7 migrations apply, (b) `students`, `administrative_requests`, `administrative_decisions`, `student_documents` counts do not decrease and `administrative_requests` grows by exactly the number of `PENDING_HQ` students without a request, (c) permission rows added = expected, `role_permissions` for existing roles only grow, (d) `audit:verify-chain` intact, (e) a query lists approved-unconsumed requests lacking `student_id` (legacy) so the flag decision is data-based.
