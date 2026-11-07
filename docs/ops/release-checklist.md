# سجل التحقق التشغيلي للخادم والإصدارات

الخادم: `root@102.203.201.67` — `/var/www/iiis_erp` — Ubuntu 20.04.6 (انتهى دعمه الأمني 2025-05-31؛ 173 تحديثاً أمنياً عبر ESM غير مطبّق) — FrankenPHP `/usr/local/bin/frankenphp php-cli` — خدمة `iiis-erp.service`.

## فحص 2026-11-06 (T017 / O-1..O-3)

| البند | النتيجة | القرار |
|---|---|---|
| O-1 المُجدوِل | **لا يوجد crontab ولا systemd timer** → `schedule:run` لم يعمل قط؛ النسخ الليلي 02:00 ومهام العقود (06:00) وامتثال الفروع (07:00) وحرمان الغياب (15:00) لم تُنفَّذ أبداً | تفعيل النسخ الليلي وحده بسطر cron مباشر (قرار المستخدم). المهام الثلاث الأخرى تُراجَع وتُجرَّب على نسخة من البيانات قبل تفعيل `schedule:run` (حرمان الغياب يقفل بأثر رجعي) |
| O-2 composer | **ثُبّت 2026-11-06**: Composer 2.11.1 في `/usr/local/bin/composer.phar` + غلاف `/usr/local/bin/composer` → `frankenphp php-cli` (PHP 8.5.12). يسأل عن root تفاعلياً | deploy.ps1 (US1): `COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-scripts --optimize-autoloader` ثم `frankenphp php-cli artisan package:discover` صراحة (لأن `@php` في سكربتات composer قد يستدعي frankenphp بلا php-cli) |
| O-2 rsync | موجود `/usr/bin/rsync` | — |
| O-3 queue worker | لا يوجد | لا ميزة تعتمد على عامل طوابير (INTEGRATION) |
| المساحة | 39G، مستخدم 14G، متاح 26G | — |
| المستندات | 2,279 ملفاً في `storage/app/private/secure_vault` | — |

## النسخ الاحتياطي

| الإصدار | التاريخ | الدليل |
|---|---|---|
| 2.5.9 | 2026-11-06 | أول نسخة كاملة id 6: 2.28GB، 2,708 ملفاً، 70 جدولاً، حالة completed |
| 2.5.10 | 2026-11-06 | انتهى نفاد الذاكرة (كان يفشل عند 128MB) |
| 2.5.11 | 2026-11-06 | نسخة تزايدية 157MB (15:01)؛ `vault_mirror` 3.0G؛ المساحة المتاحة 26G |

ملاحظة: ملفان بحجم 16 بايت (14:43، 14:47) بقايا محاولات فاشلة قبل 2.5.10؛ سياسة الاحتفاظ تحذف الفاشل بعد 24 ساعة.

## المتابعة المفتوحة
- [ ] تأكيد أول نسخة مجدولة 02:00 بعد إضافة cron (سطر في `/var/log/iiis-backup.log` + ملف جديد في `storage/app/backups/encrypted`).
- [x] تثبيت composer والتحقق بـ `composer --version` (2.11.1).
- [x] cron النسخ الليلي مضاف: `0 2 * * * ... flock ... iiis:backup-run --type=scheduled >> /var/log/iiis-backup.log`.
- vendor على الخادم ينقصه 3 حزم من composer.lock: `predis/predis`، `shuchkin/simplexlsx`، `shuchkin/simplexlsxgen` (dry-run: 3 installs, 0 updates, 0 removals). لا عطل حالياً لأن الكود يحمّل نسخاً مدمجة من `app/Support/SimpleXLSX*.php`؛ أول `composer install` في النشر سيضيفها.
- [ ] مراجعة وتفعيل المهام المجدولة الثلاث الأخرى (مهمة مستقلة).
- [ ] نسخة `--full` شهرية خارج الخادم.
- [ ] قرار ترقية Ubuntu 20.04.

## Deploy changes (feature 001 US1)

- `deploy.ps1` no longer runs `git add .` / auto-commit: it refuses to deploy when there are uncommitted local changes (prints them). Commit first.
- Server order (single fail-fast script, service restarted only at the very end): dirty-tree check -> record HEAD -> `git pull --ff-only` -> `composer install --no-dev --no-interaction --no-scripts --optimize-autoloader` (only if `composer.lock` changed or `vendor/autoload.php` missing; `COMPOSER_ALLOW_SUPERUSER=1`) + `artisan package:discover` -> `artisan iiis:predeploy-backup` -> `migrate --force` -> seeders -> caches -> restart.
- `iiis:predeploy-backup`: VACUUM INTO snapshot + sha256 + manifest in `/var/backups/iiis_erp/predeploy` (keeps newest 10, min 5), vault via the existing incremental mirror. On the very first deploy of this feature the ledger `kind` column does not exist yet, so only the sidecar manifest is written. `-DbOnly` skips the vault mirror. If migrate fails: no restart, restore steps in `docs/ops/restore-runbook.md`.

## Audit ledger load test (T066, Constitution VII)

`RUN_LOAD_TESTS=1 php artisan test --group=load tests/Feature/Safety/AuditWriteLoadTest.php`

Dev machine, SQLite in-memory, 5,000 `AuditLedger::record()` calls each in its own transaction:
about 1,744 writes/s, p95 = 0.89 ms (targets: >= 200 writes/s, p95 < 10 ms). `recordMany` 4 x 500: chain intact (2,000 v2 rows).
Re-run on the production-like file database during the rehearsal (US8) and record the numbers here.

## Migration rehearsal - mandatory per release (feature 001 US8, template for features 002-008)

