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
