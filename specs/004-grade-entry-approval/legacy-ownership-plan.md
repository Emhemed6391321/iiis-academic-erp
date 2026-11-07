# Legacy ownership and reconciliation plan (T091, FR-033, FR-032, SC-007)

Status: proposed, awaiting client acceptance (see "Decisions needed"). Nothing in this plan changes legacy data.

## 1. Principle

Every academic year is owned by exactly one grade system, recorded in `academic_year_grade_systems` (`LEGACY` or `MARKS`).
The legacy tables `grade_batches`, `student_grades`, `grade_logs` are never altered, copied or deleted by feature 004.
Their write routes stay under the closed module `grading` (423). The new stack (`mark_sheets`, `marks`) is written only for
`MARKS` years and is behind the closed-by-default switch `marks_entry`.

## 2. Year -> system table

| Situation of the year | Owner | Basis |
|---|---|---|
| At least one `grade_batches` row exists | `LEGACY` | set by the 004 migration backfill (idempotent, SELECT on `grade_batches`) |
| No `grade_batches` rows (new and future years, years created by the 003 lifecycle) | `MARKS` | backfill default; a year with no stored row is also treated as `MARKS` by the reader |

Consequences: LEGACY years are historical and read-only in the new UI; MARKS years use the new sheets. The 2031-style future
years created by `AcademicYearLifecycleService` start as `MARKS` once the backfill or the year-creation hook records them
(open item O-1 below: the lifecycle service does not yet insert the row; the reader falls back to `MARKS`, so behaviour is correct).

## 3. How legacy grades are displayed

Endpoints (module `marks_entry`, permission `marks.view`, session auth):
- `GET /api/v1/marks/legacy/years`: every year with `system`, `system_label`, `read_only`, and `legacy_batches` (branch users count only their branch).
- `GET /api/v1/marks/legacy/grades?year=&branch=&page=&per_page=`: legacy rows of one year, newest batch first. Branch users are forced to their own branch (a foreign `branch` is 404, no existence leak); HQ may filter or see all.
- Response carries `system`, `system_label`, `read_only` so the UI shows the read-only banner for LEGACY years and the new grid for MARKS years (US9.3).
- `LegacyGradeReader` issues SELECTs only. Raw values are mapped per data-model "Legacy mapping": `coursework_grade`, `semester_work_total` -> COURSEWORK; `final_exam_grade`, `semester_final_exam` (S1), `second_semester_final_exam` (S2), `second_round_grade` -> EXAM; `period1_*`, `period2_*` (activities, written, exam) -> PERIOD; `year_end_exam` -> DIPLOMA_EXAM.
- Derived legacy columns (`total_grade`, `letter_grade`, `status`, every `*_total`, grand totals) are never selected, so they cannot be echoed. If legacy history is ever imported (007), totals are recomputed by the 003 engine from the raw values.
- Legacy batch status is shown as a display mapping only (DRAFT -> draft, SUBMITTED_TO_HQ -> branch_approved, HQ_REJECTED -> returned, HQ_APPROVED / FINAL_ARCHIVED -> central_approved). Legacy has no period kind, so it is shown as "غير محدد".
- `grade_logs` is not exposed by 004; the existing `GET /audit/grade-logs` (permission `audit.view`) remains the viewer.
- Legacy rows are keyed by `student_id`, not by enrollment; no join to `student_enrollments` is required for display.

## 4. When may a year switch system

A year is switched only by an explicit, audited decision; there is no automatic switch. Proposed rules:
1. LEGACY -> MARKS is allowed only if the year has no legacy batch in `DRAFT`, `SUBMITTED_TO_HQ` or `HQ_REJECTED` (nothing in flight), the year is not the active year with open assessment periods for legacy entry, and the client has signed the acceptance for that year.
2. Switching never copies or deletes legacy rows; the legacy view of that year stays available read-only after the switch. Marks entered later live only in `marks`.
3. MARKS -> LEGACY is forbidden once any `mark_sheets` row exists for the year (it would orphan approved sheets).
4. Every switch writes `decided_by`, `decided_at`, `note` (reason mandatory) and a protected audit entry; only `super_admin` may do it.
5. Until the switch tooling exists, a switch is a deliberate manual operation by the release owner on a restored copy first, never on production without the per-release approval.

## 5. Historical data

Moving legacy grades into the new model is not done by 004. Feature 007 (historical import) loads them into `marks` with `source=IMPORT`, after the 003 enrollment backfill gives every legacy student an enrollment, using the same mapping table. Until then the read-only view is the only access path.

## 6. Verification (SC-007)

`tests/Feature/Marks/LegacyCoexistenceTest.php` compares row count and SHA-256 of the three legacy tables before and after the backfill migration re-run, after the new GET endpoints, and after hitting the closed legacy write routes. `tests/Feature/Marks/MarksRouteInventoryTest.php` guarantees every `/api/v1/marks/*` route carries the module lock, a `marks.*` permission and a registered isolation test, and that no upload route exists. The release procedure also takes the legacy hashes before and after deploy.

## 7. Decisions needed from the client

- D-1: Confirm the initial split (any year that already has a legacy batch is LEGACY, all others MARKS). In particular, which year is the first one to run on the new system, and whether the current year (if it already has legacy batches) should stay LEGACY or be switched before `marks_entry` is opened.
- D-2: Approve the switch rules in section 4 (nothing in flight, signed acceptance per year, super_admin only, one-way once new sheets exist).
- D-3: Approve that legacy grades of earlier years are imported by feature 007 rather than keyed again, and that until then they are read-only.

Open items (engineering): O-1 DONE: `AcademicYearLifecycleService::create` now records the `MARKS` row; O-2 DONE: `php artisan marks:set-grade-system {year} {MARKS|LEGACY} --reason= --by= [--dry-run]` enforces section 4 (decisions M-5, D-1 = 2026-2027); O-3 the legacy `getGradeSheet` demo fallback that leaks other branches stays unreachable because `grading` stays closed (K-14).
