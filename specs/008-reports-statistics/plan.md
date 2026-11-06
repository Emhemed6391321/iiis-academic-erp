> **Aligned with INTEGRATION.md** (2026-11-06) - reads results only through 005 `ResultsReadModel` (+ `ResultGate` for named lists); event `CentralResultsApproved` (003 class) replaces `ResultsCentrallyApproved`; listens to `HistoricalImportExecuted` (007); top-N from `policy.reports.top_students_count`; PDF export via 006 `PdfRenderer` and hidden when `PdfRenderer::available()` is false; rebuild must work without a queue worker (`reports:rebuild-aggregates` scheduled); changelog 2.13.0; migrations `2027_01_15_*`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: التقارير والإحصائيات (Reports & Statistics)

**Branch**: `008-reports-statistics` | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)
**Input**: spec.md بعد Clarifications 2026-11-06 (Q-008a: المعتمد فقط + «أولي» للمركز؛ Q-008b: أوائل افتراضي 10/صف/معهد، نسبة ثم مجموع الامتحانات، تعادل مشترك، الدور الأول فقط)

## Summary

تقارير قراءة فقط فوق نتائج 005 المعتمدة. **استراتيجية هجينة**: (أ) جداول مجاميع مسبقة الحساب (`result_aggregates`, `subject_result_aggregates`) تُعاد بناؤها لشريحة (عام، فرع، مستوى، دور) عند اعتماد النتائج (فرعياً = «أولي»، مركزياً = «معتمد») فتجعل تقارير المقارنة/الجنس/التقدير/المقرر زمن ثابت مستقلاً عن حجم التاريخ؛ (ب) استعلامات حية مفهرسة للقوائم الاسمية (ناجحون/راسبون/أوائل/أصفار/غياب/إكمال/شاذ)؛ (ج) ذاكرة مؤقتة بمفاتيح مرتبطة برقم توليد الشريحة. التصدير: Excel عبر `SimpleXLSXGen` الموجود (مع RTL) وPDF عبر غلاف mPDF المشترك من 006. العزل بـ `BranchScope` على جداول المجاميع + صلاحية لكل تقرير + اختبار تسرب. اختبار حمل بمولّد بيانات اصطناعي 10 أعوام × 23 فرعاً.

## Technical Context

**Language/Version**: PHP 8.2 محلياً / 8.5.12 إنتاج، Laravel 12
**Primary Dependencies**: موجود: `shuchkin/simplexlsxgen` (+ نسخة احتياطية في `app/Support/SimpleXLSXGen.php`، `setRightToLeft`). مشترك من 006: `App\Services\Pdf\PdfRenderer` (mPDF). لا مكتبات جديدة في 008.
**Storage**: SQLite WAL (إنتاج) — جداول مجاميع جديدة + فهارس؛ ذاكرة مؤقتة عبر `CACHE_STORE=database` الحالي (أو Redis إن فُعّل)
**Testing**: PHPUnit feature + `tests/Feature/Reports/*` + أمر حمل `reports:bench` + `reports:verify-aggregates`
**Target Platform**: FrankenPHP/VPS
**Project Type**: Laravel web — قسم `reports` مستقل في الواجهة (partial + script مستقل)
**Performance Goals**: SC-001: مقارنة 10 أعوام × 23 فرعاً < 10 ث (هدف داخلي < 1.5 ث)، تقرير فرعي < 3 ث (هدف < 0.5 ث)؛ تصدير < 20 ث
**Constraints**: بلا SQL خاص بـ SQLite (لا `strftime`، لا `INSERT OR REPLACE`، لا window functions اعتماداً)؛ التقارير لا تعدّل أي بيانات أكاديمية؛ التصدير ≤ 20,000 صف متزامناً
**Scale/Scope**: تقدير مرجعي: ~10k قيد/عام × 10 أعوام ≈ 100k قيد و≈1.2M سطر نتيجة مقرر؛ 23 فرعاً؛ 3 مستويات

## Constitution Check

| المبدأ | الحكم | كيف يتحقق |
|---|---|---|
| I. Zero Data Loss | PASS | لا يلمس السجلات الأكاديمية. جداول المجاميع **مشتقة** وليست سجلاً أكاديمياً؛ إعادة البناء بـ upsert + تصفير الصفوف غير الملموسة (لا DELETE) وتبقى قابلة لإعادة البناء من المصدر؛ FKs restrict؛ migrations إضافية |
| II. Per-year rules | PASS | نطاقات التقدير وعدد الأوائل من حزمة قواعد العام (003) بحسب عام المجاميع؛ حد الشذوذ في `report_settings` (ليس قاعدة أكاديمية) |
| III. Branch isolation | PASS | `BelongsToBranch` على كل جداول المجاميع والتشغيل؛ صلاحية لكل تقرير؛ اختبار تسرب لكل مسار وتصدير؛ المصدّرات تُبنى من الاستعلام المقيّد نفسه |
| IV. Audit | PASS | تصدير القوائم الاسمية (ناجحون/راسبون/أوائل/أصفار) = إدخال تدقيق محمي (FR-022)؛ تغيير الإعدادات مدقَّق |
| V. System computes | PASS | كل رقم مشتق من نتائج المحرك؛ لا إدخال يدوي |
| VI. Staged approval | PASS | القوائم محجوبة قبل الاعتماد المركزي؛ المعتمد فقط في الرسمي؛ «أولي» للمركز فقط |
| VII. Test & release | PASS (مخطط) | اختبارات مطابقة المجاميع مع عدّ مباشر، حمل، عزل، تصدير؛ changelog + SOP |
| VIII. Portability | PASS | استعلامات Eloquent/Query Builder قياسية؛ تجميع بـ `GROUP BY`؛ الترتيب الكثيف (DENSE) في PHP؛ حالات نصية |

