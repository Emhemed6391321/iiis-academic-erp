> **Aligned with INTEGRATION.md** (2026-11-06) - `ResultsReader` -> `ResultsReadModel`; batch issuing must also work without a queue worker (`documents:process-batch`). See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Research — 006 Official Documents

كل بند: القرار / السبب / البدائل. لا بقي `NEEDS CLARIFICATION`.

## R1. توليد PDF عربي RTL على الخادم
**القرار**: `mpdf/mpdf` (PHP خالص) مع `useOTL=0xFF` و`autoArabic` و`directionality=rtl` وخط TTF ثابت مضمَّن (Cairo Regular/Bold أو Amiri) من `resources/fonts`، `tempDir` في `storage/app/mpdf-tmp`.
**السبب**: يدعم التشكيل العربي عبر OpenType layout (وصل الحروف، الربط، BiDi للأرقام) دون أي برنامج خارجي؛ يعمل داخل عملية FrankenPHP؛ لا Node ولا متصفح؛ يتناسب مع قيد "PDF محلي".
| البديل | الحكم |
|---|---|
| dompdf | مرفوض: تشكيل عربي ضعيف (حروف مفككة، BiDi غير موثوق، أرقام معكوسة) — يفشل المتطلب الأساسي |
| Browsershot/Chromium | أفضل دقة CSS، لكن يتطلب Chromium + Node/Puppeteer على الـ VPS (لا يوجد؛ الـ FrankenPHP الساكن لا يحمل تبعيات النظام؛ تثبيته ~300MB+ ويتأثر بـ SIGILL كما حدث مع البناء الساكن)، ذاكرة 200-400MB للتوليد، وسطح هجوم أكبر. يُعاد النظر فقط إن فشل mPDF بصرياً |
| طباعة المتصفح فقط (print CSS) | لا يعطي ملفاً قابلاً للأرشفة بنفسه؛ يعتمد جهاز المستخدم؛ يُبقى **احتياطاً** (`HtmlSnapshotRenderer`): نخزّن HTML المُصيَّر + SHA-256 ويطبعه المتصفح |
| wkhtmltopdf | مهجور، Qt قديم، تشكيل عربي متوسط |
**التخفيف**: واجهة `DocumentRenderer` بتنفيذين، وقوالب Blade مبنية بجداول وCSS بسيط (بلا flex/grid) تعمل في كليهما. **Spike إلزامي** قبل البناء: (أ) ثبات mPDF على PHP 8.5.12، (ب) وجود `mbstring`/`gd`/`zlib`، (ج) جودة الشكل مقابل D3/D5، (د) صفحة واحدة لـ 12 صفاً، (هـ) ذاكرة وزمن (< 1.5 ث).

## R2. QR محلي
**القرار**: `bacon/bacon-qr-code` بمخرجات SVG (لا يحتاج GD/Imagick) يُدمج في HTML كـ data-URI؛ وفي mPDF كصورة SVG. احتياط: وسم `<barcode type="QR">` المدمج في mPDF.
**الرابط المشفّر**: `route('document.verify', uuid)` المطلق (APP_URL). المحتوى لا يحمل بيانات طالب. تصحيح أخطاء M.
**البديل المرفوض**: `api.qrserver.com` (يسرّب روابط التحقق ويفشل دون إنترنت — مخالف للدستور).

