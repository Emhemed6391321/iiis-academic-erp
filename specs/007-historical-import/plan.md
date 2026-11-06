> **Aligned with INTEGRATION.md** (2026-11-06) - engine = 003 `RuleEngine::evaluate`; results tables are `enrollment_results`/`subject_results` (005) - no table named `results`; 007 owns ALL provenance columns (students, student_enrollments, mark_sheets, marks, enrollment_results, subject_results) and dispatches `HistoricalImportExecuted`; API prefix `/api/v1/import`; changelog 2.12.0; migrations `2027_01_05_*`; audit-per-chunk remains a client-confirmation item (C-1). See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: استيراد الطلبة والدرجات التاريخية (2015–2027)

**Branch**: `007-historical-import` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)
**Input**: spec.md (Clarifications Session 2026-11-06: Q-007a/b/c) | **Depends on**: 003 (subjects, student_enrollments, rule_set_versions), 004 (mark_sheets/marks), 005 (rules engine + results), 001 (audit, backup)

## Summary

الاستيراد مركزي (`hq_it_office`) بمسار: قوالب -> رفع إلى staging (لا كتابة حية) -> تحقق آلي -> مطابقة أشخاص -> اعتماد -> تنفيذ على أجزاء قصيرة متساوية القوة قابلة للاستئناف -> حساب موازٍ وتقرير فروق -> تراجع بالدفعة عبر أعمدة المصدر (provenance).
النهج التقني: خدمة `ImportRunner` واحدة تنفّذ "شريحة بميزانية زمنية" (`runSlice`) على أي مرحلة، ولها سائقان: أمر artisan `import:run` (الأساسي للدفعات الكبيرة، يُشغَّل خارج ساعات العمل) وطلب HTTP قصير للدفعات الصغيرة. لا اعتماد على queue worker لأنه غير موثّق في الإنتاج (انظر research.md R3). قراءة XLSX بالبث (ZipArchive+XMLReader) إلى ملف CSV وسيط ثم شرائح بإزاحة بايت.

## Technical Context

**Language/Version**: PHP 8.5 (FrankenPHP 1.13.3 على VPS)، Laravel 12
**Primary Dependencies**: موجودة فقط: `Shuchkin\SimpleXLSX` (للقوالب الصغيرة/قراءة الرؤوس)، `SimpleXLSXGen` (توليد القوالب والتقارير)، ext-zip/xmlreader (يُتحقق منهما في الإنتاج). لا حزم جديدة.
**Storage**: SQLite WAL (busy_timeout 15000، IMMEDIATE)؛ ملفات على القرص `local` (`storage/app/private/imports/{batch_id}/`)
**Testing**: PHPUnit feature tests (sqlite)، مجموعة `load` لاختبار الحمل على ملف sqlite حقيقي لا `:memory:`
**Target Platform**: Linux VPS، systemd `iiis-erp.service`، النشر عبر `deploy.ps1`
**Project Type**: web-service (Laravel monolith + Blade/Alpine)
**Performance Goals**: 500k صف درجات: تحويل الملف ≥ 3,000 صف/ث، تحقق ≥ 1,500 صف/ث (<= 6 د؛ سقف SC-005 30 د)، تنفيذ ≥ 300 صف/ث (<= 28 د؛ سقف 60 د)
**Constraints**: ذاكرة ≤ 128MB لشريحة HTTP و≤ 256MB لـartisan؛ معاملة التنفيذ الواحدة ≤ 300ms قفل كتابة؛ صفحات المستخدمين الآخرين ≤ 2x زمنها المعتاد (SC-006)
**Scale/Scope**: 23 معهداً × 12 عاماً؛ حتى ~300k طالب، ~500k+ صف درجات للدفعة، ملفات مقسّمة ≤ 100k صف

## Constitution Check (v1.0.0)

| المبدأ | الحكم | كيف |
|---|---|---|
| I Zero Data Loss | PASS | رفع/تحقق لا يكتبان حياً (FR-005)؛ هجرات إضافية فقط مع hasTable/hasColumn؛ نسخة موثّقة قبل كل تنفيذ (يُمنع التنفيذ دون سجل نسخة ≤ 1 ساعة)؛ التراجع بإلغاء منطقي (`import_voided_at`) لا حذف صلب؛ `restrictOnDelete` على المفاتيح الجديدة في الجداول الجديدة |
| II Per-year rules | PASS | الحساب الموازي يستعمل `rule_set_version` للعام فقط ويرفض إن لم تُنشر/تُجمَّد؛ لا قيم قواعد في الكود |
| III Branch isolation | PASS | الاستيراد مركزي؛ صلاحيات جديدة تُنشأ وتُربط بـ`super_admin` (و`hq_it_office`) في الهجرة؛ اختبار لكل نقطة نهاية أن مستخدم الفرع يُرفض؛ البحث بالرقم القديم يحترم BranchScope |
| IV Audit | PASS مع تبسيط مبرَّر | حدث تدقيق مسلسل لكل حدث دفعة ولكل جزء منفّذ (مدى الصفوف + تجزئة المعرفات) لا لكل صف؛ التتبع لكل صف عبر أعمدة المصدر. **معتمد من العميل (C-1) كاستثناء موثَّق من الدستور IV** (Complexity Tracking). فشل كتابة التدقيق يفشل الجزء |
| V System computes | PASS | القالب يحمل الخام فقط؛ المجاميع تُحسب بمحرك 005؛ النتيجة الرسمية القديمة تُخزَّن كما صدرت (Q-007a) وليست مُدخلة يدوياً بل مستوردة موسومة |
| VI Staged approval | PASS | اعتماد الفني، قفل المستورد بعد التنفيذ، فك الاعتماد الفردي فقط عبر مسار 004 |
| VII Test & release | PASS | اختبارات الميزات + اختبار حمل 500k موثّق + تغيير سجل الإصدارات وSOP |
| VIII Portability | PASS | لا SQL خاص بـSQLite إلا محوّل صغير معزول `wal_checkpoint` يُشغَّل بشرط driver؛ أعمدة نصية للحالات؛ بحث الاسم المقارب في PHP |

