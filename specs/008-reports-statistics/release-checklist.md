# 008 reports and statistics - release checklist (changelog 2.13.0)

Run by the owner on the server. Nothing here is run by the build agents. The module `reports_statistics` stays CLOSED
after the deploy until every gate below is recorded in `quickstart.md` ("Reference numbers" and "Rehearsal results").

## Gate G8 prerequisites

1. 005 (results) is live and the live site has centrally approved results for at least one year.
2. Order of releases: 2.10.0 (005) -> 2.11.0 (006) -> 2.12.0 (007) -> 2.13.0 (008). `SystemChangelogSeeder` is run by `deploy.ps1`.
3. A fresh `PREDEPLOY` backup exists. Rollback is the backup, never `migrate:rollback` (the four 008 migrations refuse `down()` with data).

## Server items (cannot be done by the build agents)

1. Migration rehearsal on a restored copy of production (T050):

   ```bash
   php artisan iiis:rehearse-migration            # migrations 2027_01_15_000001 .. 000004 only
   ```

   Record: time of the index creation on the large `enrollment_results` / `subject_results` tables, and that re-running is a no-op.

2. First build of the aggregates and the proof that they match the live data (SC-002):

   ```bash
   time php artisan reports:rebuild-aggregates --all
   time php artisan reports:verify-aggregates --all      # must print zero differences and exit 0
   ```

3. Benchmark on a COPY (never on live data; `reports:bench --seed` writes synthetic rows and refuses `APP_ENV=production`):

   ```bash
   DB_DATABASE=/path/to/copy-or-perf.sqlite php artisan reports:bench --seed
   ```

   Targets (config `reports.bench_target_ms`, internal / acceptance ceiling): comparison 1500 / 10000 ms, branch report 500 / 3000 ms,
   export 20000 ms. If a ceiling is missed, read the plans (`IndexUsageTest`), add indexes, measure again (decision gate D14).

4. Scheduler (O-1): the Laravel scheduler must be running every minute (cron `schedule:run`). Confirm `reports:rebuild-aggregates --stale`
   runs every five minutes and `reports:verify-aggregates` nightly:

   ```bash
   php artisan schedule:list | grep reports
   ```

   No queue worker is needed for 008.

5. PDF: shown only when `documents.renderer = mpdf` (feature 006 spike passed on the production binary, FrankenPHP `-gnu` build). Until
   then users get Excel and a printable page. Check once the renderer is switched: export one report as PDF and open it.

6. Permissions: the 12 `reports.*` codes exist; `hq_studies_exams_office_director` holds all but `reports.stats.periodic.submit`;
   `hq_documents_unit_head` holds `reports.stats.lists` + `reports.export`; branch manager / exams officer do not hold
   `reports.stats.comparison`, `reports.view_preliminary`, `reports.settings.manage`.

7. Settings screen: confirm `outlier_threshold`, `export_row_cap`, `periodic_due_days` (defaults 30 / 20000 / 30) and that a change is audited
   (`REPORT_SETTING_CHANGED`).

8. Policy per year: `policy.reports.top_students_count` and `policy.reports.tie_mode` are set for every year that will be reported (the report
   states which value it used and warns when a year has no published rule set).

## Client answers to record before opening

- C-2 tie style (dense 1,2,2,3 is the default; competition and exact-N are selectable per year policy).
- C-20 outlier threshold (30 percentage points by default).
- K-2 pass-rate formula applied: passed / (passed + failed) (INTEGRATION section 17). Confirm the printed wording with the client.

## Opening

Only the super admin opens `reports_statistics`, with a written reason (audited), after the items above are recorded.
Manual scenario: `quickstart.md` section 4, then `php artisan test --filter=Reports`.