## R3. الترقيم التسلسلي
**القرار**: `serial_no` عدد صحيح لكل (`document_type_id`, `serial_year`) بفهرس فريد `(document_type_id, serial_year, serial_no)`؛ التخصيص داخل معاملة `IMMEDIATE` قصيرة: `max(serial_no)+1` ثم `insert`؛ عند `UniqueConstraintViolation` تُعاد المحاولة حتى 5 مرات مع jitter. النص المقروء `{TYPE_CODE}-{YEAR}-{NNNNN}` (مثل `DPS-2025-00042`) يُشتق ولا يُخزَّن وحده (يُخزَّن أيضاً في `serial_label` الفريد للبحث).
**`serial_year`** = السنة الميلادية لبداية العام الدراسي (2025 للعام 2025/2026) من جدول الأعوام (003).
**السبب**: يطابق الدستور (فهارس فريدة + إعادة محاولة، لا أقفال)، وبلا جدول عدّاد يتعارض معه (مخطط الـ spec ذكر `DocumentSerialCounter` — يُستغنى عنه لأن الصفوف لا تُحذف فـ max كافٍ).
**الفجوات**: تخصيص الرقم يسبق التوليد (لأن الرقم مطبوع في الوثيقة). فشل التوليد يضع الصف `VOID` بسبب مسجّل؛ يبقى الرقم مستهلكاً ومرئياً في السجل (لا فجوات صامتة).
**الإقفال**: عدّاد لكل **نوع وعام** (قرار Q-006a: نوعان منفصلان = عدّادان منفصلان). لا ترقيم لكل فرع (الافتراض في الـ spec).

## R4. الأرشفة غير القابلة للتعديل
**القرار**:
1. ملف PDF النهائي يُحفظ على قرص خاص `issued_documents` (غير عام، خارج `public`) بالمسار `{year}/{type}/{serial_label}.pdf` مع SHA-256 في DB.
2. اللقطة `issued_document_snapshots.payload` (JSON): البيانات المعروضة، الموقّعون المحلولون، إعداد القالب المطبّق (id+version+JSON)، `rule_set_version_id`، مرجع القيد/النتيجة، `renderer` وإصدار القالب.
3. صف `issued_documents` لا يتغير فيه إلا أعمدة الحالة (`status`, `revoked_*`, `source_changed_at`)؛ كل تغيير يُسجَّل في `issued_document_events` (إضافة فقط).
4. حماية على مستوى التطبيق: `IssuedDocumentSnapshot::updating/deleting` تلقيان استثناءً، لا مسار تحرير/حذف في الواجهة، لا `SoftDeletes`. أمر `documents:verify-archive` يعيد حساب SHA-256 للملفات ويقارن (يُجدوَل أسبوعياً، يُخرج تقريراً).
5. لا triggers في SQLite (يعارض VIII). 
**إعادة الطباعة**: تبث الملف المخزَّن نفسه (بايتات متطابقة) بعد التحقق من SHA-256؛ فإن تلف الملف يُرفض وتُنشَأ حادثة تدقيق. وبذلك يتحقق SC-004 حرفياً حتى لو تغيّر القالب/الخط.
**البديل**: إعادة التوليد من اللقطة عند كل طباعة — مرفوض لأن تحديث mPDF/الخط يغيّر البايتات.

## R5. القوالب القابلة للضبط (ليس WYSIWYG)
**القرار**: قالب Blade ثابت لكل نوع (`resources/views/documents/{code}.blade.php`) + سجل `document_templates` لكل (نوع، عام) بإصدارات، يحمل **JSON محدد المخطط** (`contracts/template-config.schema.json`): نصوص الترويسة، العبارات (مع متغيرات `{student_name}` المسموحة فقط)، الأعمدة الظاهرة، ترتيب الموقّعين/مسمياتهم الاحتياطية، نص التذييل، اسم الجهة («قسم/وحدة»)، هوامش. الحقول خارج المخطط ترفض.
**المبررات ضد المحرر المرئي**: (1) الصيغ الرسمية ثابتة بقرار العميل (12 مادة في صفحة A4 واحدة) وأي حرية تخطيط تكسر الاتساع؛ (2) ضمان عدم إدخال HTML/CSS حر (XSS وكسر mPDF)؛ (3) كلفة بناء/اختبار محرر عربي RTL مرتفعة جداً مقابل تغيّر نادر؛ (4) الاختبارات البصرية الثابتة ممكنة فقط مع قالب مضبوط؛ (5) ما يتغير فعلاً بين الأعوام هو النصوص/الأعمدة/الموقّعون وهي مغطاة بالضبط. إضافة نوع جديد = صف بيانات + ملف Blade (مرة واحدة من المطور).
**الحل بالعام**: قالب العام ← الافتراضي للنوع (`academic_year_id` null) ← منع الإصدار (حسب الـ spec). إصدار القالب يُجمَّد عند أول استخدام؛ التعديل ينشئ إصداراً جديداً مع تدقيق.

