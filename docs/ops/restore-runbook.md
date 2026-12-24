# Restore runbook (pre-deploy snapshot)

Snapshots live in `/var/backups/iiis_erp/predeploy/` (`predeploy_<YYYYmmdd_His>.sqlite` + `.manifest.json` with sha256, row counts, git sha). Vault files are never re-archived: they live in the write-only mirror `storage/app/backups/vault_mirror` and are never deleted.
Server facts: PHP = `/usr/local/bin/frankenphp php-cli`, service `iiis-erp.service`, app dir `/var/www/iiis_erp`, live database = the file `academic_system` in that dir. The service runs as `iiis` once `docs/ops/live-service-account.sh apply` has been run (root before that); code and `.env` are then read-only for it, and after editing `.env` restart the service. From then on run artisan by hand as that account: `cd /var/www/iiis_erp && runuser -u iiis -- /usr/local/bin/frankenphp php-cli artisan ...`; after running it as root, `chown -R iiis:iiis /var/www/iiis_erp/storage`.

When to use: `deploy.ps1` printed "DEPLOY FAILED ... Service NOT restarted" at stage migrate/seed/caches and the database is half-migrated. Nothing is restored automatically.

1. Do not restart the service. `systemctl stop iiis-erp.service` (if it is still running old code, stop it to freeze writes).
2. Identify the snapshot printed by the deploy (`Predeploy snapshot: ...`) and read its manifest.
3. Verify it: `sha256sum <snapshot>` must equal `db_sha256` in the manifest; `sqlite3 <snapshot> 'PRAGMA integrity_check'` must print `ok`.
4. Keep the damaged DB for analysis: `cp /var/www/iiis_erp/academic_system /var/backups/iiis_erp/broken_$(date +%Y%m%d_%H%M%S).sqlite` (also `-wal`/`-shm` if present).
5. Restore: `cp <snapshot> /var/www/iiis_erp/academic_system` and delete stale `academic_system-wal` / `-shm`, then, if the account `iiis` exists, `chown iiis:iiis /var/www/iiis_erp/academic_system`.
6. Return the code to the previous release: `cd /var/www/iiis_erp && git reset --hard <PREV_HEAD printed by the deploy>` (only after step 5; the server tree is clean by contract).
7. If `composer.lock` changed in that range: `COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-scripts --optimize-autoloader && /usr/local/bin/frankenphp php-cli artisan package:discover`.
8. Vault files: nothing to restore for a failed deploy (migrations do not touch them). After a disaster, rebuild from the mirror with `iiis:backup-restore` (manifest-driven) or `rsync -a storage/app/backups/vault_mirror/primary/ storage/app/private/secure_vault/`.
9. Clear caches and start: `artisan view:clear route:clear cache:clear config:clear`, `systemctl start iiis-erp.service`.
10. Smoke test: log in, open a student file, `artisan migrate:status`. Fix the failing migration locally, then deploy again.

Expected time: under 15 minutes.

## Restore from the full copy on a new server

The file `IIIS_BACKUP_..._FULL.tar` (button «نسخة كاملة إلى جهازي») holds `encrypted/<backup>.enc` and `vault_mirror/`. It opens only with the `APP_KEY` of the lost server (or its backup key), which must be kept elsewhere.

1. Install the application with the old `APP_KEY` in `.env`, then in `storage/app/backups`: `tar -xf IIIS_BACKUP_..._FULL.tar`.
2. Decrypt: a PHP file that boots Laravel and calls `App\Services\EnterpriseBackupService::decryptFile('<path>.enc', '/root/payload.zip')`; then `unzip payload.zip -d payload`.
3. Database: with the service stopped, copy `payload/database/database_*.sqlite` over the live database file (step 5 above).
4. Files: copy `payload/storage_files/public/` to `storage/app/public/`, and the student documents with step 8 above (`primary` to `storage/app/private/secure_vault`, `legacy`, if present, to `storage/app/secure_vault`).
5. Ownership, caches, start and smoke test: steps 5, 9 and 10 above. Open one student document to confirm the key.

