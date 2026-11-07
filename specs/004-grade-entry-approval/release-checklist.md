# Feature 004 release checklist (grade entry and staged approval)

Release: **2.9.0**. Module key: `marks_entry`. The module ships **closed** and stays closed until the general manager opens it (see "Module stays closed" below). Nothing here authorises a deploy; every release needs explicit per-release approval.

Legend: `[ ]` open, `[x]` done and evidenced. Nothing below is ticked yet except what the code already proves.

## 1. Gate G4 (INTEGRATION section 7)

- [ ] Feature 001 is live on the target server (`AuditLedger::record/recordMany`, `SerialNumberAllocator`, `AppendOnlyGuard`, `DeletionGuard`).
- [ ] Feature 002 is live (role `hq_studies_exams_office_director`, administrative request types).
- [ ] Feature 003 is live (rule packs, assessment periods, enrollments, branch exam codes 201 to 320).
- [x] `tests/Feature/Marks/PrerequisiteContractsTest.php` is green (symbols and signatures of 001 to 003 exist as INTEGRATION says).
- [x] `tests/Feature/Marks/FeatureSwitchTest.php` is green (fail-closed switch: no row, bad JSON or a database error means closed).
- [ ] Load-test report attached (T095, see section 4).
- [ ] At least one PUBLISHED rule-set version exists for the target academic year (needed to OPEN a sheet; without it sheet creation refuses).
- [ ] Verified predeploy backup of the database and the encrypted documents vault exists and was restored once on a scratch copy.

## 2. Module stays closed until the client opens it

- [ ] Deploy leaves `marks_entry` closed (no `modules.feature_switches` row, or `marks_entry` not `true`). Confirm: sidebar shows no «رصد الدرجات والاعتماد» group and `/marks/*` returns the closed-module response.
- [ ] Client acceptance is signed (quickstart T102 passed on the restored copy, SC-001 and SC-009 timings recorded).
- [ ] Only then the general manager (super_admin) opens it: `PUT /api/v1/system/feature-switches/marks_entry` with `{"open": true, "reason": "..."}`; the audit entry is checked.
- [ ] Roles verified after the permissions migration ran on the live database: `branch_manager`, `branch_exams_officer`, `hq_exams_director`, `hq_studies_exams_office_director`, super_admin hold exactly the marks.* grants of `2026_12_01_000005_seed_marks_permissions_and_roles` (a past release found live role permissions drifted when a migration had not run).
- [ ] Rollback plan understood: restore the predeploy backup per `docs/ops/restore-runbook.md`; never `php artisan migrate:rollback`.

## 3. Open client decisions (need an answer before or at opening)

