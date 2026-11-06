# Contract: Artisan commands and `deploy.ps1`

Invocation on the server: `/usr/local/bin/frankenphp php-cli artisan <command>`; locally `php artisan <command>`.

## 1. `iiis:predeploy-backup`

```
iiis:predeploy-backup {--release=} {--db-only} {--no-prune} {--json}
```
- Exit `0`: snapshot verified and recorded. Exit `1`: any failure (message in Arabic on stderr, nothing partial left behind).
- Output (`--json`): `{ok, ledger_id, db_file, db_sha256, db_size_bytes, files_dir, rows:{...}, integrity:"ok", free_space_bytes, pruned:[...]}`.
- Side effects: file(s) under `BACKUP_PREDEPLOY_DIR`, `backups_ledger` row (`kind=PREDEPLOY`), audit row `PREDEPLOY_BACKUP_CREATED` / `PREDEPLOY_BACKUP_FAILED`.
- Failure modes (each tested): free space too low; `VACUUM INTO` failure; `integrity_check` != ok; checksum write failure; target dir not writable.

## 2. `iiis:rehearse-migration`

```
iiis:rehearse-migration {--from-file=} {--from-ledger=} {--latest-predeploy} {--live-copy} {--with-seeders} {--keep} {--json}
```
- Exactly one source option required (`--live-copy` = make a `VACUUM INTO` copy of the live database first). Source is copied; the live database and the dev database are never opened for writing.
- Exit `0`: no pending migrations ("nothing to rehearse") or all checks passed. Exit `1`: migration exception (names the migration), a table lost rows, integrity/foreign-key/audit-chain check failed.
- Report fields: `ok, source, started_at, finished_at, pending_migrations[], failed_migration?, tables:{name:{before,after,delta,expected_growth}}, integrity, foreign_key_violations, audit_chain:{intact,count,broken_id?}, seeders_run[]`.

## 3. `audit:verify-chain`

```
audit:verify-chain {--connection=} {--from-seq=} {--chunk=2000} {--json}
```
- Exit `0` intact: prints `السلسلة سليمة: N سجل (legacy L, v2 V)`. Exit `1` broken: prints first broken record `id`, `created_at`, `reason` (`PREV_MISMATCH|HASH_MISMATCH|SEQ_GAP|MISSING_FIELD`). Streams in chunks; shows a progress bar on TTY.
- Scheduled daily 03:30; failure -> `Log::critical` + `SystemErrorLog` row + ledger `AUDIT_CHAIN_BROKEN`.

## 4. `iiis:vault-migrate-legacy`

```
iiis:vault-migrate-legacy {--dry-run} {--apply} {--limit=200} {--from-id=0} {--finalize=} {--rollback=}
```
- Default is a DRY RUN (reports only). `--apply` performs the pass: copies up to `--limit` students' legacy files (photo/signature/medical) to the vault, writes `storage/app/vault-migration/<ts>.csv`, keeps originals.
- `--finalize=<csv>`: **DEFERRED** - refuses with "deferred, requires explicit approval" (exit 1); originals are never deleted in 2.6.0.
- `--rollback=<csv>`: restores previous column values; originals are untouched.
- Exit `1` if any file failed (the rest are still processed and listed).

## 5. Existing commands touched

- `app:reset-branches`, `app:prepare-production-launch`: unchanged flags; internally run destructive work inside `AppendOnlyGuard::suspended()` after the existing confirmation. `DestructiveCommandsGuardTest` extended: both still refuse without `--allow-production` + typed DB name, and triggers are re-installed afterwards.
- `iiis:backup-run`: also archives `storage/app/private` (vault) - see research §2.
- `windows:initialize-missing`: unchanged.

## 6. `deploy.ps1` contract

Parameters (all optional): `-msg`, `-PullBackup` (download newest snapshot after success to `storage/app/rehearsal/`), `-SkipRehearsal` (logged loudly; only for hot fixes with no migrations), `-Maintenance` (artisan down/up around backup+migrate), `-DbOnly` (passes `--db-only`).

Sequence (any non-zero exit stops the script and prints the Arabic reason):

1. Existing checks (branch must be `main`, commit/push, server tree clean).
2. **[remote A]** `git pull --ff-only origin main`; compute `composerChanged = (git diff --name-only ORIG_HEAD HEAD -- composer.lock)`; if changed: verify composer exists, run `composer install --no-dev --optimize-autoloader --no-interaction`.
3. **[remote B]** `artisan migrate:status --pending` (count). If pending > 0 and not `-SkipRehearsal`: `iiis:rehearse-migration --live-copy --with-seeders` (command makes its own `VACUUM INTO` copy when none is given). Fail -> stop; live DB untouched.
4. **[remote B]** `iiis:predeploy-backup --release=<msg> [--db-only]`. Fail -> stop (before migrate).
5. **[remote C]** `[artisan down]` -> `migrate --force` -> `db:seed SystemChangelogSeeder` -> `db:seed OfficialSignatoriesSeeder` -> `view:clear route:clear cache:clear config:clear` -> `systemctl restart iiis-erp.service` -> `[artisan up]`.
6. On failure in step 5: print snapshot path + sidecar manifest + "restore: see docs/ops/restore-runbook.md", **do not restart the service**, leave maintenance mode ON if `-Maintenance` was used, exit 1.
7. On success with `-PullBackup`: `scp` the snapshot + manifest to the developer machine.

Environment variables read on the server (`.env`): `BACKUP_PREDEPLOY_DIR`, `BACKUP_PREDEPLOY_KEEP`, `DOCUMENT_SIGNATURE_KEY` (unchanged).
