> **Aligned with INTEGRATION.md** (2026-11-06) - serial allocation = `DocumentSerialAssigner` over 001 `SerialNumberAllocator::issueInt` (006's own `SerialNumberAllocator` removed); QR = 001 `LocalQrService` (`QrCodeService` removed; `bacon/bacon-qr-code` is added only by 001); 006 owns `App\Services\Pdf\PdfRenderer` and `mpdf/mpdf` (008 consumes); results via 005 `ResultGate` + `ResultsReadModel`; `StudentEnrollment` (003); no feature depends on a queue worker; changelog 2.11.0; migrations `2026_12_20_*`; director role from 002, `hq_documents_unit_head` from 003. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: الوثائق الرسمية (Official Documents)

**Branch**: `006-official-documents` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)
**Input**: spec.md بعد جلسة Clarifications 2026-11-06 (Q-006a: وثيقتان منفصلتان؛ Q-006b: صفحة تحقق بالاسم الكامل + النتيجة)

## Summary

إصدار وثائق رسمية بصيغة PDF/A4 عربية RTL مولَّدة على الخادم (mPDF)، برقم تسلسلي لكل (نوع، عام) بفهرس فريد وإعادة محاولة، ورمز QR محلي (SVG)، وأرشفة غير قابلة للتعديل (ملف PDF + SHA-256 + لقطة JSON للبيانات والموقّعين والقالب على قرص خاص)، وإعادة طباعة تُعيد **البايتات نفسها**، وإعادة إصدار وإلغاء بسبب إلزامي وتدقيق محمي، وصفحة تحقق عامة محدودة المعدل. الموقّعون يُقرؤون على الخادم من `official_document_signatories` عبر `AdminSettingsService::getSignatoriesFor` ويُضمَّنون في اللقطة (لا تُقرأ من `adminSettings` المخصصة للمدير). القوالب = ملفات Blade مبنية بجداول + سجل ضبط JSON لكل (نوع، عام) بحقول محددة سلفاً، لا WYSIWYG.

يُبنى على: `DocumentLedgerService` و`document_verifications` ومسار `/verify/{uuid}` (يُوسَّعان ولا يُستبدلان؛ الوثائق القديمة تبقى تعمل)، و`OfficialDocumentSignatory`، وخدمة التدقيق المحمية من 001، ونتائج 005 المعتمدة مركزياً.

## Technical Context

**Language/Version**: PHP 8.2 محلياً (composer ^8.2) / PHP 8.5.12 على الإنتاج (FrankenPHP v1.13.3 build -gnu)، Laravel 12
**Primary Dependencies (جديدة)**: `mpdf/mpdf` (PDF عربي)، `bacon/bacon-qr-code` (تُضاف في 001 فقط؛ 006 تستهلكها عبر `LocalQrService`). موجود: SimpleXLSXGen (غير لازم هنا).
**Storage**: SQLite WAL (إنتاج) والاختبارات؛ ملفات PDF على قرص خاص `issued_documents` (جذر `storage/app/private/issued_documents`)؛ خطوط TTF في `resources/fonts` (Cairo/Amiri، ترخيص OFL)
**Testing**: PHPUnit feature (Principle VII) + سكربت تزامن متعدد العمليات + اختبار تحمّل دفعة 100
**Target Platform**: VPS لينكس (FrankenPHP)؛ لا Chromium ولا Node ولا يُضافان
**Project Type**: Laravel web (Blade + Alpine) — قسم جديد مستقل `official_documents` بدل تضخيم `scripts.blade.php`
**Performance Goals**: وثيقة < 30 ث من فتح الطالب (الهدف الفعلي < 3 ث للتوليد)؛ دفعة 100 < 10 دقائق (هدف داخلي < 3 دقائق)؛ التحقق < 3 ث
**Constraints**: لا SQL خاص بـ SQLite؛ لا خدمات خارجية؛ ذاكرة mPDF ≤ 128MB للعملية؛ لا حذف/تعديل للقطات
**Scale/Scope**: 23 فرعاً، عشرات الآلاف من الوثائق سنوياً، 11 نوع وثيقة (انظر data-model)

## Constitution Check

