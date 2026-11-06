# Contract: HTTP behaviour changes (Safety Foundation)

Base: `/api/v1` (group middleware `auth`, `force.password_change`, `throttle:60,1`) unless stated. All messages Arabic. JSON.

## 0. Common error envelope for blocked deletion (new, used by all delete endpoints below)

```
HTTP 409
{
  "success": false, "status": "error",
  "code": "DELETION_BLOCKED",
  "message": "لا يمكن حذف الطالب «…» لوجود سجلات أكاديمية مرتبطة: 12 درجة، 3 سجلات حضور. استخدم الأرشفة بدلاً من الحذف.",
  "blockers": [ {"key":"student_grades","label":"درجات","count":12}, ... ],
  "alternative": {"action":"archive","label":"أرشفة الطالب","method":"POST","endpoint":"/api/v1/students/{id}/archive"}
}
```
Side effect: ledger row `DELETION_BLOCKED` (actor, entity, blockers, ip). Applies to super_admin too.

## 1. Delete endpoints (existing paths, new guard)

| Method + Path | Permission (unchanged) | Success | Blocked (409) when |
|---|---|---|---|
| `DELETE /students/{student}` | `students.delete` (+ controller keeps super-admin-only rule -> 403) | 200 `{success:true}`; ledger `STUDENT_DELETED_PERMANENTLY` with old values | any blocker in `deletion_guard.students` (has `academic_number`, grades, grade logs, attendance, transfers, status/type requests, issued documents) |
| `DELETE /settings/years/{id}` | `windows.manage` | 200 | year is current/locked/archived, or has batches, grades, attendance, enrolled students, rollover logs, status requests |
| `DELETE /courses/{id}` | `curriculum.manage` (+ global scope check kept) | 200 `{action:'deleted'}` | never 409: with grades it responds 200 `{action:'deactivated'}` (existing behaviour, now produced by the guard) |
| `DELETE /academic-structure/study-years/{id}` | `curriculum.manage` | 200 | students or courses attached |
| `DELETE /academic-structure/departments/{id}` | `curriculum.manage` | 200 | students or courses attached |
| `DELETE /academic-structure/classes/{id}` | `curriculum.manage` | 200 | students assigned |
| `DELETE /branches/{id}` | `branches.manage` | 200 | existing blockers + any `system_audit_trails.branch_id` row; side effect on block keeps existing `branch_status=CLOSED` behaviour |
| `DELETE /users/{user}` | `users.manage` (+ throttle `account-admin`) | 200 | user owns audit rows / grade logs / uploads: response adds `alternative:{action:'deactivate'}` |

Status change vs. today: year deletion and study-year deletion previously answered 422 when blocked; they now answer **409**. `tests/Feature/StudyYearSafeDeletionTest` assertions are updated accordingly.

## 2. `POST /settings/duplicate-courses` (`windows.manage`)

Request unchanged (`source_year_id`, `target_year_id`, `overwrite?`).
Behaviour: never deletes. `overwrite` is accepted and ignored.
Response 200:
```
{ "status":"success", "message":"تم نسخ N مقرر وتخطي M مقرر موجود.",
  "copied": N, "skipped": M, "skipped_codes": ["QRN101", ...], "overwrite_ignored": true|false }
```
422 when target year is locked (unchanged).

## 3. Local QR (new)

| Method + Path | Auth | Permission | Response |
|---|---|---|---|
| `GET /api/v1/qr/document/{uuid}.svg` | session | `students.view|reports.print_official` | `200 image/svg+xml` QR of `route('document.verify', uuid)`; `404` if the uuid is unknown to the user's branch scope; `Cache-Control: private, max-age=300` |
| `GET /qr/verify-home.svg` (web.php, no auth, `throttle:60,1`) | public | - | `200 image/svg+xml` QR of `url('/verify')` (replaces the static third-party placeholder in `transcripts.blade.php`) |
| `GET /verify/{uuid}/qr.svg` (public, `throttle:15,1` like the verify page) | public | - | QR of the public verification URL for a **valid** uuid, `404` otherwise |

Student card (`GET /students/{student}/card`, `students.view`) response gains `qr_svg` (string `data:image/svg+xml;base64,...`) built server-side from `IIIS:STU:<academic_number>` + the document-verification URL when available. The payload **no longer contains `national_id`** (was sent to api.qrserver.com).

Errors: `503 {code:'QR_UNAVAILABLE'}` if the library cannot encode (payload too long > 1,000 chars -> 422 `QR_PAYLOAD_TOO_LONG`).

## 4. Secure vault download (changed)

`GET /api/v1/secure-vault/download?path=<b64>&expires&signature` — route moves under `permission:students.view|reports.print_official`.
- 403 invalid/expired signature (unchanged); 401 unauthenticated; 400 path outside known categories (`students/photos|signatures|medical|documents|status_transitions`, `registration_drafts`, `admin_requests`) or containing `..`.
- 403 + ledger `UNAUTHORIZED_FILE_ACCESS_ATTEMPT` when the `branch_<id>` segment differs from the user's branch (unchanged semantic, now also for `hq/` files requested by non-central users when the category is `medical`).
- Every successful read writes a `SECURE_FILE_ACCESSED` ledger row (fail-loud is **not** required here: read audit stays best-effort).
- Headers unchanged (`nosniff`, no-store).

Student payloads: `profile_photo_url`, `signature_url`, `medical_report_url` return signed vault URLs for vault paths and `/storage/...` only for legacy paths until `--finalize`.

## 5. Upload contract (store/update student, excuses, transfers)

`POST /students`, `PUT|PATCH|POST /students/{id}` (`students.create`): `profile_photo`, `signature`, `medical_report` (file) or `*_base64` (data URI) are decoded, **content-sniffed** (magic bytes, not the declared MIME), size <= 10 MB, scanned, then stored in the vault. Failure -> `422 {success:false, code:'FILE_REJECTED', message, field}` and the whole request is aborted (transaction). Allowed: PDF, JPEG, PNG, WebP.

## 6. Branch isolation matrix (behavioural contract, every endpoint covered by a test)

| Entity | Endpoints that read/write it | Branch user of another branch gets |
|---|---|---|
| AdministrativeRequest | `GET/POST /admin-requests`, `POST /admin-requests/{id}/decide` | list omits; `decide` on foreign id -> 404 |
| StudentTransfer | `POST /student-workflow/transfer-request/{id}/step`, `GET /student-workflow/requests?track=transfer`, `GET /student-workflow/transfers/export`, comments endpoints | 404 / filtered; from- or to-branch user sees it |
| EnrollmentStatusRequest | `GET|POST /students/{s}/file/status-requests`, `POST /student-workflow/status-request/{id}/action`, workflow list | 404 / filtered |
| StudyTypeChangeRequest | `POST /student-workflow/system-request/{id}/action`, workflow list | 404 / filtered |
| StudentDocument | `POST/DELETE /students/{s}/file/documents`, `GET /students/{s}` documents, `GET /students/pending-registrations` | 404 on foreign document; embedded list empty |

Central users (`GLOBAL_SCOPE`) see everything; console/scheduler contexts (no auth user) are unscoped.
