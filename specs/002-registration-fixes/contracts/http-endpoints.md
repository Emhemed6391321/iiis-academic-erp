> **Aligned with INTEGRATION.md** (2026-11-06) - `StudentEnrollmentService` renamed `RegistrationEnrollmentService`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: HTTP endpoints (Registration Fixes)

Base `/api/v1` (group middleware `auth`, `force.password_change`, `throttle:60,1`). JSON; Arabic messages. "BS" = branch-scoped (001 scopes) so a foreign-branch id answers 404. Every endpoint below has a feature test proving a user of another branch cannot read or write (quickstart matrix).

Common error shapes: validation `422 {success:false,message,errors:{field:[msg]}}` (+ `step` per field when produced by the registration validator: `errors_by_step:{1:[...],5:[...]}`); permission `403`; unknown/foreign id `404`.

## A. Requirements (US2)

| Method Path | Permission | Request | Response |
|---|---|---|---|
| `GET /students/registration-requirements` | `students.create\|admin_settings.view` | - | `200 {requirements:{version,steps,fields[],documents[]}, document_types:{KEY:label}, blind_labels:[...]}` |
| `POST /students/registration-requirements/resolve` | `students.create` | `{nationality_category, study_type, current_study_year_id, has_disability, disability_type, studied_abroad, branch_id?}` | `200 {fields:[{key,step,required,rules}], documents:[{type,label,required}], steps:{…}, context:{blind,level_order,…}}` |
| `PUT /settings/registration-requirements` | `admin_settings.manage` | `{requirements:{…}, reason}` (reason >= 5) | `200 {requirements, version}`; `422` unknown field/doc/flag, or a category left without an identity key; ledger `REGISTRATION_REQUIREMENTS_CHANGED` (old/new/reason) |
| `GET /settings/registration-core-fields` / `PUT` | `admin_settings.view` / `.manage` | `{fields:[...], reason}` | `200 {fields}` (subset of student columns) |
| `GET /settings/deadline-alerts` / `PUT` | `windows.view` / `windows.manage` | `{enabled, days:[7,3,1]}` days: 1..10 ints, <= 6 items | `200 {enabled,days}` |

## B. Drafts (US2 / FR-008) — BS, creator or `students.approve_branch` holders of the same branch

| Method Path | Permission | Request | Response / errors |
|---|---|---|---|
| `GET /registration-drafts` | `students.create` | `?status=DRAFT` | `200 {drafts:[{id,title,current_step,updated_at,files_count}]}` own branch; `?mine=1` |
| `POST /registration-drafts` | `students.create` | `{payload:{…}, current_step}` | `201 {draft}`; duplicate identity among open drafts/students returns `warnings:[{type:'DUPLICATE_IDENTITY',ref}]` (non-blocking) |
| `GET /registration-drafts/{id}` | `students.create` | - | `200 {draft, files:[{id,slot,label,original_name,url}]}` |
| `PUT /registration-drafts/{id}` | `students.create` | `{payload, current_step, updated_at}` | `200 {draft}`; `409 DRAFT_STALE` when `updated_at` differs |
| `POST /registration-drafts/{id}/files` | `students.create` | multipart `slot`, `label?`, `file` | `201 {file}`; `422 FILE_REJECTED` (content sniff), replaces an existing non-`OTHER` slot |
| `DELETE /registration-drafts/{id}/files/{fileId}` | `students.create` | - | `200` |
| `POST /registration-drafts/{id}/discard` | `students.create` | - | `200`; status `DISCARDED` (no deletion) |

## C. Registration submit (US2, US3, US8, US9)

