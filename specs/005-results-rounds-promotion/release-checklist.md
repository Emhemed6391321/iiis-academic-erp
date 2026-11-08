# Release checklist - feature 005 (version 2.10.0)

Gate G5. Items marked **(user/server)** cannot be done from the development branch: they need a production backup, the server, or the client.

## 1. Order and gates

- [ ] Feature 004 (marks, release 2.9.0) is live on the server first. 005 reads approved 004 marks and uses its single-cell unlock for appeals.
- [ ] Full suite green on the release branch (`php artisan test`), plus `--filter="Results|Rollover"`, `ReleaseVersionAndSopTest`, `DashboardViewsDivBalanceTest`, `ResultsRouteInventoryTest`, the contract tests.
- [ ] Legacy-guard test green (`tests/Feature/Rollover/LegacyRolloverGuardTest.php`) and backup-accessor test green (`RolloverStartPreconditionsTest`).
- [ ] Predeploy backup taken (`PredeployBackupCommand`, PREDEPLOY tag). Rollback = restore that backup per `docs/ops/restore-runbook.md`; never `migrate:rollback`.
- [ ] Changelog 2.10.0 and SOP-RES-01..08 are in the release (seeded by `deploy.ps1` on the server).

## 2. Migrations (10 files: 2026_12_10_000001..000008, 2026_12_11_000001, 2026_12_12_000001)

- [ ] **(user/server)** Migration rehearsal on a restored copy of a production backup (T099): baseline fingerprints + `PRAGMA integrity_check` / `foreign_key_check`; `migrate --pretend`; `migrate` twice; permissions present on `super_admin`; fingerprints unchanged; keep the report with the release.
- [ ] **(user/server)** Rollover kill-and-resume rehearsal (T100) on the restored copy: 3 branches x 500 enrollments, SIGKILL mid-run, re-run, no duplicates, reconciliation balances, source fingerprints identical, time < 5 min (target < 60 s), `rollover:revert` before activity, restore of the pre-run backup. Save `rehearsal-report-<date>.md`.
- [ ] **(user/server)** Backup accessor against a real 001 ledger row (T101): rollover refuses without a verified backup <= 24 h.
- [ ] After migrate: `rollover_v2` setting seeded ON (legacy yearly progression answers 410 only after the module is opened).

## 3. Scheduler (routes/console.php) - needs the server cron entry for `schedule:run`

- [ ] `enrollments:backfill --since="3 days ago"` daily 01:30.
- [ ] `rollover:warn-overdue` daily 07:00.
- [ ] `results:close-intisab-renewals` daily 07:30.
- [ ] Confirm `php artisan schedule:list` on the server shows all three.

## 4. Module stays closed

- [ ] After deploy the module `results_rollover` ("النتائج والترحيل السنوي") is CLOSED; the sidebar group «النتائج والترفيع» is hidden and all pages/APIs answer MODULE_CLOSED.
- [ ] Only the general manager opens it, with a written reason, after acceptance; until then the legacy yearly progression keeps working.
- [ ] **(user)** Quickstart steps 1-13 on the restored copy (T106) before opening.

## 5. Open client questions

From INTEGRATION section 14 and the implementation reports (decisions M-1..M-22 are settled; M-23/M-24 are being implemented on a separate branch):

- [ ] C-3 appeal day counting: the policy offers ANNOUNCEMENT_IS_DAY_1 / NEXT_DAY / WORKING_DAYS; the client must choose per year (no default).
- [ ] WORKING_DAYS definition: which days are the weekend (central `weekend_days` setting) and which official holidays count; confirm both sources.
- [ ] C-10/C-11 excused-absence route (second round vs special exam) and absence limits per enrollment type: confirm the year-policy values.
- [ ] C-13 Intisab minimum age: effective year of the rule.
- [ ] C-17 history of consecutive fails before the system (pre-system years): how they count toward the two-consecutive-fails flag.
- [ ] Second round `fail_outcome`: what exactly an INCOMPLETE subject (no stored result) means for the year outcome.
- [ ] Recompute-version policy at approval: whether a rule-set version change after computation forces a recompute before central approval.
- [ ] Intisab renewal window: confirm the final M-23 wording (counted from the start of the new year's registration period; one date for all branches; no auto-expiry when that period has no start date) and M-24 (HQ may also confirm for any branch) once that branch is merged.
- [ ] Default number of Intisab renewal days per year (`enrollment_changes.intisab_renewal_days`): no default in code; the head of studies & exams must set it for each year.

## 6. Task status (Phase 10)

T097, T098, T102, T103, T104, T105 done in code/docs. T099, T100, T101 (rehearsal part) and T106 (quickstart on a restored copy) are **(user/server)**.
