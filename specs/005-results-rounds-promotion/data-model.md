> **Aligned with INTEGRATION.md** (2026-11-06) - `enrollment_results.round` (was `round_cycle`; FIRST/SECOND/SPECIAL/SUPPLEMENTARY/FINAL); `rule_set_version_id`/`engine_version`/`inputs_hash` nullable and `source` (COMPUTED|IMPORTED_OFFICIAL) added for 007's imported official results; enrollment statuses are 003's `annual_status`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model — 005

Additive, idempotent migrations (`hasTable/hasColumn`), FKs `restrictOnDelete`, string statuses, `BelongsToBranch` on branch-owned models. Nothing here alters `students`, `grade_*`, or 003/004 tables except adding a nullable column only if 003 lacks it (see Notes).

## Derived results

### subject_results  (branch-owned; derived — recomputable)
`id`, `branch_id`, `enrollment_id` fk, `subject_id` fk, `round` string(12), `rule_set_version_id` fk, `engine_version` string(20), `inputs_hash` char(64), `state` (`COMPUTED|STALE|APPROVED`), `outcome` string(12) (`PASS|FAIL|ABSENT|EXEMPT|PENDING_ROUND`), `detail` json (components, totals, percentage, grade band, applied raise/rounding/merge — engine output only), `computed_at`.
Unique `(enrollment_id, subject_id, round)`; index `(branch_id, round, outcome)`.

### enrollment_results  (branch-owned; derived)
`id`, `branch_id`, `academic_year_id`, `enrollment_id`, `round` (`FIRST|SECOND|SPECIAL|SUPPLEMENTARY|FINAL`), `rule_set_version_id`, `engine_version`, `inputs_hash`, `state`, `outcome` string(16) (`PROMOTED|GRADUATED|FAILED|SECOND_ROUND|SPECIAL_EXAM|SUPPLEMENTARY|REPEAT`), `unexcused_absences` uint, `percentage` decimal(5,2) null, `grade_band` string null, `detail` json, `missing_subjects` json null (when incomplete: result not stored as final, `state=INCOMPLETE` is not persisted — listing endpoint computes it), `computed_at`.
Unique `(enrollment_id, round)`; index `(branch_id, academic_year_id, outcome)`. `FINAL` row is the one used by rollover.

## Rounds

### round_assignments (branch-owned)
`id`, `branch_id`, `enrollment_id`, `academic_year_id`, `round` (`SECOND|SPECIAL|SUPPLEMENTARY`), `reason` (`FAILED|EXCUSED_ABSENCE|POLICY_SUPPLEMENTARY`), `status` (`PROPOSED|CONFIRMED|CANCELLED`), `source_result_id`, `created_by` null (system), `cancelled_reason`. Unique `(enrollment_id, round)`.
### round_assignment_subjects
`round_assignment_id`, `subject_id`; unique pair. Used by 005's `SheetRosterResolver`.

## Release / announcement

### result_releases (branch-owned; "ResultAnnouncement")
`id`, `branch_id`, `academic_year_id`, `round`, `state` (`NONE|BRANCH_READY|CENTRAL_APPROVED|ANNOUNCED`), `branch_ready_at/by`, `observations_closed_at/by`, `central_approved_at/by`, `administrative_decision_id` fk null, `rule_set_version_id` (frozen at central approval), `announced_at/by`, `appeal_deadline_at`, `appeal_days_snapshot`, `appeal_max_subjects_snapshot`.
Unique `(branch_id, academic_year_id, round)`. Transitions forward only; no skip.

## Appeals

### appeals (branch-owned)
`id`, `appeal_number` string(20) unique (`AP-YYYY-000001`), `branch_id`, `enrollment_id`, `release_id`, `round`, `filed_by`, `filed_at`, `deadline_at` snapshot, `status` (`FILED|UNDER_REVIEW|ESCALATED|DECIDED`), `branch_report` text null, `report_file_id` null (secure vault), `decided_by/at`, `decision_notes`, `open_key` bigint null (= enrollment_id*10+round index while status ≠ DECIDED; unique ⇒ one open appeal per enrollment/round).
### appeal_subjects
`appeal_id`, `subject_id`, `recorded_mark_snapshot` decimal null, `inside_paper_value`, `outside_paper_value`, `teacher_sheet_value`, `review_outcome` (`PENDING|CONFIRMED|CORRECTION`), `corrected_value` null, `unlock_request_id` fk null (004). Unique `(appeal_id, subject_id)`.

## Enrollment changes

### enrollment_change_requests (branch-owned)
`id`, `request_number` string(20) unique (`EC-YYYY-000001`), `branch_id`, `student_id`, `enrollment_id` (source), `type` (`EXCEPTIONAL_YEAR|SUSPENSION|RESUME|WITHDRAWAL|TYPE_CHANGE`), `origin` (`MANUAL|AUTO_SUGGESTED`), `status` (`SUGGESTED|PENDING_HQ|APPROVED|APPLIED|REJECTED|CANCELLED`), `payload` json (target type, target year, reason, report file), `administrative_request_id` fk (restrict, null while SUGGESTED), `requested_by`, `branch_head_applied_by/at` (suspension), `applied_at`, `resulting_enrollment_id` null.
Unique-open guard: `open_key` string = `{student_id}:{type}` while status ∈ {SUGGESTED,PENDING_HQ,APPROVED}; unique ⇒ no duplicate open request of a type. One suspension ever: `suspension_once_key` = student_id for non-cancelled/non-rejected SUSPENSION rows (unique).

## Rollover

