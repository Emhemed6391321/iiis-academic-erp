> **Aligned with INTEGRATION.md** (2026-11-06) - `AcademicAudit` is a facade over 001 `AuditLedger` (no own writer); `CentralResultsApproved` payload extended; consumption contract uses `RuleEngine`, `RuleSetResolver`, `PeriodAvailabilityService`, `EnrollmentLedger::createFollowUp`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: التدقيق والأحداث وعقد الاستهلاك للمراحل اللاحقة

## 1. التدقيق (الدستور IV)

`App\Services\Academic\AcademicAudit::record(AcademicAuditEvent $e): void` — **يرمي استثناء** عند أي فشل (يفشل المعاملة المحيطة). التنفيذ يفوّض إلى خدمة التدقيق الموحدة في 001 (FR-016/022: actor, timestamp بالثانية, entity, old, new, reason, request_no, approver + سلسلة تجزئة). إلى أن تُسلَّم 001: محوّل مؤقت فوق `SystemAuditTrail::log(...)` يتحقق من أن النتيجة ليست `null` وإلا يرمي `AuditWriteFailed` (لأن `log()` الحالية تبتلع الأخطاء)، ويضع الحقول الإضافية في `payload` بمفاتيح ثابتة `reason, request_no, approver_id`.

| event_type | الكيان | old/new | السبب إلزامي |
|---|---|---|---|
| `ACADEMIC_YEAR_CREATED` | academic_year | — / الصف | لا |
| `ACADEMIC_YEAR_LABEL_CHANGED` | academic_year | التسميتان | **نعم** (FR-069) |
| `ACADEMIC_YEAR_ACTIVATED` / `ACADEMIC_YEAR_CLOSED` | academic_year | lifecycle | الإغلاق: نعم |
| `PERIOD_DATES_CHANGED` | window | start/end/is_active | لا |
| `PERIOD_EXTENDED_FOR_BRANCH` / `PERIOD_EXTENSION_REVOKED` | window_exception | extended_until | **نعم** |
| `SUBJECT_CREATED` / `SUBJECT_UPDATED` / `SUBJECT_DEACTIVATED` / `SUBJECT_NAME_SET` / `SUBJECT_EQUIVALENT_LINKED` | subject | الحقول | لا (التعطيل: نعم) |
| `COURSE_SUBJECT_LINKED` | course | subject_id | لا |
| `BRANCH_EXAM_CODE_CHANGED` | branch | القيمتان | لا |
| `RULE_VERSION_CREATED` | rule_set_version | المصدر | نعم إن `version_no>1` |
| `RULE_POLICY_CHANGED` | rule_set_version | فروقات السياسة | لا (مسودة) |
| `RULES_CHANGED` | rule_set_version | قائمة (rule_id, حقل, قديم, جديد) | لا (مسودة) |
| `RULE_VERSION_PUBLISHED` / `RULE_VERSION_WITHDRAWN` | rule_set_version | content_hash | السحب: **نعم** |
| `RULE_VERSION_FROZEN` | rule_set_version | approval_ref | تلقائي (المعتمِد = مرجع الحدث) |
| `ENROLLMENT_CREATED` / `ENROLLMENT_STATUS_CHANGED` / `ENROLLMENT_VOIDED` | student_enrollment | الحقول | التغيير/الإلغاء: نعم |
| `ENROLLMENT_BACKFILL_RUN` | batch | أعداد (منشأ/متخطى/استثناء) | لا |
| `ACADEMIC_SEED_APPLIED` | migration | اسم الحزمة وأعدادها | لا |

التعبئة الرجعية والبذر في الترحيلات: سجل تدقيق **ملخص واحد** لكل تشغيل (لا لكل صف) حتى لا يتضخم السجل، مع بقاء `source=BACKFILL` على كل صف.

## 2. الحدث `CentralResultsApproved` (يعرّفه 003 وتطلقه 005)