### `POST /students` (existing path; middleware `academic.year.active`, `permission:students.create`; **`check.window:REGISTRATION` removed**)
Request: existing multipart/JSON fields + optional `draft_id`, `studied_abroad`; `admission_request_id` accepted only while `registration.legacy_request_number_enabled=1` and only for legacy requests without `student_id`.
Server steps: permission `students.approve_branch` - enforced when setting `registration.enforce_branch_approval_permission=1` (default 0 for the first release; the migration already granted it to every `students.create` holder), otherwise `403 {code:'APPROVAL_NOT_ALLOWED'}` and the UI offers draft-saving only -> validate all steps -> routing reasons.
Responses:
- `201 {success:true, student:{…, academic_number, computer_exempt}, message}` – enrolled.
- `409 {success:false, code:'EXCEPTIONAL_REQUIRED', reasons:[{type:'LATE_REGISTRATION',label:'…',detail:'انتهت فترة التسجيل في …'}], message:'تعذر تسجيل الطالب مباشرة: …'}` – nothing persisted, no number.
- `422` validation (`errors`, `errors_by_step`), `422 {code:'MISSING_DOCUMENTS', missing_documents:[…]}`, `422 {code:'BLIND_REPORT_REQUIRED'}`.
- `409 {code:'DUPLICATE_IDENTITY', existing:{type:'student'|'request', id, ref}}`.
Ledger: `STUDENT_REGISTERED` or `REGISTRATION_ROUTED_EXCEPTIONAL` (reasons) or `STUDENT_CREATION_BLOCKED` (existing).

### `POST /students/exceptional-registration` (`students.create`; `academic.year.active`)
Multipart: the same registration fields/files as `POST /students` + `guardian_request` (file, required) + `justification` (min 10) + optional `draft_id`. The reasons are **recomputed on the server** (a client cannot choose them); if none apply -> `422 {code:'NOT_EXCEPTIONAL'}`.
`201 {success:true, student:{id,academic_status:'PENDING_HQ', academic_number:null}, request:{id,request_no,request_type,reasons[],status:'PENDING_HQ'}, message}`; `422 MISSING_GUARDIAN_REQUEST|MISSING_JUSTIFICATION`; `409 DUPLICATE_IDENTITY`.

### `POST /students/{student}/resubmit-exceptional` (`students.create`, BS)
Body `{justification, guardian_request?}`; allowed only for `REJECTED_REVISION` students without number. `201 {request}`; `422 {code:'NOT_RESUBMITTABLE'}`.

### Changed existing student endpoints
- `PUT|PATCH|POST /students/{student}` (`students.create`): for non-central users on an approved student, any change to a field in `registration.core_fields` -> `422 {success:false, code:'CORE_DATA_LOCKED', fields:['birth_date',…], request_endpoint:'/api/v1/students/{id}/core-change-requests', message}`; non-core fields save normally. Central users: need `reason` (>= 5) when core fields change -> numbered direct decision + ledger; response adds `decision:{decision_number}`. `before_or_equal:today` on `birth_date`.
- `POST /students/{student}/approve-hq` / `reject-hq` (`students.approve_hq`): if an open `administrative_request` exists for the student -> `422 {code:'USE_ADMIN_REQUEST_DECISION', request_id}`; otherwise unchanged behaviour (now through `RegistrationEnrollmentService`). `reject-hq` for `OTHER` no longer purges.
- `POST /students/{student}/submit-hq` (`students.submit_hq`): for `OTHER` creates the `NON_LIBYAN_REGISTRATION` request (idempotent) and returns `request`.
- `POST /students/{student}/file/change-study-type`, `/change-placement`, `/change-status` (`CHANGE_STUDENT_STATUS`): non-central users -> `403 {code:'USE_REQUEST_FLOW', message, flow:'study-type-request'|'status-request'}`; central users apply and receive `decision`.
- `DELETE /students/{student}`: 001 guard (409 `DELETION_BLOCKED`).

## D. Core-data change requests (US7)

| Method Path | Permission | Request | Response |
|---|---|---|---|
| `POST /students/{student}/core-change-requests` | `students.create` + branch manager rule: user must hold `students.approve_branch` | multipart `changes[field]=value` (>=1), `reason` (min 10), `proof[]` files (<=5) | `201 {request}`; `422 {code:'NO_EFFECTIVE_CHANGE'}`; `422 {code:'NOT_CORE_FIELD', fields}`; `409 {code:'PENDING_REQUEST_EXISTS'}` |
| `GET /students/{student}/core-change-requests` | `students.view` | - | `200 {requests:[…]}` BS |

