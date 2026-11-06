> **Aligned with INTEGRATION.md** (2026-11-06) - `mark_sheets` keyed by `period_key` (+ nullable `operational_window_id`), gains `source` (ENTRY|IMPORT); roster state is `annual_status='ENROLLED'` of 003; engine call is `RuleEngine::evaluate`; migrations `2026_12_01_*`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model — 004

All migrations additive, idempotent (`Schema::hasTable/hasColumn` guards), FKs `restrictOnDelete`. String status columns validated in PHP (Principle VIII). Timestamps = `created_at/updated_at` unless noted. Branch-owned models use `BelongsToBranch` (global `BranchScope`).

## Entities

### mark_sheets  (MarkSheet — branch-owned)
| column | type | notes |
|---|---|---|
| id | pk | |
| branch_id | fk branches | scope key |
| academic_year_id | fk | |
| study_level_id | fk study_years | level (ROADMAP glossary) |
| subject_id | fk subjects (003) | |
| period_key | string(30) | one of the 10 keys of `operational_windows.period_key` (003) |
| operational_window_id | fk operational_windows null | the window row; NULL only when `source='IMPORT'` (historical years) |
| source | string(10) default 'ENTRY' | `ENTRY` / `IMPORT` (007); IMPORT sheets are created `central_approved`, locked, hidden from queue and entry UI |
| round | string(12) | `FIRST` `SECOND` `SPECIAL` `SUPPLEMENTARY` (005 uses the last three) |
| component | string(14) | `COURSEWORK` `EXAM` `PERIOD` `DIPLOMA_EXAM` |
| rule_set_version_id | fk (003) | bound at creation; never changes; nullable only when `source='IMPORT'` |
| requires_central | bool | resolved from rule set at creation |
| status | string(20) | `draft` `branch_approved` `central_approved` `returned` |
| teacher_name | string(120) null | printed on review sheet |
| branch_approved_by / _at | fk users null / ts | |
| central_approved_by / _at | fk users null / ts | |
| returned_by / _at / return_reason | | central send-back |
| reapproval | bool default false | true after unlock cycle on a centrally approved sheet |
| version | uint default 1 | optimistic lock for state transitions |

Unique: `uk_sheet (branch_id, academic_year_id, study_level_id, subject_id, period_key, round)`. Index: `(status, requires_central)` for the central queue; `(branch_id, academic_year_id, status)`.

### marks  (Mark — branch_id denormalised for BranchScope)
| column | type | notes |
|---|---|---|
| id | pk | |
| mark_sheet_id | fk | |
| enrollment_id | fk student_enrollments (003) | the pivot (ROADMAP 2.4-2) |
| branch_id | fk | copy of sheet branch (scope + index) |
| raw_value | decimal(6,2) null | only raw input |
| entry_status | string(18) | `EMPTY` `VALUE` `ABSENT_EXCUSED` `ABSENT_UNEXCUSED` `CHEATING` |
| is_required | bool | false for exempt/not-applicable (blind: computer; intisab: coursework) |
| max_value / min_value | decimal(6,2) null | frozen from rule set + enrollment type |
| roster_state | string(10) | `ACTIVE` `EXCLUDED` (transferred/suspended after sheet open; row and value kept) |
| unlock_request_id | fk unlock_requests null | non-null ⇒ this cell alone is editable |
| version | uint default 1 | optimistic concurrency per cell |
| last_batch_uuid | char(36) null | idempotent retry |
| entered_by, updated_by | fk users null | |

Unique `uk_mark (mark_sheet_id, enrollment_id)`; index `(enrollment_id)`; `(branch_id, mark_sheet_id)`. CHEATING stores raw_value NULL and counts as 0 in the engine; ABSENT_* keep value NULL.
No computed column exists: totals, percentage, band, pass/fail are produced by `RuleEngine::evaluate` on read (Principle V).

### unlock_requests  (UnlockRequest — branch-owned)
`id`, `request_number` string(20) unique (`UR-YYYY-000001`), `branch_id`, `mark_sheet_id`, `mark_id`, `enrollment_id`, `subject_id`, `current_value` decimal null + `current_status`, `requested_value` decimal null + `requested_status`, `reason` text (required), `requested_by`, `status` string(12) `PENDING` `APPROVED` `REJECTED` `CONSUMED` `CANCELLED`, `decided_by`, `decided_at`, `decision_notes`, `administrative_request_id` fk (restrict), `origin_type` string(16) `BRANCH` | `APPEAL`, `origin_id` bigint null (005 appeals), `open_key` bigint null (= mark_id while PENDING/APPROVED, else NULL), `consumed_at`.
Unique: `request_number`; `uk_unlock_open (open_key)`. Index `(branch_id,status)`, `(status)` for the director's inbox.

### mark_approval_events  (ApprovalEvent — append-only)
`id`, `mark_sheet_id`, `action` (`BRANCH_APPROVE` `CENTRAL_APPROVE` `RETURN` `REAPPROVE` `UNLOCK_OPEN` `RELOCK`), `from_status`, `to_status`, `actor_id`, `note`, `unlock_request_id` null, `created_at`. Model guard forbids update/delete (like `SystemAuditTrail`). Complements, does not replace, the protected audit.

### seat_number_patterns
`id`, `academic_year_id`, `scope` (`BRANCH`|`CENTRAL`), `pattern` string(80), `sort_mode` string(16) default `NAME_ALPHA`, `locked_at` null (set on first issue), `updated_by`. Unique `(academic_year_id, scope)`.