## R6. الموقّعون
**القرار**: `DocumentPayloadBuilder` يستدعي `AdminSettingsService::getSignatoriesFor($documentCode, $student->branch_id)` على الخادم ويضع النتيجة في الحمولة واللقطة؛ لا يقرأ `adminSettings` المخصصة للمدير (ذاكرة المشروع). أكواد جديدة في `official_document_signatories` (يزرعها migration بإضافة خانات ناقصة فقط كالمنهج الحالي): `transfer_general_transcript`, `transfer_pass_form`, `student_id_letter`, `seat_numbers_list`, `mark_sheet`, `diploma_general_transcript`, `diploma_pass_statement`, `diploma_pass_form`, `grade3_pass_statement`, `grade3_transcript` (+ `conduct_cert` الموجود).
**فجوة**: الخانة تحوي `user_id`/التسكين فقط للاسم، والوزير/مدير الإدارة ليسوا مستخدمين → عمود جديد `custom_name_override` (nullable) يُقرأ في `getSignatoriesFor`.
**البوابة**: كل خانة `required` في تعريف النوع يجب أن يكون لها `title` (والاسم إن `show_name`)؛ وإلا يُمنع الإصدار برسالة تذكر الخانة (FR-005). ختم/توقيع حي = حيّز فارغ فقط (D11).

## R7. صفحة التحقق العامة
**القرار**: يبقى `GET /verify/{uuid}` (+ `/api/v1/verify/{uuid}`) ويُوسَّع `VerificationService`: يبحث في `issued_documents` ثم يرجع إلى `document_verifications` القديم. عرض الجديد (Q-006b): الاسم الكامل، نوع الوثيقة، الرقم التسلسلي، تاريخ الإصدار، الجهة، العام، النتيجة/نطاق التقدير، الحالة. حقول بيضاء ثابتة في كود الاستجابة. القديم يبقى مقنَّعاً كما هو.
**الحالات**: `VALID` سارية، `PENDING_CENTRAL` (تظهر غير معتمدة)، `REVOKED` ملغاة (بلا السبب الداخلي)، `REISSUED` مع إشارة لوجود إصدار أحدث، `TAMPERED` (عدم تطابق HMAC/SHA-256).
**الحماية**: `throttle:15,1` الحالي + حد عام ثانٍ (`RateLimiter::for('verify-global', 600/min)`) ، معرّف UUID v4 غير قابل للتخمين، `Cache-Control: no-store`, `X-Robots-Tag: noindex`، استجابة موحّدة لغير الموجود، إزالة `full_hash`/`student_code` من الاستجابة الجديدة، تسجيل محاولات الفشل المتكررة في السجل (لا في التدقيق المحمي).
**HMAC**: يُعاد استعمال `DOCUMENT_SIGNATURE_KEY`؛ المادة الموقّعة = `uuid|type|serial_label|file_sha256|snapshot_sha256`.

## R8. دورة الحياة والاعتماد المزدوج
حالات: `ISSUING` (مؤقتة) → `VALID`؛ `PENDING_CENTRAL` (كشف سنوات النقل) → `VALID` بعد `documents.approve_central`؛ `REVOKED`؛ `REISSUED`؛ `VOID` (فشل توليد). الانتقال بأحداث فقط. إعادة الإصدار تنشئ وثيقة جديدة (`supersedes_id`) في المعاملة نفسها التي تضع القديمة `REISSUED`. الإلغاء يتطلب سبباً ≥ 10 أحرف.

## R9. بوابات الإصدار لكل نوع (`IssuanceGate`)
- وثائق النتائج (استمارات/كشوف/إفادات): نتيجة القيد المعتمدة مركزياً للدور المعني (قراءة من 005 عبر `ResultsReadModel`)؛ طالب الفرع نفسه؛ الوثائق المركزية بصلاحية مركزية.
- حسن السيرة وتعريف الطالب: قيد نشط في العام (لا اعتماد نتائج).
- أرقام الجلوس: أرقام موجودة في القيد (004).
- كشف الرصد: وجود الكشف (أي حالة) — لا تحمل نتيجة نهائية.
- حالة «اعتماد» تغيّر نتائج لاحقاً → لا تمنع الطباعة القديمة بل تنبّه.

