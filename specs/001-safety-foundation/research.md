> **Aligned with INTEGRATION.md** (2026-11-06) - `SerialNumberAllocator` gains `issueInt` and `withRetry`; `AuditLedger` gains `recordMany`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Research: Safety Foundation (Phase 0)

All findings below come from reading the code at `b6a5dc4` (file:line references are to that tree). No `[NEEDS CLARIFICATION]` remained after the spec Clarifications session.

## 1. Backup before `migrate --force`

**Current state**: `deploy.ps1` runs one chained SSH command `git pull --ff-only && artisan migrate --force && db:seed ... && ... && systemctl restart` (deploy.ps1 "remoteCmd"). No backup, no `composer install`. The nightly `iiis:backup-run` (routes/console.php, 02:00) uses `EnterpriseBackupService::createBackup()`.

**Decision**: add a dedicated, fast, verifiable snapshot service `PredeployBackupService` + command `iiis:predeploy-backup`, called by `deploy.ps1` *after* `git pull` (so the command exists on the first deploy of this feature) and *before* `migrate`.

What it does, in order:
1. Preflight: free space on the backup volume >= `2 x db_size + files_size` (fails with Arabic message otherwise; `--db-only` is an explicit, logged override).
2. DB snapshot: `VACUUM INTO '<dir>/predeploy_<UTC>_<sha7>.sqlite'` through the same PDO connection (same technique as `EnterpriseBackupService::dumpDatabase`, which already proves it works with WAL). It is transactionally consistent without stopping writers.
3. Verify: open the snapshot read-only, `PRAGMA integrity_check` must return `ok`, `PRAGMA foreign_key_check` is recorded (not fatal: prod drift), count rows of the key tables (students, student_grades, grade_logs, system_audit_trails, administrative_requests/decisions, document_verifications, student_documents) into a sidecar `.manifest.json`, then `sha256_file`.
4. Files: `rsync -a --link-dest=<previous snapshot>` of `storage/app/private` (vault + docs) and `storage/app/public` into `<dir>/files_<UTC>/` (hard-linked, so near-zero cost after the first run). If `rsync` is missing the command falls back to a plain recursive copy only when the tree is < 1 GB, otherwise it fails.
5. Ledger: insert into `backups_ledger` with `kind='PREDEPLOY'` (new additive column, see data-model). **Important**: `backups_ledger.type` and `status` are Laravel `enum` columns, which SQLite implements as `CHECK` constraints, so `'deploy'` cannot be inserted without rebuilding the table. We keep `type='manual'`, `status='completed'` and distinguish with `kind`.
6. Retention: keep the newest `BACKUP_PREDEPLOY_KEEP` (default 10, minimum enforced 5) snapshots; never delete when only one exists; pruning only touches `kind='PREDEPLOY'` rows so the 7/4/monthly policy of `applyRetentionPolicy()` is unaffected (that policy would otherwise treat deploy snapshots as ordinary backups and delete them after 7 days - we also add `where kind is null` to its queries).
7. Exit code 0 only if all steps pass. `deploy.ps1` stops before `migrate` on non-zero and prints the failing step.

**Where**: default `BACKUP_PREDEPLOY_DIR=/var/backups/iiis_erp/predeploy` (outside the git working tree, so `git status` dirty-check in deploy.ps1 is unaffected and a `git clean` can never remove it). Spec assumption asked for a recommendation of an off-server copy: `deploy.ps1 -PullBackup` `scp`s the newest snapshot to `./storage/app/rehearsal/` on the developer machine; the runbook recommends scheduling this weekly.

**Alternatives rejected**
- *Call `EnterpriseBackupService::createBackup()` from deploy*: it encrypts by reading the whole archive into memory (`encryptFile`/`decryptFile` concatenate all chunks), takes the full media directory every time, and its retention would prune deploy backups. Fine for nightly, wrong for a gate that must be quick and restorable with a single `cp`.
- *`sqlite3 .backup` CLI over SSH*: the binary is not guaranteed on the VPS (static FrankenPHP only); PDO `VACUUM INTO` needs nothing extra.
- *Copy `database.sqlite` + `-wal`*: not atomic under live writes.
- *Maintenance mode during deploy*: adds downtime; the snapshot is already consistent. Offered as opt-in `-Maintenance` switch (artisan `down`/`up`) for risky releases.