| المبدأ | الحكم | كيف يتحقق |
|---|---|---|
| I. Zero Data Loss | PASS | جداول جديدة بـ `restrictOnDelete`؛ لا حذف للقطات/الوثائق (حالات + أحداث)؛ migrations إضافية بـ hasTable/hasColumn؛ جدول `document_verifications` القديم (كاسكيد الفرع) **لا يُمَسّ**؛ الأرقام غير المكتملة تبقى صفوف VOID ولا يُعاد استخدامها |
| II. Per-year rules | PASS | القوالب مرتبطة بالعام (`academic_year_id`) ومُصدَّرة بإصدارات؛ التقريب/التقدير/المهل من حزمة القواعد (003/005) لا من القالب |
| III. Branch isolation | PASS | `IssuedDocument` بـ `BelongsToBranch`؛ اختبار عزل لكل endpoint؛ صلاحيات جديدة تُنشأ في migration وتُربط بـ super_admin؛ صفحة التحقق العامة تستعمل `withoutGlobalScopes` عمداً وبحقول بيضاء |
| IV. Audit | PASS | إصدار/طباعة/إعادة إصدار/إلغاء/اعتماد مركزي/تغيير قالب = إدخال تدقيق داخل المعاملة نفسها، وفشله يُفشل الإجراء |
| V. System computes | PASS | القالب يستهلك حمولة محسوبة؛ لا حقول مُدخلة للمشتقات؛ الصيغة النحوية من الجنس |
| VI. Staged approval | PASS | `IssuanceGate`: نتيجة معتمدة مركزياً شرط؛ كشف سنوات النقل يبقى `PENDING_CENTRAL` حتى مدير المكتب |
| VII. Test & release | PASS (مخطط) | فئات اختبار في quickstart؛ changelog + SOP + `ReleaseVersionAndSopTest` ضمن مهمة الإصدار |
| VIII. Simplicity/portability | PASS | الترقيم max+1 + فهرس فريد + إعادة محاولة (بلا جدول عدّاد ولا قفل صفوف)؛ حالات نصية؛ بلا triggers؛ مكتبتان جديدتان مبررتان (لا بديل محلي) |
| قيود التقنية | PASS | QR/PDF محليان؛ الملفات على قرص خاص؛ `api.qrserver.com` لا يُستعمل في أي وثيقة جديدة |

**إعادة التحقق بعد التصميم**: لا انتهاكات؛ الإضافات المبررة أدناه.

## Complexity Tracking

| الإضافة | لماذا | البديل الأبسط المرفوض |
|---|---|---|
| `issued_documents` + `issued_document_snapshots` + `issued_document_events` بجانب `document_verifications` | القديم: `branch_id cascadeOnDelete` و`student_id nullOnDelete` ينتهكان I، بلا رقم تسلسلي ولا ملف، ويكشف hash كاملاً علناً | توسيع القديم: يُبقي الكاسكيد، وإصلاحه يتطلب إعادة بناء جدول على SQLite (محظور دون خطة بيانات) |
| عمود `custom_name_override` على `official_document_signatories` | الوزير ومدير الإدارة ليسوا مستخدمين؛ يجب أن يأتي الاسم المطبوع من الإعدادات | تثبيته في القالب: يخالف D11 |

## Project Structure

### Documentation
```text
specs/006-official-documents/
├── plan.md  research.md  data-model.md  quickstart.md
├── contracts/ (http-api.md, services.md, template-config.schema.json)
└── tasks.md   # /speckit-tasks (غير منشأ هنا)
```

