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