**Failure semantics (FR-003)**: `deploy.ps1` splits the remote command into three SSH calls (pull / backup+rehearsal / migrate+seed+restart). If migrate fails, the script prints the snapshot path, the sidecar manifest, and the restore steps from `docs/ops/restore-runbook.md`, and does **not** run `systemctl restart`. Laravel wraps each SQLite migration in a transaction, so the failing migration itself rolls back; earlier migrations of the same batch stay applied (additive, backward compatible with the still-running old code).

**Restore (SC-002, <= 10 steps / 30 min)**: stop service -> copy snapshot over `database/database.sqlite` (and remove `-wal/-shm`) -> hardlink-copy `files_<ts>` back if files were affected -> `git checkout <previous commit>` -> `artisan migrate:status` -> start service -> smoke test -> run `audit:verify-chain`.

## 2. Backup coverage bug found (fix included)

`SecureFileVaultService::storeSecure()` writes to `Storage::disk('local')` whose root is `storage/app/private` (config/filesystems.php:33-39), i.e. `storage/app/private/secure_vault/...`. `EnterpriseBackupService::packMediaFiles()` copies `storage/app/public` and `storage/app/secure_vault` (EnterpriseBackupService ~L271-272). **The real vault location is not in the nightly backup**, and `restoreBackup()` restores only `storage_files/public`. Fix: pack `storage/app/private` (and keep `storage/app/secure_vault` for legacy), restore both. The same wrong path also exists in `app/Console/Commands/CreateEnterpriseBackup.php:63` and `app/Http/Controllers/Api/SystemHealthController.php:76`; all three are fixed by the independent HOTFIX group (tasks.md Phase 0, release 2.5.9). A test creates a vault file, runs `createBackup`, and asserts it appears in the archive and after restore.

## 3. Making the audit table append-only on SQLite

**Current state** (SystemAuditTrail.php): Eloquent `updating`/`deleting` hooks throw; `promoteToCanonical()` updates through `DB::table()` (legit exception); `log()` swallows every `Throwable`; chain head is read with no lock (`orderByDesc('id')->first()`); hash material includes `user_id` and `branch_id`; FK `user_id`/`branch_id` use `ON DELETE SET NULL`.

**Three layers (decision)**
1. *Model layer*: keep the hooks.
2. *Builder layer*: trait `AppendOnly` overrides `newEloquentBuilder()` returning `AppendOnlyBuilder`, whose `update()`, `increment/decrement`, `delete()`, `forceDelete()` throw. This closes `SystemAuditTrail::where(...)->delete()` (used today in `SecurityPhaseOneComprehensiveTest:305`). Applied to `SystemAuditTrail`, `GradeLog`, and (002) `AdministrativeDecision`.
3. *Database layer*: SQLite triggers (migration, only when driver is sqlite):
   ```sql
   CREATE TRIGGER IF NOT EXISTS trg_audit_no_delete BEFORE DELETE ON system_audit_trails
   BEGIN SELECT RAISE(ABORT, 'AUDIT_APPEND_ONLY'); END;
   CREATE TRIGGER IF NOT EXISTS trg_audit_no_update BEFORE UPDATE ON system_audit_trails
   WHEN NOT (OLD.is_offline_staged = 1 AND NEW.is_offline_staged = 0)
   BEGIN SELECT RAISE(ABORT, 'AUDIT_APPEND_ONLY'); END;
   ```
   The `WHEN` clause keeps the single legitimate mutation (promotion of an offline-staged row). Same pair for `grade_logs`.

