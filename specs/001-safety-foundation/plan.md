> **Aligned with INTEGRATION.md** (2026-11-06) - Owns the shared blocks: `AuditLedger` (+`AuditRecord`, `record`, `recordMany`), `SerialNumberAllocator` (`issue`, `issueInt`, `withRetry`), `LocalQrService`, `DeletionGuard`, `AppendOnlyGuard`, backup accessor `BackupLedger::latestVerified()`; ops prerequisites O-1..O-3 (scheduler, composer, no queue-worker dependency); changelog 2.6.0. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: Safety Foundation (Phase 0)

**Branch**: `001-safety-foundation` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/001-safety-foundation/spec.md` (Clarifications session 2026-11-06 included)

## Summary

Phase 0 protects the data before any studies-and-exams work lands. Eight deliverables, all additive:

1. **Pre-migrate backup + gate** in `deploy.ps1`: new `iiis:predeploy-backup` (consistent `VACUUM INTO` snapshot + file hardlink snapshot + integrity check + checksum + `backups_ledger` row), a `iiis:rehearse-migration` rehearsal on an isolated copy, composer-install-on-lock-change, and failure messaging with restore steps.
2. **DeletionGuard**: one data-driven service (`config/deletion_guard.php`) used by every delete path that can cascade (students, academic years, study years, departments, courses, users, branches); `duplicateCourses` stops deleting.
3. **grade_logs protection**: no fallback user, mandatory real reason after approval, never deleted by app paths, mirrored into the protected ledger.
4. **Protected audit ledger**: `system_audit_trails` extended with the seven fields as real columns, `chain_seq` unique + retry (no forks), fail-loud `AuditLedger` service, append-only at Model + Query Builder + SQLite trigger level, `audit:verify-chain` command, scheduled nightly verification.
5. **Local QR**: `bacon/bacon-qr-code` (SVG, no GD needed); `api.qrserver.com` removed from views and CSP; student-card QR payload built server-side (stops leaking national ID to a third party).
6. **Branch isolation** on `AdministrativeRequest`, `StudentTransfer`, `EnrollmentStatusRequest`, `StudentDocument` (+ `StudyTypeChangeRequest` found unscoped during research) with tests per endpoint.
7. **Sensitive files** (photo, signature, medical report, excuse/transfer attachments) on the encrypted private vault with content sniffing; legacy files migrated by a reversible command.
8. **Migration rehearsal** command and release-gate step (also covers a backup-coverage bug found in research: the vault directory is not in the backup).

Plus two small cross-cutting contracts required by 002-008 (final signatures in INTEGRATION.md section 2):

- `SerialNumberAllocator` (unique index + retry): `issue(table, column, prefix, padding, insert, attempts)`, `issueInt(scopedQuery, column, insert, attempts)` (next int in a scope: document serials, seat sequences) and `withRetry(attempt, attempts)`.
- `AuditLedger::recordMany(AuditRecord[] 1..500)`: ONE chain-head read, contiguous `chain_seq` block, one shared second-precision `created_at`, all-or-nothing, same unique-violation retry as `record()`, called inside the caller's transaction (savepoint). Required by 004 (per-save batches) and 005 (per-chunk). Entry DTO is `AuditRecord`; verify command stays `audit:verify-chain`.
- Ops prerequisites verified before release: O-1 scheduler cron running on the VPS, O-2 composer on the VPS + `composer install` on lock change, O-3 no later feature may depend on a queue worker.

## Technical Context

**Language/Version**: PHP ^8.2 per `composer.json` (dev 8.2.12, production FrankenPHP v1.13.3 / PHP 8.5.12) — code must run on both; Laravel 12.

**Primary Dependencies**: existing (`shuchkin/simplexlsx`, `simplexlsxgen`); **new**: `bacon/bacon-qr-code ^3.0` (+ transitive `dasprid/enum`). No other packages.

**Storage**: SQLite WAL, `transaction_mode = IMMEDIATE`, `busy_timeout = 15000` (`config/database.php`). Files on `storage/app/private` (disk `local`, used by `SecureFileVaultService`) and `storage/app/public`.

**Testing**: PHPUnit 11, `sqlite :memory:` + `RefreshDatabase` (every migration runs in tests). File-based SQLite tests (pattern of `SqliteTransactionModeTest`) for concurrency/trigger/rehearsal tests.

**Target Platform**: Linux VPS 102.203.201.67 via SSH from Windows PowerShell (`deploy.ps1`), FrankenPHP (`/usr/local/bin/frankenphp php-cli`), systemd `iiis-erp.service`.

**Project Type**: Laravel monolith (Blade + Alpine dashboard + JSON API under `/api/v1`).

**Performance Goals**: audit write ≤ 5 ms median inside a transaction; ≥ 200 sequential audit writes/s on the VPS (grade entry calls it per changed field in 004); pre-deploy backup of current DB + files < 2 min; chain verification streams in chunks of 2,000 rows (memory < 64 MB at 500k rows).

**Constraints**: single SQLite writer (short transactions; no long loops inside a write transaction); Constitution VIII (no SQLite-specific SQL except guarded trigger DDL); additive migrations only with `hasTable`/`hasColumn`/`hasIndex` guards; existing hash-chain rows must verify unchanged (FR-021); no downtime beyond the existing restart.

**Scale/Scope**: 21 branches, thousands of students, `system_audit_trails` grows to 10⁵–10⁶ rows; ~10 delete paths to guard; 5 models to scope; 8 files to touch in views/CSP for QR.

## Constitution Check

*GATE: passed before Phase 0 research; re-checked after Phase 1 design (both pass).*

| # | Principle | Result | Evidence / Justification |
|---|---|---|---|
| I | Zero Data Loss | PASS | This feature IS the enforcement: pre-migrate backup (FR-001), DeletionGuard for every cascading path, `duplicateCourses` no longer deletes, grade_logs kept, all 4 migrations additive and guarded. Legacy-file migration keeps originals until `--finalize`. No new FK to academic records is created (no new academic tables). |
| II | Per-Year Configurable Rules | N/A (pass) | No academic rule is introduced; configuration (retention count, guard registry) lives in `config/*.php`, not in academic code paths. |
| III | Branch Isolation & Least Privilege | PASS | `BranchScope` variants on the 4 named models + `StudyTypeChangeRequest`; a feature test per endpoint (other-branch read/write denied, central user sees all, console context unaffected). No new permissions are needed, so no migration grant is required (documented in spec Clarifications). Vault download keeps signed URL + branch-dir check and adds permission middleware. |
| IV | Protected Audit Trail | PASS | Seven fields as columns; fail-loud `AuditLedger::record()` inside the business transaction; `chain_seq` unique + retry; append-only at three layers; `audit:verify-chain`; legacy rows verified with the legacy formula. `SystemAuditTrail::log()` (best-effort) stays for non-critical events and is documented as such. |
| V | System Computes, Humans Enter Raw Marks | N/A (pass) | No computed academic values here. |
| VI | Staged Approval Workflows | N/A (pass) | Supplies the audit/guard primitives 004–006 build on; no workflow change. |
| VII | Test & Release Discipline | PASS | ≥ 40 new feature tests (see quickstart matrix); documented audit-write load test; `SystemChangelogSeeder` version 2.6.0 entries + SOP entries (backup/restore, deletion refusal, chain verification, rehearsal) in `procedures.blade.php`; `ReleaseVersionAndSopTest` stays green. |
| VIII | Simplicity & Portability | PASS with 1 justified exception | Status/kind columns are strings, no enums. Only SQLite-specific code: trigger DDL in one helper (`AppendOnlyGuard`), behind `DB::getDriverName()==='sqlite'`; PostgreSQL equivalent documented in research.md §3. Reuses `EnterpriseBackupService`, `SecureFileVaultService`, `BranchScope`, `SystemAuditTrail`. |

**Post-design re-check**: unchanged; Complexity Tracking lists the four justified additions.

## Project Structure

### Documentation (this feature)

```text
specs/001-safety-foundation/
├── plan.md              # This file
├── research.md          # Phase 0 decisions (backup, QR lib, append-only, guard, vault, rehearsal)
├── data-model.md        # Phase 1 (additive schema + config registries)
├── quickstart.md        # Phase 1 (manual + automated verification, rehearsal, rollback drill)
├── contracts/
│   ├── http-endpoints.md   # Changed/new HTTP behaviour (409 DELETION_BLOCKED, QR, vault download)
│   └── cli-commands.md     # Artisan commands + deploy.ps1 contract
└── tasks.md             # Phase 2 (/speckit-tasks) - NOT created here
```

### Source Code (repository root) — concrete files

```text
app/
├── Console/Commands/
│   ├── PredeployBackupCommand.php            # NEW  iiis:predeploy-backup
│   ├── MigrationRehearsalCommand.php         # NEW  iiis:rehearse-migration
│   ├── VerifyAuditChainCommand.php           # NEW  audit:verify-chain
│   ├── MigrateLegacySensitiveFilesCommand.php# NEW  iiis:vault-migrate-legacy
│   ├── PrepareProductionLaunch.php           # MOD  wrap destructive run in AppendOnlyGuard::suspended()
│   └── ResetBranchesData.php                 # MOD  same
├── Exceptions/
│   ├── AuditWriteFailedException.php         # NEW
│   └── DeletionBlockedException.php          # NEW
├── Http/
│   ├── Concerns/RespondsToBlockedDeletion.php# NEW  409 JSON builder trait
│   ├── Controllers/Api/
│   │   ├── StudentController.php             # MOD  destroy() via DeletionGuard; photo/signature/medical -> vault (store/update/saveBase64File); getCard adds qr_svg
│   │   ├── StudentFileController.php         # MOD  addExcuse/transferStudent attachments -> vault
│   │   ├── CourseController.php              # MOD  destroy() via guard (keeps deactivate behaviour)
│   │   ├── SettingsController.php            # MOD  deleteYear via guard; duplicateCourses never deletes (ignores overwrite, returns report)
│   │   ├── AcademicStructureController.php   # MOD  destroyStudyYear/destroyDepartment/destroyBranchClass via guard
│   │   ├── BranchOperationsController.php    # MOD  safeDeleteBranch: add audit-row blocker via guard
│   │   ├── UserController.php                # MOD  destroy(): users with audit rows -> deactivate instead (guard)
│   │   ├── FastGradeEntryController.php      # MOD  pass real reason; wrap logChange + approve in AuditLedger
│   │   ├── SecureVaultDownloadController.php # MOD  audit read via ledger; reject unknown categories
│   │   └── QrController.php                  # NEW  local QR endpoints
│   └── Middleware/SecurityHeadersMiddleware.php # MOD remove api.qrserver.com from img-src
├── Models/
│   ├── SystemAuditTrail.php                  # MOD  v2 fields, AppendOnly builder, verify delegated to AuditLedger
│   ├── GradeLog.php                          # MOD  AppendOnly builder, audit_entry_id
│   ├── BackupLedger.php                      # MOD  fillable kind
│   ├── AdministrativeRequest.php             # MOD  use BelongsToBranch
│   ├── StudentTransfer.php                   # MOD  addGlobalScope(TransferBranchScope)
│   ├── EnrollmentStatusRequest.php           # MOD  addGlobalScope(StudentBranchScope)
│   ├── StudyTypeChangeRequest.php            # MOD  same
│   ├── StudentDocument.php                   # MOD  same
│   ├── Student.php                           # MOD  vault-aware signature/medical URL accessors
│   ├── Builders/AppendOnlyBuilder.php        # NEW  update()/delete()/truncate-style methods throw
│   ├── Concerns/AppendOnly.php               # NEW  trait: newEloquentBuilder() -> AppendOnlyBuilder
│   └── Scopes/{TransferBranchScope,StudentBranchScope}.php  # NEW
├── Services/
│   ├── Audit/{AuditLedger.php,AuditRecord.php}              # NEW
│   ├── Backup/{PredeployBackupService.php,MigrationRehearsalService.php} # NEW
│   ├── Safety/{DeletionGuard.php,GuardResult.php,SerialNumberAllocator.php,AppendOnlyGuard.php} # NEW
│   ├── Qr/LocalQrService.php                                # NEW
│   ├── EnterpriseBackupService.php           # MOD  include storage/app/private (vault) in packMediaFiles + restore it
│   ├── ForensicGradeLoggerService.php        # MOD  no user-1 fallback; reason rule; dual-write ledger
│   ├── StudyYearDeletionService.php          # MOD  delegate blockers to DeletionGuard
│   └── SecureFileVaultService.php            # MOD  storeSecure(): add webp/pdf-exec checks stay; expose storeMany helper
config/{backup.php,deletion_guard.php,audit.php,qr.php}     # NEW (qr.php: enabled flag, error-correction level, max payload)
database/migrations/
├── 2026_11_10_000001_extend_system_audit_trails_for_protected_ledger.php  # NEW
├── 2026_11_10_000002_add_kind_to_backups_ledger_table.php                # NEW
├── 2026_11_10_000003_link_grade_logs_to_audit_ledger.php                 # NEW
└── 2026_11_10_000004_add_branch_lookup_indexes.php                       # NEW
database/seeders/SystemChangelogSeeder.php                  # MOD  v2.6.0 entries
resources/views/dashboard/
├── sections/students.blade.php                             # MOD  card QR -> server svg (L2892)
├── sections/transcripts.blade.php                          # MOD  placeholder QR -> /qr/verify-home.svg (L149)
└── sections/procedures.blade.php                           # MOD  SOP-SAF-01..04
routes/{api.php,web.php,console.php}                        # MOD  qr routes, schedule audit:verify-chain 03:30
deploy.ps1                                                  # MOD  see contracts/cli-commands.md
composer.json / composer.lock                               # MOD  bacon/bacon-qr-code
docs/ops/restore-runbook.md                                 # NEW  <=10-step restore (SC-002)
tests/Feature/Safety/                                       # NEW  see quickstart.md matrix
```

**Structure Decision**: keep the existing Laravel layout; group new infrastructure services in sub-namespaces (`Audit`, `Backup`, `Safety`, `Qr`) so 004–006 can import them, and drive guard behaviour from config so later phases register their tables (`student_enrollments`, `marks`, `issued_documents`) without touching service code.

## Complexity Tracking

| Violation / Addition | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| SQLite trigger DDL (VIII exception) | Spec FR-020 demands that direct Query Builder / raw SQL edits are refused; Model events cannot see them. | App-level guard alone is bypassable by `DB::table()`; verify command only *detects*. Triggers are 2 statements, guarded by driver, documented PG equivalent. |
| New composer dependency `bacon/bacon-qr-code` | Local QR (FR-023). | Hand-written QR encoder is high-risk; both libraries are pure PHP; bacon is smallest. Requires `composer install` in deploy (added, with lock-change detection). |
| `SerialNumberAllocator` (not in spec FRs) | Constitution "Technology & Security Constraints" mandates unique index + retry for decision/document/seat numbers; 002 (decisions) depends on it. | Re-implementing in each phase duplicates the retry logic; `lockForUpdate()` is a no-op on SQLite. |
| Extending guard to `users` and `branches` | Deleting them sets `system_audit_trails.user_id/branch_id` to NULL via FK `SET NULL`, which silently breaks the hash chain (hashed columns). | Leaving them unguarded makes FR-020/FR-019 unreachable. |

## Risks & Rollback

| Risk | Impact | Mitigation | Rollback |
|---|---|---|---|
| Triggers block legitimate maintenance (launch/reset commands, user deletion) | Command aborts mid-run | Commands wrap in `AppendOnlyGuard::suspended()` after their existing double confirmation and write a CRITICAL audit line first; user/branch deletion guarded earlier with a clear message | `DROP TRIGGER trg_audit_*` via `AppendOnlyGuard::disable()` (documented in runbook) |
| `composer install` missing/fails on VPS | Deploy half applied | `deploy.ps1` preflight checks composer when `composer.lock` changed, aborts before pull side effects are used by migrate; fallback = manual `composer install` documented | Revert commit; `git pull` previous; vendor unchanged |
| Backup disk full / slow | Deploy blocked | Preflight free-space check; clear Arabic message; `--db-only` explicit override | n/a (nothing changed yet) |
| Branch scope breaks transfer handshake or console jobs | Transfers invisible | `TransferBranchScope` matches from/to; scope is skipped when no authenticated user; dedicated tests for all 4 stages + scheduled commands | Remove `addGlobalScope` line (single commit revert) |
| Existing tests assume deletable students/audit rows | CI red | Update `StudentArchivingAndDeletionTest::test_super_admin_can_permanently_delete_student_and_cascade_data`, `StudyYearSafeDeletionTest` (status 409), `SecurityPhaseOneComprehensiveTest` L305 (use `AppendOnlyGuard::suspended`) | n/a |
| Vault migration of legacy files corrupts or loses a file | Photos/medical reports lost | Dry-run first, copy-then-verify-hash, originals kept until `--finalize`, report CSV, covered by the backup that precedes the release | `--rollback` restores column values from the report and leaves originals untouched |
| `bacon-qr-code` incompatible with PHP 8.5 | QR fails in prod only | Rehearsal runs `phpunit --filter Qr` with the production binary (`frankenphp php-cli`) on the VPS copy before go-live | Revert composer change; QR endpoints return 503 (cards degrade to text) |

**Migration rehearsal on a restored production backup** (mandatory release step, FR-031/032; details in quickstart.md §4):

1. `deploy.ps1 -PullBackup` (or `scp` of the newest `predeploy_*.sqlite`) to `storage/app/rehearsal/prod_copy.sqlite` on the dev machine.
2. `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders` → runs pending migrations + the two deploy seeders against the copy only, compares per-table row counts, runs `PRAGMA integrity_check` / `foreign_key_check`, verifies the audit chain, writes `report.json`.
3. Exit code ≠ 0 stops the release; `deploy.ps1` runs the same command on the server against a fresh `VACUUM INTO` copy before taking the real backup.