### Source Code (جديد/معدّل)
```text
app/Models/ IssuedDocument, IssuedDocumentSnapshot, IssuedDocumentEvent, DocumentType, DocumentTemplate
app/Services/Documents/
  DocumentIssuanceService.php     # تنسيق: بوابة -> ترقيم -> توليد -> أرشفة -> تدقيق
  IssuanceGate.php                # قواعد المنع لكل نوع
  DocumentSerialAssigner.php      # wrapper over 001 SerialNumberAllocator::issueInt (scope: type + serial_year)
  DocumentPayloadBuilder.php      # طالب + قيد + نتائج + موقّعون + تواريخ
  Renderers/{DocumentRenderer, MpdfRenderer, HtmlSnapshotRenderer}.php
  ArchiveStore.php  VerificationService.php   # QR via 001 App\Services\Qr\LocalQrService
app/Services/Pdf/PdfRenderer.php  # غلاف mPDF مشترك (يعيد استعماله 008)
app/Http/Controllers/Api/OfficialDocumentController.php  DocumentTemplateController.php
app/Http/Controllers/PublicVerificationController.php    # يُوسَّع: الجديد ثم القديم
app/Console/Commands/DocumentsVerifyArchive.php          # فحص SHA-256 لكل الأرشيف
resources/views/documents/{_layout,_header,_signatures}.blade.php + {type}.blade.php (جداول، بلا flex/grid)
resources/views/dashboard/sections/official_documents.blade.php (+ script partial مستقل)
resources/fonts/   database/migrations/2026_12_20_*  (جداول، صلاحيات، أنواع، موقّعون، قوالب افتراضية)
tests/Feature/Documents/*
```
**Structure Decision**: خدمات في `app/Services/Documents` وقسم واجهة مستقل. `StudentRegistryReportController` (تعريف الطالب وحسن السيرة) يُحوَّل لاحقاً إلى الخدمة الجديدة خلف مفتاح إعداد `documents.use_new_issuance`، فلا تنكسر مسارات الإنتاج الحالية.

## Delivery phases
1. Spike (يوم): mPDF على PHP 8.5.12 على الـ VPS + خط + QR SVG + 12 صفاً في صفحة (بوابة قرار: ينجح أو يُعتمد `HtmlSnapshotRenderer`).
2. Migrations + نماذج + صلاحيات + أنواع + موقّعون + ترقيم + أرشفة + بوابة.
3. قوالب P1: استمارة نجاح (نظامي/انتساب/كفيف/دور ثانٍ) + صفحة التحقق.
4. دورة الحياة (إعادة طباعة/إصدار/إلغاء/اعتماد مركزي) + التدقيق.
5. الوثائق المركزية ثم وثائق الفرع الأخرى ثم الكشوف التشغيلية.
6. دفعات (Queue) + اختبارات تحمّل + changelog + SOP.

## Risks & Rollback

| الخطر | الأثر | التخفيف / الرجوع |
|---|---|---|
| mPDF غير مدعوم رسمياً على PHP 8.5 أو تنقصه امتدادات (gd/mbstring) في البناء الساكن | يتعطل التوليد | Spike مبكر على الـ VPS؛ احتياطي `HtmlSnapshotRenderer` (طباعة المتصفح + لقطة HTML + SHA-256) بنفس القوالب؛ مفتاح `documents.renderer=mpdf|html` |
| تشكيل عربي رديء (اتصال/أرقام/BiDi) | وثيقة غير مقبولة | OTL مفعّل + خط ثابت مضمَّن + مقارنة بصرية مع عينات D0..D7 وموافقة العميل قبل التعميم |
| ازدحام كتابة SQLite أثناء الدفعات | database locked | معاملات IMMEDIATE قصيرة؛ التوليد خارج المعاملة؛ Queue بعامل واحد؛ إعادة محاولة الترقيم |
| تغيّر نتيجة بعد الإصدار | وثيقة قديمة مخالفة | `source_changed_at` + تنبيه + إعادة إصدار بدل التعديل |
| تسرب بيانات في التحقق العلني | خصوصية | قائمة حقول بيضاء + اختبار عقد + `Cache-Control: no-store` + noindex؛ إزالة `full_hash` من الاستجابة |
| تغيّر `DOCUMENT_SIGNATURE_KEY` | يسقط التحقق | لا يُدوَّر دون خطة؛ يوثَّق في SOP؛ التحقق يقارن أيضاً SHA-256 للملف المخزَّن |
| امتلاء القرص بالـ PDF | توقف | ~100-300KB للوثيقة؛ مراقبة؛ المجلد ضمن النسخ الاحتياطي |

**Rollback**: الميزة خلف مفتاح وحدة `official_documents` (مغلق افتراضياً)؛ الرجوع = إغلاق المفتاح فتعود المسارات القديمة، وتبقى الجداول الجديدة دون حذف (additive)؛ لا `down()` مدمّر؛ وعند الضرورة تُستعاد قاعدة البيانات من نسخة ما قبل `migrate` ويبقى الأرشيف دون لمس.