**FK `SET NULL` conflict**: deleting a user or branch fires `ON DELETE SET NULL`, which is an UPDATE on audit rows -> the trigger aborts (desired: it also corrupts the chain because `user_id` is hashed). Therefore users/branches that own audit rows must never be hard-deleted: `DeletionGuard` returns "deactivate instead" for them (`UserController::destroy` at L389-391 and `BranchOperationsController::safeDeleteBranch` get the guard).

**Destructive commands**: `app:reset-branches` and `app:prepare-production-launch` delete users (`ResetBranchesData` L83, `PrepareProductionLaunch` L96). They already require `--allow-production` + typing the DB name. They will call `AppendOnlyGuard::suspended(fn () => ...)` which drops/recreates the triggers, writes a CRITICAL ledger row first, and restores triggers in `finally`. `DestructiveCommandsGuardTest` keeps asserting that confirmation is still required.

**Portability (VIII)**: all trigger DDL sits in `AppendOnlyGuard::install()/remove()`; non-sqlite drivers get `REVOKE UPDATE, DELETE` / a `BEFORE UPDATE OR DELETE` plpgsql trigger documented in the same class docblock but not executed now. Marked in Complexity Tracking.

**Alternative rejected**: rebuilding the table with `WITHOUT ROWID`/immutable semantics - SQLite has no immutable table feature; triggers are the only DB-level mechanism.

## 4. Hash chain v2 (no forks, columns not payload)

**Problems in v1**: fork under concurrency (head read unlocked); hash input is `json_encode($payload)` after an Eloquent array round-trip (empty objects decode to `[]`, so a re-encode can differ from what was hashed); new fields would be buried in `payload`.

**Design**
- New nullable columns on `system_audit_trails`: `entity_type`, `entity_id`, `old_values` (json text), `new_values` (json text), `reason`, `request_no`, `approver_id`, `chain_version` (1 legacy / 2), `chain_seq` (UNIQUE, nullable so legacy rows keep NULL; SQLite permits many NULLs in a unique index).
- Writer (`AuditLedger::record`): inside `DB::transaction` (nested = savepoint) read head `max(chain_seq)` and its `record_hash` (or, for the first v2 row, the last legacy `record_hash`, so the old chain continues); `chain_seq = head+1`; build the exact JSON strings once and hash `json_encode([...ordered scalar fields...])` (unambiguous, no delimiter collisions); insert through `DB::table()->insert` with those very strings. A `UNIQUE` violation (concurrent writer) triggers up to 5 retries re-reading the head. Because `transaction_mode=IMMEDIATE` already serialises writers, the unique index is the safety net, as the constitution requires.
- Verifier (`AuditLedger::verify`, used by the command): streams `chunkById(2000)` in two phases - phase A legacy rows by `id` with the *unchanged* v1 formula (FR-021); phase B v2 rows by `chain_seq` verifying `previous_hash == previous.record_hash`, contiguity of `chain_seq`, and the hash recomputed from the raw DB strings. Reports first broken row (id, created_at, reason: PREV_MISMATCH / HASH_MISMATCH / SEQ_GAP) and exits 1. Offline-staged rows are skipped exactly as in v1.
- Cost: one indexed `max()` + one insert per event.

**Fail-loud (FR-017)**: `AuditLedger::record()` throws `AuditWriteFailedException`; callers (grade entry, approve/unlock, rule changes, document issue, 002 decisions) call it inside the business transaction so the rollback undoes the grade change. `SystemAuditTrail::log()` keeps swallowing for informational events (66 call sites) but now forwards to the same writer so every new row is on the v2 chain. Event types that *require* reason/approver/request number are listed in `config/audit.php` and validated by `AuditRecord`.

## 5. Delete-guard pattern

**Cascade inventory** (migrations): `students` -> cascades `student_documents`, `student_transfers`, `student_grades`, `grade_logs`, notes, behaviors, excuse_requests, status_history, enrollment_status_requests, study_type_change_requests, attendance (migrations 000006/000007/000010/2026_09_18_000003). `academic_years` -> cascades `courses` (via 2026_09_17_053300), `operational_windows`, `student_attendance`. `grade_batches` -> `student_grades`. `student_grades` -> `grade_logs`. `courses` -> `course_books`. `study_years`/`departments` -> `courses`. `branches` -> `student_attendance`, `branch_assessments`, `operational_window_exceptions`, facilities, warehouse tables. `users` -> `user_permissions`, `employee_placements`, and `SET NULL` on audit rows.

