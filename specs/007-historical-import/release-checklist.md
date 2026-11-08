# 007 historical import - release checklist

Run by the owner on the server. Nothing here is run by the build agents. Record each result in
`research.md` appendix "R3 results" (task T001) before the module is opened.

## Phase 0: production checks (read-only, before any 007 deploy)

All commands below only read. Do not change a setting to make a check pass without a separate decision.

1. Worker and scheduler (O-1). 007 must not depend on either; this only documents the situation.

   ```bash
   systemctl list-units | grep -i -E "queue|worker"
   crontab -l -u www-data 2>/dev/null | grep -i schedule      # or the deploy user that owns the app
   ```

2. PHP extensions (hard requirement, gate G7). Both lines must be printed.

   ```bash
   /usr/local/bin/frankenphp php-cli -m | grep -E "^(zip|xmlreader)$"
   ```

3. Effective upload and execution limits, for the web path and for the CLI.

   ```bash
   /usr/local/bin/frankenphp php-cli -r 'foreach (["upload_max_filesize","post_max_size","max_file_uploads","max_execution_time","memory_limit"] as $k) echo $k, "=", ini_get($k), PHP_EOL;'
   # web path: the same values as the running app sees them (use the app's own diagnostics page or a temporary read-only route; do not leave it in place)
   grep -rn -i -E "request_body|max_size|read_timeout|php_ini|upload" /etc/caddy /etc/frankenphp 2>/dev/null
   ```

   Decision: if `post_max_size` is smaller than the biggest expected file, large files go through the inbox folder
   `storage/app/private/imports/inbox/` (T049) and `import:run`, not through the web upload.

4. Free disk space: at least 3 times the SQLite file plus WAL headroom, on the volume that holds the database and the backups.

   ```bash
   APP=/path/to/academic_system            # the deployed release directory
   ls -l "$APP"/database/database.sqlite*
   df -h "$APP" "$APP"/storage "$APP"/database
   du -sh "$APP"/storage/app/private
   ```

5. Time zone and `systemd-run` for the deploy user (used to run a long `import:run` detached).

   ```bash
   timedatectl | grep -i "time zone"
   date
   sudo -n -l -U "$(whoami)" 2>/dev/null | grep -i systemd-run || echo "systemd-run via sudo: not available"
   systemd-run --user --collect --wait /bin/true && echo "systemd-run --user: ok"
   ```

6. Backup is current (the import approval itself requires a verified backup no older than 1 hour, FR / INTEGRATION 4):

   ```bash
   cd "$APP" && php artisan list | grep -E "iiis:backup-run|iiis:predeploy-backup"
   ls -lt "$APP"/storage/app/private/backups 2>/dev/null | head -5
   ```

## Before the 007 release (code deployed dark)

- 003, 004 and 005 are live (the 007 migrations stop with a message naming the missing table if not).
- The role `hq_studies_exams_office_director` exists (gate G3); the permissions migration stops without it.
- Deploy only with the owner's explicit per-release approval. The module key `historical_import` stays CLOSED.
- After deploy: `php artisan migrate:status | grep 2027_01_05` shows four ran migrations; `import_batches` is empty.

## Opening the module (separate decision, after acceptance)

- Rehearsal import of a small real file on a copy of the production database (never on the live one first).
- Technical review of the batch report by an authorised user; approval and execution are explicit actions.
- A super_admin opens `historical_import` through the audited feature switch. Nothing imports before that.

## Client confirmations still open (do not block Phase 1-2)

- Gender code order in old files (1 = male, 2 = female is a proposal).
- Branch codes 201..320 that match no `branches.exam_center_code` stay inactive until each is linked (C-16).
- Hijri and Gregorian labels of the year table (2018-2019 gap, 1438-1440 shift of the minutes).

## Release order and what the build agents did NOT do (007 final pass)

- Release order: 2.10.0 (005) -> 2.11.0 (006) -> **2.12.0 (007)**. The 2.12.0 changelog entry is `deployed_at = 2027-01-20 12:00:00`; the 006 entry (2.11.0) must carry a `deployed_at` between 2026-12-20 and 2027-01-20. `ReleaseVersionAndSopTest` only checks `version_compare(latest, '2.10.0', '>=')` for the older releases; the new 2.12.0 test also asserts that 2.11.0, when present, is deployed before 2.12.0. If 006 adds its own "latest version" assertions, they must use the same `>=` form.
- Deploy only with the owner's explicit approval per release. The module key `historical_import` stays CLOSED; opening it is a separate audited decision after the rehearsal.
- New in this pass (no new migration): `import:rollback`, `import:verify` (with `--snapshot` and `--compare=`), `import:perf-seed` (refuses production), `ImportFixtureSeeder` (not in DatabaseSeeder), numbering and discrepancy phases, `POST /batches/{id}/rollback`, `GET /batches/{id}/discrepancies[/report]`, `POST /discrepancies/{id}/review`.

### Still to do on the server (T061, T064, T065, T066, T067)

1. T064: `php artisan iiis:rehearse-migration` for the four 2027_01_05 migrations on a restored production copy (times, untouched row counts, provenance columns only added).
2. T061 / G7: run `tests/Load/ImportLoadTest.php` on the reference server with a restored copy: `LOAD_DB=/path/import-load.sqlite LOAD_COPY=1 IMPORT_LOAD_STUDENTS=50000 IMPORT_LOAD_MARKS=500000 php artisan test tests/Load/ImportLoadTest.php` (the file name must contain "load"; results are appended to `docs/studies-exams/load-test-007.md`). Laptop numbers are informational only. SC-006 (a concurrent user process, p95 <= 2x baseline) is NOT measured by the harness: run the 004-style second process against the same file during the run and record it.
3. T065 rehearsal per quickstart section 3: `import:verify 0 --snapshot`, upload, approve, `import:run --execute --until-done` at night, `import:verify <id>`, review discrepancies, `import:rollback`, then `import:verify 0 --compare=<snapshot>` must say identical. The IT officer signs.
4. T066 usability check (SC-011) and T067 gate G7 items: `zip`/`xmlreader`, upload limits or inbox path, free disk >= 3x DB, load run recorded, module CLOSED, year table corrected, C-1 exception recorded in the release notes.

### Open client questions (defaults are configurable, nothing blocks)

| Question | Default now | Where |
|---|---|---|
| `academic_status` of a student created by an import | `GRADUATED` | `config/import.php` `new_student_status` |
| Separate approver (not the uploader) | on | `require_separate_approver` |
| Level 3 term to period mapping | S1 -> P1_COURSEWORK, S2/ANNUAL -> P2_COURSEWORK, exam -> DIPLOMA_FINAL | `MarkCommitter::periods` |
| Unknown `official_result` text | no result stored, warned (`W_RESULT_UNMAPPED`), text kept in the staged row | `ResultCommitter::outcome` |
| Blank `annual_status` | `ENROLLED` | `EnrollmentCommitter` |
| Numbering year for new academic numbers | `2026-2027` | `numbering_year_label` |
| Re-upload of the same people after a rollback | the voided student still holds its unique national id, so those rows fail with a conflict until a decision is taken (revive the voided row, or new identity) | open |
