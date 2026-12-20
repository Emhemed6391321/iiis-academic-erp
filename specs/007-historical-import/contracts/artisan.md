# Contract: Artisan commands

| الأمر | الغرض |
|---|---|
| `import:run {batch} [--until-done] [--max-minutes=240] [--sleep-ms=50] [--chunk=500] [--force-hours]` | تحويل/تحقق/تنفيذ حسب حالة الدفعة؛ يستأنف من المؤشر؛ يأخذ قفل `import`؛ يخرج 0 عند اكتمال/إيقاف نظيف، 2 عند فشل جزء (الحالة `failed`)، 3 إن القفل مأخوذ، 4 خارج ساعات المسموح |
| `import:rollback {batch} --reason= [--chunk=500]` | تراجع منطقي بأجزاء، متكرر |
| `import:verify {batch}` | يعيد حساب تجزئة المعرفات لكل جزء ويقارنها بسلسلة التدقيق، ويقارن عدّادات `import_rows` بالجداول الحية |
| `import:perf-seed --students= --marks= --seed= --out=` | ملف اصطناعي للحمل (بيئة غير الإنتاج فقط؛ يرفض التشغيل إن `APP_ENV=production`) |
| `import:status {batch}` | المرحلة، المؤشر، معدل الصفوف/ث، ETA، حجم WAL |

تشغيل موصى به على الخادم:
`systemd-run --unit=import-<id> --collect --uid=iiis --working-directory=/var/www/iiis_erp --property=Nice=10 --property=IOSchedulingClass=idle /usr/local/bin/frankenphp php-cli artisan import:run <id> --until-done`
(المتابعة: `journalctl -u import-<id> -f` أو شاشة التقدم).
