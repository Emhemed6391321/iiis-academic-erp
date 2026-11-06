# Tasks: Safety Foundation (Phase 0) — 001

**Input**: `specs/001-safety-foundation/` (spec.md, plan.md, research.md, data-model.md, contracts/, quickstart.md) + `docs/studies-exams/INTEGRATION.md` (authoritative for names/ownership/versions).
**Prerequisites**: none (first release in the train). Changelog version: hotfix **2.5.9** (independent, ships first) then **2.6.0** (rest of 001). Migration window `2026_11_10_*`.
**Tests**: REQUIRED (Constitution VII). Every test task precedes the implementation it covers and must be seen failing first.
**Format**: `- [ ] Txxx [P?] [USn?] description with exact path`. `[P]` = different files, no dependency on an unfinished task. Each task is sized for one focused session (<= ~2 h).
**Conventions**: Arabic user-facing messages; migrations additive + `hasTable`/`hasColumn`/`hasIndex` guarded + `down()` no-op for security objects; no SQLite-specific SQL outside `AppendOnlyGuard`; no new permissions in this feature (spec Clarifications) so no `super_admin` grant migration is required.

---

## Phase 0: HOTFIX — nightly backup must include `storage/app/private/secure_vault` (ships independently FIRST, version 2.5.9, no migrations)

**Why**: INTEGRATION.md K-1. `SecureFileVaultService` writes to disk `local` = `storage/app/private`, i.e. `storage/app/private/secure_vault/...`, but three places look at `storage/app/secure_vault` (a directory that does not hold the real vault): `app/Services/EnterpriseBackupService.php:286` (`packMediaFiles`), `app/Console/Commands/CreateEnterpriseBackup.php:63` (`iiis:backup`-style vault snapshot) and `app/Http/Controllers/Api/SystemHealthController.php:76` (vault health check creates/probes the wrong folder). Photos, signatures and medical reports are therefore unrecoverable after a disaster. This group needs nothing else from 001 and must not wait for it.

**Independent test / done when**: a vault file created via `SecureFileVaultService::storeSecure()` appears in the archive produced by `EnterpriseBackupService::createBackup()` AND in the `CreateEnterpriseBackup` snapshot, is restored by `restoreBackup()`, and `SystemHealthController` reports the real vault directory.

