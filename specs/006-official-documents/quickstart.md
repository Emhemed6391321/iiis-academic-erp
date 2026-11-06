# Quickstart — 006 Official Documents

## 0. Spike (قبل أي بناء)
```bash
composer require mpdf/mpdf bacon/bacon-qr-code
php -m | grep -E "mbstring|gd|zlib|intl"           # محلياً وعلى الـ VPS: /usr/local/bin/frankenphp php-cli -m
php artisan tinker   # أو سكربت scratch: توليد PDF لقالب 12 مادة بـ Cairo + QR SVG، قياس الزمن والذاكرة
```
معيار النجاح: عربي متصل صحيح، الأرقام لاتينية، صفحة A4 واحدة، < 1.5 ث، < 128MB، يعمل على PHP 8.5.12 على الـ VPS. الفشل ⇒ `documents.renderer=html` ويُسجَّل قرار في research.md.

## 1. إعداد محلي
```bash
php artisan migrate                     # جداول 006 + أنواع + صلاحيات + خانات موقّعين
php artisan db:seed --class=OfficialSignatoriesSeeder
# .env: DOCUMENT_SIGNATURE_KEY إلزامي
# فعّل الوحدة من المفتاح (modules) كمدير عام
```

## 2. سيناريو يدوي (من الواجهة)
1. بحساب `branch_exams_officer` ونتيجة طالب **غير** معتمدة: محاولة الإصدار تُرفض بـ `RESULTS_NOT_APPROVED`.
2. اعتمد النتيجة مركزياً (005) ثم أصدر «استمارة نجاح» ⇒ PDF برقم `…-00001` وQR.
3. امسح QR (أو افتح `/verify/{uuid}`): الاسم الكامل + النوع + الرقم + التاريخ + النتيجة + «سارية».
4. غيّر اسم الموقّع في الإعدادات ثم أعد الطباعة: الملف مطابق بايتاً (قارن SHA-256).
5. «إعادة إصدار» بسبب ⇒ رقم جديد، والقديمة «أُعيد إصدارها» في صفحة التحقق.
6. «إلغاء» دون سبب ⇒ مرفوض؛ بسبب ⇒ «ملغاة».
7. كشف سنوات النقل ⇒ `PENDING_CENTRAL` ثم `approve-central` بحساب مدير المكتب.

## 3. الاختبارات (يجب أن تنجح)
```bash
php artisan test --filter=Documents
```
| الملف | يغطي |
|---|---|
| IssuanceGateTest | منع قبل الاعتماد؛ موقّع ناقص؛ فرع آخر؛ بلا قالب (SC-003) |
| SerialNumberTest | تتابع لكل (نوع،عام)؛ تعارض مُحاكى (إدخال مسبق) ⇒ إعادة محاولة؛ عدم إعادة استعمال VOID |
| ConcurrentIssuanceScript | `tests/scripts/concurrent_issue.php` يطلق 8 عمليات × 25 وثيقة على SQLite WAL: صفر تكرار، صفر database locked (SC-002) |
| ArchiveImmutabilityTest | تحديث/حذف اللقطة يفشل؛ إعادة الطباعة بايتات مطابقة بعد تغيير الموقّع/القالب (SC-004)؛ تلف الملف ⇒ INTEGRITY_FAILED |
| LifecycleTest | إعادة إصدار/إلغاء/اعتماد مركزي والانتقالات المحظورة؛ تدقيق بالحقول السبعة؛ فشل التدقيق يُفشل الإجراء (SC-008) |
| PublicVerificationContractTest | القائمة البيضاء فقط؛ لا رقم وطني/hash؛ ملغاة/معاد إصدارها/غير موجودة؛ throttle؛ ترويسات no-store (SC-005) |
| BranchIsolationTest | كل endpoint: فرع آخر ⇒ 403/404 |
| SignatoriesFromServerTest | الحمولة تحمل الموقّعين من الخادم؛ غير الأدمن يصدر دون وصول لـ adminSettings |
| TemplateConfigTest | رفض حقول خارج المخطط؛ قالب العام ثم الافتراضي؛ تجميد بعد الاستخدام |
| NoDerivedValuesInBladeTest | static: لا حساب في قوالب الوثائق (SC-007) |
| ReleaseVersionAndSopTest | changelog + SOP (Principle VII) |

## 4. اختبار الأداء والتحمّل
```bash
php artisan documents:bench --count=100 --type=DIPLOMA_PASS_FORM   # (أمر dev فقط) يقيس زمن/ذاكرة الدفعة
```
المعيار: 100 وثيقة < 10 دقائق (هدف < 3)، ذروة ذاكرة < 128MB، لا ارتفاع تراكمي.

## 5. الإصدار
- نسخة قاعدة بيانات قبل `migrate --force` (آلية 001).
- أضف نسخة إلى `SystemChangelogSeeder` وإدخالات SOP في `procedures.blade.php`.
- تأكد من وجود `resources/fonts` في النشر ومجلد `storage/app/private/issued_documents` قابل للكتابة ومشمول بالنسخ الاحتياطي.
- بعد النشر: `php artisan documents:verify-archive` مرة واحدة، وفعّل الوحدة تدريجياً (فرع تجريبي أولاً).

## 6. الرجوع
أغلق مفتاح الوحدة `official_documents` وأعد `documents.use_new_issuance=false`؛ لا حذف للجداول أو الملفات؛ استعادة DB من نسخة ما قبل migrate عند الضرورة فقط.
