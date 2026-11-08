---
description: "Task list for 006-official-documents (changelog 2.11.0)"
---

# Tasks: الوثائق الرسمية (Official Documents)

**Input**: `specs/006-official-documents/` (spec, plan, research, data-model, contracts/*, quickstart) + `docs/studies-exams/INTEGRATION.md` (AUTHORITATIVE where names differ).
**Prerequisites**: 001 live (AuditLedger, SerialNumberAllocator, LocalQrService, DeletionGuard, AppendOnlyGuard), 002 live (director role), 003 live (`hq_documents_unit_head`, `student_enrollments`, rule sets, `official_document_signatories` data), 004 live (`FeatureSwitch`, module key registry), 005 live (`ResultGate`, `ResultsReadModel`, `CentralResultsApproved`, `ResultsChanged`).
**Tests**: REQUIRED (Constitution VII). Test tasks come before the implementation they cover; write them first and see them fail.
**Name rules (INTEGRATION.md wins)**: `DocumentSerialAssigner` (over 001 `SerialNumberAllocator::issueInt`), `LocalQrService` (not `QrCodeService`), `PdfRenderer` (owned HERE), `ResultGate` + `ResultsReadModel` (not `ResultsReader`), `StudentEnrollment` (`annual_status`), `AuditLedger::record/recordMany` (command `audit:verify-chain`), response envelope `{success,status,message,data?,errors?,code?}`, closed module = HTTP 423 `MODULE_CLOSED`. No feature step may depend on a queue worker (batch must have `documents:process-batch`).

## Format: `- [ ] T### [P?] [US?] Description with exact path`
`[P]` = different files, no dependency on an unfinished task. Paths are relative to the repo root (`academic_system/`). Migrations live in `database/migrations/2026_12_20_0000NN_*.php` and are guarded with `hasTable/hasColumn`, additive, `down()` refuses when data exists, FKs `restrictOnDelete`.

---

## Phase 1: Setup and decision spike

- [ ] T001 SPIKE (decision gate, ~1 day) on the PRODUCTION FrankenPHP v1.13.3 `-gnu` PHP 8.5.12 build: run `/usr/local/bin/frankenphp php-cli -m` and confirm `mbstring`, `gd`, `zlib`, `intl` (intl needed for Hijri, R10); `composer require mpdf/mpdf` in a scratch dir (not the repo); render the 12-row pass form (Cairo/Amiri, `useOTL=0xFF`, `autoArabic`, RTL) + a `LocalQrService` SVG; record: Arabic shaping correct, Latin digits, ONE A4 page for 12 rows (and 11 for blind), time < 1.5 s, peak memory < 128 MB. Script at `tests/scripts/mpdf_spike.php` (dev only, not shipped). Output feeds T002.
- [ ] T002 Record the spike result and decision in `specs/006-official-documents/research.md` (new section "R14 Spike result"): `documents.renderer = mpdf` if all criteria pass, else `html` (HtmlSnapshotRenderer: stored rendered HTML + SHA-256, browser print). Also record whether `ext-intl` exists (else pure-PHP Hijri fallback with configurable day offset). Gate: no later task except T003-T006 may start before this decision. Mark release gate G6 (INTEGRATION section 7) with the result.
- [x] T003 Add `mpdf/mpdf` to `composer.json`/`composer.lock` (006 is its ONLY owner; do NOT add `bacon/bacon-qr-code`, 001 owns it). Confirm `deploy.ps1` runs `composer install` on `composer.lock` change (ops prerequisite O-2) and that the lock file is committed. (quickstart.md's `composer require mpdf/mpdf bacon/bacon-qr-code` is superseded: only mpdf.)
- [ ] T004 [P] Add Arabic TTF fonts (Cairo Regular/Bold, OFL licence file) under `resources/fonts/` and make `deploy.ps1`/release checklist ship the folder; create `storage/app/mpdf-tmp` handling (created lazily, writable) in `config/documents.php`.
- [x] T005 [P] Create `config/documents.php` (keys: `renderer` env `DOCUMENTS_RENDERER` default `mpdf`, `use_new_issuance` default false, `fonts_path`, `mpdf_temp_dir`, `verify_throttle`, `verify_global_per_minute` 600, `batch_max` 200, `hijri_day_offset` 0) and the private disk `issued_documents` (root `storage/app/private/issued_documents`, not public) in `config/filesystems.php`. Document that the folder is covered by the 001 backup of `storage/app/private`.
- [x] T006 [P] Ensure `DOCUMENT_SIGNATURE_KEY` is required at boot for the documents module: add a check in `app/Providers/AppServiceProvider.php` (log critical + `PdfRenderer::available()` unaffected) and mention rotation ban in `.env.example` comment.

---

## Phase 2: Foundational (blocks every user story)

### Tests first

- [x] T007 [P] Write `tests/Feature/Documents/MigrationsTest.php`: all 006 migrations run twice without error (idempotent), tolerate a missing OPTIONAL role `hq_documents_unit_head` (skip with log) but FAIL when `hq_studies_exams_office_director` is missing (gate G3), `down()` refuses with data, all new FKs are `restrict`, `super_admin` holds all 8 `documents.*` permissions.
- [x] T008 [P] Write `tests/Feature/Documents/ModuleClosedTest.php`: with no DB setting every `/api/v1/documents/*` route returns 423 `MODULE_CLOSED`; opening the key `official_documents` via `FeatureSwitch` makes them reachable; public `/verify/{uuid}` stays reachable regardless (legacy documents must keep verifying).
- [x] T009 [P] Write `tests/Feature/Documents/SerialNumberTest.php`: sequential per `(document_type_id, serial_year)`; independent counters per type and year (Q-006a); simulated unique collision (pre-inserted row) triggers retry and succeeds; a `VOID` row's number is never reused; assert no `lockForUpdate` and calls go through 001 `SerialNumberAllocator::issueInt`.
- [x] T010 [P] Write `tests/Feature/Documents/SignatoriesFromServerTest.php`: payload carries signatories resolved server-side via `AdminSettingsService::getSignatoriesFor`; priority user -> `custom_name_override` -> placement; a non-admin issuer can issue without any access to `adminSettings` (memory: official forms read server signatories); a missing required slot blocks with `SIGNATORY_MISSING` naming the slot (FR-005).
- [x] T011 [P] Write `tests/Feature/Documents/ArchiveModelsTest.php`: `IssuedDocumentSnapshot` and `IssuedDocumentEvent` reject update and delete (exception) and are not reachable by `DeletionGuard`-bypassing paths; `IssuedDocument::updating` allow-list (only `status`, `revoked_*`, `approved_central_*`, `source_changed_at`, `print_count`); DeletionGuard registry contains `issued_documents`.

### Implementation

- [x] T012 Create migration `database/migrations/2026_12_20_000001_create_document_types_and_templates_tables.php`: `document_types` and `document_templates` exactly per data-model.md (unique `(document_type_id, academic_year_id, version)`).
- [x] T013 Create migration `database/migrations/2026_12_20_000002_create_issued_documents_tables.php`: `issued_documents` (unique `document_uuid`, unique `serial_label`, unique `(document_type_id, serial_year, serial_no)`, indexes per data-model), `issued_document_snapshots` (unique `issued_document_id`), `issued_document_events` (index `(issued_document_id, created_at)`); `enrollment_id` references `student_enrollments`; do NOT touch `document_verifications`.
- [x] T014 Create migration `database/migrations/2026_12_20_000003_add_signatory_override_and_document_slots.php`: add `official_document_signatories.custom_name_override` string(150) nullable (guarded) and `firstOrCreate` the new `document_code` slots from research R6 (`transfer_general_transcript`, `transfer_pass_form`, `student_id_letter`, `seat_numbers_list`, `mark_sheet`, `diploma_general_transcript`, `diploma_pass_statement`, `diploma_pass_form`, `grade3_pass_statement`, `grade3_transcript`; `conduct_cert` already exists).
- [x] T015 Create migration `database/migrations/2026_12_20_000004_add_documents_permissions.php` creating the 8 codes and attaching per INTEGRATION section 3.2: `documents.issue_branch`, `documents.reprint` -> `branch_manager`, `branch_exams_officer` (BRANCH documents of their own branch only) AND `hq_documents_unit_head` (CENTRAL documents; client N-3); `documents.issue_central`, `documents.reissue` -> `hq_documents_unit_head`; `documents.approve_central`, `documents.revoke`, `documents.templates.manage` -> `hq_studies_exams_office_director`; `documents.archive.view` -> director + `hq_documents_unit_head`; ALL to `super_admin`. Roles fetched with `Role::where('name', ...)`; missing director = fail, missing documents head = skip + log. (N-3 resolved: `hq_documents_unit_head` holds `documents.reprint` for central documents; branch roles cannot reprint central documents; the head cannot reprint branch documents unless the permission matrix is changed.)
- [x] T016 Create migration `database/migrations/2026_12_20_000005_seed_document_types_templates_settings.php`: idempotently seed the 11 `document_types` (codes/prefixes/scope/flags from data-model), one PUBLISHED default template per type (`academic_year_id` NULL, config valid against `contracts/template-config.schema.json`), and settings keys `documents.renderer` (value from T002) and `documents.use_new_issuance=false`.
- [x] T017 [P] Create models `app/Models/DocumentType.php`, `app/Models/DocumentTemplate.php` (status vocabulary `DRAFT|PUBLISHED|RETIRED` validated in PHP, one PUBLISHED per `(type, year)` enforced in PHP).
- [x] T018 [P] Create `app/Models/IssuedDocument.php` (`BelongsToBranch`, allow-list `updating` guard, status constants + state machine from data-model, no `SoftDeletes`), `app/Models/IssuedDocumentSnapshot.php` and `app/Models/IssuedDocumentEvent.php` (trait `App\Models\Concerns\AppendOnly` from 001; install DB-level protection only through 001 `AppendOnlyGuard`, never custom trigger DDL here).
- [x] T019 Append registry rows for `issued_documents`, `issued_document_snapshots`, `issued_document_events` to `config/deletion_guard.php` (table, fk, label) and add audit event types `DOCUMENT_ISSUED`, `DOCUMENT_PRINTED`, `DOCUMENT_REISSUED`, `DOCUMENT_REVOKED`, `DOCUMENT_CENTRAL_APPROVED`, `DOCUMENT_TEMPLATE_CHANGED`, `DOCUMENT_INTEGRITY_FAILED` to `config/audit.php`.
- [x] T020 Create `app/Services/Pdf/PdfRenderer.php` (OWNED here, consumed by 008): `fromHtml(string $html, array $options = []): string` and `available(): bool` (false when mpdf class/ext missing or `documents.renderer=html`); mpdf config per R1; `tempDir` from config; memory/time guard. Add `tests/Feature/Documents/PdfRendererTest.php` (bytes start with `%PDF`, `available()` false when forced to html, Arabic sample renders).
- [x] T021 Create `app/Services/Documents/Renderers/DocumentRenderer.php` (interface, `RenderedDocument` DTO), `MpdfRenderer.php` (wraps `PdfRenderer`) and `HtmlSnapshotRenderer.php` (stores rendered HTML, ext `html`, SHA-256) plus a resolver reading `documents.renderer`. Test both produce identical payload-derived HTML (`tests/Feature/Documents/RendererSelectionTest.php`).
- [x] T022 Create `app/Services/Documents/DocumentSerialAssigner.php` (`allocate(DocumentType, int $serialYear, array $rowAttributes): IssuedDocument` calling 001 `SerialNumberAllocator::issueInt(scoped query on type+year, 'serial_no', insert)`; builds `serial_label` `{PREFIX}-{YEAR}-{NNNNN}`; `serial_year` = Gregorian start year of the academic year from 003). Makes T009 pass.
- [x] T023 Extend `AdminSettingsService::getSignatoriesFor` (existing file under `app/Services/`; locate with grep) to honour `custom_name_override` with the order user -> override -> placement, returning `slot_key,title,name,show_name,show_title`. Makes T010 pass.
- [x] T024 Create `app/Services/Documents/DocumentPayloadBuilder.php` (header/student/enrollment/doc/signatories/footer keys exactly as `contracts/services.md`; Latin digits; passport fallback when no national id (no empty field); gender grammar forms (FR edge); Hijri via `IntlDateFormatter @calendar=islamic-umalqura` or pure-PHP fallback with `documents.hijri_day_offset`; Hijri/Gregorian year labels from 003 tables (FR-014)). Results part is delegated per document family (US1/US4/US5).
- [x] T025 Create `app/Services/Documents/ArchiveStore.php`: write PDF/HTML to disk `issued_documents` at `{year}/{type}/{serial_label}.{ext}`, compute SHA-256, `verify(IssuedDocument): bool`, streaming read; never overwrites an existing path.
- [x] T026 Create `app/Services/Documents/IssuanceGate.php`: `check(DocumentType, Student, ?StudentEnrollment, ?string $round, User $actor): GateResult` throwing `IssuanceBlocked(code, message_ar)` with codes `RESULTS_NOT_APPROVED, SIGNATORY_MISSING, NO_TEMPLATE, WRONG_BRANCH, NOT_ENROLLED, SCOPE_FORBIDDEN`; results-family types call 005 `ResultGate::assert('OFFICIAL_DOCUMENTS', $branchId, $yearId, $round)` and `ResultsReadModel::centralApproved(...)` (NEVER re-implement "is it approved"); template fallback year -> type default -> block (FR edge).
- [x] T027 Create `app/Services/Documents/DocumentIssuanceService.php` implementing the fixed order of `contracts/services.md` (gate -> allocate (tx 1, `ISSUING`) -> payload -> render + `LocalQrService` outside tx -> write file -> tx 2: snapshot + sha256 + HMAC `uuid|type|serial_label|file_sha256|snapshot_sha256` + status + event + `AuditLedger::record` -> on any failure in render/write/tx2 set `VOID` with reason and delete only the unreferenced partial file). Audit failure rolls back tx 2 (FR-027).
- [x] T028 Register routes in `routes/api.php` under `/api/v1/documents` with middleware `module.closed:official_documents` + per-route permission middleware, and `app/Http/Controllers/Api/OfficialDocumentController.php` skeleton (`types`, `preflight`, `issue`, `show`, `index`, `file`, `reissue`, `revoke`, `approveCentral`, `stale`, `batch`, `batchStatus`); no PUT/PATCH/DELETE routes anywhere. Makes T008 pass.
- [x] T029 [P] Register the `verify-global` limiter (`RateLimiter::for('verify-global', 600/min)`) in `app/Providers/AppServiceProvider.php` and the `official_documents` module key check: if `config/feature_modules.php` (004) lacks it, append the key (default closed).

**Checkpoint**: T007-T011 green; a `DocumentIssuanceService` call with a stub template can allocate, archive and audit.

---

## Phase 3: User Story 1 - Issue pass form with header, serial and QR (P1) - MVP

**Goal**: Authorised issuer produces an A4 pass form for a centrally approved student: header, 12 subjects, computed totals/percentage/band, serial, QR, archive row.
**Independent test**: approve a student's result (005), issue `TRANSFER_PASS_FORM`/`DIPLOMA_PASS_FORM`, verify layout, values, serial, QR, archive record; unapproved result is rejected without consuming a serial.

### Tests first

- [x] T030 [P] [US1] Write `tests/Feature/Documents/IssuanceGateTest.php`: before central approval -> 422 `gate=RESULTS_NOT_APPROVED` with Arabic reason and NO serial consumed (SC-003); missing signatory; other-branch student -> `WRONG_BRANCH`; no template -> `NO_TEMPLATE`; not enrolled; ResultGate is the only approval check (mock `ResultGate` and assert it is called).
- [x] T031 [P] [US1] Write `tests/Feature/Documents/PassFormVariantsTest.php` with fixtures via `ResultsReadModel` fake: regular (12 rows, coursework column), INTISAB (coursework column hidden, exam = total, title contains "انتساب"), blind approved (11 rows, no computer, total over visible subjects), second round (round2 filled, round1 blank for re-sat subject), percentage with 2 decimals using rounding from the rule set (FR-009), general result exactly as `ResultView` (FR-013).
- [x] T032 [P] [US1] Write `tests/Feature/Documents/NoDerivedValuesInBladeTest.php` (static scan of `resources/views/documents/**` for arithmetic/`@php` computations; SC-007) and `tests/Feature/Documents/PassFormLayoutTest.php` (12-row render produces exactly 1 page with mpdf when available, skipped otherwise; HTML snapshot contains all rows).
- [x] T033 [P] [US1] Write `tests/Feature/Documents/BranchIsolationTest.php` skeleton covering `types, preflight, issue, show, file` now (more endpoints are appended by later stories): other-branch user -> 404 for ids / 403 for permission; central issuer may issue central types only.

### Implementation

- [x] T034 [US1] Create result-family payload part in `app/Services/Documents/DocumentPayloadBuilder.php` (or `app/Services/Documents/Payloads/PassFormPayload.php`): consumes `ResultsReadModel::forDocument($enrollmentId, $round): ResultView` only; maps `rows[]{no,subject,max,min,coursework?,round1?,round2?,total}` and `totals{...}`; NO calculation here.
- [x] T035 [P] [US1] Create layout partials `resources/views/documents/_layout.blade.php`, `_header.blade.php`, `_signatures.blade.php` (tables only, no flex/grid; RTL; QR slot; space for live signature/stamp) and the pass-form views `resources/views/documents/transfer_pass_form.blade.php`, `diploma_pass_form.blade.php` driven by `template_config.visible_columns`.
- [x] T036 [US1] Implement `preflight` and `issue` in `app/Http/Controllers/Api/OfficialDocumentController.php` (validation, scope check `documents.issue_branch` vs `issue_central`, 201 payload `{id, serial_label, status, download_url}`, 422 with `gate` key, 409 on retry exhaustion) delegating to `DocumentIssuanceService`.
- [x] T037 [US1] Create dashboard section `resources/views/dashboard/sections/official_documents.blade.php` plus an independent script partial (`resources/views/dashboard/sections/official_documents_script.blade.php`) with student search -> type select -> preflight reasons -> issue -> download; Arabic RTL; section hidden unless user has a `documents.*` permission and module open. Register sidebar entry following the existing pattern (do not grow `scripts.blade.php`).
- [x] T038 [US1] Make T030-T033 pass; add `GET /documents/types` filtering by the user's scope permission.

**Checkpoint**: MVP - an approved student's pass form is issued, archived and audited.

---

## Phase 4: User Story 2 - Public verification via QR (P1)

**Goal**: Anyone scanning the QR sees a whitelisted, non-sensitive verdict; status changes are immediate; abuse is throttled.
**Independent test**: scan an issued document -> VALID with whitelist only; revoke -> REVOKED instantly; unknown id -> uniform not-found.

### Tests first

- [x] T039 [P] [US2] Write `tests/Feature/Documents/PublicVerificationContractTest.php`: JSON exactly the whitelist of `contracts/http-api.md` (type, serial, student_name, result, academic_year, issuer, issued_on, revoked_on, reissued, status, is_valid); asserts ABSENT: national id, address, phone, detailed marks, `hash`, `full_hash`, `student_id`, revoke reason; statuses VALID/PENDING_CENTRAL (`is_valid=false`)/REVOKED/REISSUED/TAMPERED; unknown uuid and bad HMAC -> identical 404 body (no data leak); headers `Cache-Control: no-store`, `X-Robots-Tag: noindex`; response < 3 s (SC-005).
- [x] T040 [P] [US2] Write `tests/Feature/Documents/VerificationThrottleTest.php` (per-IP `throttle:15,1` and `verify-global` 429) and `tests/Feature/Documents/LegacyVerificationCompatTest.php` (old `document_verifications` rows still verify with the old masked output; new lookup order: `issued_documents` first, then legacy).
- [x] T041 [P] [US2] Write `tests/Feature/Documents/QrLocalOnlyTest.php`: QR comes from `LocalQrService` (assert no HTTP client call, `Http::fake()` with `assertNothingSent`), encoded URL is `route('document.verify', uuid)` and carries no student data (FR-016, spec scenario 4).

### Implementation

- [x] T042 [US2] Create `app/Services/Documents/VerificationService.php`: lookup, HMAC (`DOCUMENT_SIGNATURE_KEY`) + stored `file_sha256` comparison -> `TAMPERED`, whitelist mapper (single place), uniform not-found.
- [x] T043 [US2] Extend `app/Http/Controllers/PublicVerificationController.php` (existing) and routes `GET /verify/{uuid}` (HTML) and `GET /api/v1/verify/{uuid}` (JSON) with `throttle:15,1` + `throttle:verify-global`, no-store/noindex headers; use `withoutGlobalScopes()` deliberately; remove `full_hash`/`student_code` from the NEW response only; log repeated failures to the normal log (not the protected audit).
- [x] T044 [P] [US2] Create the Blade view `resources/views/documents/verify.blade.php` (RTL, status badge, whitelist fields only; "بانتظار الاعتماد المركزي" state) and make T039-T041 pass.

---

## Phase 5: User Story 3 - Immutable archive, reprint, reissue, revoke (P1)

**Goal**: Each issued document is frozen; reprint returns the same bytes; reissue and revoke are audited and visible on the verification page.
**Independent test**: issue, change signatory and template, reprint -> identical SHA-256; reissue -> new serial, old REISSUED; revoke without reason refused.

### Tests first

- [x] T045 [P] [US3] Write `tests/Feature/Documents/ArchiveImmutabilityTest.php`: reprint scope (N-3): branch manager/exams officer reprint only own-branch BRANCH documents (foreign branch 404, central document 403), `hq_documents_unit_head` reprints CENTRAL documents (branch document 403); reprint streams the stored bytes (equal SHA-256) after signatory/template/rule change (SC-004); tampered file -> reprint refused, `INTEGRITY_FAILED` event + audit, status shown TAMPERED publicly; `print_count` increments and `PRINTED` event + audit written; no route allows PUT/PATCH/DELETE (route list assertion); even `super_admin` cannot edit or delete a snapshot.
- [x] T046 [P] [US3] Write `tests/Feature/Documents/LifecycleTest.php`: reissue requires `documents.reissue` + reason, creates new doc with `supersedes_id` in one transaction and old -> `REISSUED`; revoke needs reason >= 10 chars; forbidden transitions (REVOKED -> VALID, REISSUED -> REVOKED, VOID -> any) rejected; each action writes an `AuditLedger` entry with the seven fields (actor, second-precision time, entity, old, new, reason, request/approver) and an audit failure makes the action fail with no state change (FR-027, SC-008).
- [x] T047 [P] [US3] Write `tests/Feature/Documents/ConcurrentIssuanceTest.php` (in-process 200 issues, unique serials, SC-002) and script `tests/scripts/concurrent_issue.php` launching 8 processes x 25 documents on SQLite WAL (zero duplicates, zero "database locked").
- [x] T048 [P] [US3] Write `tests/Feature/Documents/StaleDocumentsTest.php`: a `ResultsChanged` event (INTEGRATION 4.8 payload `academicYearId, branchId, ?studyLevelId, round, enrollmentIds[], cause`) sets `source_changed_at` on VALID documents of those enrollments + `SOURCE_CHANGED` event, never alters the snapshot; `GET /documents/stale` lists them.

### Implementation

- [x] T049 [US3] Implement `reprint`, `reissue`, `revoke` in `DocumentIssuanceService` and the controller endpoints (`GET /documents/{id}/file` with sha256 check and `Content-Disposition: inline`, `POST /documents/{id}/reissue`, `POST /documents/{id}/revoke`); append them to `BranchIsolationTest`.
- [x] T050 [US3] Create listener `app/Listeners/MarkIssuedDocumentsStale.php` for `ResultsChanged` (idempotent, sync, `withoutGlobalScopes`), register in `app/Providers/EventServiceProvider.php` (or `AppServiceProvider`), and implement `GET /documents` (search by type, year, branch, status, serial, student; paginated), `GET /documents/{id}` (with events), `GET /documents/stale` (permission `documents.archive.view`).
- [x] T051 [P] [US3] Add archive UI to `resources/views/dashboard/sections/official_documents.blade.php` (list, details, reprint, reissue/revoke dialogs with mandatory reason, stale-document banner prompting reissue per spec edge case).
- [x] T052 [US3] Create `app/Console/Commands/DocumentsVerifyArchive.php` (`documents:verify-archive {--year=}`: recompute SHA-256 for stored files, report corruption, emit `INTEGRITY_FAILED` events, exit code 1 on any mismatch; ALSO report documents stuck in `ISSUING` for more than 10 minutes (process died between tx 1 and tx 2) and mark them `VOID` with reason, keeping the serial visible) with `tests/Feature/Documents/VerifyArchiveCommandTest.php`; schedule weekly in `routes/console.php` (works from the scheduler, O-1).

---

## Phase 6: User Story 4 - Central documents: diploma and grade-3 (P2)

**Goal**: Documents unit head / director issue diploma and grade-3 documents with their own signatories and counters.
**Independent test**: issue `DIPLOMA_GENERAL_TRANSCRIPT` (minister + general director + exams director) and `DIPLOMA_PASS_STATEMENT`; branch user is refused.

- [x] T053 [P] [US4] Write `tests/Feature/Documents/CentralDocumentsTest.php`: five central types issue with the default signatories of FR-003, independent serial counters per type/year, branch user denied with permission reason, central type results gated by `ResultGate OFFICIAL_DOCUMENTS`, `DIPLOMA_PASS_STATEMENT` (text) and `DIPLOMA_PASS_FORM` (tabular) are separate types (Q-006a).
- [x] T054 [P] [US4] Create views `resources/views/documents/diploma_general_transcript.blade.php`, `diploma_pass_statement.blade.php` (textual: section, seat number, round, band, percentage, year, institute, city), `grade3_pass_statement.blade.php`, `grade3_transcript.blade.php` (tables only).
- [x] T055 [US4] Add payload mappers for these types in `app/Services/Documents/Payloads/` (central scope: issuer's institute line from template, not branch) and seed default signatory slots check; extend `IssuanceGate` scope rule (`SCOPE_FORBIDDEN` for branch users on CENTRAL types).
- [x] T056 [US4] Append central-type cases to `BranchIsolationTest` and verify `RolePermissionMatrixTest`/`BranchManagerPermissionsTest` counts updated for the 8 new permissions (update the expected counts in those existing tests).

---

## Phase 7: User Story 5 - Branch documents for transfer years (P2)

**Goal**: Branch issues transfer-year general transcript (dual approval), transfer pass form, conduct certificate and student ID letter.
**Independent test**: transfer general transcript stays `PENDING_CENTRAL` and not "valid" until the director approves.

- [x] T057 [P] [US5] Write `tests/Feature/Documents/DualApprovalTest.php`: `TRANSFER_GENERAL_TRANSCRIPT` -> `PENDING_CENTRAL`, public page shows `is_valid=false` and "pending"; `POST /documents/{id}/approve-central` only for `documents.approve_central` and only from `PENDING_CENTRAL` -> `VALID` (event + audit); dual approval applies to no other type (FR-028).
- [x] T058 [P] [US5] Write `tests/Feature/Documents/ActiveEnrollmentDocsTest.php`: `CONDUCT_CERTIFICATE` and `STUDENT_ID_LETTER` need an active `StudentEnrollment` (`annual_status='ENROLLED'`, not voided), not centrally approved results (R9); each gets serial + QR in the same registry.
- [x] T059 [P] [US5] Create views `resources/views/documents/transfer_general_transcript.blade.php`, `conduct_certificate.blade.php`, `student_id_letter.blade.php`.
- [x] T060 [US5] Implement `approveCentral` (service + `POST /documents/{id}/approve-central`) and the `PENDING_CENTRAL` branch in `DocumentIssuanceService::issue`; add UI "pending central approval" list for the director.
- [x] T061 [US5] Legacy route switch (R13): add flag `documents.use_new_issuance` handling in `StudentRegistryReportController` (`getEnrollmentCertificate`, `getGoodConductCertificate`) so that when true they delegate to the new service; default false; test in `tests/Feature/Documents/LegacyRoutesFlagTest.php` (old behaviour unchanged when false, old documents still verifiable).

---

## Phase 8: User Story 6 - Configurable templates and signatories (P2)

**Goal**: Authorised user manages per-type, per-year templates and signatory lists; printed names come from server settings.
**Independent test**: change the documents-unit-head name in settings -> new document prints the new name, old archive keeps the old.

- [x] T062 [P] [US6] Write `tests/Feature/Documents/TemplateConfigTest.php`: config validated against `template-config.schema.json` (unknown keys rejected, `{variables}` whitelist only), year template -> type default -> block, published template is frozen once used (edit = new version), publish retires previous (audited `DOCUMENT_TEMPLATE_CHANGED`), `unit_word` قسم/وحدة honoured (C-18), preview is watermarked and consumes no serial and creates no archive row.
- [x] T063 [P] [US6] Write `tests/Feature/Documents/TemplatePermissionTest.php`: every template endpoint requires `documents.templates.manage`; branch user denied; foreign-branch irrelevant (central reference) but verify 403 for BM/BEO.
- [x] T064 [US6] Create `app/Http/Controllers/Api/DocumentTemplateController.php` + routes (`GET/POST /documents/templates`, `POST /documents/templates/{id}/publish`, `POST /documents/templates/{id}/preview`), a `TemplateConfigValidator` in `app/Services/Documents/TemplateConfigValidator.php` using the JSON schema, and preview rendering with watermark option in `PdfRenderer`.
- [x] T065 [US6] Add template management + signatory slot preview UI to `resources/views/dashboard/sections/official_documents.blade.php` (version list, draft/publish, preview); signatory editing continues to use the existing admin signatories screen (add `custom_name_override` input there).

---

## Phase 9: User Story 7 - Operational sheets (P3)

**Goal**: Branch prints seat-numbers list and mark-entry sheet.
**Independent test**: seat list shows numbers exactly as stored; mark sheet shows subject, round, teacher and signature spaces.

- [x] T066 [P] [US7] Write `tests/Feature/Documents/OperationalSheetsTest.php`: seat list reads `student_enrollments.seat_number`/004 `seat_numbers` as stored (no regeneration), `MARK_SHEET` needs an existing sheet (any status) and carries no final result, signatories teacher + branch manager, other-branch refusal.
- [x] T067 [P] [US7] Create views `resources/views/documents/seat_numbers_list.blade.php`, `mark_sheet.blade.php` and payload mappers reading 004 data through its read services (no direct `marks` queries).
- [x] T068 [US7] Wire both types in `IssuanceGate` (R9: no results approval needed) and the UI type selector; append to `BranchIsolationTest`.

---

## Phase 10: Polish and cross-cutting

- [x] T069 [P] Create `GenerateIssuedDocumentJob` and batch endpoints `POST /documents/batch` (<= 200 ids, 202 `{batch_id}`) and `GET /documents/batch/{id}` in the controller; create batch tables only if not in T013 (add migration `2026_12_20_000006_create_document_batches_table.php` if needed); command `app/Console/Commands/DocumentsProcessBatch.php` (`documents:process-batch`) that processes pending batches synchronously and is scheduled every minute in `routes/console.php` so NO queue worker is required (INTEGRATION O-3); `tests/Feature/Documents/BatchIssuanceTest.php` (dispatchSync path and scheduler path both complete, failures listed, per-student gate errors do not abort the batch).
- [ ] T070 [P] Create dev-only command `app/Console/Commands/DocumentsBench.php` (`documents:bench --count=100 --type=DIPLOMA_PASS_FORM`, refuses when `APP_ENV=production`) and record results in `specs/006-official-documents/quickstart.md`: single document < 3 s (target; SC-001 < 30 s), 100 documents < 10 min (target < 3 min, SC-006), peak memory < 128 MB, no cumulative growth.
- [x] T071 [P] Add audit/seven-field assertions across all lifecycle actions in `tests/Feature/Documents/AuditFieldsTest.php` (issue, print, reissue, revoke, approve-central, template change) and a chain check `php artisan audit:verify-chain` passes after the suite (SC-008).
- [x] T072 [P] Add SOP entries to `resources/views/.../procedures.blade.php` (locate with grep): issuing, reprint vs reissue vs revoke, verification page content, "never rotate `DOCUMENT_SIGNATURE_KEY`" (K-12), archive folder backup, mPDF/HTML renderer switch, `documents:verify-archive`.
- [x] T073 Add changelog version **2.11.0** to `database/seeders/SystemChangelogSeeder.php` (Arabic summary of 006) and make `tests/Feature/ReleaseVersionAndSopTest.php` pass (sidebar shows latest published version; `deploy.ps1` seeds it).
- [ ] T074 Rehearse migrations 2026_12_20_000001-000005 with `iiis:rehearse-migration` on a restored production copy (each < 30 s, counts of `document_verifications` unchanged, existing signatory rows untouched); record result in `specs/006-official-documents/quickstart.md`.
- [ ] T075 Release-gate checklist run (INTEGRATION G6): mPDF spike result on PROD binary recorded, fonts shipped, signatory data confirmed with the client (C-18), PDF sample visual sign-off (C-19) or HTML fallback chosen, module `official_documents` left CLOSED, post-deploy `documents:verify-archive` once, pilot branch first.
- [ ] T076 Run the full `php artisan test --filter=Documents` plus `ReleaseVersionAndSopTest` and walk the manual scenario in `quickstart.md` section 2 (7 steps); fix drifts.

---

## Dependencies and execution order

```
Phase 1 (T001-T002 spike gate) -> T003-T006
Phase 2 (tests T007-T011 first) -> migrations T012-T016 -> models T017-T019 -> PdfRenderer/renderers T020-T021
        -> Assigner T022, signatories T023, payload T024, archive T025 -> Gate T026 -> IssuanceService T027 -> routes T028-T029
US1 (MVP) -> US2 and US3 can run in parallel after US1 (US3 reprint needs US1 issue; US2 needs issued rows)
US4, US5 depend on US1 (+US3 for approve flow shares lifecycle code); US6 independent of US4/US5 after Phase 2 (but US1 needs the default template from T016)
US7 after Phase 2
Polish after the stories being released
```
- Stories by priority: US1, US2, US3 (all P1) -> US4, US5, US6 (P2) -> US7 (P3).
- T061 (legacy switch) must not ship enabled; flag stays false until acceptance.

### Parallel examples
- Phase 2 tests T007-T011 together; models T017/T018 together.
- US1 tests T030-T033 together; T035 (views) with T034 (payload) then T036.
- After US1: team A on US2 (T039-T044), team B on US3 (T045-T052).
- US4 views (T054), US5 views (T059), US7 views (T067) are all [P].

## Implementation strategy

- **MVP = Phase 1 + Phase 2 + US1 + US2 + US3 minimum viable subset**: strictly the first shippable slice is US1 (issue pass form) with US2 (verification) because a printed QR must resolve; US3 reprint/revoke is required before opening the module for real use (all three are P1).
- Ship dark: module `official_documents` stays closed; open per acceptance (pilot branch first).
- If the T001/T002 spike fails, everything proceeds with `HtmlSnapshotRenderer`; `PdfRenderer::available()` returns false so 008 hides PDF export.
- Total tasks: 76 (Setup 6, Foundational 23, US1 9, US2 6, US3 8, US4 4, US5 5, US6 4, US7 3, Polish 8).
