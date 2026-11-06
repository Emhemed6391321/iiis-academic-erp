> **Aligned with INTEGRATION.md** (2026-11-06) - role `hq_studies_exams_office_director` is created ONLY here (003-008 attach permissions to it); reserved permissions `.grade_unlock`/`.results_approval` removed. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model: Registration Fixes

Rules for all migrations: additive; `Schema::hasTable` / `hasColumn` / `hasIndex` guards; idempotent seeds (`insertOrIgnore` / `firstOrCreate`); statuses are strings validated in PHP; JSON stored in `text` columns (cast to array in models); new FKs to academic records use `restrictOnDelete`. Existing tables are never rebuilt (SQLite), so columns added to existing tables are plain indexed integers, not FKs (documented per column).

Migration order (dates after 001's `2026_11_10_*`):

## 1. `2026_11_12_000001_create_registration_drafts_tables`

### `registration_drafts`
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint PK | no | |
| branch_id | unsignedBigInteger | no | index; `BelongsToBranch` (no FK, matches `branch_notices` precedent; branches are never deleted, 001 guard) |
| created_by | unsignedBigInteger | no | index (user) |
| status | string(20) | no | `DRAFT` / `CONVERTED` / `DISCARDED` |
| current_step | unsignedTinyInteger | no | default 1; highest step reached |
| title | string(150) | yes | display label (first+family name when available) |
| payload | text (json) | no | form values excluding files; no base64 |
| identity_key | string(100) | yes | index; normalised `NID:…` / `ADM:…` / `PSP:…` |
| student_id | unsignedBigInteger | yes | set when `CONVERTED` |
| last_saved_at | timestamp | yes | |
| created_at / updated_at | timestamps | | `updated_at` is the optimistic-lock token |
Indexes: `(branch_id, status)`, `(created_by, status)`.

### `registration_draft_files`
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint PK | no | |
| draft_id | foreignId -> registration_drafts | no | `restrictOnDelete` |
| slot | string(40) | no | `PHOTO`, `SIGNATURE`, `GUARDIAN_REQUEST`, or a `StudentDocument::DOCUMENT_TYPES` key |
| label | string(150) | yes | title for `OTHER` |
| original_name | string(255) | no | |
| vault_path | string(255) | no | `secure_vault/registration_drafts/branch_<id>/<uuid>.<ext>.enc` |
| mime_type | string(80) | no | detected, not claimed |
| file_size | unsignedBigInteger | no | |
| file_hash | string(64) | no | sha256 of clear bytes |
| uploaded_by | unsignedBigInteger | no | |
| timestamps | | | |
Index `(draft_id, slot)`. One file per non-`OTHER` slot enforced in service (replace = new row + old row status? -> old row removed from the draft by service; vault file retained until draft purge).

## 2. `2026_11_12_000002_extend_administrative_requests_and_decisions`

### `administrative_requests` (existing: id, request_type(40), status(20), branch_id, requested_by, subject_name, national_id, passport_number, administrative_number, study_year_id, justification, decided_by, decided_at, decision_notes, consumed_at, timestamps)
| New column | Type | Null | Index | Purpose |
|---|---|---|---|---|
| request_no | string(30) | yes | UNIQUE `uq_adminreq_no` | `REQ-YYYY-NNNNNN` (allocator); backfilled for existing rows (`REQ-<year of created_at>-<id padded>`) |
| student_id | unsignedBigInteger | yes | idx | student the request is about (no FK: existing table) |
| reasons | text (json array of type strings) | yes | - | all applicable reasons (FR-038); NULL = single type |
| payload | text (json) | yes | - | type-specific data (core-data `changes`, exceptional `justification` extras, `backfilled`) |
| source_type | string(40) | yes | UNIQUE `(source_type, source_id, request_type)` | `student_transfers` / `enrollment_status_requests` / `study_type_change_requests` for workflow-managed rows |
| source_id | unsignedBigInteger | yes | (same) | |
| workflow_managed | boolean default false | no | - | true = decision only, no decide endpoint |
| notified_at | timestamp | yes | - | branch notice sent |
Existing `justification` stays `text NOT NULL`; decision-only rows write a generated sentence. `request_type` values documented in contracts/admin-request-types.md. `status` values unchanged (`PENDING_HQ`, `APPROVED`, `REJECTED`). `study_year_id` keeps meaning "target level" for `GRADE_LEVEL_ENROLLMENT`.

### `administrative_request_files` (new)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | PK | no | |
| request_id | foreignId -> administrative_requests | no | `restrictOnDelete` |
| slot | string(40) | no | `GUARDIAN_REQUEST`, `PROOF`, `OTHER` |
| label | string(150) | yes | |
| original_name | string(255) | no | |
| vault_path | string(255) | no | |
| mime_type, file_size, file_hash | | no | as above |
| uploaded_by | unsignedBigInteger | yes | |
| timestamps | | | |
Index `(request_id)`.

### `administrative_decisions` (existing: id, decision_number UNIQUE, request_id UNIQUE FK restrict, outcome(10), issued_by, issued_at, notes, timestamps)
| New column | Type | Null | Index | Purpose |
|---|---|---|---|---|
| decision_type | string(40) | yes | idx | copy of the request type (search/filter) |
| student_id | unsignedBigInteger | yes | idx | |
| branch_id | unsignedBigInteger | yes | idx | |
| supersedes_decision_id | unsignedBigInteger | yes | idx | correction chain (FR-026) |
| reasons | text (json) | yes | - | snapshot of reasons |
Backfill existing decisions in PHP chunks (`decision_type`, `student_id`=null, `branch_id` from request) **before** triggers are created. Then sqlite triggers `trg_decision_no_update` / `trg_decision_no_delete` (no exceptions) through 001's `AppendOnlyGuard`. `AdministrativeDecision` uses the `AppendOnly` trait.

## 3. `2026_11_12_000003_add_registration_permissions_and_roles`

Permissions (module `requests` unless noted), inserted with `insertOrIgnore`, attached to `super_admin` in the same migration:

| code | display_name | default holders |
|---|---|---|
| `students.approve_branch` (module `students`) | اعتماد التسجيل وتوليد رقم القيد من الفرع | every role holding `students.create` at migration time + super_admin |
| `admin_requests.view_central` | عرض قائمة طلبات الاعتماد المركزي | GLOBAL roles holding `students.approve_hq` + super_admin + new role |
| `admin_requests.decide.age_exception` | البت في طلب السن الاستثنائي | super_admin only |
| `admin_requests.decide.grade_level`, `.late_registration`, `.non_libyan`, `.core_data_change`, `.enrollment_type_change`, `.enrollment_status_change`, `.transfer`, `.exceptional_year` | البت في … | GLOBAL roles holding `students.approve_hq`, new role, super_admin |
| ~~`admin_requests.decide.grade_unlock`, `.results_approval`~~ | removed by INTEGRATION.md (the types decide with `marks.unlock_decide` (004) / `results.approve_release` (005) through the registry) | - |

Role `hq_studies_exams_office_director` (display "مدير مكتب الدراسة والامتحانات", `GLOBAL_SCOPE`, description) via `firstOrCreate`; its `job_positions` row (`ROLE_HQ_STUDIES_EXAMS_OFFICE_DIRECTOR`, `role_id`) created like `2026_10_17_000001`. Existing role names untouched. Tests that count permissions (`RolePermissionMatrixTest`, `BranchManagerPermissionsTest`) are updated to the new totals.

## 4. `2026_11_12_000004_add_computer_exemption_and_study_origin_to_students`

| Column (students) | Type | Null/default | Notes |
|---|---|---|---|
| computer_exempt | boolean | default false, not null | derived by `ComputerExemptionService`; not fillable |
| computer_exempt_at | timestamp | yes | when last set |
| studied_abroad | boolean | default false, not null | step 2 checkbox; drives `EQUIVALENCY_CERT` |
Index on `(academic_status)` is added only if missing (`hasIndex`) to support `scopeEnrolled()` counts.

## 5. `2026_11_12_000005_create_deadline_alerts_table`

| Column | Type | Null | Notes |
|---|---|---|---|
| id | PK | no | |
| window_id | unsignedBigInteger | no | `operational_windows.id` (no FK: windows are removed by safe year deletion; alerts are operational, non-academic) |
| branch_id | unsignedBigInteger | no | |
| threshold_days | smallint | no | 0 = closed notice |
| effective_end_at | datetime | no | window end after the branch's extension at send time |
| status | string(10) | no | `SENT` / `SKIPPED` |
| notice_id | unsignedBigInteger | yes | `branch_notices.id` |
| sent_at | timestamp | no | |
UNIQUE `uq_deadline_alert (window_id, branch_id, threshold_days, effective_end_at)`; index `(branch_id, sent_at)`. Model `DeadlineAlert` uses `BelongsToBranch`.

## 6. `2026_11_12_000006_seed_registration_settings` (rows in `administrative_settings`; `insertOrIgnore` so re-runs never overwrite edits)

| key | group | type | default |
|---|---|---|---|
| `registration.requirements` | registration | json | document in research.md §2 |
| `registration.core_fields` | registration | json | `["first_name","father_name","grandfather_name","family_name","mother_name","national_id","administrative_number","passport_number","birth_date","birth_place","gender","nationality","nationality_category","department_id","study_type","health_status","has_disability","disability_type"]` |
| `registration.deadline_alert_days` | registration | json | `[7,3,1]` |
| `registration.deadline_alerts_enabled` | registration | string | `1` |
| `registration.rejected_retention_days` | registration | string | `90` |
| `registration.legacy_request_number_enabled` | registration | string | `1` |
| `registration.enforce_branch_approval_permission` | registration | string | `0` (flip to `1` after the matrix is reviewed) |

## 7. `2026_11_12_000007_backfill_pending_registration_requests`

For each `students` row with `academic_status='PENDING_HQ'` and no `administrative_requests` row with that `student_id`, insert a request: `request_type = NON_LIBYAN_REGISTRATION` when `nationality_category='OTHER'`, otherwise the neutral registry type `LEGACY_REGISTRATION_REVIEW` (handler = `ExceptionalRegistrationHandler`; the original reason of a returned Libyan file is not guessable). Common values: `status=PENDING_HQ`, `requested_by=NULL`, `branch_id=students.branch_id`, `justification='ملف قائم قبل الإصدار 2.7.0 أُدرج في مسار الاعتماد المركزي'`, `payload={"backfilled":true}`. Idempotent (students that already have a request are skipped). The inserted row count is reported by the migration rehearsal.

## 8. State machines

### Registration (students.academic_status, existing enum values only)
```
(none) --POST /students, no reasons-------------------------> ENROLLED_ACTIVE (number issued)
(none) --POST /students/exceptional-registration-----------> PENDING_HQ (no number) + request PENDING_HQ
PENDING_HQ --decide APPROVED (handler enroll)---------------> ENROLLED_ACTIVE (number issued, decision AD-…)
PENDING_HQ --decide REJECTED--------------------------------> REJECTED_REVISION (data kept, decision AD-…)
REJECTED_REVISION --resubmit-exceptional--------------------> PENDING_HQ (+ new request)
REJECTED_REVISION --archive job (retention)-----------------> is_archived = true (no deletion)
```
### Draft: `DRAFT -> CONVERTED` (on successful enrollment/exceptional submit) | `DRAFT -> DISCARDED` (user).
### Administrative request: `PENDING_HQ -> APPROVED | REJECTED` (immutable afterwards; `consumed_at` for single-use legacy types). Workflow-managed rows are inserted already decided.

## 9. Validation rules (server)

- Registration submit: all `registration.requirements` resolved-required fields non-blank (trimmed), `birth_date` in `[1900-01-01, today]`, identity unique, documents present for every required type (vault readable), blind -> medical report; `mother_name` min 3 words (seeded rule).
- Exceptional registration: `guardian_request` file (pdf/jpg/png <= 10 MB) and `justification` min 10 chars (<= 2000).
- Core-data change: `changes` keys subset of `registration.core_fields`; at least one value differs from current; `reason` min 10; identity uniqueness re-checked at decision time.
- Decision: reason (notes) required for REJECTED (existing); decider must hold decide-permission for every reason type.