Local drill, 2026-12-19, on a copy of the live database (20 MB): a snapshot was taken with `iiis:predeploy-backup --db-only`, the copy was damaged on purpose (half the marks deleted, a table dropped, a stray column added), then steps 2 to 5, 9 (caches) and 10 (migration status, row counts, `audit:verify-chain`) were followed. All rows came back, the audit chain was intact, 17 seconds in total. Not covered: stopping and starting the service, returning the code, composer, file ownership, vault files and logging in. The drill on a server (T039) is still open.

## Rollback of the 2.6.0 safety foundation itself

Use only when the feature misbehaves; restoring data from the snapshot (steps above) is needed only if a migration itself corrupted data. Additive columns and tables stay in place (harmless).

- Code: `git revert` the release commit(s) of 2.6.0, then redeploy. Do not `git reset --hard` past a release whose migrations already ran without restoring the matching snapshot.
- Append-only triggers: `php artisan tinker --execute="App\Services\Safety\AppendOnlyGuard::remove();"` removes the triggers on `system_audit_trails` / `grade_logs`. Record the action in the incident notes; reinstall by running the guard install (migration) again once fixed.
- Branch scopes: remove the `addGlobalScope` lines added by US6 (a single commit) if a scope blocks a legitimate view.
- Local QR: set `config('qr.enabled')` to false (`config/qr.php`); the student card falls back to the textual number.
- Legacy vault migration: `iiis:vault-migrate-legacy` never deletes originals; undo a pass with `--rollback=<csv>`. `--finalize` (original removal) is deferred and refuses to run in 2.6.0, so there is nothing to undo there.
- Data: restore from the pre-deploy snapshot with the steps above only if migrations misbehaved.

## Rollback of the 2.7.0 registration fixes (feature 002, T095)

Use when a 2.7.0 behaviour misbehaves in production. Nothing here restores deleted data, because 2.7.0 deletes nothing. Migrations are additive and stay in place.

1. **Wizard UI (old tabs return)**: in `resources/views/dashboard/sections/students.blade.php` remove the 002 includes `dashboard.partials.registration_stepper`, `dashboard.partials.registration_drafts`, `dashboard.partials.registration_review` and `dashboard.partials.registration_footer`. In `resources/views/dashboard/modals/scripts.blade.php` remove the mixin lines `...window.registrationWizardMixin()` and `...window.centralRequestsMixin()`. Defaults fixes (no default birth date, mandatory mother name) stay in place.
2. **Approval permission without deploy**: set `registration.enforce_branch_approval_permission` to `0` (the release default). Branch users keep approving as before.
3. **Legacy request number without deploy**: set `registration.legacy_request_number_enabled` to `1` only if a branch still needs the removed «رقم طلب الاعتماد» field. Only approved, unconsumed, unlinked legacy requests are accepted.
4. **Hard 403 for late registration**: re-add the `check.window:REGISTRATION` middleware to `POST /students` in `routes/api.php` (currently `academic.year.active` and `permission:students.create` only). Late or closed registrations then return 403 again instead of routing to an exceptional request.
5. **Requirements**: restore the previous requirements JSON from the ledger old value of the `REGISTRATION_REQUIREMENTS_CHANGED` entry (settings screen, or a direct update of that setting).
6. **Deadline alerts**: remove the cron line from the server crontab if it was added. Banners are computed live and need no rollback.
7. **Backfilled requests**: the migration `2026_11_12_000007_backfill_pending_registration_requests` created one `administrative_requests` row per `PENDING_HQ` student that lacked one. These rows are identifiable by `payload.backfilled = true`. Do not delete them: decisions reference them. Reject or decide them through the central queue if the student should not stay pending.
8. **Full restore**: only from the 001 pre-deploy snapshot, using the steps above in this runbook. Do this only if a 2.7.0 migration itself corrupted data.