Decision effect (`POST /admin-requests/{id}/decide`, see E): body adds `approved_fields:['birth_date',…]` (default all); duplicate identity at execution -> `422 {code:'DUPLICATE_IDENTITY'}` and the request stays pending.

## E. Administrative requests & decisions (US3, US4, US6)

| Method Path | Permission | Request | Response |
|---|---|---|---|
| `GET /admin-requests/types` | `students.view` | - | `200 {types:[{type,label,enabled_in_ui,requires_student,decide_permission,can_decide(bool for caller)}]}` from `config/admin_requests.php` |
| `GET /admin-requests` | `students.view` | filters `type`, `status`, `branch_id` (central only), `from`, `to` (dates), `q` (request_no / decision_number / name / national id), `page` | `200 {requests:[{id,request_no,request_type,reasons,status,branch,subject_name,student_id,decision:{decision_number,outcome,issued_at}?,can_decide,created_at}],meta}` BS for branch users (they see only their branch) |
| `GET /admin-requests/central` | `admin_requests.view_central` | same filters | HQ queue (all branches); same shape |
| `GET /admin-requests/{id}` | `students.view` | - | `200 {request, student?:{…}, payload, diff:[{field,label,old,new}] (core change), files:[{id,slot,label,url}], decision?}` BS |
| `POST /admin-requests` | `students.create` | `{request_type, subject_name, national_id?, passport_number?, administrative_number?, study_year_id?, justification, student_id?, payload?}` | `201 {request}`; only types with `enabled_in_ui` and `workflow_managed=false`; `student_id` validated against caller's branch |
| `POST /admin-requests/{id}/decide` | `students.approve_hq\|admin_requests.view_central` **plus** per-type check in service | `{outcome:'APPROVED'\|'REJECTED', notes?, approved_fields?}` notes required for REJECTED | `200 {decision:{decision_number,…}, effect:{student_enrolled?:{academic_number}}}`; `403 {code:'DECIDE_NOT_ALLOWED', required:[perm…]}`; `422` already decided; `404` unknown; workflow-managed -> `422 {code:'WORKFLOW_MANAGED'}` |
| `GET /admin-decisions` | `students.view` | `number=AD-2026-000012` or `q`, `student_id`, `type` | `200 {decisions:[{decision_number,decision_type,outcome,issued_at,issuer,request_no,student:{id,name},branch}]}` branch users limited to their branch (decision has `branch_id`) |
| `GET /admin-decisions/{number}` | `students.view` | - | `200 {decision, request, student, branch, issuer, text (rendered Arabic body), qr_svg?}` for print; BS-equivalent check by `branch_id` |
Immutability: no PUT/PATCH/DELETE routes exist for decisions; attempts at model level raise (001).

Notifications: every decision of types with `notice_template` calls `BranchNotice::notify(branch_id, title, body)` (title/body Arabic with decision number and, when enrolled, the academic number).

## F. Deadline alerts (US5)

| Method Path | Permission | Response |
|---|---|---|
| `GET /deadline-banners` | any authenticated | `200 {banners:[{window_id,title,window_type,ends_at,days_left,severity:'info'|'warning'|'danger',message}], closed:[{window_id,title,message}]}` for the caller's branch (central users: `?branch_id=`) |
Console: `windows:send-deadline-alerts` hourly. (No archive job: rejected registrations stay visible permanently - C-6.)

## G. Web routes / views

No new web routes. `public/js/registration-wizard.js` and `public/js/central-requests.js` are static assets referenced from `partials/head.blade.php`.

## H. Permission summary

| Endpoint group | Required permission |
|---|---|
| Resolve / drafts / exceptional / core-change submit | `students.create` (+ `students.approve_branch` to finalise or submit core change) |
| Central queue | `admin_requests.view_central` |
| Decide | route: `students.approve_hq\|admin_requests.view_central`; service: `admin_requests.decide.<type>` for **every** reason (AGE_EXCEPTION legacy clause: super_admin or DIR_GEN holder) |
| Settings | `admin_settings.manage` (`windows.manage` for deadline alerts) |