## R10. التواريخ الهجرية
الهجري للعام الدراسي من جدول الأعوام (003). تاريخ الإصدار بالهجري: `IntlDateFormatter` مع `@calendar=islamic-umalqura` إن توفّر `ext-intl` (يُتحقق في Spike)، وإلا خوارزمية PHP خالصة + إزاحة يوم قابلة للضبط (ملاحظة العينات: 21 جمادى الأولى 1448 = 2026/11/01). أرقام لاتينية دائماً.

## R11. الدفعات والأداء
`GenerateIssuedDocumentJob` (Queue قاعدة البيانات) للدفعات مع بديل إلزامي بلا worker: أمر `documents:process-batch` يُجدوَل ويعالج الدفعات المعلقة (INTEGRATION O-3)؛ التوليد خارج معاملة الكتابة (المعاملة: تخصيص الرقم ثم حفظ النتيجة). تقدير: 0.3–1 ث/وثيقة ⇒ 100 وثيقة ≈ 1–2 دقيقة (الهدف 10). الذاكرة: نسخة mPDF لكل مهمة ثم تحرير. اختبار تحمّل مرفق.

## R12. الصلاحيات (تُنشأ في migration وتُربط بـ super_admin)
`documents.issue_branch`, `documents.issue_central`, `documents.reprint`, `documents.reissue`, `documents.revoke`, `documents.approve_central`, `documents.templates.manage`, `documents.archive.view`. ربط افتراضي: `hq_documents_unit_head` (issue_central, reprint للوثائق المركزية — N-3، reissue), `hq_studies_exams_office_director` (approve_central, revoke, templates.manage)، `branch_exams_officer` و`branch_manager` (issue_branch, reprint). تُعدَّل من المصفوفة (D6). الأسماء بنمط نقطي كالموجود.

## R13. تحويل المسارات القديمة
`getEnrollmentCertificate`/`getGoodConductCertificate` تبقى كما هي حتى اكتمال النوعين `CONDUCT_CERTIFICATE`/`STUDENT_ID_LETTER` الجديدين، ثم يبدّل مفتاح `documents.use_new_issuance` المسارين إلى الخدمة الجديدة؛ الوثائق القديمة تبقى قابلة للتحقق عبر السجل القديم.

## افتراضات مقيّدة بما يصدر عن 005/003 (تُطابق عند /speckit-tasks)
`results` (أو ما يقابله) يحمل: القيد، الدور، الحالة المركزية، المجموع، النسبة، التقدير، النتيجة العامة، سطور المقررات؛ و`student_enrollments` يحمل رقم الجلوس وصفة القيد وحالة الكفيف؛ وحزمة القواعد تعرّض `rounding` و`grade_bands`. الواجهة `ResultsReadModel` تعزل 006 عن شكل جداول 005.

## R14. Spike result — PENDING production check
**الحالة**: لم يُنفَّذ بعد. T001/T002 يتطلبان تشغيل النسخة الإنتاجية الفعلية (FrankenPHP v1.13.3 `-gnu` / PHP 8.5.12) ولا يستطيع وكيل التطوير لمس الخادم. إلى أن يمرّ الـ spike: **`documents.renderer` الافتراضي = `html`** (انحراف مقصود عن نص T005 الذي يضع `mpdf`)، و`PdfRenderer::available()` يعيد `false`، وتُؤرشَف الوثائق كـ HTML + SHA-256. تبديل `mpdf` قرار تشغيلي: ضبط `DOCUMENTS_RENDERER=mpdf` أو إعداد `documents.renderer` بعد نجاح الاختبار أدناه.

