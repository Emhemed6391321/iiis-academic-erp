# Quickstart & Verification: Safety Foundation

Prereqs: PHP 8.2+ locally, `composer install` (adds `bacon/bacon-qr-code`), SSH access for the deploy checks. Commands run from the project root.

## 1. Automated verification (CI / pre-commit)

```
composer install
php artisan test --filter=Safety          # new suite tests/Feature/Safety
php artisan test                          # whole suite must stay green (updated tests listed below)
```

### Test matrix (new, `tests/Feature/Safety/`)

| Test class | Covers | Spec |
|---|---|---|
| `PredeployBackupCommandTest` | snapshot created + integrity ok + sha256 + ledger `kind=PREDEPLOY`; low-space failure; non-writable dir failure; retention keeps >=5 and never the only one; `applyRetentionPolicy` ignores PREDEPLOY | FR-001..004, US1 |
| `BackupIncludesVaultTest` | vault file in `createBackup` archive and restored | research §2 |
| `DeployScriptContractTest` | static check: `deploy.ps1` calls `iiis:predeploy-backup` before `migrate --force`, does not restart on migrate failure, contains `composer.lock` detection | FR-001/003 |
| `DeletionGuardStudentTest` | student with grades / academic_number / logs / transfers / issued doc -> 409, rows intact; draft without number deletable; super_admin also blocked; archived student blocked | US2, FR-005, FR-008 |
| `DeletionGuardYearCourseTest` | year with grades/students -> 409; empty year deletable; course with grades -> deactivated; study year / department / class guards | FR-006/007 |
| `DeletionGuardUserBranchTest` | user/branch with audit rows -> 409 + deactivate alternative | research §3 |
| `DuplicateCoursesNeverDeletesTest` | target year with/without grades; `overwrite=true` ignored; report counts | FR-010, US2.5/6 |
| `DeletionGuardCoverageTest` | every `->delete()` call site in `app/` that targets a guarded entity is routed through the guard (static scan with an allow-list) | FR-011 |
| `GradeLogProtectionTest` | no user-1 fallback; locked batch requires reason >=5 chars; no canned text; GradeLog update/delete (model, builder, raw SQL) all fail; mirrored ledger row exists | FR-012..015 |
| `AuditLedgerRecordTest` | seven fields persisted as columns; reason/approver/request_no validated per `config/audit.php`; `log()` still works | FR-016 |
| `AuditLedgerFailLoudTest` | forced writer failure rolls back the grade change and surfaces an error | FR-017, US4.2 |
| `AuditLedgerConcurrencyTest` | file-based SQLite, 20 sequential retries with injected unique collision -> no duplicate `chain_seq`, chain verifies | FR-018, US4.3 |
| `AuditChainVerifyCommandTest` | intact -> exit 0 + count; tamper cases (edit field, delete row via trigger-suspended raw SQL, reorder `chain_seq`) -> exit 1 + first broken id; legacy rows continue to verify | FR-019/021, SC-005 |
| `AuditAppendOnlyTest` | `update/delete/increment` via Eloquent, builder, `DB::table()` (trigger) all rejected; staged->canonical promotion still works | FR-020, US4.6 |
| `AppendOnlyGuardCommandsTest` | reset/launch commands still need confirmation and re-install triggers | edge case |
| `LocalQrServiceTest` | SVG returned, deterministic, contains no `http` fetch; payload > limit -> 422; decode check when `ext-gd` + `khanamiryan/qrcode-detector-decoder` (dev) available (skipped otherwise) | FR-023/024 |
| `NoExternalQrRegressionTest` | grep `app/ resources/ public/js` and CSP header: no `qrserver` | US5.3, SC-006 |
| `QrEndpointsTest` | document svg, verify-home svg, auth/branch isolation, card payload has `qr_svg` and no `national_id` | contracts §3 |
| `BranchIsolationAdminRequestTest` / `...TransferTest` / `...StatusRequestTest` / `...StudyTypeRequestTest` / `...StudentDocumentTest` | per-endpoint matrix of contracts §6: foreign branch 404/filtered; central sees all; to-branch sees transfer; stage handshake still works | FR-025/026, SC-007 |
| `BranchScopeConsoleContextTest` | scheduled commands (`MonitorAbsenceThresholds`, etc.) and a tinker-like run without user read unscoped | FR-027 |
| `SensitiveFileStorageTest` | new photo/signature/medical land in vault, not public disk; public URL 404; signed URL works for same branch, 403 for other branch; `.pdf` with executable content rejected; base64 with wrong MIME rejected | FR-028/030, SC-008 |
| `LegacyVaultMigrationTest` | dry-run changes nothing; real pass moves + verifies hash + CSV; `--rollback` restores; `--finalize` refuses on hash mismatch | FR-029 |
| `MigrationRehearsalCommandTest` | copy leaves source byte-identical; pending migration applied only on copy; row-loss detection (a test migration that deletes rows -> exit 1); report content | FR-031/032 |
| `SerialNumberAllocatorTest` | collision retry, prefix isolation, gives up after N attempts with clear exception | constitution |
| `AuditWriteLoadTest` (group `load`) | 5,000 ledger writes inside IMMEDIATE transactions on a file DB: p95 < 10 ms, chain intact | VII |