### rollover_runs (branch-owned)
`id`, `branch_id`, `from_year_id`, `to_year_id`, `status` (`PLANNED|RUNNING|PAUSED|COMPLETED|COMPLETED_WITH_ERRORS|CANCELLED|REVERTED`), `window_start_at`, `deadline_at`, `decided_by` (office director), `administrative_decision_id`, `backup_ref` (backup record id), `backup_sha256`, `backup_verified_at`, `plan_summary` json, `reconciliation` json, `last_warned_at`, `started_at`, `completed_at`.
Unique `(branch_id, from_year_id, to_year_id)`.
### rollover_items
`id`, `run_id`, `branch_id`, `source_enrollment_id` **unique**, `outcome`, `status` (`PENDING|DONE|ERROR|SKIPPED|REVERTED`), `block_reason` null, `target_enrollment_id` null unique, `source_fingerprint` char(64) (hash of immutable source fields: student, year, level, type, branch, status at plan time), `error` text null, `processed_at`.
Indexes `(run_id, status)`.

## Recompute and closing

### result_recompute_runs
`id`, `academic_year_id`, `trigger`, `scope` json, `from_version_id`, `to_version_id`, `status` (`PREVIEWED|APPROVED|APPLIED|CANCELLED`), `preview_json`, `affected_count`, `requested_by`, `approved_by`, `administrative_decision_id`, `applied_at`.
### year_closing_events (append-only)
`id`, `academic_year_id`, `action` (`CLOSE|REOPEN`), `basis` (`ALL_ROLLED|CENTRAL_DECISION`), `administrative_decision_id`, `actor_id`, `reason`, `created_at`. Model guard: no update/delete.

## State machines
```
ResultRelease:  NONE -> BRANCH_READY -> CENTRAL_APPROVED -> ANNOUNCED
   capability gates: GENERAL_SHEET>=BRANCH_READY | LISTS,SUCCESS_SHEETS,DOCUMENTS,ROLLOVER>=CENTRAL_APPROVED | APPEAL_FILING = ANNOUNCED & now<=deadline
EnrollmentChangeRequest: SUGGESTED -> PENDING_HQ -> APPROVED -> APPLIED ; PENDING_HQ -> REJECTED ; any open -> CANCELLED
RolloverRun: PLANNED -> RUNNING <-> PAUSED -> COMPLETED | COMPLETED_WITH_ERRORS ; PLANNED -> CANCELLED ; (before any activity in to_year) -> REVERTED
RolloverItem: PENDING -> DONE | ERROR -> (retry) DONE ; PENDING -> SKIPPED(BLOCKED outcome) ; DONE -> REVERTED
Result row: COMPUTED -> STALE (marks changed) -> COMPUTED ; COMPUTED -> APPROVED (release central approved)
```

## New permissions (seeded in the same migration, attached to `super_admin`)
`results.view`, `results.compute`, `results.request_release`, `results.approve_release`, `results.announce`, `appeals.file`, `appeals.review`, `appeals.decide`, `enrollment_changes.request`, `enrollment_changes.decide`, `enrollment_changes.apply_suspension`, `rollover.plan`, `rollover.run`, `rollover.override`, `year.close`, `results.recompute_request`, `results.recompute_approve`. Defaults: branch_manager → view, request_release, announce, appeals.file, enrollment_changes.request; branch_exams_officer → view, compute(branch preview), appeals.file/review, enrollment_changes.request/apply_suspension; `hq_studies_exams_office_director` → everything central incl. rollover.* and year.close, recompute_*; `hq_exams_director` → view, approve_release, appeals.decide.

## Audit events
`RESULT_COMPUTED`, `RESULT_STALE`, `RESULT_RECOMPUTED`, `RECOMPUTE_APPROVED`, `RELEASE_BRANCH_READY`, `RELEASE_CENTRAL_APPROVED`, `RELEASE_ANNOUNCED`, `ROUND_ASSIGNED`, `ROUND_ASSIGNMENT_CANCELLED`, `APPEAL_FILED`, `APPEAL_REVIEWED`, `APPEAL_DECIDED`, `ENROLLMENT_CHANGE_REQUESTED|APPROVED|REJECTED|APPLIED`, `ROLLOVER_PLANNED|STARTED|ITEM_DONE|ITEM_ERROR|COMPLETED|REVERTED`, `YEAR_CLOSED`, `YEAR_REOPENED`. Each carries actor, second-precision time, entity, old, new, reason, request number (AD-/UR-/EC-/AP-) and approver.

## Notes
* `student_enrollments` is 003's: it already has `previous_enrollment_id` and the unique index `uq_enrollment_student_year_active (student_id, academic_year_id, active_slot)`; 005 adds nothing to it. Status vocabulary is `annual_status` (`ENROLLED` = active, `SUSPENDED`, `DISCONTINUED` = withdrawn, outcomes `PROMOTED/HELD_BACK/FAILED/GRADUATED` written here; plus `PROVISIONAL` for an Intisab enrollment created by rollover until the branch confirms renewal during the registration window, otherwise set to `DISCONTINUED` = dropout for that year - client N-2); a reverted rollover target is voided with `voided_at`/`void_reason` (not `CANCELLED`).
* `enrollment_results` and `subject_results` additionally carry `source string(20) default 'COMPUTED'` (`COMPUTED|IMPORTED_OFFICIAL`) and `rule_set_version_id`, `engine_version`, `inputs_hash` are NULLABLE (imported official results, Q-007a). Provenance columns (`import_*`) are added by 007, not here.
* Down migrations throw if the table has rows.