### seat_numbers
`id`, `academic_year_id`, `scope`, `branch_key` uint (branch_id for BRANCH scope, 0 for CENTRAL), `study_level_id`, `enrollment_id`, `sequence` uint, `seat_number` string(30), `issued_by`, `issued_at`, `sent_to_branch_at` null (diploma distribution, FR-027).
Unique: `uk_seat (academic_year_id, scope, branch_key, seat_number)`, `uk_seat_enrollment (enrollment_id, scope)`; index `(academic_year_id, scope, branch_key, study_level_id, sequence)` for max-sequence lookup.

### confidential_numbers  (central only — no BranchScope; reachable only with `marks.confidential_manage`)
`id`, `academic_year_id`, `enrollment_id`, `code` string(20), `entered_by`, `entered_at`. Unique `(academic_year_id, code)`, `(academic_year_id, enrollment_id)`.

### academic_year_grade_systems
`academic_year_id` unique fk, `system` (`LEGACY`|`MARKS`), `decided_by`, `decided_at`, `note`.

## State machine (MarkSheet)

```
         create (SheetFactory, explicit POST, period open)
                 |
              [draft] <----------------------------+
        edit cells (versioned)                     |
                 | branch approve (all required    | central RETURN (reason mandatory)
                 | cells filled; period open)      |
        [branch_approved] (all cells locked) -------+--> [returned] --edit--> branch approve
                 |
   requires_central = false --> final at branch_approved (counts as approved)
   requires_central = true
                 | central approve
        [central_approved]

Unlock cycle (any approved state): UnlockRequest APPROVED -> only that mark editable
   -> branch REAPPROVE: clears unlock_request_id, request CONSUMED;
      sheet re-enters the central queue (reapproval=true) iff requires_central.
```
Rules: transitions only through `SheetStateMachine` with `version` check; each transition writes `mark_approval_events` + protected audit in one tx. Edits are legal iff `status ∈ {draft, returned}` or the cell carries `unlock_request_id`. First-semester sheets (`requires_central=false`) are final at `branch_approved` (D5). Approval requires: period open for the branch (or exception), every `is_required ∧ roster_state=ACTIVE` mark has `entry_status ≠ EMPTY` (else 422 listing students), user branch = sheet branch.

## Audit events (7 fields: actor, timestamp-to-second, entity, old, new, reason, request_no/approver)
`MARK_ENTERED`, `MARK_CHANGED`, `SHEET_BRANCH_APPROVED`, `SHEET_CENTRAL_APPROVED`, `SHEET_RETURNED`, `SHEET_REAPPROVED`, `UNLOCK_REQUESTED`, `UNLOCK_APPROVED`, `UNLOCK_REJECTED`, `CELL_RELOCKED`, `SEAT_ISSUED`, `CONFIDENTIAL_SET`, `PERIOD_OVERRIDE_USED` (super admin). Entity string: `enrollment:{id}/subject:{id}/sheet:{id}`. Draft edits carry reason NULL; edits under an unlock carry the unlock reason + `request_no` + approver.

## Legacy mapping (read-only; no copying)
| Legacy | New concept | Note |
|---|---|---|
| `grade_batches.academic_year_id, branch_id, study_year_id` | sheet year / branch / level | |
| `grade_batches.semester` (1/2) | assessment period (term S1/S2) | legacy has no period kind: shown "غير محدد" |
| `grade_batches.exam_type SECOND_ROUND` | `round=SECOND` | |
| `grade_batches.status` DRAFT / SUBMITTED_TO_HQ / HQ_REJECTED / HQ_APPROVED / FINAL_ARCHIVED | draft / branch_approved / returned / central_approved / central_approved | display mapping only |
| `student_grades.coursework_grade`, `semester_work_total` | COURSEWORK mark | |
| `final_exam_grade`, `semester_final_exam`, `second_semester_final_exam` | EXAM mark (S1 / S2) | |
| `period1_*`, `period2_*` (activities/written/exam) | PERIOD marks, Year 3 | `*_total` columns are legacy derived: not mapped |
| `year_end_exam` | DIPLOMA_EXAM mark | |
| `second_round_grade` | round `SECOND` EXAM mark | |
| `total_grade`, `letter_grade`, `status`, `*_total` | derived — never mapped | recomputed by 003 engine if ever imported |
| `student_grades.student_id` | enrollment (needs 003 backfill / 007 import) | legacy view reads by `student_id` |
| `student_grades.course_id` → `courses` | `subjects` via 003 catalog map | |
| `grade_logs` | shown read-only beside new audit | not migrated |
`LegacyGradeReader` issues SELECTs only; legacy screens/routes stay under module `grading` (closed).

## Planned migrations
1. `create_marks_core_tables` (mark_sheets, marks, mark_approval_events)
2. `create_unlock_requests_table` (the `GRADE_UNLOCK` request type is a string constant, no schema change)
3. `create_seat_and_confidential_tables`
4. `create_academic_year_grade_systems_table` (+ idempotent backfill)
5. `seed_marks_permissions_and_roles` (permissions → `super_admin`; default role attachments; guarded when 003 roles are absent)
6. `seed_default_seat_patterns` (per existing year)
Each `down()` throws if the table holds rows. Also owned here: `config/feature_modules.php` + `FeatureSwitch` (keys `marks_entry, results_rollover, official_documents, historical_import, reports_statistics`, default closed). Roster = `StudentEnrollment::active()` (`annual_status='ENROLLED' AND voided_at IS NULL`).