لا انتهاكات؛ Complexity Tracking:

| الإضافة | لماذا | البديل الأبسط المرفوض |
|---|---|---|
| جدولا مجاميع + جدول تشغيل الشرائح | هدف 10 ث على 1.2M سطراً ينمو مع السنين؛ SQLite كاتب واحد | استعلامات حية فقط: تُقدَّر 1–3 ث اليوم وتتدهور مع النمو وتتنافس مع إدخال الدرجات وقت الذروة |

## Project Structure

```text
specs/008-reports-statistics/ plan.md research.md data-model.md quickstart.md contracts/{http-api.md,catalog.md,export-format.md}
app/Models/ ResultAggregate, SubjectResultAggregate, AggregateSlice, ReportSetting, ReportRun
app/Services/Reports/
  AggregateBuilder.php        # يعيد بناء شريحة (year,branch,level,round)
  ReportRegistry.php          # تعريف التقارير: صلاحية، مرشحات، نطاق، مُنفِّذ
  Queries/{ComparisonReport,GenderReport,SubjectReport,GradeBandReport,TopStudentsReport,
           PassFailListReport,AbsenceReport,ZeroMarksReport,CompletionReport,OutlierReport,
           StudentCountReport,PeriodicBranchReport,PostPromotionReconciliation}.php
  TopStudentsRanker.php       # ترتيب كثيف DENSE 1،2،2،3
  Exporters/{XlsxExporter,PdfExporter}.php
app/Listeners/ RefreshAggregatesOnApproval (يستمع BranchResultsFinalized/CentralResultsApproved/ResultsChanged من 005)
app/Jobs/RebuildAggregateSliceJob.php
app/Http/Controllers/Api/ReportController.php ReportSettingController.php
app/Console/Commands/{ReportsRebuildAggregates,ReportsVerifyAggregates,ReportsBench}.php
database/seeders/dev/ReportsLoadSeeder.php   # بيانات اصطناعية (لا تُنشر)
resources/views/dashboard/sections/reports.blade.php + reports/pdf/*.blade.php
tests/Feature/Reports/*
```
**Structure Decision**: كل منطق التقارير في `Services/Reports`؛ تعريف كل تقرير ككلاس صغير يطبّق `ReportQuery` (مرشحات→مصفوفة صفوف+ملخص) فيُستعمل بلا تغيير للشاشة وExcel وPDF (مصدر واحد للحقيقة، SC-005).

## Delivery phases
1. نماذج/migrations/فهارس + `AggregateBuilder` + المستمعون + أمر إعادة بناء كامل للتاريخ.
2. بيانات الحمل الاصطناعية + `reports:bench` (بوابة قرار: إن تجاوزت المجاميع الهدف يُحلّل الفهرس).
3. تقارير P1 (مقارنة، جنس، مقرر، قوائم مع الحاجز، أوائل/تقدير P2).
4. التصدير Excel/PDF + تدقيق القوائم الاسمية.
5. التقارير الإدارية (غياب، أصفار، إكمال، شاذ، أعداد، دوري، مطابقة بعد الترحيل).
6. واجهة، SOP، changelog، اختبارات حمل نهائية.

## Risks & Rollback

| الخطر | الأثر | التخفيف / الرجوع |
|---|---|---|
| عدم تطابق مجاميع مسبقة مع المصدر (حدث فُقد/فك اعتماد) | أرقام خاطئة رسمياً | `reports:verify-aggregates` (مقارنة مع عدّ حي) يُجدوَل ليلياً ويُنبّه؛ `AggregateSlice.source_fingerprint` (عدد+max(updated_at)) يكشف التقادم؛ الصفحة تُظهر «آخر تحديث» وتعيد البناء عند عدم التطابق |
| قفل SQLite أثناء إعادة البناء وقت إدخال الدرجات | تأخير/أخطاء | Queue بعامل واحد؛ معاملة قصيرة لكل شريحة؛ جدولة ثقيلة خارج الذروة؛ إعادة محاولة |
| اعتماد 005 على أسماء جداول/أحداث لم تُحسم | إعادة عمل | الاعتماد على `ResultsReadModel` (005) (طبقة تعيين) بدل جداول 005 مباشرة؛ تُطابق في /speckit-analyze |
| تسرب بيانات الفروع عبر التصدير | حرج | التصدير يمر من `ReportQuery` المقيّدة نفسها؛ اختبار على 100% من التقارير |
| ملف Excel كبير يستهلك الذاكرة (SimpleXLSXGen في الذاكرة) | OOM | سقف 20,000 صف؛ تقسيم أوراق؛ رسالة تضييق مرشحات؛ لاحقاً Queue |
| تفسير التعادل مخالف لتوقع العميل | خلاف | الترتيب الكثيف 1،2،2،3 (قرار العميل C-2) المعلن في تذييل التقرير؛ قابل للتغيير بقيمة `tie_mode` (سياسة العام `reports.tie_mode` في 003، الافتراضي DENSE) |
**Rollback**: الوحدة خلف مفتاح `reports_statistics`؛ إغلاقه يخفي الشاشات؛ الجداول الجديدة مشتقة قابلة لإعادة البناء ولا تُحذف يدوياً؛ لا تعديل لجداول موجودة (فهارس مصدر 005 فقط، إضافية)؛ استعادة DB من نسخة ما قبل migrate عند الضرورة.
