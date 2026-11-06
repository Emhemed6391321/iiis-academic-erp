# DeletionGuard registry (feature 001)

`App\Services\Safety\DeletionGuard` refuses to delete an entity that still has linked records. It answers HTTP 409 `DELETION_BLOCKED` with an Arabic message, the list of blockers and an alternative (archive / deactivate / close), and writes a `DELETION_BLOCKED` audit entry. The check runs BEFORE the database is touched. The rules live in `config/deletion_guard.php` (registry `entities`).

## Registered entities (001)

students, academic_years, study_years, departments, courses, users, branches, branch_classes.

## How a later feature appends rows

Features 003-007 only APPEND rows to the registry in their own PR; they never edit or re-implement the guard. A row is added under the existing entity key (`blockers`) or as a new entity key:

```php
'blockers' => [
    ['table' => 'student_enrollments', 'fk' => 'student_id', 'label' => 'قيود دراسية'],
    // optional: 'where' => [...] extra condition, 'via' => ['table' => 'courses', 'fk' => 'academic_year_id']
],
'blocker_columns' => [['column' => 'academic_number', 'label' => 'رقم قيد رسمي']],
'alternative' => ['action' => 'archive', 'label' => '...', 'method' => 'POST', 'endpoint' => '/api/v1/...'],
```

Rules:
- Counts are unscoped `DB::table` queries, so a branch scope can never produce a false "empty".
- Every new FK that points at a protected entity MUST be covered: `DeletionGuardCascadeCoverageTest` reads the SQLite schema and fails on any `ON DELETE CASCADE` / `SET NULL` onto a protected entity that has no registry row.
- The controller calls `DeletionGuard::assertDeletable($entity, $id, $name)` before any delete.
- Append-only tables (`system_audit_trails`, `grade_logs`, and event tables of 002-008) abort deletes at the database level, so a missing registry row shows up as a raw SQLite error: treat that as a release blocker.

## Rows owed by later features (INTEGRATION section 2)

| Feature | Tables to register |
|---|---|
| 003 | `student_enrollments`, `rule_sets`, `subjects` |
| 004 | `mark_sheets`, `marks` |
| 005 | `enrollment_results` |
| 006 | `issued_documents` |
| 007 | `legacy_study_numbers` |

## Audit event types reserved for 002-008

Listed in `config/audit.php` (`events`): `CORE_DATA_CHANGED`, `RULESET_CHANGED`, `DOCUMENT_REVOKED`, `REGISTRATION_REQUIREMENTS_CHANGED`, `FEATURE_SWITCH_CHANGED`. Events that need a reason, an approver or a request number are declared in `reason_required_events`, `approver_required_events`, `request_no_required_events`.