**Raw delete call sites** (grep of `->delete()`): `StudentController` L1651-1661 (non-Libyan purge, 002 replaces), L2177-2186 (`destroy` also deletes `StudentGrade` rows directly), `SettingsController` L433 (`duplicateCourses overwrite`), `StudyYearDeletionService` L173-185, `CourseController` L344, `AcademicStructureController` L264/L403/L539, `UserController` L391, `BranchOperationsController` L1185. Everything not academic (properties, contracts, changelog, bug reports, calendar events) is out of scope.

**Decision**: `DeletionGuard::check(string $entity, int $id): GuardResult` driven by `config/deletion_guard.php`:
```php
'students' => [
  'blockers' => [
    ['table'=>'student_grades','fk'=>'student_id','label'=>'درجات'],
    ['table'=>'grade_logs','fk'=>'student_id','label'=>'سجلات تعديل درجات'],
    ['table'=>'student_attendance','fk'=>'student_id','label'=>'حضور وغياب'],
    ['table'=>'student_transfers','fk'=>'student_id','label'=>'تحويلات'],
    ['table'=>'enrollment_status_requests','fk'=>'student_id','label'=>'طلبات حالة قيد'],
    ['table'=>'study_type_change_requests','fk'=>'student_id','label'=>'طلبات صفة قيد'],
    ['table'=>'document_verifications','fk'=>'student_id','label'=>'وثائق صادرة'],
  ],
  'blocker_columns' => [['column'=>'academic_number','label'=>'رقم قيد رسمي']],
  'alternative' => ['action'=>'archive','label'=>'أرشفة الطالب','endpoint'=>'POST /students/{id}/archive'],
],
```
Counts use `DB::table()` (unscoped) so a branch user cannot get a false "empty" because the scope hid rows. 003-006 append their tables (`student_enrollments`, `marks`, `issued_documents`) to the same file. The service returns counts per blocker; the controller trait `RespondsToBlockedDeletion` renders HTTP 409 `{success:false,status:'error',code:'DELETION_BLOCKED',message,blockers[],alternative}`, writes a `DELETION_BLOCKED` ledger row, and the whole delete runs `DeletionGuard::assertDeletable()` *inside* the delete transaction (re-check under the write lock, no TOCTOU).

`duplicateCourses` (FR-010): remove the `Course::where(target)->delete()` branch entirely; `overwrite` is accepted for compatibility but ignored and the report states copied/skipped counts. `CourseController::destroy` already deactivates when grades exist (L318-327); it is moved under the guard so the rule lives in one place.

Student cleanup deletions (documents/notes/history rows of a deletable draft) remain, but run only after the guard passes, in the same transaction.

## 6. grade_logs and the forensic logger

`ForensicGradeLoggerService::logChange` falls back to user id 1 when unauthenticated and to the text "رصد درجات اعتيادي عبر شاشة الكنترول" (ForensicGradeLoggerService L28-47). Decision: throw `AuditWriteFailedException` when `Auth::user()` is null; accept `reason`; if the grade's batch is locked/approved (`GradeBatch::isLocked()` / `student_grades.is_locked`), a reason shorter than 5 characters is rejected (`ValidationException`, Arabic message), otherwise `reason` is stored as provided (NULL allowed, no canned text). Each `GradeLog` row is mirrored by an `AuditLedger` row (`entity_type=student_grade`, old/new, reason, approver when unlock) in the same transaction and linked by `grade_logs.audit_entry_id`. FK cascades on `grade_logs` stay (cannot change without rebuild); protection is the guard + the builder/trigger layers + the ledger mirror.

## 7. Local QR library