### Existing tests that must be updated (listed so they are not mistaken for regressions)

- `StudentArchivingAndDeletionTest::test_super_admin_can_permanently_delete_student_and_cascade_data` -> student must be a numberless draft with no grades; add the 409 counter-case.
- `StudyYearSafeDeletionTest` -> blocked status 409.
- `SecurityPhaseOneComprehensiveTest` L305 (`SystemAuditTrail::withoutGlobalScopes()->delete()`) -> wrap in `AppendOnlyGuard::suspended()`.
- `GradeControlAndForensicAuditTest`, `AuditVerificationDeepInspectionTest`, `UserDeletionTest`, `DestructiveCommandsGuardTest` -> re-run; adjust only where they assert the old canned reason / user fallback / deletable user with audit rows.
- `RolePermissionMatrixTest`, `BranchDataIsolationTest`, `BranchManagerIdorIsolationTest` -> must pass unchanged (they prove the scopes do not break manager flows); fix any `withoutGlobalScopes` assumption they expose.
- `ReleaseVersionAndSopTest` -> keeps passing once v2.6.0 + `SOP-SAF-*` entries are added (codes unique, actions defined).

## 2. Manual verification (local, `php artisan serve` + seeded dev DB)

1. **Backup gate**: `php artisan iiis:predeploy-backup --release=test` -> check `BACKUP_PREDEPLOY_DIR` has `predeploy_*.sqlite` + `.manifest.json`; open with `sqlite3 file "pragma integrity_check"` -> `ok`; `backups_ledger` shows `kind=PREDEPLOY`. Fill the disk quota / set dir read-only and re-run -> Arabic failure, exit 1.
2. **Delete guard**: in the UI archive screen try deleting (as super_admin) a student that has grades -> red message with counts + archive suggestion; delete a brand-new numberless draft -> succeeds and appears in the audit screen.
3. **Duplicate courses**: copy year A -> year B twice; second run reports `copied 0 / skipped N`; no course disappears.
4. **Audit**: change a grade after approval without a reason -> blocked; with a reason -> `select * from system_audit_trails order by id desc limit 1` shows the seven columns. Run `php artisan audit:verify-chain` -> exit 0. Then in `sqlite3`: `drop trigger trg_audit_no_update; update system_audit_trails set reason='x' where id=<n>;` and run the command -> exit 1 naming `<n>`. Re-run migrations to restore the trigger (or `php artisan tinker` -> `AppendOnlyGuard::install()`).
5. **QR**: open a student card with DevTools Network open and filter `qr` -> only `data:` / same-origin requests; scan with a phone: opens `/verify/<uuid>`. Disconnect the network: QR still renders.
6. **Isolation**: log in as the Tripoli branch manager test account (memory: reuse `branch-manager-test-account`), request `/api/v1/admin-requests/<id-from-other-branch>/decide` -> 404.
7. **Sensitive files**: register a student with a medical report; `curl` the old-style `/storage/students/medical_reports/<name>` -> 404; the card shows it through a signed URL; as another branch's manager, the same signed URL path -> 403.
8. **Legacy vault migration**: `php artisan iiis:vault-migrate-legacy --dry-run` prints counts; run for real with `--limit=5`; check CSV; `--rollback=<csv>` restores.