- [x] T001 [P] [HOTFIX] Write failing `tests/Feature/Safety/BackupIncludesVaultTest.php`: store a file with `SecureFileVaultService::storeSecure()` (real path `storage/app/private/secure_vault/...`), run `EnterpriseBackupService::createBackup()`, assert the encrypted archive manifest/extracted tree contains the vault file with matching sha256; then `restoreBackup()` into a clean temp storage and assert the file is back; assert legacy `storage/app/secure_vault` (if present) is still packed (research §2).
- [x] T002 [P] [HOTFIX] Write failing `tests/Feature/Safety/EnterpriseBackupCommandVaultTest.php` for `app/Console/Commands/CreateEnterpriseBackup.php`: command output/manifest lists files from `storage/app/private/secure_vault` (count + hashes) and still archives legacy `storage/app/secure_vault` when it exists; exit code 0.
- [x] T003 [P] [HOTFIX] Write failing `tests/Feature/Safety/SystemHealthVaultPathTest.php` for `app/Http/Controllers/Api/SystemHealthController.php`: health check probes `storage/app/private/secure_vault` (read/write round trip), does NOT create `storage/app/secure_vault`, and reports status DOWN with an Arabic-readable error when the real vault is unwritable.
- [x] T004 [HOTFIX] Fix `app/Services/EnterpriseBackupService.php` (`packMediaFiles` ~L271-286 and the matching `restoreBackup()` branch): pack `storage_path('app/private')` (covers `secure_vault` and later 006's document archive) into `storage_files/private`, keep packing legacy `storage/app/secure_vault`, restore both; keep memory behaviour unchanged. Makes T001 pass.
- [x] T005 [HOTFIX] Fix `app/Console/Commands/CreateEnterpriseBackup.php` (L63 `$vaultSource`): source = `storage_path('app/private/secure_vault')` plus legacy path fallback; manifest records both roots. Makes T002 pass.
- [x] T006 [HOTFIX] Fix `app/Http/Controllers/Api/SystemHealthController.php` (L76 `$vaultDir`): use `storage_path('app/private/secure_vault')` (shared constant/helper so the three call sites cannot drift). Makes T003 pass.
- [x] T007 [HOTFIX] Run `php artisan test --filter="Backup|EnterpriseBackup|SystemHealth"` and fix assertions in existing `tests/Feature/EnterpriseBackupSystemTest.php` and `tests/Feature/BackupDatabaseSnapshotTest.php` that hard-code the old vault path (adjust paths only, never weaken integrity assertions).
- [x] T008 [HOTFIX] Release bookkeeping for 2.5.9: add version `2.5.9` entry to `database/seeders/SystemChangelogSeeder.php` (`requires_migration: false`, Arabic text: nightly backup now includes the encrypted file vault); add SOP entry `SOP-SAF-01` (backup contents + manual vault copy + how to confirm the archive holds `secure_vault`) to `resources/views/dashboard/sections/procedures.blade.php`; run `php artisan test --filter=ReleaseVersionAndSopTest`.
- [x] T009 [HOTFIX] Ops pre-check (before deploy): on the VPS confirm free disk >= 3x `storage/app/private` size (`du -sh storage/app/private; df -h`), take a MANUAL copy of `storage/app/private` (INTEGRATION K-1 stop-gap) and record path/size in `docs/ops/release-checklist.md`; confirm the scheduler is running by reading the last `backups_ledger` rows (nightly 02:00 entries exist) — this is also ops prerequisite O-1.
- [x] T010 [HOTFIX] Deploy 2.5.9 with the existing `deploy.ps1` (no migrations, so no rehearsal needed; deploy.ps1 changes of 001 are NOT in this release). Post-deploy: run `iiis:backup-run --type=scheduled` once manually, verify the new `backups_ledger` row, list archive contents and confirm `secure_vault` files are present, and confirm next-morning 02:00 run succeeded. Record evidence in `docs/ops/release-checklist.md`.

**Checkpoint H**: vault is now in the nightly backup and restorable. Everything below may ship later as 2.6.0.

**Done 2026-11-06** (shipped to production): 2.5.9 (vault path via `App\Support\SecureVaultPaths`, backup+restore+health), 2.5.10 (streaming AES-256-CBC encrypt/decrypt, byte-compatible — prod backup was OOM at 128MB), 2.5.11 (incremental vault mirror `storage/app/backups/vault_mirror` + `vault_manifest.json`, `--full` self-contained mode, `backup:enterprise-snapshot` cleanup restricted to `snapshot_*` — it used to delete any dir under storage/app/backups older than 7 days). First complete prod backup id 6 (2.28GB, 2,708 files); after 2.5.11 disk 26GB free. T010 pending only the next-morning 02:00 confirmation. Tests: `tests/Feature/Safety/{BackupIncludesVault,SystemHealthVaultPath,BackupStreamingEncryption,IncrementalVaultBackup}Test.php`.
**Impact on later tasks**: US1 predeploy backup MUST reuse the vault mirror (do not re-archive the vault per deploy); T032 retention must also never touch `vault_mirror/`.

---

## Phase 1: Setup (shared infrastructure)

- [x] T011 Add `bacon/bacon-qr-code ^3.0` (and transitive `dasprid/enum`) to `composer.json`/`composer.lock`; run `composer install`; confirm `ext-mbstring`/`ext-xmlwriter` requirements. (Only 001 adds this package — INTEGRATION §2.)
  - NOTE (T011): `bacon/bacon-qr-code` is installed locally (vendor is gitignored). It must ship together with the `deploy.ps1` composer install change (T037) — do NOT deploy this dependency before that change exists, otherwise production returns 500 on every request.
- [x] T012 [P] Create `config/backup.php`: `predeploy.{dir (env BACKUP_PREDEPLOY_DIR default /var/backups/iiis_erp/predeploy), keep (env BACKUP_PREDEPLOY_KEEP=10, enforced minimum 5), require_files=true, min_free_ratio}`, `rehearsal.{dir=storage/app/rehearsal, expected_data_migrations=[]}` (data-model §5).
- [x] T013 [P] Create `config/audit.php`: `reason_required_events`, `approver_required_events`, `request_no_required_events`, `min_reason_length=5`, full event-type catalogue incl. `DELETION_BLOCKED`, `STUDENT_DELETED_PERMANENTLY`, `PREDEPLOY_BACKUP_CREATED/FAILED`, `AUDIT_CHAIN_BROKEN`, `SECURE_FILE_ACCESSED`, `UNAUTHORIZED_FILE_ACCESS_ATTEMPT`, `GRADE_EDIT_AFTER_APPROVAL`, `GRADE_UNLOCKED`, `CORE_DATA_CHANGED`, `RULESET_CHANGED`, `DOCUMENT_REVOKED`, `REGISTRATION_REQUIREMENTS_CHANGED`, `FEATURE_SWITCH_CHANGED` (events other features will record must exist here — `AuditRecord` rejects unknown types).
- [x] T014 [P] Create `config/qr.php` (`enabled`, `ecc=M`, `max_payload=1000`) and `config/deletion_guard.php` skeleton with all eight entities (`students, academic_years, study_years, departments, courses, users, branches, branch_classes`) and the blockers listed in research §5 (filled/verified in US2).
- [x] T015 [P] Create `app/Exceptions/AuditWriteFailedException.php` and `app/Exceptions/DeletionBlockedException.php` (carries `GuardResult`).
- [x] T016 [P] Create test scaffolding `tests/Feature/Safety/` with a reusable `FileSqliteTestCase`/trait (file-based SQLite helper modelled on `SqliteTransactionModeTest`) used by concurrency, trigger, rehearsal and load tests.
- [x] T017 Ops prerequisites O-1..O-3 verification on the VPS, written to `docs/ops/release-checklist.md`: O-1 scheduler (`schedule:run` cron/equivalent) running; O-2 `composer` installed (path) and `rsync` present; O-3 decision "no feature depends on a queue worker" recorded (optional `iiis-queue.service` not required); create `/var/backups/iiis_erp/predeploy` owned by the service user; `df -h /var/backups`.

---

## Phase 2: Foundational (BLOCKS all user stories)

**Tests first**

- [x] T018 [P] Write failing `tests/Feature/Safety/SafetyMigrationsTest.php`: the four 2026_11_10 migrations run twice without error, add only the documented columns/indexes/triggers, keep every pre-existing row of `system_audit_trails`/`grade_logs`/`backups_ledger` (count + checksum of a seeded sample), and `down()` is a no-op (Constitution I).
- [x] T019 [P] Write failing `tests/Feature/Safety/AuditLedgerRecordTest.php`: seven fields persisted as queryable columns (`user_id`, `created_at` second precision, `old_values`, `new_values`, `reason`, `request_no`, `approver_id`) + `event_type/entity_type/entity_id`; reason/approver/request_no validated per `config/audit.php`; unknown event type rejected; unauthenticated actor -> `AuditWriteFailedException`; first v2 row continues the last legacy `record_hash`; `SystemAuditTrail::log()` still works (FR-016).
- [x] T020 [P] Write failing `tests/Feature/Safety/AuditLedgerRecordManyTest.php`: `recordMany` writes 1..500 rows with ONE head read, contiguous `chain_seq`, one shared `created_at`, all-or-nothing (a failing 3rd record leaves zero rows), >500 rejected, works inside caller transaction (savepoint) (INTEGRATION §2.1).
- [x] T021 [P] Write failing `tests/Feature/Safety/SerialNumberAllocatorTest.php`: `issue` collision retry + prefix isolation + gives up after N attempts with clear exception; `issueInt` next integer per scope; `withRetry` retries only on `UniqueConstraintViolationException`; no `lockForUpdate` used (INTEGRATION §2.2).

**Implementation**

- [x] T022 Create migration `database/migrations/2026_11_10_000001_extend_system_audit_trails_for_protected_ledger.php`: add `chain_version` (default 1), `chain_seq` (nullable, UNIQUE `uq_audit_chain_seq`), `entity_type`, `entity_id`, `old_values`, `new_values`, `reason`, `request_no` (idx), `approver_id` (idx, NO FK), idx `(entity_type, entity_id)`; all `hasColumn/hasIndex` guarded; triggers installed last via `AppendOnlyGuard::install()` when driver is sqlite (data-model §1).
- [x] T023 [P] Create migration `database/migrations/2026_11_10_000002_add_kind_to_backups_ledger_table.php`: `kind string(20) nullable` + index; do NOT touch the `type`/`status` enum-check columns.
- [x] T024 [P] Create migration `database/migrations/2026_11_10_000003_link_grade_logs_to_audit_ledger.php`: `audit_entry_id` unsignedBigInteger nullable + index (no FK); sqlite triggers `trg_gradelog_no_delete`/`trg_gradelog_no_update` via `AppendOnlyGuard`.
- [x] T025 [P] Create migration `database/migrations/2026_11_10_000004_add_branch_lookup_indexes.php` with the six `hasIndex`-guarded indexes (student_documents, enrollment_status_requests, study_type_change_requests by `student_id`; student_transfers `from_branch_id`/`to_branch_id`; administrative_requests `branch_id`).
- [x] T026 Implement `app/Services/Safety/AppendOnlyGuard.php` (sole holder of trigger DDL): `install()`, `remove()`, `suspended(Closure)` (drop/recreate in `finally`, writes a CRITICAL ledger row first), driver check `DB::getDriverName()==='sqlite'`, PostgreSQL equivalent documented in docblock only (Constitution VIII exception, Complexity Tracking).
- [x] T027 [P] Implement `app/Models/Builders/AppendOnlyBuilder.php` and trait `app/Models/Concerns/AppendOnly.php` (`newEloquentBuilder()`; `update/increment/decrement/delete/forceDelete` throw). Namespace per INTEGRATION §2 (`App\Models\Concerns\AppendOnly`).
- [x] T028 Implement `app/Services/Audit/AuditRecord.php` (DTO exactly as INTEGRATION §2.1, validation against `config/audit.php`) and `app/Services/Audit/AuditLedger.php::record()` (inside `DB::transaction`/savepoint, head = `max(chain_seq)`, v2 hash `["v2", previous_hash, chain_seq, created_at, event_type, user_id, branch_id, entity_type, entity_id, old_values, new_values, reason, request_no, approver_id, description, ip_address, payload]`, insert via `DB::table`, unique-violation retry <= 5 re-reading head, throws `AuditWriteFailedException`). Makes T019 pass.
- [x] T029 Implement `AuditLedger::recordMany(array $records): array` (single head read, contiguous seq block, shared `created_at`, all-or-nothing, max 500, same retry). Makes T020 pass.
- [x] T030 [P] Implement `app/Services/Safety/SerialNumberAllocator.php` (`issue`, `issueInt`, `withRetry`; no row locks). Makes T021 pass.
- [x] T031 Update `app/Models/SystemAuditTrail.php`: use `AppendOnly`, `fillable` for v2 columns, keep model hooks and `promoteToCanonical()`; `log()` stays best-effort (swallows) but forwards to the ledger writer so every new row is on the v2 chain; remove `verifyChainIntegrity` body in favour of `AuditLedger::verify` (added in US4).
- [x] T032 [P] Update `app/Models/BackupLedger.php` (`kind` fillable; `latestVerified(): ?{id,path,sha256,taken_at}` accessor used by 005/007) and `app/Services/EnterpriseBackupService.php::applyRetentionPolicy()` queries `whereNull('kind')` so PREDEPLOY rows are never pruned by the 7/4/monthly policy; teach `verifyIntegrity()` to accept absolute paths.

**Review notes (coordinator, 2026-11-06)**:
- RELEASE GATE: the append-only triggers abort the `ON DELETE SET NULL` (users/branches -> system_audit_trails) and the `ON DELETE CASCADE` (students -> grade_logs). 2.6.0 MUST NOT ship without US2 DeletionGuard covering users, branches and students (T051), otherwise deleting such a user/branch/student fails with a raw SQLite error.
- RELEASE GATE: `bacon/bacon-qr-code` (T011) requires the deploy.ps1 `composer install` step (US1) in the same release — vendor/ is gitignored.
- Legacy chain break: rehearsal on a copy of the dev DB shows the pre-existing legacy chain restarts at id 138 (zero previous_hash after a 2026-10-01 restore); main's old verifier reports the same break, so it is NOT a regression. T062 `audit:verify-chain` must report legacy breaks as `LEGACY_BREAK` (informational) separately from v2 breaks; prod likely has the same.
- Added `tests/Feature/Safety/OfflineAuditPromotionTest.php` (offline staged rows still promotable under triggers; promoted rows immutable).
- Rehearsal on dev DB copy: 10 pending migrations incl. 4 new ran clean; 244 audit rows preserved; 4 triggers installed.

**Checkpoint F**: ledger, allocator, append-only primitives and 4 migrations exist; T018-T021 green. User stories can proceed (US1 and US2 in parallel, US3 after US4's ledger wiring tasks as noted).

---

## Phase 3: User Story 1 — guaranteed backup before every deploy (P1) — FR-001..004, SC-001, SC-002

**Goal**: `deploy.ps1` takes a verified snapshot (DB + files) before `migrate --force`, stops on failure, never restarts on a half-migrated DB.
**Independent test**: `PredeployBackupCommandTest` + `DeployScriptContractTest` green; restore drill executed once.

- [x] T033 [P] [US1] Write failing `tests/Feature/Safety/PredeployBackupCommandTest.php` (file DB): snapshot created, `PRAGMA integrity_check`=ok, sha256 + `.manifest.json`, ledger `kind=PREDEPLOY`/`type=manual`/`status=completed`; low free space -> exit 1 + Arabic message; non-writable dir -> exit 1; `--db-only` explicit override logged; retention keeps >= 5, never deletes the only one, `--no-prune`; scheduled `applyRetentionPolicy` ignores PREDEPLOY; failure leaves no partial files and marks row `failed` (FR-001..004).
- [x] T034 [P] [US1] Write failing `tests/Feature/Safety/DeployScriptContractTest.php` (static scan of `deploy.ps1`): `iiis:predeploy-backup` appears before `migrate --force`; no `systemctl restart` on migrate failure path; `composer.lock` change detection + `composer install --no-dev --optimize-autoloader`; three separate SSH calls; `-PullBackup/-SkipRehearsal/-Maintenance/-DbOnly` parameters exist (FR-001/003).
- [x] T035 [US1] Implement `app/Services/Backup/PredeployBackupService.php`: preflight free space (>= 2x db + files), `VACUUM INTO` snapshot, verify (integrity, FK check recorded, key-table row counts into manifest, sha256), `rsync -a --link-dest` of `storage/app/private` + `storage/app/public` (copy fallback only < 1 GB), ledger row, retention (min 5, never the only one), audit rows `PREDEPLOY_BACKUP_CREATED/FAILED` (research §1).
- [x] T036 [US1] Implement `app/Console/Commands/PredeployBackupCommand.php` (`iiis:predeploy-backup {--release=} {--db-only} {--no-prune} {--json}`, exit codes and JSON per contracts/cli-commands.md §1). Makes T033 pass.
- [x] T037 [US1] Modify `deploy.ps1`: split into remote A (`git pull --ff-only`, `composer.lock` diff detection, composer preflight + install), remote B (pending-migration count, predeploy backup; rehearsal call added in T093), remote C (`[down]` -> `migrate --force` -> `db:seed SystemChangelogSeeder` -> `db:seed OfficialSignatoriesSeeder` -> clear caches -> restart -> `[up]`); on migrate failure print snapshot path + manifest + restore reference and DO NOT restart; add `-PullBackup`, `-SkipRehearsal` (loud log), `-Maintenance`, `-DbOnly`. Makes T034 pass.
- [x] T038 [P] [US1] Write `docs/ops/restore-runbook.md`: the 10-step restore (quickstart §5), rollback of triggers, expected times; include the vault `rsync` step. (SC-002.)
- [ ] T039 [US1] Restore drill (SC-002): on a restored copy follow the runbook end-to-end, time it (< 30 min, <= 10 steps), record result in `docs/ops/restore-runbook.md`. Manual, needs T036-T038.

---

**US1 review notes (coordinator, 2026-11-06)**: prod runs classic FrankenPHP (no Octane/worker) so pulled code is served on the next request. Added maintenance mode: `artisan down --retry=60` (old code) after the dirty check and before `git pull`; `artisan up` only after the restart. Failure at git-pull/composer/predeploy-backup ⇒ `git reset --keep "$PREV_HEAD"` + `artisan up` (DB untouched); failure at migrate/seed/caches/restart ⇒ site stays in maintenance with restore instructions. Verified by 3 new contract tests and an end-to-end sandbox simulation (bare git repo + stub php/composer/systemctl) of success, composer-fail, backup-fail, migrate-fail; base64 transport from PowerShell verified (4,692 chars, no CR, `bash -n` OK). T039 restore drill still manual.

## Phase 4: User Story 2 — block deletion of academic records (P1) — FR-005..011, SC-003

**Goal**: one data-driven `DeletionGuard` in front of every cascading delete path; `duplicateCourses` never deletes.
**Independent test**: all `DeletionGuard*` tests + `DuplicateCoursesNeverDeletesTest` green; existing deletion tests updated.

- [x] T040 [P] [US2] Write failing `tests/Feature/Safety/DeletionGuardStudentTest.php`: student with grades / `academic_number` / grade logs / attendance / transfers / status or type requests / issued document -> 409 `DELETION_BLOCKED` with Arabic message, counts and `archive` alternative, rows intact, `DELETION_BLOCKED` ledger row, super_admin also blocked, archived student blocked; numberless draft deletable and ledger `STUDENT_DELETED_PERMANENTLY` written; counts use unscoped `DB::table` (branch user cannot get a false "empty") (FR-005/008/009).
- [x] T041 [P] [US2] Write failing `tests/Feature/Safety/DeletionGuardYearCourseTest.php`: year with grades/batches/enrolled students -> 409 (was 422); empty year deletable; course with grades -> 200 `action:deactivated`; study year / department / class guards (FR-006/007).
- [x] T042 [P] [US2] Write failing `tests/Feature/Safety/DeletionGuardUserBranchTest.php`: user or branch owning `system_audit_trails` rows -> 409 with `deactivate` alternative; no `SET NULL` ever executed on audit rows (research §3).
- [x] T043 [P] [US2] Write failing `tests/Feature/Safety/DuplicateCoursesNeverDeletesTest.php`: target year with/without grades; `overwrite=true` ignored (`overwrite_ignored: true`); response `copied/skipped/skipped_codes`; target courses with grades untouched; empty target works (FR-010, US2.5/6).
- [x] T044 [P] [US2] Write failing `tests/Feature/Safety/DeletionGuardCoverageTest.php`: static scan of `app/` for `->delete()`/`forceDelete`/`::destroy` on guarded models outside an allow-list proves each is routed through `DeletionGuard` (FR-011, >= 10 paths — SC-003).
- [x] T045 [US2] Implement `app/Services/Safety/GuardResult.php` + `app/Services/Safety/DeletionGuard.php` (`check(entity,id)`, `assertDeletable()` re-checked inside the delete transaction, counts per blocker, `blocker_columns`, alternative) and complete `config/deletion_guard.php` for all eight entities (document in file header that 003-007 only APPEND rows: `student_enrollments`, `rule_sets`, `subjects`, `mark_sheets`, `marks`, `enrollment_results`, `issued_documents`, `legacy_study_numbers`).
- [x] T046 [P] [US2] Create `app/Http/Concerns/RespondsToBlockedDeletion.php` (409 envelope `{success:false,status:'error',code:'DELETION_BLOCKED',message,blockers[],alternative}` + ledger row).
- [x] T047 [US2] Wire `app/Http/Controllers/Api/StudentController.php::destroy` (~L2177-2186) through the guard; remove the direct `StudentGrade` deletion; cleanup of draft documents/notes only after the guard passes, same transaction; ledger old values on success. (`rejectAndPurgeNonLibyan` is NOT touched here — replaced by 002.)
- [x] T048 [P] [US2] Wire `app/Http/Controllers/Api/SettingsController.php`: `deleteYear` via guard (409) and `duplicateCourses` (~L433) — delete the target-year `Course::where(...)->delete()` branch, accept-and-ignore `overwrite`, return copied/skipped report.
- [x] T049 [P] [US2] Wire `app/Http/Controllers/Api/CourseController.php::destroy` (~L344, keeps deactivate-when-grades behaviour, rule now lives in the guard) and `app/Services/StudyYearDeletionService.php` (delegate blockers to `DeletionGuard`).
- [x] T050 [P] [US2] Wire `app/Http/Controllers/Api/AcademicStructureController.php` (`destroyStudyYear` ~L264, `destroyDepartment` ~L403, `destroyBranchClass` ~L539) via the guard (409 for blocked).
- [x] T051 [P] [US2] Wire `app/Http/Controllers/Api/UserController.php::destroy` (~L389-391) and `app/Http/Controllers/Api/BranchOperationsController.php::safeDeleteBranch` (~L1185): users/branches with audit rows -> guard 409 + deactivate alternative (keep existing `branch_status=CLOSED` behaviour).
- [x] T052 [US2] Update existing tests: `StudentArchivingAndDeletionTest::test_super_admin_can_permanently_delete_student_and_cascade_data` (numberless draft + add 409 counter-case), `StudyYearSafeDeletionTest` (422 -> 409), `UserDeletionTest`; run `php artisan test --filter="Deletion|Archiving|StudyYear|UserDeletion"`.

---

## Phase 5: User Story 3 — protect `grade_logs` from loss (P1) — FR-012..015

**Goal**: no fallback user, mandatory real reason after approval, grade logs never deleted/updated by app paths, mirrored to the ledger.
**Depends on**: Phase 2 (ledger, AppendOnly), T047 (student delete guarded).

- [x] T053 [P] [US3] Write failing `tests/Feature/Safety/GradeLogProtectionTest.php`: no user-1 fallback (unauthenticated -> `AuditWriteFailedException`, grade unchanged); locked/approved batch needs reason >= 5 chars (ValidationException, Arabic), no canned text; unlocked allows NULL reason; `GradeLog` update/delete via model, builder and raw `DB::table` all fail; deleting a student/grade through any app path is refused (US3.1); mirrored ledger row exists and `grade_logs.audit_entry_id` links it; approval/unlock events are queryable from the same ledger by `entity_type=student_grade` (FR-012..015); existing rows survive migrations (US3.2).
- [x] T054 [US3] Modify `app/Services/ForensicGradeLoggerService.php` (~L28-47): remove user-1 fallback and canned reason, accept `reason`, apply the post-approval reason rule, dual-write via `AuditLedger::record()` in the same transaction and set `audit_entry_id`.
- [x] T055 [US3] Modify `app/Models/GradeLog.php` (`AppendOnly`, `audit_entry_id`) and `app/Http/Controllers/Api/FastGradeEntryController.php` (pass the user-entered reason; wrap `logChange` + approve/unlock in `AuditLedger` inside the business transaction so an audit failure rolls the grade change back). Makes T053 pass.
- [x] T056 [US3] Update/verify existing tests `GradeControlAndForensicAuditTest`, `AuditVerificationDeepInspectionTest` (adjust only assertions on the old canned reason/user fallback); run them green.

---

## Phase 6: User Story 4 — extended, protected, verifiable audit trail (P1) — FR-016..022, SC-004, SC-005

**Goal**: fail-loud ledger, no forks, append-only at three layers, `audit:verify-chain`, legacy rows keep verifying.

- [x] T057 [P] [US4] Write failing `tests/Feature/Safety/AuditLedgerFailLoudTest.php`: forced writer failure (event listener/mock) rolls back the grade change and surfaces an Arabic error; no silent swallow in `record()` while `SystemAuditTrail::log()` stays best-effort (FR-017, US4.2, SC-004).
- [x] T058 [P] [US4] Write failing `tests/Feature/Safety/AuditLedgerConcurrencyTest.php` (file SQLite via T016): injected unique collisions -> retried, no duplicate `chain_seq`, chain verifies; 20 sequential retries (FR-018, US4.3).
- [x] T059 [P] [US4] Write failing `tests/Feature/Safety/AuditChainVerifyCommandTest.php`: intact -> exit 0 + counts (legacy L / v2 V); tamper cases (edit a field, delete a row with triggers suspended, reorder `chain_seq`, gap) -> exit 1 naming first broken id/`created_at`/reason (`PREV_MISMATCH|HASH_MISMATCH|SEQ_GAP|MISSING_FIELD`); legacy rows verify with the unchanged v1 formula; offline-staged rows skipped; chunked 2,000 (FR-019/021, SC-005).
- [x] T060 [P] [US4] Write failing `tests/Feature/Safety/AuditAppendOnlyTest.php`: update/delete/increment via Eloquent, builder and `DB::table()` (trigger) rejected; staged->canonical promotion still works; user/branch FK `SET NULL` aborted (FR-020, US4.6).
- [x] T061 [P] [US4] Write failing `tests/Feature/Safety/AppendOnlyGuardCommandsTest.php`: `app:reset-branches` and `app:prepare-production-launch` still require `--allow-production` + typed DB name (extend `DestructiveCommandsGuardTest`), run inside `AppendOnlyGuard::suspended()`, write a CRITICAL ledger row first, and triggers are reinstalled afterwards even on exception.
- [x] T062 [US4] Implement `AuditLedger::verify(?string $connection, ?int $fromSeq): VerifyReport` (phase A legacy by id with v1 formula, phase B v2 by `chain_seq`: previous hash, contiguity, recomputed hash from raw strings; `chunkById(2000)`, memory < 64 MB at 500k rows) + `VerifyReport` value object. Makes T059 (logic) pass.
- [x] T063 [US4] Implement `app/Console/Commands/VerifyAuditChainCommand.php` (`audit:verify-chain {--connection=} {--from-seq=} {--chunk=2000} {--json}`, Arabic output `السلسلة سليمة: N سجل`, progress bar on TTY, exit codes) and schedule it daily 03:30 in `routes/console.php`; on failure `Log::critical` + `SystemErrorLog` row + ledger `AUDIT_CHAIN_BROKEN`, no `BranchNotice` (research §12).
- [x] T064 [P] [US4] Modify `app/Console/Commands/PrepareProductionLaunch.php` (~L96) and `app/Console/Commands/ResetBranchesData.php` (~L83): wrap destructive work in `AppendOnlyGuard::suspended()` after the existing confirmations. Makes T061 pass.
- [x] T065 [US4] Update `tests/Feature/SecurityPhaseOneComprehensiveTest.php` (~L305 `SystemAuditTrail::withoutGlobalScopes()->delete()`) to use `AppendOnlyGuard::suspended()`; run `php artisan test --filter="Audit|SecurityPhaseOne|DestructiveCommands"`.
- [x] T066 [P] [US4] Write `tests/Feature/Safety/AuditWriteLoadTest.php` (`@group load`, file DB): 5,000 ledger writes inside IMMEDIATE transactions p95 < 10 ms, >= 200 writes/s target documented, `recordMany` batches of 500, chain intact afterwards; record numbers in `docs/ops/release-checklist.md` (Constitution VII documented load test; INTEGRATION K-11).

---

## Phase 7: User Story 6 — branch isolation on unprotected tables (P1) — FR-025..027, SC-007

**Goal**: scopes on `AdministrativeRequest`, `StudentTransfer`, `EnrollmentStatusRequest`, `StudentDocument` (+ `StudyTypeChangeRequest`); each endpoint has a cross-branch test.
**Depends on**: T025 (indexes).

- [x] T067 [P] [US6] Write failing `tests/Feature/Safety/BranchIsolationAdminRequestTest.php`: `GET/POST /admin-requests`, `POST /admin-requests/{id}/decide` — foreign-branch id -> 404, list omits foreign rows, branch user cannot write for another branch, central (GLOBAL_SCOPE) sees all.
- [x] T068 [P] [US6] Write failing `tests/Feature/Safety/BranchIsolationTransferTest.php`: `POST /student-workflow/transfer-request/{id}/step`, `GET /student-workflow/requests?track=transfer`, `GET /student-workflow/transfers/export`, comments endpoints — from- and to-branch users see it, third branch 404/filtered; all four stages of the handshake still work (US6.2/6.6).
- [x] T069 [P] [US6] Write failing `tests/Feature/Safety/BranchIsolationStatusRequestTest.php` (`GET|POST /students/{s}/file/status-requests`, `POST /student-workflow/status-request/{id}/action`, workflow list) and `BranchIsolationStudyTypeRequestTest.php` (`POST /student-workflow/system-request/{id}/action`, workflow list): foreign branch 404/filtered, central sees all.
- [x] T070 [P] [US6] Write failing `tests/Feature/Safety/BranchIsolationStudentDocumentTest.php`: `POST/DELETE /students/{s}/file/documents`, `GET /students/{s}` embedded documents, `GET /students/pending-registrations` — foreign document 404, embedded list empty, download denied.
- [x] T071 [P] [US6] Write failing `tests/Feature/Safety/BranchScopeConsoleContextTest.php`: scheduled commands (`MonitorAbsenceThresholds`, etc.) and a no-user context read these tables unscoped with the same results as before (FR-027).
- [x] T072 [P] [US6] Create `app/Models/Scopes/TransferBranchScope.php` (`from_branch_id = :b OR to_branch_id = :b`) and `app/Models/Scopes/StudentBranchScope.php` (`whereIn('<table>.student_id', students of branch)` via query builder, no recursion into Student scope); both skip when unauthenticated or `hasGlobalAccessScope()`.
- [x] T073 [US6] Apply scopes in models: `app/Models/AdministrativeRequest.php` (`BelongsToBranch`), `StudentTransfer.php` (`TransferBranchScope`), `EnrollmentStatusRequest.php`, `StudyTypeChangeRequest.php`, `StudentDocument.php` (`StudentBranchScope`). Makes T067-T071 pass.
- [x] T074 [US6] Re-verify existing consumers: `StudentTransferWorkflow` (destination manager via `to_branch_id`), `StudentWorkflowController::getSummaryCounters/getRequests`, `AdministrativeRequestController::index`; run `php artisan test --filter="RolePermissionMatrix|BranchDataIsolation|BranchManagerIdorIsolation|Transfer|Workflow"` and fix `withoutGlobalScopes` assumptions (do not weaken isolation tests).

---

## Phase 8: User Story 5 — local QR, no third-party calls (P2) — FR-023, FR-024, SC-006

- [x] T075 [P] [US5] Write failing `tests/Feature/Safety/LocalQrServiceTest.php`: `svg()` deterministic, no `<script>`, no `http` fetch; payload > `max_payload` -> 422 `QR_PAYLOAD_TOO_LONG`; `dataUri()` base64 SVG; decode check when `ext-gd` + dev decoder available (skipped otherwise).
- [x] T076 [P] [US5] Write failing `tests/Feature/Safety/NoExternalQrRegressionTest.php`: grep `app/ resources/ public/js` and the CSP header — no `qrserver` (US5.3, SC-006).
- [x] T077 [P] [US5] Write failing `tests/Feature/Safety/QrEndpointsTest.php`: `GET /api/v1/qr/document/{uuid}.svg` (auth + `students.view|reports.print_official`, foreign branch 404, `Cache-Control private`), `GET /qr/verify-home.svg` and `GET /verify/{uuid}/qr.svg` (public, throttled, 404 for unknown uuid), `GET /students/{id}/card` has `qr_svg` and payload has NO `national_id`; `503 QR_UNAVAILABLE` when disabled.
- [x] T078 [US5] Implement `app/Services/Qr/LocalQrService.php` (`svg(string $payload, int $size = 240, string $ecc = 'M'): string`, `dataUri(...)`; bacon SVG backend) per INTEGRATION §2. Makes T075 pass.
- [x] T079 [US5] Create `app/Http/Controllers/Api/QrController.php` and routes in `routes/api.php` / `routes/web.php` (permissions, throttles per contracts/http-endpoints.md §3).
- [x] T080 [US5] Modify `StudentController::getCard()` to return server-built `qr_svg` (payload `IIIS:STU:<academic_number>` + verification URL, no national ID); replace third-party calls in `resources/views/dashboard/sections/students.blade.php` (~L2892) and `transcripts.blade.php` (~L149 -> `/qr/verify-home.svg`); remove `api.qrserver.com` from `app/Http/Middleware/SecurityHeadersMiddleware.php` (~L29 `img-src`). Makes T076/T077 pass.
- [ ] T081 [US5] Manual check: student card with DevTools Network (only `data:`/same-origin), phone scan opens `/verify/<uuid>`, network disconnected still renders (quickstart §2.5).

---

**US3/US4/US6 review notes (coordinator, 2026-11-06)**: full suite 515 passed ×2 runs (earlier backup-test failures were caused by two agents running suites concurrently on shared storage — not reproducible alone). `audit:verify-chain` on a copy of real data: `LEGACY_BREAK id=138` informational, exit 0 (1 with --strict); a new login appended v2 row id and chain stays intact. US6 leaks confirmed failing-first (5 models + 5 endpoints returned 403/leaked; live-notifications bell showed all branches' pending requests — `BranchIsolationLiveAlertsTest` added by coordinator, fails without the scope). Real-data check: every user without branch_id has a GLOBAL_SCOPE role, every branch role user has a branch.

## Phase 9: User Story 7 — sensitive files off the public disk (P2) — FR-028..030, SC-008

- [x] T082 [P] [US7] Write failing `tests/Feature/Safety/SensitiveFileStorageTest.php`: new photo/signature/medical land in the vault (`students/photos|signatures|medical`), not the public disk; public `/storage/...` URL 404; signed URL works for same branch, 403 for other branch and for unauthorized permission; `.pdf` with executable content rejected; base64 with wrong MIME rejected (content sniffing); `FILE_REJECTED` 422 aborts the whole request transactionally; excuse attachments and transfer documents go to the vault; unknown category/`..` path -> 400 (FR-028/030).
- [x] T083 [P] [US7] Write failing `tests/Feature/Safety/LegacyVaultMigrationTest.php`: `--dry-run` changes nothing; real pass copies + verifies sha256 + CSV + column update in short transaction; originals kept; `--rollback=<csv>` restores column values; `--finalize=<csv>` deletes originals only when vault hash verifies and refuses on mismatch; exit 1 when any file failed, rest still processed (FR-029).
- [x] T084 [US7] Modify `app/Services/SecureFileVaultService.php` (`storeMany` helper, categories) and `app/Models/Student.php` (vault-aware `signature_url`, `medical_report_url` accessors alongside existing `profile_photo_url`).
- [x] T085 [US7] Modify `StudentController::store/update` (~L253-290, L438-466) and `saveBase64File()` (~L1909-1962): photo/signature/medical through `storeSecure()`, magic-byte sniffing for base64, size <= 10 MB, `FILE_REJECTED` envelope; `getCard` uses the new URL accessors; keep `/storage/` fallback only for legacy paths.
- [x] T086 [P] [US7] Modify `app/Http/Controllers/Api/StudentFileController.php` (`addExcuse`, `transferStudent` attachments -> vault).
- [x] T087 [US7] Modify `app/Http/Controllers/Api/SecureVaultDownloadController.php` and its route: `permission:students.view|reports.print_official`, category allow-list, `..` rejection (400), best-effort `SECURE_FILE_ACCESSED` ledger row, `UNAUTHORIZED_FILE_ACCESS_ATTEMPT` on branch-dir mismatch (also `hq/` medical for non-central users). Makes T082 pass.
- [x] T088 [US7] Implement `app/Console/Commands/MigrateLegacySensitiveFilesCommand.php` (`iiis:vault-migrate-legacy {--dry-run} {--limit=200} {--finalize=} {--rollback=}`, CSV in `storage/app/vault-migration/<ts>.csv`). Makes T083 pass. (`--finalize` is NOT run in this release — a later release after verification.)

**US7 review notes (implementation, 2026-11-06)**:
- `iiis:vault-migrate-legacy` is **dry-run by default**; a real pass needs `--apply` (explicit `--dry-run` always wins). It copies, decrypts the vault copy and compares sha256 with the original (byte-identical copy: EXIF stripping is skipped for migration), then switches the column only `WHERE column = old_path`. Originals are never moved or deleted. `--limit` counts students; `--from-id=<n>` is a cursor to step past students whose files fail (printed at the end of each run). One `LEGACY_FILES_MIGRATED` ledger row per applied batch (system actor allowed); `--rollback=<csv>` writes `LEGACY_FILES_MIGRATION_ROLLED_BACK`.
- `--finalize` is **deferred**: the command refuses (exit 1, "deferred, requires explicit approval") and changes nothing. A later release, after verification and explicit approval, may implement deleting originals.
- Download of another branch's file keeps the contract status 403 + `UNAUTHORIZED_FILE_ACCESS_ATTEMPT` ledger row (not 404); `hq/` medical files are central-only.
- New vault categories: `students/excuses`, `students/transfers` (allow-list in `SecureVaultPaths::ALLOWED_PATH_PATTERN`). Still on the public disk (out of US7 scope): `StudentWorkflowController` request attachments (`requests/status|system|transfer`) and branch photos/logo.

---

## Phase 10: User Story 8 — migration rehearsal on a restored production copy (P2) — FR-031, FR-032, SC-009

- [x] T089 [P] [US8] Write failing `tests/Feature/Safety/MigrationRehearsalCommandTest.php` (file DB): source copy left byte-identical; pending migration applied only to the copy; a test migration that deletes rows -> exit 1 naming the migration; `expected_data_migrations` growth allowed; `PRAGMA integrity_check`/`foreign_key_check` + `AuditLedger::verify('rehearsal')` in report; "nothing to rehearse" exit 0; report.json fields per contracts/cli-commands.md §2; dev and live DB never opened for writing.
- [x] T090 [US8] Implement `app/Services/Backup/MigrationRehearsalService.php` (copy source / decrypt `.enc`, runtime connection `rehearsal`, `Migrator::usingConnection`, before/after row counts, seeders on `--with-seeders`, report JSON + human summary, `--keep`).
- [x] T091 [US8] Implement `app/Console/Commands/MigrationRehearsalCommand.php` (`iiis:rehearse-migration {--from-file=} {--from-ledger=} {--latest-predeploy} {--live-copy} {--with-seeders} {--keep} {--json}`). Makes T089 pass.
- [x] T092 [US8] Extend `AuditLedger::verify()` to accept the `rehearsal` connection name and ensure legacy+v2 chains verify on a restored copy (reuse T062; test in T089).
- [x] T093 [US8] Wire the rehearsal into `deploy.ps1` remote B (runs `iiis:rehearse-migration --live-copy --with-seeders` when `migrate:status` shows pending migrations and `-SkipRehearsal` is absent; non-zero stops before backup/migrate); extend `DeployScriptContractTest` (T034) accordingly (FR-032). **Implemented as opt-in `-Rehearse`** (runs before maintenance mode on a temp export of `origin/main`, exit 6 aborts before any change); default deploy unchanged.
- [x] T094 [P] [US8] Document in `docs/ops/release-checklist.md` the mandatory per-release step (quickstart §4): pull snapshot, run rehearsal, acceptance criteria (exit 0, `pending_migrations` exact, every `delta >= 0`, integrity ok, FK violations not above baseline, audit chain intact), attach `rehearsal.json` to release notes; this checklist is the template every later feature (002-008) copies.

---

**US5/US8 review notes (coordinator, 2026-11-06)**: T093 rehearsal step hardened — the NEW code must never boot with its default connection on the LIVE database (error logger/cache/sessions use the default connection). The live file is now only read by a read-only `VACUUM INTO` (PDO `SQLITE_OPEN_READONLY`) into `$REH_DIR/live-copy.sqlite`, then `DB_DATABASE="$REH_COPY" artisan iiis:rehearse-migration --from-file="$REH_COPY"`. New contract test `test_rehearsal_never_points_new_code_at_the_live_database`. Rehearsal on a real-data copy initially FAILED on `ROWS_LOST administrative_settings` caused by the already-shipped intentional `2026_10_27_000002_remove_official_stamp` (pending only in the drifted dev DB) — added `backup.rehearsal.reviewed_row_deletions` keyed by migration+table (2 new tests: reviewed loss passes; another migration's loss in the same table still fails). Re-run on real-data copy: 10 migrations, integrity ok, FK 0, audit chain intact, seeders OK. Deploy sandbox simulation re-run: 4 scenarios unchanged. Full suite 552 passed.

**US7 review notes (coordinator, 2026-11-06)**: full suite 577 passed. `rejectAndPurgeNonLibyan` keeps its pre-existing v2.5.8 behaviour (deletes the purged student's files; covered by `NonLibyanRegistrationTest::test_hq_rejection_purges_the_student_its_documents_and_their_files`), now also for vault paths; purged vault files remain recoverable from `vault_mirror` (never pruned). Client decision C-6 (rejected files never deleted, status «مرفوض») MUST replace this purge in feature 002 for rows AND files together — do not partially change it in 001. Follow-ups: StudentWorkflowController request attachments still on the public disk; `update()` does not discard vault files if its transaction fails after upload; `iiis:vault-migrate-legacy` never deletes originals (`--finalize` refuses) — run on the VPS only by the user: dry-run, then `--apply --limit=200`, review CSV, repeat. Foreign-branch vault download returns 403 + `UNAUTHORIZED_FILE_ACCESS_ATTEMPT` per contract.

## Phase 11: Polish, release 2.6.0 and ops gates

- [ ] T095 [P] Extend the existing `tests/Feature/ReleaseVersionAndSopTest.php` (write before T096, must fail first): changelog `2.5.9` (`requires_migration: false`) and `2.6.0` (`requires_migration: true`) present and ordered, SOP codes `SOP-SAF-01..04` unique with defined actions.
- [ ] T096 Add version `2.6.0` entries to `database/seeders/SystemChangelogSeeder.php` (backup gate, deletion guard, audit ledger, local QR, branch isolation, vault, rehearsal) and update/add SOP entries in `resources/views/dashboard/sections/procedures.blade.php`: `SOP-SAF-01` (backup/restore incl. predeploy, extends the 2.5.9 entry), `SOP-SAF-02` (deletion refusal and alternatives), `SOP-SAF-03` (chain verification and what to do on `AUDIT_CHAIN_BROKEN`), `SOP-SAF-04` (migration rehearsal). Run `ReleaseVersionAndSopTest` (FR-033).
- [ ] T097 [P] Run the full suite `php artisan test`; resolve remaining red tests listed in quickstart "Existing tests that must be updated" (`RolePermissionMatrixTest`, `BranchDataIsolationTest`, `BranchManagerIdorIsolationTest` must pass unchanged).
- [ ] T098 [P] Add `docs/ops/deletion-guard-registry.md` (how later features append `config/deletion_guard.php` rows, with the INTEGRATION §2 list) and a short README block in `config/audit.php` listing event types reserved for 002-008.
- [ ] T099 **Migration rehearsal on a restored production backup** (release gate): `deploy.ps1 -PullBackup` / `scp` newest snapshot to `storage/app/rehearsal/prod_copy.sqlite`; `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders --keep --json > rehearsal.json`; accept only per T094 criteria (exactly the 4 migrations of 001 pending, 0 negative deltas, audit chain intact, each migration < 30 s); attach to release notes.
- [ ] T100 Run the targeted suite with the PRODUCTION binary on the VPS copy: `/usr/local/bin/frankenphp php-cli vendor/bin/phpunit --filter "Qr|AuditLedger"` in a throw-away tree (bacon-qr-code on PHP 8.5.12; research §7) — gate for T104.
- [ ] T101 Ops pre-check before 2.6.0 deploy: O-1/O-2/O-3 verified (T017), `composer` path configured for `deploy.ps1`, backup dir writable and free space >= 3x DB+files, a manual `iiis:predeploy-backup --release=test` succeeds, restore drill (T039) recorded, `SC-002` time < 30 min.
- [ ] T102 [P] Run the quickstart manual checklist §2 (items 1-8) on the dev DB with the existing Tripoli branch-manager QA account (do not create another); fix gaps.
- [ ] T103 [P] Record rollback notes in `docs/ops/restore-runbook.md` (quickstart §6: `AppendOnlyGuard::remove()`, scope line revert, `config('qr.enabled')`, `--finalize` deferral).
- [ ] T104 Deploy 2.6.0: `.\deploy.ps1 -msg "v2.6.0: safety foundation" -PullBackup`; expected sequence pull -> composer install (lock changed) -> rehearsal -> predeploy backup -> migrate -> seeders -> restart. Post-deploy: `artisan audit:verify-chain` exit 0, GM sees 2.6.0 in the updates log, scheduled `audit:verify-chain` appears in the next-morning log, `iiis:vault-migrate-legacy --dry-run` report saved (real pass and `--finalize` scheduled as a follow-up decision, FR-029).

---

## Dependencies & Execution Order

```
Phase 0 HOTFIX (T001-T010) ───────────────► ships alone as 2.5.9 (no dependency on any other phase)
Phase 1 Setup (T011-T017)
   └─► Phase 2 Foundational (T018-T032)  [BLOCKS all stories]
          ├─► US1 Predeploy backup (T033-T039)   ─┐
          ├─► US2 DeletionGuard   (T040-T052)     │ parallel after Phase 2
          ├─► US4 Audit hardening (T057-T066)     │
          ├─► US6 Branch isolation(T067-T074)     │
          ├─► US5 Local QR        (T075-T081)     │ P2: after P1 stories, or in parallel by another dev
          ├─► US7 Vault           (T082-T088)     │
          │      US3 grade_logs   (T053-T056) needs T047 (US2 student delete) and T028 (ledger)
          └─► US8 Rehearsal       (T089-T094) needs T062 (verify) and T037 (deploy.ps1)
                                  ▼
                      Phase 11 Polish & release (T095-T104)
```
- US1 needs US8's T093 only for the rehearsal call inside `deploy.ps1`; US1 is shippable without it (T037 leaves a clearly marked hook).
- Within each story: tests (red) -> models/services -> controllers/commands -> integration.
- `deploy.ps1` is edited by T037 then T093: serialize those two.

### Parallel execution examples
- Phase 0: T001, T002, T003 (three test files) in parallel; then T004/T005/T006 in parallel (three different files).
- Phase 2: T018-T021 tests together; T023, T024, T025 migrations together after T022's design is fixed; T027, T030, T032 together.
- After Phase 2: US1, US2, US4, US6 teams in parallel; all `[P]` test-writing tasks inside a story in parallel.
- US2 wiring T048-T051 (four different controllers) in parallel after T045/T046.

## Implementation Strategy

**MVP = Phase 0 (hotfix 2.5.9) shipped alone**, then Phase 1 + 2 + **US1** (verified pre-migrate backup gate) — the minimum that makes every later migration in 002-008 safe (INTEGRATION gate step 1 additionally needs the rehearsal (US8) and the restore drill). Recommended increments for 2.6.0: Foundational -> US1 -> US2+US3 -> US4 -> US6 -> US8 -> US5 -> US7 -> Polish. US5/US7/US8 are P2 and can be cut from 2.6.0 without blocking 002 EXCEPT: 002 needs `AuditLedger`, `SerialNumberAllocator`, `AppendOnlyGuard`, branch scopes (US6), `DeletionGuard`, predeploy backup and the rehearsal (gate G1) — so US1, US2, US4, US6, US8 + Foundational are the true release-blocking set; US5 (006 needs it) and US7 may follow as 2.6.x if time-boxed.

## FR / SC coverage matrix

| Requirement | Tasks |
|---|---|
| FR-001, FR-002 | T033, T035, T036, T037 |
| FR-003 | T034, T037, T038 |
| FR-004 | T033, T035, T032 |
| FR-005 | T040, T045, T047 |
| FR-006 | T041, T045, T048 |
| FR-007 | T041, T049 |
| FR-008, FR-009 | T040, T045, T046 |
| FR-010 | T043, T048 |
| FR-011 | T044, T047-T051 |
| FR-012 | T053, T055, T056 |
| FR-013, FR-014 | T053, T054 |
| FR-015 | T053, T054, T055 |
| FR-016 | T019, T022, T028 |
| FR-017 | T057, T055 |
| FR-018 | T058, T028 |
| FR-019 | T059, T062, T063 |
| FR-020 | T060, T022, T024, T026, T027 |
| FR-021 | T059, T062 |
| FR-022 | T028, T029, T020, T098 |
| FR-023, FR-024 | T075-T080 |
| FR-025, FR-026 | T067-T070, T072, T073 |
| FR-027 | T071 |
| FR-028, FR-030 | T082, T084-T087 |
| FR-029 | T083, T088, T104 |
| FR-031, FR-032 | T089-T094, T099 |
| FR-033 | T008, T095, T096 |
| SC-001 | T033, T034, T037 |
| SC-002 | T039, T101 |
| SC-003 | T044 (+T040-T043) |
| SC-004 | T057, T019 |
| SC-005 | T059 |
| SC-006 | T076, T077, T081 |
| SC-007 | T067-T071 |
| SC-008 | T082 |
| SC-009 | T089, T099 |
| Constitution VII load test | T066 |
| INTEGRATION K-1 (vault backup) | T001-T010 |
| INTEGRATION K-3 (composer on deploy) | T034, T037, T101 |
| INTEGRATION O-1..O-3 | T009, T017, T101 |