Every release that contains migrations is rehearsed on a COPY of production data before `deploy.ps1` is run. The rehearsal command never writes to the source: the live database is copied with `VACUUM INTO`, snapshots are copied as files, and everything runs on `storage/app/rehearsal/<timestamp>/rehearsal.sqlite` through a runtime connection named `rehearsal` (a test proves the source stays byte-identical).

1. Pull a recent snapshot: `.\deploy.ps1 -PullBackup` after a deploy, or `scp root@102.203.201.67:/var/backups/iiis_erp/predeploy/predeploy_<latest>.sqlite storage/app/rehearsal/prod_copy.sqlite`.
2. `php artisan iiis:rehearse-migration --from-file=storage/app/rehearsal/prod_copy.sqlite --with-seeders --keep --json > rehearsal.json` (other sources: `--from-ledger=<id|file>`, `--latest-predeploy`, `--live-copy`; a `.enc` backup is decrypted to a copy).
3. Acceptance criteria (all must hold, otherwise the release is blocked):
   - exit code `0`;
   - `pending_migrations` lists exactly the release's migrations;
   - every table `delta >= 0` (`data_loss_migrations` is empty; growth is allowed, tables listed in `config/backup.php` `rehearsal.expected_data_migrations` are flagged `expected_growth`);
   - `integrity` is `ok`;
   - `foreign_key_violations` is not above `foreign_key_baseline` (production drift is allowed but must not grow);
   - `audit_chain.intact` is `true` (legacy breaks are informational);
   - each migration takes < 30 s.
4. Attach `rehearsal.json` to the release notes.
5. Optional on the server: `.\deploy.ps1 -Rehearse` runs the same command (`--live-copy --with-seeders`) against the NEW code exported from `origin/main` into a temporary directory, BEFORE maintenance mode, the pull, the backup and the migrate. If it fails the deploy stops with exit 6 and nothing on the server has changed. Off by default so it never blocks a hot fix; use it for every release with migrations.

## Feature 002 (2.7.0) - gate G2 and migration rehearsal (T001)

Local part verified 2026-11-06 (dev workstation, no server contact):
- `SystemChangelogSeeder` contains 2.6.0; `php artisan list` shows `iiis:predeploy-backup`, `iiis:rehearse-migration`, `audit:verify-chain`.
- Copy rehearsal of the seven `2026_11_12_*` migrations on a COPY of the dev database (dev copy had not yet run the 001 migrations, so they ran first): students 21 -> 21, student_documents 8 -> 8, users 19 -> 19, administrative_decisions 0 -> 0, student rows checksum identical, role names (except the new role) checksum identical; roles +1, permissions +11 (47 -> 58), administrative_requests 0 -> 1 (the single `PENDING_HQ` student backfilled), `trg_decision_no_update/no_delete` installed; second `migrate` run: "Nothing to migrate".

Still to be done ON THE SERVER before any 002 deploy (not executed here):
- [ ] confirm 001 v2.6.0 is live and `php artisan audit:verify-chain` exits 0 on production;
- [ ] confirm a verified `backups_ledger` row `kind=PREDEPLOY` exists (`iiis:predeploy-backup`);
- [ ] run `iiis:rehearse-migration --live-copy --with-seeders` against the production copy and attach `rehearsal.json` (expect `administrative_requests` to grow by the number of `PENDING_HQ` students without a request).

## Feature 002 (2.7.0) - batch 5: deadline alerts (US5), core data (US7), computer exemption (US8), approval permission (US9)

**Deadline alerts need a cron line that is NOT installed yet.** The production server runs no scheduler (`schedule:run` is not in cron; only the backup line is). The alert command is written so that nothing breaks when it never runs: the banners are computed live, and no feature waits for it. When the client agrees, add this single line to the server crontab (root), and nowhere else:

```
5 * * * * cd /var/www/iiis_erp && flock -n /tmp/iiis-deadline-alerts.lock /usr/local/bin/frankenphp php-cli artisan windows:send-deadline-alerts >> /var/log/iiis-deadline-alerts.log 2>&1
```

- The command is idempotent (`deadline_alerts` unique key): running it hourly, twice, or late never sends a notice twice; a late run sends one notice per window and branch, not one per missed threshold.
- Dry run on the server (safe, writes nothing): `php artisan windows:send-deadline-alerts --dry-run`.
- `routes/console.php` already lists the hourly entry (`withoutOverlapping`). It only takes effect if `schedule:run` is ever cron-driven, which is a separate, deliberate decision (O-1 in this file); do not add `schedule:run` for this alone.
- Until the cron line exists, branches see the banners (computed live) but no notices are written. The client must be told this.

## Feature 002 (2.7.0) - T086 concurrency and performance evidence (local, 2026-11-07)

Measured on the dev workstation (Windows, PHP 8.2, file-based SQLite through `UsesFileSqlite`). No server contact.

| Check | Result |
|---|---|
| `DecisionNumberingConcurrencyTest` (100 decisions over two PDO connections: unique and gap-free; forced collision retried; failed transaction leaves no hole; request numbers unique) | 4 tests passed |
| `AcademicNumberRetryTest` (forced academic-number collision retried once; identity collision not retried) | 3 tests passed |
| Numbering code uses no row locks (`RegistrationConstitutionGuardTest`) | passed; `lockForUpdate` removed from `AcademicNumberGeneratorService::latestNumber` (a no-op on SQLite, and the UNIQUE index plus retry is the real guard) |

Not run yet (needs the staging copy and the VPS, so it stays open in `tasks.md` T086):
- 20 simultaneous `POST /students` with unique identities on a staging copy: expected 20 unique academic numbers and zero 5xx. Record the `busy_timeout` waits from the logs.
- `ab -n 200 -c 5` on the resolve endpoint: p95 < 100 ms. `ab` is not installed on the dev workstation.