Re-check after Phase 1: لا مخالفات جديدة. بقيت نقطة IV المذكورة.

## Project Structure

```text
specs/007-historical-import/
├── plan.md  research.md  data-model.md  quickstart.md
└── contracts/ routes.md  artisan.md  templates.md  validation-codes.md

app/
├── Models/Import/{ImportBatch,ImportRow,ImportIssue,ImportCodeMap,LegacyStudyNumber,ImportDiscrepancy,ImportFieldChange}.php
├── Models/Concerns/HasImportProvenance.php     # scope NotVoided + العلاقات
├── Services/Import/
│   ├── ImportRunner.php            # runSlice(batch, budget) آلة الحالات + القفل + الاستئناف
│   ├── XlsxStreamReader.php        # ZipArchive+XMLReader -> CSV وسيط
│   ├── SpoolFile.php               # CSV وسيط بإزاحة بايت
│   ├── TemplateBuilder.php         # القوالب الثلاثة + ورقة الرموز
│   ├── RowValidator.php            # مراحل التحقق
│   ├── StudentMatcher.php          # الرقم الوطني/الجواز/القديم/الاسم+الميلاد
│   ├── Committers/{StudentCommitter,EnrollmentCommitter,MarkCommitter,NumberingCommitter}.php
│   ├── DiscrepancyAnalyzer.php     # يستدعي RuleEngine (005) النقي
│   └── BatchRollbackService.php
├── Http/Controllers/Api/Import/{Batch,CodeMap,Template,Review}Controller.php
└── Console/Commands/{ImportRun,ImportRollback,ImportPerfSeed,ImportVerify}.php
database/migrations/2026_11_*_historical_import_*.php   # إضافية + بذر الرموز + الصلاحيات
resources/views/ (صفحات Blade/Alpine: استيراد، مراجعة، رموز)
tests/Feature/Import/*  tests/Load/ImportLoadTest.php (group load)
```

**Structure Decision**: داخل التطبيق الحالي (Laravel monolith)؛ خدمات تحت `App\Services\Import` ونماذج تحت `App\Models\Import`، متوافقة مع تسمية ROADMAP (`import_batches`/`import_rows`). لا مشروع ثانٍ ولا مستودعات (repository).

## Complexity Tracking

> الاستثناء الأول (تدقيق لكل جزء) **معتمد من العميل — C-1 (2026-11-06)** ويُسجَّل كاستثناء موثَّق من الدستور IV.

| الانحراف | لماذا | البديل الأبسط المرفوض |
|---|---|---|
| تدقيق لكل جزء لا لكل صف درجة (IV) | سلسلة تجزئة متسلسلة لـ500k صف تضيف 500k كتابة تسلسلية داخل نفس القفل وتضاعف زمن التنفيذ | تدقيق لكل صف: يفشل SC-005/006. التعويض: provenance لكل صف + `import:verify` يعيد حساب تجزئة كل جزء |
| أعمدة provenance بلا FK على جداول موجودة | SQLite لا يضيف FK لجدول موجود بلا إعادة بناء (04_codebase_data) | إعادة بناء `students`: مخاطرة بالمبدأ I |
| أمر artisan بدل queue | لا worker موثّق في الإنتاج | نشر worker جديد: تغيير بنية تحتية خارج النطاق |

## Phases

0. R: research.md (قرارات). 1. Design: data-model, contracts, quickstart. 2. (tasks.md لاحقاً عبر /speckit-tasks) ترتيب مقترح: هجرات+صلاحيات -> رموز -> قوالب -> قارئ XLSX+spool -> staging+تحقق -> مطابقة -> مراجعة/اعتماد -> committers -> تراجع -> حساب موازٍ/فروق -> اختبار حمل -> بروفة على نسخة الإنتاج -> إصدار.

## Risks (ملخص؛ التفصيل في research.md R12)

1. حظر كتابة طويل يجمّد المستخدمين -> أجزاء 500 صف، sleep بين الأجزاء، تنفيذ خارج الدوام.
2. تضخم ملف WAL -> checkpoint دوري + مراقبة الحجم.
3. ملفات المصدر ملوّثة (أرقام وطنية خاطئة، أسماء) -> تحقق + مراجعة يدوية للمطابقة المقارِبة، لا دمج آلي.
4. اعتماد 003/004 على شكل `marks`/`student_enrollments` -> العقد في data-model §6 يُراجع قبل المهام.
5. غياب worker/ini غير موثّق -> التحقق من الخادم مهمة أولى (quickstart §0).

## Rollback & Rehearsal

- قبل التنفيذ: نسخة موثقة؛ بعده: `import:rollback` (منطقي، أجزاء، متكرر) أو استرجاع النسخة كملاذ أخير.
- بروفة إلزامية: استعادة آخر نسخة إنتاج على بيئة منفصلة، تشغيل الدفعة الكاملة، قياس الأزمنة، `import:verify`، ثم تراجع كامل ومقارنة أعداد وتجزئات الجداول (SC-009) قبل أي تنفيذ حقيقي. التفاصيل: quickstart.md.