**ما يجب أن يشغّله المستخدم على الخادم** (مجلد مؤقت خارج المستودع؛ لا يلمس بيانات الإنتاج):
```
/usr/local/bin/frankenphp php-cli -v
/usr/local/bin/frankenphp php-cli -m | grep -i -E "mbstring|gd|zlib|intl"
mkdir -p /tmp/mpdf-spike && cd /tmp/mpdf-spike
composer require mpdf/mpdf bacon/bacon-qr-code --no-interaction     # إن غاب gd: أضف --ignore-platform-req=ext-gd (النص يعمل بلا gd)
cp <repo>/tests/scripts/mpdf_spike.php .
/usr/local/bin/frankenphp php-cli mpdf_spike.php /tmp/mpdf-spike/vendor/autoload.php dejavusans "" /tmp/mpdf-spike/out.pdf
```
ثم افتح `out.pdf` بالعين وقارنه بنموذج العميل (D3/D5): وصل الحروف العربية صحيح، الأرقام لاتينية، الجدول من اليمين لليسار، الـ QR ظاهر، صفحة A4 واحدة لـ 12 صفاً (11 للكفيف). السكربت يطبع PASS/FAIL للمعايير الآلية: الامتدادات، عدم وجود استثناء، ترويسة `%PDF`، صفحة واحدة، الزمن < 1.5 ث، الذاكرة < 128MB. سجّل هنا الأرقام ونتيجة الفحص البصري، ثم حدّد `documents.renderer` (`mpdf` إن نجحت كل المعايير، وإلا يبقى `html`) وسجّل وجود `ext-intl` (وإلا يُستعمل الهجري الاحتياطي مع `documents.hijri_day_offset`).

**ملاحظة مهمة (اكتُشفت محلياً على PHP 8.2، ليست بوابة)** عند محاولة T004 (خط Cairo):
- ملف Cairo الحالي في `google/fonts` متغيّر الأوزان فقط (`Cairo[slnt,wght].ttf`). نسختان ثابتتان Regular/Bold مستخرجتان منه بـ fontTools **ترفضهما mPDF 8.3.1 مع `useOTL`**: `This font [cairo] contains MarkGlyphSets - Not tested yet`. حذف جدول MarkGlyphSets من GDEF يزيل الاستثناء لكن يظهر تحذير `Uninitialized string offset` داخل `Otl.php` (تحليل جداول غير موثوق)، لذلك لم تُعتمد أي نسخة معدّلة.
- خط Amiri الحالي (`google/fonts/ofl/amiri`) يُرفض أيضاً: `GPOS Lookup Type 5, Format 3 not supported`.
- **لم يُضَف أي ملف خط إلى المستودع (T004 غير مكتمل).** المطلوب في الـ spike: تجربة خط عربي OFL متوافق مع mPDF (إصدار أقدم من Amiri/Cairo، أو Scheherazade، أو خطوط mPDF المضمّنة مثل `XB Riyaz`/`DejaVu Sans`) والاعتماد على ما يمرّ بصرياً مع العميل. الإعداد الحالي: `config/documents.php` → `font_family` الافتراضي `dejavusans` (مضمّن في حزمة mpdf) و`custom_fonts` فارغة؛ يُسجَّل الخط المخصّص تلقائياً إن وُجدت ملفاته في `resources/fonts`.
- فحص محلي غير ملزم: `mpdf/mpdf` v8.3.1 مع DejaVu Sans رسم صفحة عربية RTL (48KB، 0.26 ث، 26MB). لا يُعتدّ به كقرار.

**ملاحظة نشر (O-2)**: `mpdf/mpdf` v8.3.1 يتطلب `ext-gd`؛ أُضيف بـ `--ignore-platform-req=ext-gd` لأن gd غير متوفر على جهاز التطوير. إن لم يكن `ext-gd` محمّلاً في بناء الإنتاج فسيفشل `composer install` في `deploy.ps1` بعد دمج هذا الفرع؛ تحقق من `frankenphp php-cli -m` قبل النشر.

**افتراضات أُخذت دون العميل** (تُراجَع): نصوص الترويسة الافتراضية في قوالب النوع، وعناوين خانات التوقيع الجديدة (migration 000003)، وإزاحة الهجري الاحتياطي = +1 يوم لتطابق عينة العميل (21 جمادى الأولى 1448 = 2026/11/01).