```php
final class CentralResultsApproved {
    public function __construct(
        public readonly int $academicYearId,
        public readonly string $approvalRef,        // رقم القرار/الطلب
        public readonly ?int $approvedBy,
        public readonly \DateTimeImmutable $approvedAt,
        public readonly ?int $studyYearId = null,    // اختياري: مستوى
        public readonly ?int $branchId = null,       // الفرع صاحب الإصدار (005)
        public readonly ?string $round = null,       // FIRST|SECOND|SPECIAL|SUPPLEMENTARY
        public readonly ?int $releaseId = null,      // result_releases.id (005)
    ) {}
}
```
- المستمع `FreezeRuleSetOnCentralApproval`: يجد الإصدار الفعّال للعام، إن كان `PUBLISHED` يحوّله إلى `FROZEN` (`frozen_at/by/freeze_ref`) ويدوّن `RULE_VERSION_FROZEN`؛ إن كان مجمّداً أصلاً: لا شيء (idempotent)؛ إن لم يوجد إصدار فعّال: يرمي استثناءً ويُسجَّل (لا يحدث اعتماد نتائج بلا قواعد).
- الاختبار: `Event::dispatch` في اختبار Feature ثم التحقق أن أي تعديل مباشر على الإصدار يُرفض وأن إنشاء إصدار لاحق يتطلب سبباً.

## 3. عقد الاستهلاك

### 004 (رصد الدرجات)
- `PeriodAvailabilityService::isOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?CarbonInterface $at = null): bool`.
- `RuleSetResolver::limitsFor(RuleSetSnapshot, subjectId, enrollmentType, component): ?MarkLimits` و`RuleSetResolver::requiresCentral(RuleSetSnapshot, periodKey, round, levelOrder): bool` (يقرأ `policy.central_approval.required_period_keys`؛ كشوف الدبلوم مركزية دائماً).
- `RuleSetResolver::effectiveFor(academicYearId): RuleSetSnapshot` (يقرأ `snapshot` المخزنة ويتحقق من `content_hash`) — يرمي `NoEffectiveRuleSet` إن لم يوجد.
- يكتب `rule_set_versions.first_used_at` عبر `RuleSetVersionService::markUsed($versionId)` عند أول فتح كشف.
- أي كشف/درجة يخزّن `rule_set_version_id` و`subject_id` و`period_key`؛ `courses` لا تدخل في المفتاح الجديد.

### 005 (النتائج والأدوار والترحيل)
- `RuleEngine::evaluate(...)` هو المصدر الوحيد لـ pass/fail والغياب وأهلية الدور الثاني/الامتحان الخاص (`LevelResult.outcome`)؛ مقيِّم 005 (`EnrollmentProgressionEvaluator`) يحوّل النتيجة فقط ولا يعيد اشتقاقها. تخزّن النتيجة مع `rule_set_version_id` و`content_hash` (FR-039).
- تطلق `CentralResultsApproved`.
- تنفّذ `MarkSetProvider` (واجهة يعرّفها 003) لتشغيل `RuleImpactPreviewService` ثم تنفذ إعادة الحساب بطلب مركزي صريح ومعتمد (Q-003b).
- الترحيل الجديد يستدعي `EnrollmentLedger::createFollowUp(StudentEnrollment $source, int $studyYearId, string $enrollmentType, int $toAcademicYearId, array $opts = [])` (يستبدل ربط 003 المؤقت في `executeStudentProgression`). 002 تستدعي `EnrollmentLedger::createForRegistration(Student)` من `RegistrationEnrollmentService`.
- قراءة `policy.registration_age/second_round/repeat/appeals` من الإصدار الفعّال لا من أي ثابت.

### 007 (الاستيراد التاريخي)
- المقررات التاريخية `LEG-*` وأسماء الأعوام (`subject_year_names`) مرجع الربط؛ ربط مقرر مستورد غير مطابق يمرّ بـ `academic_review_items` لا بإنشاء تلقائي.
- الحساب الموازي (Q-007a) بلقطة إصدار عام الاستيراد: `RuleEngine::evaluate` بلا كتابة في النتائج الرسمية المخزنة.
- `StudentEnrollment` بمصدر `IMPORT` وبعام تاريخي `is_historical=1` (بلا المساس بـ `is_current`)؛ البوابات المربوطة بالعام الحالي (`academic.year.active`, `check.window`) لا تُستعمل في الاستيراد.
- `branches.exam_center_code` لبناء أرقام الجلوس.

### 006 (الوثائق)
- التقدير واسم المقرر في العام يُقرآن من `LevelResult`/`subject_year_names`؛ لا قيم مكتوبة يدوياً.