Resolved and already implemented (INTEGRATION section 14): M-1 (HQ may approve any branch's sheet), M-2 (blocking counter in attendance days), M-3 (automatic roster sync on opening), M-4 (signatories: department head and branch director). They are not repeated below.

From `specs/004-grade-entry-approval/legacy-ownership-plan.md`:

- [ ] **D-1** Confirm the initial year split (a year with a legacy batch is LEGACY, all others MARKS); which year is the first on the new system, and whether the current year stays LEGACY or is switched before `marks_entry` opens.
- [ ] **D-2** Approve the switch rules (nothing in flight, signed acceptance per year, super_admin only, one-way once new sheets exist).
- [ ] **D-3** Approve that legacy grades of earlier years are imported by feature 007 rather than keyed again, and are read-only until then.

Additional open points raised during the build:

- [ ] **C-8** Grade-3 coursework split between periods P1 and P2 is unknown, so no per-period cap is applied (INTEGRATION C-8 unchanged). Client to supply the caps or confirm none.
- [ ] **Section-scoped rosters** Whether a section (department) user may see and enter only their own section's students, or the whole sheet.
- [ ] **Diploma level for central seats** Which study level the centrally generated diploma seat numbers and the diploma sheets belong to.
- [ ] **`{year}` digits** How many digits `{year}` takes in a seat-number pattern (two or four) and whether it is the Gregorian or the academic-year start.
- [ ] **Unlock after period close** Whether a single-cell unlock may be granted and edited after its assessment period has closed (today the period gate applies; only a super_admin override is audited).
- [ ] **Branch managers and cell history** Whether branch managers (not only the head of studies and exams and the general manager) may see the per-cell history; today it needs `marks.audit_view`, which branch roles do not hold.
- [ ] **SHEET_OPENED audit** Whether opening a sheet (not only editing or approving) must be written to the audit ledger; today it is not an audited event.

## 4. Load-test gate (T095) on a restored production copy

- [ ] T092 to T094 harness is built (`tests/Load`), runs against a restored backup copy, never the live server.
- [ ] S1 sustained: 46 users for 10 minutes, p95 save at most 1.5 s, p99 at most 3 s, 0% errors, busy retries at most 2%.
- [ ] S2 burst and the other scenarios pass their thresholds; oracle compares 100% of cells; `audit:verify-chain` passes; audit entries equal changed cells; seat uniqueness holds.
- [ ] Report saved under the feature folder with p50/p95/p99, retry counts, WAL size.
- [ ] If S2 fails after tuning, the documented PostgreSQL decision gate (plan R5.7) is triggered; that is not a release.

## 5. Migration rehearsal (T097)

- [ ] Restored production backup used; baseline counts and SHA-256 for `grade_batches, student_grades, grade_logs, system_audit_trails, students, courses` recorded.
- [ ] `php artisan migrate --pretend` reviewed (8 additive migrations: marks core tables, unlock requests, seat and confidential tables, academic-year grade systems, permissions and roles seed, default seat patterns, branch-manager audit grant `2026_12_01_000007`, nullable `subject_rules.max_period` column `2026_12_01_000008`).
- [ ] `php artisan migrate` run twice (second run is a no-op), under 30 seconds.
- [ ] Counts and hashes of the legacy tables are identical afterwards (legacy grades untouched).

## 6. Quickstart (T102)

- [ ] `specs/004-grade-entry-approval/quickstart.md` steps 1 to 8 executed on the restored copy, including the manual SC-001 timing (40-student sheet entered, saved and review-printed in under 10 minutes) and SC-009.

## 7. Server scheduler

- [ ] The server runs the Laravel scheduler (one cron line for `php artisan schedule:run`); 004 itself adds no new scheduled job, but the 003 nightly enrollment backfill (01:30) depends on it. Decision taken at deploy and recorded.

## 7a. Grade system of 2026-2027 (client decision M-5, legacy-ownership-plan section 4)

The first year on the new marks system is 2026-2027. The operator switches it through the audited command BEFORE `marks_entry` is opened, on a restored copy first and on production only with the per-release approval. The command never copies or deletes legacy rows and writes the year row plus a ledger entry (`ACADEMIC_YEAR_GRADE_SYSTEM_SET`) with the reason.

- [ ] Dry run first (writes nothing; lists any draft, submitted or rejected legacy batch that blocks the switch):
  `php artisan marks:set-grade-system 2026-2027 MARKS --reason="بدء العام الدراسي 2026-2027 على نظام رصد الدرجات الجديد" --by=<super_admin email or id> --dry-run`
- [ ] If it lists legacy batches, finish them (approve or reject and archive) in the old screens, then repeat the dry run until it reports that the switch can be executed.
- [ ] Real run (same command without `--dry-run`):
  `php artisan marks:set-grade-system 2026-2027 MARKS --reason="بدء العام الدراسي 2026-2027 على نظام رصد الدرجات الجديد" --by=<super_admin email or id>`
- [ ] Verify: `academic_year_grade_systems` shows `MARKS` for 2026-2027 with `decided_by`, `decided_at` and the note; the audit viewer shows the `ACADEMIC_YEAR_GRADE_SYSTEM_SET` entry; legacy table counts and SHA-256 (`grade_batches, student_grades, grade_logs`) are identical before and after.
- [ ] Earlier years stay `LEGACY` (read-only, imported later by feature 007). `MARKS -> LEGACY` is refused once any sheet exists for the year.
- [ ] Head of studies and exams enters the period caps of grade 3 per subject (column «حد الفترة الدورية» in the rule editor) before the first P1/P2 sheet is opened; until then cells fall back to the coursework maximum and the validator warns.

## 8. Release hygiene

- [x] Changelog 2.9.0 added (T098) and SOP entries SOP-MRK-01 to SOP-MRK-09 added (T099).
- [x] `ReleaseVersionAndSopTest` expects 2.9.0 and the SOP codes (T100).
- [ ] Full test suite green on the release commit; `PerformanceBudgetTest` re-run alone if it flakes under load.
- [ ] No deploy, push or server change without explicit per-release approval.
