> **Aligned with INTEGRATION.md** (2026-11-06) - `GRADE_UNLOCK` decides with `marks.unlock_decide` (004) and `RESULTS_APPROVAL` with `results.approve_release` (005); 005 adds `ENROLLMENT_SUSPENSION`, `ENROLLMENT_RESUME`, `FILE_WITHDRAWAL`, `NEXT_YEAR_TYPE_CHANGE` (decide permission `enrollment_changes.decide`); `EXCEPTIONAL_YEAR` stays here and 005 supplies its handler. `RegistrationEnrollmentService` replaces `StudentEnrollmentService`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: administrative request type registry (`config/admin_requests.php`)

Maps Appendix A of the spec to concrete types. `request_type` is a `string(40)`; adding a type = one config entry + one handler class (no migration, no list-UI change; FR-037).

```php
'types' => [
  'TYPE' => [
    'label'            => 'Arabic label',
    'decide_permission'=> 'admin_requests.decide.xxx',
    'handler'          => App\Services\AdminRequests\Handlers\XxxHandler::class,
    'requires_student' => bool,
    'workflow_managed' => bool,   // decision-only rows inserted by DecisionIssuer; no /decide
    'enabled_in_ui'    => bool,
    'notice'           => ['approved' => 'title|body template', 'rejected' => '…'],
  ],
]
```

| # (App. A) | Type | Label | Created by | Handler effect on APPROVED | On REJECTED | Decide permission | UI |
|---|---|---|---|---|---|---|---|
| 8 | `AGE_EXCEPTION` | سن خارج المسموح | wizard exceptional path / `POST /admin-requests` | with student: `RegistrationEnrollmentService::enroll`; legacy (no student): sets approved, consumed by typed number | student `REJECTED_REVISION` | `admin_requests.decide.age_exception` (+ legacy DIR_GEN OR) | yes |
| 1 | `GRADE_LEVEL_ENROLLMENT` | تسجيل في الصف الثاني/الثالث | wizard | enroll | rejected state | `…grade_level` | yes |
| 2 | `LATE_REGISTRATION` | تسجيل متأخر (الصف الأول) | wizard (window closed) | enroll | rejected state | `…late_registration` | yes |
| 6 | `NON_LIBYAN_REGISTRATION` | تسجيل طالب غير ليبي | wizard / `submit-hq` / backfill | enroll | rejected state | `…non_libyan` | yes |
| - | `LEGACY_REGISTRATION_REVIEW` | مراجعة ملف تسجيل قائم | backfill only | enroll | rejected state | `…non_libyan` | list only |
| 3 | `CORE_DATA_CHANGE` | تعديل بيانات أساسية | `POST /students/{id}/core-change-requests` or HQ direct | `CoreDataChangeHandler`: re-check identity, apply `approved_fields`, status history, ledger, exemption sync | no change; notice with reason | `…core_data_change` | yes |
| 4 | `ENROLLMENT_TYPE_CHANGE` | تغيير صفة القيد (نظامي/انتساب) | decision-only from `StudyTypeChangeRequest` final outcome or HQ direct change | (effect already applied by existing workflow) `DecisionOnlyHandler` | idem | `…enrollment_type_change` | list only |
| 4 | `ENROLLMENT_STATUS_CHANGE` | تغيير حالة القيد (إيقاف/تجديد) | decision-only from `EnrollmentStatusRequest` final outcome or HQ direct | decision only | idem | `…enrollment_status_change` | list only |
| 5 | `TRANSFER` | نقل طالب بين المعاهد | decision-only from `StudentTransferWorkflow` final approval / any rejection | decision only (the workflow moved the student) | idem | `…transfer` | list only |
| US4.4 | `EXCEPTIONAL_YEAR` | سنة استثنائية | `POST /admin-requests` (student_id required) | decision only (effect consumed by 005 via `consumed_at`) | notice | `…exceptional_year` | yes |
| 7 | `GRADE_UNLOCK` | فك اعتماد درجات | 004 | `NullHandler` | - | `marks.unlock_decide` (004) | `enabled_in_ui=false` |
| 9 | `RESULTS_APPROVAL` | اعتماد النتائج | 005 | `NullHandler` | - | `results.approve_release` (005) | `enabled_in_ui=false` |
| FR-026 | `DECISION_CORRECTION` | تصحيح قرار سابق | `POST /admin-requests` with `payload.supersedes_decision_id` | `DecisionOnlyHandler`; decision stores `supersedes_decision_id` | - | `…core_data_change` (reuse) | yes |

## Payload schemas (`administrative_requests.payload`)

- Exceptional registrations: `{ "justification": "…", "guardian_request_file_id": 12, "draft_id": 7?, "routing": {"reasons":["NON_LIBYAN_REGISTRATION","GRADE_LEVEL_ENROLLMENT"], "details":{"level_order":2,"age":21,"window":"REGISTRATION"}} }` (student data is in `students` + `student_documents`).
- `CORE_DATA_CHANGE`: `{ "changes": { "birth_date": {"old":"2006-01-01","new":"2005-03-14"}, … }, "reason": "…", "proof_file_ids":[3,4] }`.
- Decision-only rows: `{ "source": {"type":"student_transfers","id":55}, "summary":"من فرع … إلى فرع …" }`.
- `DECISION_CORRECTION`: `{ "supersedes_decision_id": 9, "correction": "…" }`.

## Decision text (print)

`AdministrativeDecisionController@show` renders an Arabic body from `notice`/type templates: "قرار رقم {number} بتاريخ {date} — {الجهة المصدرة}: {الموافقة|عدم الموافقة} على {label} للطالب {name} ({request_no})، السبب: {notes}". Signatory names/titles come from the server payload (`AdminSettingsService::getSignatoriesFor('administrative_decision')`), never from the client (memory rule: printed signatures read server signatories); a seeder entry for the new document code is added with the existing `OfficialSignatoriesSeeder`.

## Strictest-decider rule

For a request with `reasons=[R1…Rn]`, `canDecide(user)` is true iff the user holds `decide_permission(Ri)` for every `Ri` (and, for `AGE_EXCEPTION`, additionally satisfies the legacy director clause when the user lacks the explicit permission). The list endpoint exposes `can_decide` computed the same way; the decide endpoint re-checks.