| Option | PHP | Needs | Output | Verdict |
|---|---|---|---|---|
| `bacon/bacon-qr-code` ^3.0 | ^8.1 | `ext-mbstring`; SVG backend needs `ext-xmlwriter` (bundled) | SVG, EPS, PNG(GD/Imagick) | **chosen**: smallest, used by Fortify/2FA ecosystem, no GD |
| `chillerlan/php-qrcode` ^5 | ^7.4-8.3 (v6 needs 8.2+) | `ext-mbstring` | SVG, PNG, ... | good, bigger surface, more options than needed |
| `endroid/qr-code` | ^8.1 | GD for PNG | many | pulls bacon anyway |
| Hand-written encoder | - | - | - | rejected (correctness risk) |

`LocalQrService::svg(string $payload, int $size = 240, string $ecc = 'M'): string` (INTEGRATION.md section 2 signature; older text said `$text, $size=160, $margin=1`) uses `ErrorCorrectionLevel::M`, `SvgImageBackEnd`, returns a sanitized SVG string (no `<script>`; generated by library). Wrapped as `data:image/svg+xml;base64,...` for `<img>`. Compatibility with PHP 8.5.12 is verified by running the QR tests with the production binary during rehearsal (quickstart §4). If the lock changes, `composer install --no-dev --optimize-autoloader` must run on the server: `deploy.ps1` detects `composer.lock` changes between old/new HEAD and runs it (`$php /usr/local/bin/composer` path configurable; preflight aborts with a clear message when composer is absent).

Call sites: `students.blade.php:2892` (builds `IIIS:STU:<academic_number>:NID:<national_id>:BR:<branch>` and sends it to a third party) -> `StudentController::getCard()` returns `qr_svg` computed server-side; `transcripts.blade.php:149` (static placeholder) -> `/qr/verify-home.svg`; CSP `img-src` loses `https://api.qrserver.com` (`SecurityHeadersMiddleware` L29). Verification links stay `route('document.verify')`. Regression test greps `app/ resources/ public/js` for `qrserver`.

## 8. Branch isolation