## 3. Production deploy walk-through (first deploy of this feature)

1. Verify prerequisites over SSH: `which composer` (or `/usr/local/bin/composer`), `which rsync`, `df -h /var/backups`. Create the directory: `mkdir -p /var/backups/iiis_erp/predeploy && chown <service-user> ...`; set `BACKUP_PREDEPLOY_DIR` in the server `.env` if different.
2. Bump version: add 2.6.0 entries in `SystemChangelogSeeder` (`requires_migration: true`) and SOP entries `SOP-SAF-01..04`.
3. `.\deploy.ps1 -msg "v2.6.0: safety foundation" -PullBackup`
4. Expected console: pull ok -> composer install ok (lock changed) -> rehearsal ok (report path) -> predeploy backup ok (path, sha256) -> migrate ok -> seeders ok -> restart ok.
5. Post-deploy: `ssh ... artisan audit:verify-chain` (exit 0), open the site, log in as GM, check the updates log shows 2.6.0.

## 4. Migration rehearsal on a restored production backup (required for every release with migrations)

Local dev machine:
1. Pull a recent snapshot: `.\deploy.ps1 -PullBackup` after a deploy, or `scp root@102.203.201.67:/var/backups/iiis_erp/predeploy/predeploy_<latest>.sqlite storage/app/rehearsal/prod_copy.sqlite`.
2. `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders --keep --json > rehearsal.json`
3. Acceptance: exit 0; `pending_migrations` lists exactly the release's migrations; every table `delta >= 0`; `integrity: ok`; `foreign_key_violations` equals the baseline recorded in the snapshot manifest (prod drift is allowed but must not grow); `audit_chain.intact: true`.
4. Run the targeted suite against the copy's schema with the **production PHP**: on the VPS, `cd /var/www/iiis_erp && /usr/local/bin/frankenphp php-cli vendor/bin/phpunit --filter "Qr|AuditLedger"` (requires dev dependencies; if absent use `composer install` in a throw-away copy of the tree, never on the live tree).
5. Attach `rehearsal.json` to the release notes. A failed rehearsal blocks the release.

Server-side (automatic in `deploy.ps1`): `artisan iiis:rehearse-migration --live-copy --with-seeders` runs before the backup and before the real migrate.

## 5. Restore drill (SC-002) — practise before first production use

1. `systemctl stop iiis-erp.service`
2. `cp /var/backups/iiis_erp/predeploy/predeploy_<ts>.sqlite /var/www/iiis_erp/database/database.sqlite`
3. `rm -f database/database.sqlite-wal database/database.sqlite-shm`
4. (only if files changed) `rsync -a --delete /var/backups/iiis_erp/predeploy/files_<ts>/private/ storage/app/private/`
5. `git checkout <previous-release-commit>`
6. `frankenphp php-cli artisan migrate:status` (must match the previous release)
7. `systemctl start iiis-erp.service`
8. Smoke: login, open a student file, open the audit screen
9. `artisan audit:verify-chain`
10. Record the drill time in `docs/ops/restore-runbook.md` (target < 30 min).

## 6. Rollback of this feature itself

- Code: `git revert` the release commit(s); additive columns/tables stay (harmless).
- Triggers: `php artisan tinker --execute="App\Services\Safety\AppendOnlyGuard::remove();"`.
- Branch scopes: remove the `addGlobalScope` lines (one commit).
- QR: the card falls back to the textual number if `LocalQrService` is disabled by `config('qr.enabled', true)`.
- Data: restore from the pre-deploy snapshot using §5 only if migrations themselves misbehaved.
