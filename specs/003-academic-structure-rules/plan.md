> **Aligned with INTEGRATION.md** (2026-11-06) - migrations renumbered `2026_11_20_0000NN`; changelog 2.8.0 (was 2.6.0); creates ONLY role `hq_documents_unit_head` (director role is 002's); `AcademicAudit` is a facade over 001 `AuditLedger` (temporary `SystemAuditTrail` adapter dropped, 003 ships after 001); no `AssessmentPeriod` class (`PeriodAvailabilityService`); owns the year-level outcome in `LevelResult`, 005 only maps it; `EnrollmentLedger` also exposes `createFollowUp`/`createForRegistration`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Implementation Plan: الهيكل الأكاديمي ومحرك القواعد لكل عام دراسي

**Branch**: `003-academic-structure-rules` (اسم مجلد فقط؛ لا فرع git مرتبط) | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: `specs/003-academic-structure-rules/spec.md` (بعد جلسة التوضيح 2026-11-06: Q-003a, Q-003b, Q-005b) + قرارات D1–D14 + `docs/studies-exams/ROADMAP.md`.

## Summary

بناء طبقة "هيكل أكاديمي + قواعد" **بجانب** الجداول القائمة (`courses`, `student_grades`, `LibyanOfficialGradingEngine` تبقى كما هي) تتكون من:

1. **محرك قواعد نقي** (`App\Domain\Rules`) بلا أي وصول لقاعدة البيانات: `RuleEngine::evaluate(RuleSetSnapshot, StudentMarks, EvaluationContext): LevelResult` مع أثر شرح (trace) لكل قرار. القيم الأكاديمية كلها تأتي من لقطة الإصدار.
2. **حزم قواعد إصدارية** (`rule_sets` → `rule_set_versions` → `subject_rules`): أعمدة مكتوبة (typed) لقاعدة المقرر، وكتلة JSON مُتحقَّق منها (`policy`) لسياسات مستوى العام. دورة الحياة مسودة ← منشورة ← مجمّدة، والنشر يخزّن **لقطة (snapshot) ثابتة بتجزئة SHA-256** هي ما يقرأه المحرك لاحقاً.
3. **كتالوج مقررات ثابت** (`subjects` + `subject_year_names`) مع مقررات تاريخية ما قبل 2018 (Q-007c) وربط إضافي `courses.subject_id`.
4. **سجل قيد سنوي** `student_enrollments` (+ سلسلة تغيير الحالة) مع تعبئة رجعية آمنة التكرار وربط إضافي بالترحيل الحالي.
5. **توحيد حالة العام** (`lifecycle`: DRAFT/ACTIVE/CLOSED) مع بقاء `is_current/is_locked/status` مرآةً متزامنة، وتسميات هجرية/ميلادية قابلة للتعديل.
6. **الفترات العشر** بتوسعة `operational_windows` (إضافات فقط) واستعلام موحد `PeriodAvailabilityService`.
7. **رمز امتحاني للفرع** `branches.exam_center_code` (201..320) ببذر بمطابقة الأسماء وتقرير مراجعة.
8. **دور مركزي جديد واحد (`hq_documents_unit_head`) + 9 صلاحيات** تُلحق بـ `super_admin` في الترحيل نفسه؛ دور `hq_studies_exams_office_director` تنشئه 002 فقط (تُربط به الصلاحيات هنا).
9. **شاشات إدارة** (أقسام Blade مستقلة) خلف الصلاحيات **دون** ربطها بـ `CLOSED_MODULES`.
10. **حزمة اختبارات ذهبية** تُرمّز قواعد الإكسل (2015-16 و2017-18 و2018+) وكشف 517/880 = 58.75% مقبول.

## Technical Context

**Language/Version**: PHP ^8.2 (محلياً 8.2.12؛ الإنتاج FrankenPHP/PHP 8.5.12) — الكود الجديد متوافق مع 8.2 كحد أدنى (`readonly class` وenums مدعومة فيه؛ لا ميزات من 8.3+)، Laravel 12.

**Primary Dependencies**: لا حزم Composer جديدة. المحرك PHP صرف بحساب أعداد صحيحة (انظر research §R3). مخطط JSON يُشحن كعقد توثيقي، والإنفاذ في PHP (§R2).

**Storage**: SQLite (WAL، `transaction_mode=IMMEDIATE`) إنتاجاً وللاختبار `:memory:`؛ الشيفرة محايدة لقاعدة البيانات (نصوص بدل enum، `json` بدل SQL خاص، فهارس فريدة مع NULL قابلة للنقل لـ PostgreSQL).

**Testing**: PHPUnit 11 — اختبارات Unit للمحرك (بلا DB) + Feature للنقاط والترحيلات + Golden fixtures + `ReleaseVersionAndSopTest` + اختبار عزل الفروع لكل نقطة.

**Target Platform**: خادم Linux (VPS) FrankenPHP؛ واجهة RTL عربية Blade + Alpine.

**Project Type**: web-service (Laravel monolith، بلا فصل frontend).

**Performance Goals**: معاينة 12 مقرراً < 3 ث (المتوقع < 50 مللي ث)؛ تحقق ونشر حزمة < 2 ث؛ استعلام الفترة المفتوحة < 100 مللي ث؛ التعبئة الرجعية ≥ 500 سجل/ث بدفعات 200.

**Constraints**: كاتب SQLite وحيد → كل معاملة قصيرة (دفعات ≤ 200)؛ إضافات فقط (لا حذف/إعادة كتابة)؛ لا FK جديد على جدول قائم (قيد SQLite) → فهرس + حارس تطبيقي؛ الوحدات المغلقة تبقى مغلقة؛ نصوص عربية.

**Scale/Scope**: ~23 فرعاً، آلاف الطلبة، 13 عاماً دراسياً، 36 مقرراً رسمياً + ~5 تاريخية، حزمة سنوية ≈ 3 مستويات × 12 مقرراً × صفتين ≈ 72 قاعدة.

## Constitution Check

*GATE: يجب أن يمر قبل Phase 0، ويُعاد بعد Phase 1.*

| المبدأ | الحكم | كيف يتحقق في التصميم |
|---|---|---|
| **I. Zero Data Loss** | PASS (مع استثناء موثّق) | كل الترحيلات إضافية ومحروسة بـ `hasTable/hasColumn` ومتكررة الأمان؛ لا حذف/تقصير/إعادة كتابة؛ مفاتيح الجداول الجديدة `restrictOnDelete`؛ النسخة قبل `migrate` من 001 (FR-001) شرط إصدار؛ البذر داخل الترحيلات. **استثناء**: `courses.subject_id` عمود بلا FK (قيد SQLite) — حارس تطبيقي + أمر تحقق (Complexity Tracking). التعبئة الرجعية إدراج فقط ولا تلمس `students`. |
| **II. Per-Year Configurable Rules** | PASS | كل قيمة أكاديمية بيانات: أعمدة `subject_rules` + `policy`؛ الإصدارات + التجميد؛ إعادة حساب سنة سابقة تستعمل لقطة إصدارها؛ فحص آلي يمنع الأرقام الأكاديمية في `app/Domain/Rules` (SC-002). البذر من ملفات بيانات لا من الكود. |
| **III. Branch Isolation & Least Privilege** | PASS | `student_enrollments` بـ `BelongsToBranch`/`BranchScope`؛ أضيف الـ trait لـ `OperationalWindowException`؛ جداول القواعد والكتالوج مرجعية مركزية (ليست مملوكة لفرع) فتُحمى بالصلاحية لا بالنطاق؛ 9 صلاحيات تُلحق بـ `super_admin` في ترحيل الصلاحيات نفسه؛ لا إعادة تسمية لأي `name` دور؛ اختبار عزل لكل نقطة (SC-012). |
| **IV. Protected Audit Trail** | PASS (يعتمد 001) | كل تغيير (عام/فترة/تمديد/مقرر/رمز/قاعدة/نشر/تجميد/قيد) يمر عبر `AcademicAudit` → خدمة 001 (FR-022) بالحقول السبعة؛ فشل التدقيق يُفشل المعاملة. حتى تُسلَّم 001: محوّل يلف `SystemAuditTrail::log` ويرمي استثناء عند الإرجاع null (انظر contracts/audit-and-events.md). |
| **V. System Computes** | PASS | المحرك النقي هو المصدر الوحيد للمجاميع/النسب/التقدير/النجاح/الأهلية؛ لا حقل مشتق يُدخل يدوياً؛ المعاينة تعرض الناتج فقط. |
| **VI. Staged Approvals** | PASS (نطاق جزئي) | لا رصد هنا. نعرّف حدث `CentralResultsApproved` ومستمعاً يجمّد الإصدار الفعّال؛ إصدار جديد بعد التجميد بسبب مدقَّق ولا إعادة حساب تلقائية (Q-003b). |
| **VII. Test & Release Discipline** | PASS | اختبارات المحرك/الذهبية/النقاط/الصلاحيات/الترحيل؛ إدخال `SystemChangelogSeeder` (v2.8.0 — 2.6.0 لـ001 و2.7.0 لـ002) + SOP في `procedures.blade.php`؛ تحديث `RolePermissionMatrixTest` و`AlpineStateContractTest` و`FrontendApiContractTest` و`ApiRoutesSmokeTest`. اختبار الحمل غير مطلوب (لا رصد درجات) وتُوثَّق ملاحظة الكاتب الوحيد للتعبئة. |
| **VIII. Simplicity & Portability** | PASS (مع تبرير) | حالات نصية؛ لا SQL خاص بـ SQLite (لا triggers ولا `INSERT OR IGNORE` يدوي — نستعمل `insertOrIgnore` من Laravel/استعلام وجود)؛ إعادة استخدام: `academic_years`, `study_years`, `departments` (=الشعبة), `operational_windows` + exceptions, `role_permissions`. إضافات مبررة في Complexity Tracking. |

**إعادة الفحص بعد Phase 1**: لا مخالفات جديدة؛ ثلاثة تعقيدات مُسجَّلة أدناه.

## Project Structure

### Documentation (this feature)

```text
specs/003-academic-structure-rules/
├── plan.md                    # هذا الملف
├── research.md                # قرارات R1–R14 مع البدائل المرفوضة
├── data-model.md              # الجداول والأعمدة والفهارس والتحويلات والبذر
├── quickstart.md              # التشغيل والتحقق والبروفة
├── contracts/
│   ├── api.md                 # نقاط HTTP + الصلاحيات + أمثلة
│   ├── rule-engine.md         # واجهة المحرك النقي والمدخلات/المخرجات والأثر
│   ├── year-policy.schema.json
│   ├── subject-rule.schema.json
│   ├── audit-and-events.md    # أحداث التدقيق + حدث التجميد + عقد الاستهلاك لـ004/005/007
│   └── permissions.md         # الأدوار والصلاحيات الجديدة
├── checklists/requirements.md
└── tasks.md                   # (يُنتج بـ /speckit-tasks — ليس هنا)
```

### Source Code (repository root)

```text
app/Domain/Rules/                      # نقي: لا Eloquent، لا DB، لا facades، لا now()
├── Support/        Decimal.php (أعداد صحيحة بمقياس 1/100)، Rational.php، Rounding.php
├── Snapshot/       RuleSetSnapshot, SubjectRuleSnapshot, TermRule, YearPolicy (+ فروعه), GradeBand
├── Input/          StudentMarks, SubjectMarks, TermMarks, EvaluationContext
├── Result/         SubjectResult, LevelResult, TraceStep, Reason (enum)
├── Engine/         RuleEngine, SubjectEvaluator, EligibilityEvaluator, BandResolver
└── Validation/     RuleSetValidator (يعمل على اللقطة)، Violation

app/Services/Academic/                 # طبقة التطبيق (تقرأ/تكتب DB وتستدعي المحرك)
├── RuleSetVersionService.php          # create/copy/amend/publish/withdraw/freeze
├── RuleSetSnapshotBuilder.php         # صفوف DB → RuleSetSnapshot (+ التجزئة المعيارية)
├── RuleSetResolver.php                # الإصدار الفعّال لعام → RuleSetSnapshot (يتحقق من التجزئة) — تستهلكه 004/005
├── RuleSetComparer.php                # فروقات قيمةً بقيمة (FR-040)
├── SimulationService.php              # معاينة/مقارنة بلا كتابة (FR-064..067)
├── RuleImpactPreviewService.php       # Q-003b: مقارنة نتائج مخزنة بين إصدارين (عقد MarkSetProvider)
├── AcademicYearLifecycleService.php   # الكاتب الوحيد لحالة العام + المرآة
├── AssessmentPeriodService.php        # ضبط/نسخ/تمديد + PeriodAvailabilityService
├── SubjectCatalogService.php          # كتالوج/أسماء/ربط courses
├── EnrollmentLedger.php               # إنشاء قيد، تغيير حالة، recordPromotion()
├── EnrollmentBackfillService.php      # تعبئة رجعية متكررة الأمان + تقرير
├── BranchExamCodeService.php          # تعيين/مطابقة/تقرير
└── AcademicAudit.php                  # محوّل لخدمة تدقيق 001 (يرمي عند الفشل)

app/Models/   RuleSet, RuleSetVersion, SubjectRule, Subject, SubjectYearName,
              StudentEnrollment, EnrollmentStatusChange, RuleSimulationCase, AcademicReviewItem
app/Http/Controllers/Api/Academic/  AcademicYearController, AssessmentPeriodController,
              SubjectCatalogController, RuleSetController, RuleSimulationController,
              EnrollmentController, BranchExamCodeController
app/Events/CentralResultsApproved.php  +  app/Listeners/FreezeRuleSetOnCentralApproval.php
app/Console/Commands/  enrollments:backfill, rules:verify, academic:verify-links, academic:review-report
database/migrations/2026_11_20_0000NN_*.php        # ≈12 ملفاً (انظر data-model.md §ترتيب الترحيلات)
database/data/academic/  years.php, subjects.php, rulepack_2015.php, rulepack_2017.php,
                         rulepack_2018plus.php, branch_exam_codes.php, hijri_labels.php
resources/views/dashboard/sections/  academic_years, assessment_periods, subject_catalog,
              rule_sets (+ rule_editor, rule_simulator, rule_compare), enrollments_ledger
resources/views/dashboard/modals/academic_scripts.blade.php   # مكوّن Alpine مستقل (لا تضخيم scripts.blade.php)
tests/Unit/Rules/            # بلا DB: المحرك، التقريب، التقدير، المدقق
tests/Feature/Academic/      # النقاط، العزل، الترحيلات، التجميد، الفترات، القيود
tests/Fixtures/academic/     # rulesets/*.json، marks/*.json، expected/*.json (الذهبية)
```

**Structure Decision**: مونوليث Laravel قائم؛ طبقة نقية منفصلة في `app/Domain/Rules` (قابلة للاختبار بلا قاعدة بيانات وتستهلكها 004/005) وطبقة خدمات في `app/Services/Academic`. لا Repositories ولا Actions (العرف الحالي: Services + Controllers) — نتبع العرف.

### كيف تُغلق الوحدة المغلقة وتتعايش (FR-074)

- لا يُعدَّل `ModuleStateController::CLOSED_MODULES` ولا `ShieldedFeatureMiddleware`. المسارات الجديدة تحت `/api/v1/academic/*` **خارج** مجموعة `ShieldedFeature` وبلا `module.closed:*`، بصلاحيات فقط.
- الشاشات في مجموعة شريط جانبي جديدة "الهيكل الأكاديمي والقواعد" (بجانب `academic_structure` القائم) تُظهرها `hasPermission()`؛ وليست تحت قسم `study_and_exams` المقفل بـ "قريباً".
- اختبار تعايش: (أ) مستخدم مخوّل يصل إلى `/academic/*` (200) بينما `/grades/sheet` و`/exams/pending-batches` ما زالا 423؛ (ب) `CLOSED_MODULES` لم يتغير (اختبار ثبات)؛ (ج) لا مسار جديد يحمل `module.closed`.
- جدول `courses` وشاشات `curriculum` والمحرك القديم تعمل كما هي؛ الجديد يُقرأ فقط من 004 فصاعداً. قواعد التعايش في research §R10.

## Phasing داخل الميزة (ترتيب التسليم المقترح — يفصّله /speckit-tasks)

| المرحلة | المحتوى | بوابة الخروج |
|---|---|---|
| A. أساس البيانات | ترحيلات: review_items، تسميات/حالة الأعوام، أقسام، كتالوج، رمز الفرع، صلاحيات/أدوار | بروفة على نسخة الإنتاج تمر؛ SC-008 |
| B. المحرك النقي + الذهبية | Domain/Rules + fixtures + المدقق | اختبارات ذهبية خضراء (517/880) بلا DB |
| C. الحزم الإصدارية | جداول القواعد + خدمات النسخ/النشر/التجميد + بذر 13 عاماً مسودات | مقارنة لقطة البذر مع fixtures |
| D. الفترات والأعوام | توسعة النوافذ + الاستعلام الموحد + `AcademicYearLifecycleService` وإعادة توجيه المتحكمات | `OperationalWindowGovernanceTest` و`TimeWindowEnforcementTest` القائمان يمران دون تعديل |
| E. القيود | `student_enrollments` + التعبئة + ربط الترحيل | SC-006/007 |
| F. الواجهات | الأقسام والمعاينة والمقارنة | اختبارات العقد الأمامي |
| G. الإصدار | changelog + SOP + بروفة نهائية | `ReleaseVersionAndSopTest` |

## Risks (الأعلى أولاً)

| # | الخطر | الأثر | التخفيف |
|---|---|---|---|
| R-1 | **انجراف مخطط الإنتاج** عن التطوير (حدث سابقاً: `min_final_exam_score`) | فشل ترحيل في الإنتاج | كل `Schema::table` محروس بـ `hasColumn`؛ بروفة إلزامية على نسخة مستعادة؛ لا افتراض على وجود جداول/أعمدة غير مثبتة |
| R-2 | **أكثر من 25 ملفاً تقرأ `is_current/is_locked/status`** — استبدالها ينكسر | انحراف حالة العام | `lifecycle` عمود جديد وتبقى الأعمدة القديمة **مرآة** تكتبها خدمة واحدة؛ اختبار اتساق شامل؛ أمر `academic:verify-links` يفحص التطابق |
| R-3 | **الكاتب الوحيد في SQLite**: التعبئة الرجعية/البذر تحجز الكتابة أثناء دخول الفروع | بطء/`database is locked` | دفعات ≤ 200 في معاملات قصيرة؛ التعبئة في ترحيل منفصل؛ قياس زمنها في البروفة؛ النشر خارج ساعات الذروة |
| R-4 | **قيم بذر الإكسل خاطئة** (الحاسوب 32 أم 40؛ T20 منهج الدعوة؛ توزيع فترتي الصف الثالث غير معروف؛ مجموع الفصلين) | نتائج غير صحيحة عند الاعتماد | الحزم تُبذر **مسودات** فقط ولا تُنشر آلياً؛ كل قيمة مشكوك فيها تدخل `academic_review_items` بنوع `SEED_ASSUMPTION`؛ لا نشر دون مراجعة مدير المكتب |
| R-5 | **تجاوز الجمود (immutability)** عبر Query Builder/SQL مباشر | تعديل حزمة منشورة بصمت | لقطة + تجزئة؛ `rules:verify` يقارن الصفوف بالتجزئة؛ حراسة نموذجية؛ التدقيق |
| R-6 | **تبعية 001** (خدمة التدقيق، النسخة قبل الترحيل، حارس الحذف) لم تُسلَّم بعد | لا يمكن إصدار 003 قبلها | `AcademicAudit` محوّل بواجهة ثابتة؛ لا نشر إنتاجي لـ003 قبل بوابة 001-FR-001/031 |
| R-7 | **شاشات الإعدادات تعرض 11 عاماً تاريخياً جديداً** في قوائم الأعوام (قوائم `AcademicYear::all()`) | ازدحام/اختيار عام خاطئ | العام التاريخي `lifecycle=CLOSED`؛ فحص كل استعلام يملأ قوائم اختيار (جرد في tasks) وإضافة `scopeSelectable`؛ لا يتغير `is_current` |
| R-8 | **مفاهيم متضاربة بين `AdmissionRulesService` (002) وحدود العمر في الحزمة** | قاعدتان للسن | 003 تخزّن فقط؛ 002 لا تتغير؛ بند مطابقة موثّق لـ005 (قراءة الحدود من الإصدار الفعّال) |
| R-9 | توزيع الأدوار: `hq_exams_director` (رئيس القسم الذي يصيغ القواعد حسب D2) مقابل الدور الجديد الناشر | التباس | مصفوفة موثقة في contracts/permissions.md: القسم يحرّر، المكتب ينشر |
| R-10 | `RolePermissionMatrixTest`/ترحيلات الصلاحيات السابقة حذفت وأعادت إدراج صلاحيات دور (10_14) | فقد صلاحيات | ترحيلنا إدراجي فقط (لا delete)؛ اختبار يثبت بقاء صلاحيات الأدوار القديمة كما هي |

## Rollback

- **الشيفرة**: النشر السابق يعمل على المخطط الجديد دون تعديل (كل شيء إضافي وقابل لـ NULL، والمحرك القديم لم يُمس) → التراجع بإعادة نشر الإصدار السابق فقط.
- **المخطط/البيانات**: أمامي فقط. `down()` لا يحذف جداول/أعمدة في الإنتاج (تُترك عمداً كما في `add_min_final_exam_score`)؛ التراجع الحقيقي = استعادة النسخة التي تأخذها 001 قبل `migrate --force` (أمر الاستعادة موثق في quickstart). لا أحد يشغّل `migrate:rollback` في الإنتاج.
- **تراجع منطقي بلا استعادة**: مفتاح اختبار `config('academic.engine_enabled')` ليس مطلوباً لأن 003 لا تغيّر مساراً قائماً حرجاً؛ أما ربط الترحيل بسجل القيد (تغيير الشيفرة الوحيد في مسار قائم) فمحاط بـ try/rethrow داخل معاملته ومعلَّم بـ feature flag في `system_central_settings` (`academic.enrollment_ledger_on_promotion`, افتراضي true) يُطفأ دون نشر.

## Migration rehearsal on restored prod backup (إلزامي قبل أي نشر)

يعتمد على أمر البروفة في 001 (FR-031). خطوات 003 فوقه:

1. استعادة أحدث نسخة إنتاج (`VACUUM INTO` المشفرة) إلى مجلد معزول و`DB_DATABASE` مؤقت.
2. التقاط **بصمة قبل**: عدد صفوف + `sha256` لمحتوى مرتب لجداول `students, student_grades, grade_batches, grade_logs, courses, branches, users, roles, role_permissions, operational_windows, academic_years(الأعمدة القديمة)`.
3. `migrate --force` وقياس الزمن لكل ترحيل (حد القبول: كل ترحيل < 30 ث؛ التعبئة < 60 ث).
4. **بصمة بعد** وتقرير فروق: المسموح فقط — زيادة `academic_years` (أعوام مبذورة) و`role_permissions/roles/permissions` (جديدة) و`operational_windows` (لا تغيير في الصفوف القديمة، فقط أعمدة جديدة) وأعمدة جديدة؛ أي فرق آخر = فشل (SC-008).
5. إعادة تشغيل `migrate` (لا شيء معلّق) وإعادة `enrollments:backfill` (يجب 0 مُنشأ) وإعادة بذر الرموز الامتحانية (0 تغيير): فحص التكرار.
6. `php artisan academic:verify-links` (courses.subject_id يتيمة = 0؛ تطابق المرآة؛ عام نشط واحد) و`rules:verify` و`academic:review-report` ويُراجَع التقرير يدوياً (أعوام بلا تسمية، دورات بلا ربط، فروع بلا رمز).
7. تشغيل حزمة الاختبارات الكاملة على نسخة الإنتاج المُرحَّلة (اختبارات القراءة فقط) + سيناريو quickstart اليدوي بحسابين: المدير العام ومدير فرع.

## Complexity Tracking

| انحراف | لماذا لازم | البديل الأبسط المرفوض ولماذا |
|---|---|---|
| `courses.subject_id` بلا FK على DB | SQLite لا يضيف FK لجدول قائم دون إعادة بناء (يخالف إضافية المبدأ I) | إعادة بناء `courses` (خطر فقد بيانات/cascade وتغيير 108 صف + `student_grades.course_id`) |
| أعمدة مرآة `is_current/is_locked/status` بجانب `lifecycle` (تكرار حالة) | 25+ ملفاً تقرأها؛ حذفها يكسر البوابات (FR-004 يمنع حذفها) | نقل كل القراء دفعة واحدة — خطر انحدار عالٍ؛ المرآة تُدار بكاتب وحيد ومُختبَرة |
| لقطة JSON مخزنة بجانب صفوف القواعد (نسخ مزدوج) | ضمان لا تغيّر النتيجة بعد النشر + تجزئة للتحقق + قراءة المحرك بلا DB | قراءة الصفوف مباشرة — تتيح التفاف على الجمود وتجعل إعادة الحساب التاريخي هشة |
| جدول `academic_review_items` عام | تقارير مراجعة متعددة (ربط مقررات، رموز فروع، تسميات أعوام، استثناءات تعبئة، افتراضات بذر) بشكل موحد | ملف CSV لكل تقرير — لا يُتتبع ولا يُغلق ولا يظهر في الواجهة |
| كتلة JSON للسياسات (بدل أعمدة) | ~12 مجموعة متداخلة (خرائط حسب صفة القيد، قوائم) لا يُستعلم عنها فرادى وتتطور | 40+ عموداً/جدولاً فرعياً — يضخم الترحيلات والنسخ والمقارنة بلا فائدة استعلام |