`BranchScope` filters `<table>.branch_id` and skips when unauthenticated or `hasGlobalAccessScope()`. Models: `AdministrativeRequest` has `branch_id` -> `use BelongsToBranch` (also auto-fills branch on create). `StudentTransfer` has `from_branch_id`/`to_branch_id` -> `TransferBranchScope` (`where from = :b or to = :b`). `EnrollmentStatusRequest`, `StudyTypeChangeRequest`, `StudentDocument` have no `branch_id` -> `StudentBranchScope`: `whereIn('<table>.student_id', fn($q) => $q->select('id')->from('students')->where('branch_id', $b))` using the query builder (no recursion into `Student`'s own scope). A denormalised `branch_id` column was rejected: it would need backfill and would drift after a transfer.

Route-model binding resolves through the scope, so foreign IDs return 404 ("غير موجود", spec scenario 1). Existing consumers re-checked: `StudentTransferWorkflow` (already imports `BranchScope`; destination manager sees the transfer through `to_branch_id`), `StudentWorkflowController::getSummaryCounters/getRequests` (manual `whereHas('student')` filters stay correct and become redundant), `AdministrativeRequestController::index` manual filter kept. Console/scheduler: no `Auth::user()` -> scope inactive (FR-027). Index migration adds `student_documents(student_id)`, `enrollment_status_requests(student_id)`, `study_type_change_requests(student_id)`, `student_transfers(from_branch_id)`, `student_transfers(to_branch_id)`, `administrative_requests(branch_id)` guarded by `Schema::hasIndex`.

## 9. Sensitive files

Today `StudentController::store/update` store photo, signature and medical report on the **public** disk (L253-290, L438-466) and `saveBase64File()` trusts the `data:` MIME (L1909-1962). Documents uploaded as `StudentDocument` already go through the vault (`StudentDocumentService`). `Student::getProfilePhotoUrlAttribute` already understands `secure_vault/` paths and returns a 30-minute signed URL.

Decision: route the three columns through `SecureFileVaultService::storeSecure()` (magic-byte sniffing, size cap, antivirus heuristics, EXIF strip, AES at rest) with categories `students/photos`, `students/signatures`, `students/medical`; add `signature_url` / `medical_report_url` accessors (vault aware) and use them in `getCard`; JS keeps its `/storage/` fallback only for legacy paths. `SecureVaultDownloadController` additionally requires `permission:students.view|reports.print_official`, audits every read through the ledger, and rejects paths outside the known categories. Excuse attachments (`StudentFileController::addExcuse`) and transfer documents (`transferStudent`) move to the vault too.

Legacy migration `iiis:vault-migrate-legacy`: iterate students whose three columns do not start with `secure_vault/`; read from the public disk; `storeSecure`; verify `sha256` of decrypted bytes equals the original; update the column inside a short transaction; append `{student_id, column, old_path, new_path, sha256}` to `storage/app/vault-migration/<ts>.csv`. Originals are left in place; `--finalize` (a later release) deletes originals listed in a CSV whose new file still verifies; `--rollback` restores the old column values. Chunked (`--limit`, default 200) because SQLite has a single writer.

## 10. Migration rehearsal

`MigrationRehearsalService` (command `iiis:rehearse-migration {--from-file=} {--from-ledger=} {--latest-predeploy} {--live-copy} {--with-seeders} {--keep}`):
1. Copy the source (`.sqlite`, or decrypt a `.enc` backup through `EnterpriseBackupService::decryptFile` and extract) into `storage/app/rehearsal/<ts>/rehearsal.sqlite`. Never touches the live file.
2. Register a runtime connection `rehearsal` (copy of `database.connections.sqlite` with the new path); `Migrator::usingConnection` switches the default connection while migrating, so migrations that call `DB::table()` hit the copy.
3. Snapshot row counts of every existing table, run `migrate --force --database=rehearsal`, run the deploy seeders when `--with-seeders`, snapshot again.
4. Compare: every pre-existing table must have `after >= before`, and tables in the `expected_data_migrations` list in `config/backup.php` may grow; any decrease is a failure. Run `PRAGMA integrity_check`, `PRAGMA foreign_key_check`, and `AuditLedger::verify('rehearsal')`.
5. Write `report.json` (+ human summary), exit 0/1; names the failing migration on error. `--keep` retains the copy for inspection, otherwise it is deleted.

Gate: `deploy.ps1` runs it on the server against a fresh `VACUUM INTO` copy when `artisan migrate:status` shows pending migrations (skipped otherwise), before the real backup; non-zero stops the deploy. Developers run it locally with a pulled snapshot (quickstart §4).

## 11. SerialNumberAllocator

`SerialNumberAllocator::issue(string $table, string $column, string $prefix, int $padding, Closure $insert, int $attempts = 5)`: compute `max(column)` for the prefix (string max is correct with zero padding), call `$insert($candidate)` inside the caller's transaction, catch `UniqueConstraintViolationException`, re-read and retry. No `lockForUpdate()` (no-op in SQLite). Used by 002 for `AD-YYYY-NNNNNN`, available to 004 (seat numbers), 006 (documents). `AcademicNumberGeneratorService::generate` adopts it in 002. Added by alignment: `issueInt(Closure $scopedQuery, string $column, Closure $insert, int $attempts = 5)` (next integer = max+1 inside a scope, e.g. 006 `(document_type_id, serial_year)` and 004 seat `sequence`) and generic `withRetry(Closure $attempt, int $attempts = 5)`; `AuditLedger::recordMany(AuditRecord[])` (single head read, contiguous seq block, all-or-nothing, max 500) is the batch form of `record()`.

## 12. Scheduling & noise

`audit:verify-chain` is scheduled daily at 03:30 (after the 02:00 backup). A failure is an HQ/technical concern, not a branch one: it writes `Log::critical` and a `SystemErrorLog` row (visible in the existing error-monitoring screen) and a `AUDIT_CHAIN_BROKEN` ledger entry; no `BranchNotice`. No new queue workers.
