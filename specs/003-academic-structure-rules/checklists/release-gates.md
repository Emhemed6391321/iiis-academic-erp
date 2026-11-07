# Release gates (T131) - feature 003 (target 2.8.0)

Source of truth: `docs/studies-exams/INTEGRATION.md` (release order table, ops prerequisites O-1..O-3, risk K-10) and `plan.md` (R-3).
Every box must be ticked by the person who deploys, with the date and a note, BEFORE the release. Nothing here is done by the code.

Hard rule: no deploy, push or server change without explicit per-release approval from the owner. No server data is ever deleted.

## A. Prerequisites that must already be live

- [ ] **001 live** (2.6.0): `AuditLedger`, `DeletionGuard`, `AppendOnlyGuard`, `SerialNumberAllocator` are on the server.
- [ ] A **fresh, verified `PREDEPLOY` backup** exists (taken just before this release, restore-checked: `iiis:backup-run` / `iiis:predeploy-backup`, verified with the 001 restore command).
- [ ] **002 live** (2.7.0): the role `hq_studies_exams_office_director` exists on the server (gate **G3**). A missing director role makes migration 13 fail; do not work around it.
- [ ] `registration.enforce_branch_approval_permission` is **untouched** (still `0`). 003 never writes this setting.

## B. Rehearsal (T129, done by the coordinator on a restored production backup)

- [ ] `iiis:rehearse-migration` / restore of the latest backup into a scratch database passed.
- [ ] Each of the 13 `2026_11_20_*` migrations ran in **under 30 s**; the enrollment backfill in **under 60 s**.
- [ ] `academic:snapshot-counts` before and after, then `academic:diff-counts`: `students`, `student_grades`, `grade_batches`, `grade_logs`, `courses`, `branches`, `users` identical in count and hash (SC-008); only the allowed tables grew.
- [ ] A second `migrate`, a second `enrollments:backfill` (0 created) and a second branch-code seed (0 changes) changed nothing.
- [ ] `academic:verify-links`, `rules:verify` and `academic:review-report` all ran; the report was read by hand (years without a label, courses without a subject link, branches without an exam code) and every open review item has an owner.
- [ ] Output saved under `specs/003-academic-structure-rules/checklists/rehearsal-YYYYMMDD.md`.

## C. Content safety

- [ ] **No rule pack is published automatically.** After the migrations every rule version is a DRAFT; publishing is a manual act of the studies office (`rules.publish`). Check: no `rule_set_versions` row has status `PUBLISHED` or `FROZEN` right after the deploy, unless the office published it.
- [ ] No assessment period other than `REGISTRATION` is active for a year without a published rule version (`academic:verify-links` check 5).
- [ ] Legacy `window_type` values on existing operational windows are unchanged (only `period_key`, `level_scope`, `sort_order` were added).

## D. Operations

- [ ] **O-1 scheduler running**: `schedule:run` (cron or equivalent) is confirmed running on the VPS. The nightly `enrollments:backfill --since` safety net, the 02:00 backup and the 03:30 `audit:verify-chain` depend on it.
- [ ] **K-10 legacy rollover**: the legacy `executeStudentProgression` / year rollover is **not run** between the 003 deploy and the 005 deploy unless the flag `academic.enrollment_ledger_on_promotion` is on. Client decision M-12: the flag is ON by default (migration 2026_11_20_000011 seeds `'1'`, and a missing row counts as ON; an explicit `'0'` turns the hook off). The migration was not deployed before the decision. Tell the studies office in writing that the yearly rollover now writes the enrollment ledger.
- [ ] **R-3 timing**: deploy **outside peak hours** (branches entering data). SQLite has a single writer; the backfill holds short transactions of at most 200 students, and `database is locked` retries are expected only briefly.
- [ ] The release has its changelog entry (`SystemChangelogSeeder`) and its SOP directory entry (`procedures.blade.php`); the deploy script seeds them.
- [ ] Rollback plan: restore the `PREDEPLOY` backup. Migrations never drop columns or data, so a code rollback alone leaves the added columns in place harmlessly.

## E. Automated guards (green on the release commit)

- [ ] Full `php artisan test` passes (0 failed).
- [ ] `ModuleCoexistenceTest`, `RouteWalkPermissionAndIsolationTest`, `MigrationsAreAdditiveAndPortableTest`, `AuditCoverageTest`, `VerifyLinksCommandTest` pass.
- [ ] Optional local timing run: `php artisan test --group=performance` (skipped automatically when `CI` is set).

## F. After the deploy

- [ ] `php artisan migrate --force` output shows the 13 migrations once; `php artisan academic:verify-links` exits 0 on the server.
- [ ] Closed modules (`grading`, `study_and_exams`, `transcripts`, `batch_print`) still answer 423; the academic screens open for authorized roles only (FR-074).
- [ ] **Scheduler on the server**: production cron today runs backups only. The nightly `enrollments:backfill --since` (01:30) and other scheduled jobs run only if `* * * * * php artisan schedule:run` is installed. Decide and install at deploy time (user action).
