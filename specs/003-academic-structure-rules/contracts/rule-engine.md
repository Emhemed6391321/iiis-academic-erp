> **Aligned with INTEGRATION.md** (2026-11-06) - year-level outcome ownership clarified (section appended). See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: محرك القواعد النقي (`App\Domain\Rules`)

**الضمانات**: لا DB، لا Eloquent، لا facades، لا `now()`/`config()`/`request()`؛ نفس المدخلات ⇒ نفس المخرجات بالبايت؛ لا آثار جانبية؛ الحساب بأعداد صحيحة (الدرجة ×100، النسبة بنقاط الأساس). اختبار بنيوي يفشل إن استورد أي ملف تحت `app/Domain/Rules` ما يبدأ بـ `Illuminate\` أو `App\Models\` أو `App\Services\`. اختبار آخر (SC-002) يفشل إن وُجد حرفي رقمي أكاديمي (غير 0/1/100/10000 ومقاييس التحويل) في هذا المجلد.

## الواجهة

```php
final class RuleEngine
{
    public function evaluate(RuleSetSnapshot $rules, StudentMarks $marks, EvaluationContext $ctx): LevelResult;
    public function evaluateSubject(RuleSetSnapshot $rules, SubjectMarks $marks, EvaluationContext $ctx): SubjectResult; // لمعاينة مقرر واحد
}
final class RuleSetValidator
{
    /** @return Violation[]  (severity ERROR|WARNING, path, code, message_ar) */
    public function validate(RuleSetSnapshot $rules): array;
}
```

### المدخلات
- `RuleSetSnapshot{version_id, rule_set_id, academic_year_id, version_no, content_hash, schema_version, policy: YearPolicy, levels: map<level_order, map<subject_key, map<enrollment_type, SubjectRuleSnapshot>>>}` — يُبنى بـ `RuleSetSnapshotBuilder` (طبقة التطبيق) أو يُقرأ من `rule_set_versions.snapshot`.
- `EvaluationContext{level_order:1..3, enrollment_type, round: FIRST|SECOND|SPECIAL, medical_report_attached: bool}`. `subject_key` = `subjects.id` (رقمي) مع `official_code`/`name` للعرض داخل اللقطة.
- `StudentMarks{subjects: map<subject_key, SubjectMarks>}`؛ `SubjectMarks{terms: map<term_key, TermMarks{coursework: ?Decimal, exam: ?Decimal}>, total_only: ?Decimal, absence: NONE|EXCUSED|UNEXCUSED, cheating: bool, exempt_requested: bool, round2: ?SubjectMarks}`.

### المخرجات
```jsonc
// LevelResult
{
  "rule_set_version_id": 123, "content_hash": "ab…", "level": 3, "enrollment_type": "REGULAR", "round": "SECOND",
  "subjects": [ /* SubjectResult[] */ ],
  "total_mark": 51700, "total_max": 88000, "percent_bp": 5875, "percent_display": "58.75",
  "grade_band": {"key":"ACCEPTABLE","label":"مقبول"},
  "passed_all_subjects": true,
  "failed_subject_keys": [],
  "absence": {"unexcused": 0, "excused": 0, "limit": 4, "blocks_second_round": false},
  "second_round_eligibility": {"eligible": false, "reason_code": "ALL_PASSED"},
  "outcome": "PASSED",   // PASSED | SECOND_ROUND_ELIGIBLE | NOT_ELIGIBLE_ABSENCE | REPEAT_YEAR | SPECIAL_EXAM_ELIGIBLE | INCOMPLETE
  "warnings": [], "trace": [ /* TraceStep[] */ ]
}
// SubjectResult
{ "subject_key": 9, "official_code": 3105, "name": "أصول الفقه",
  "max": 8000, "min": 4000, "mark": 4000, "coursework": null, "exam": null,
  "exam_min_effective": null, "exempt": false, "raised": false, "raise_detail": null,
  "status": "PASS",      // PASS | FAIL | ABSENT | EXEMPT | CHEATING | INCOMPLETE
  "reason_codes": ["TOTAL_MIN_MET"], "trace": [ /* TraceStep[] */ ] }
// TraceStep
{ "code": "EXAM_MIN_COMPUTED", "subject_key": 9, "params": {"basis":5600,"pct_bp":4000,"rounding":"NEAREST","value":2200},
  "message_ar": "حُسب الحد الأدنى للامتحان: 40% من 56 = 22" }
```
القيم الرقمية في JSON بالوحدات الصحيحة (×100) مع حقول `*_display` اختيارية للعرض.

### رموز الأسباب الثابتة (Reason enum؛ الاختبارات تعتمد عليها لا على النص)
`TOTAL_MIN_MET`, `TOTAL_MIN_NOT_MET`, `EXAM_MIN_MET`, `EXAM_MIN_NOT_MET`, `EXAM_SPLIT_UNKNOWN`, `RAISED_SUBJECT_TOTAL`, `RAISED_EXAM_MIN`, `RAISE_NOT_APPLICABLE_ROUND`, `RAISE_DEFICIT_TOO_LARGE`, `EXEMPT_APPLIED`, `EXEMPT_REJECTED_NO_REPORT`, `EXEMPT_NOT_ALLOWED`, `ABSENT_EXCUSED`, `ABSENT_UNEXCUSED`, `CHEATING_ZERO`, `MARK_EXCEEDS_MAX`, `MARK_MISSING`, `RULE_MISSING`, `ROUNDED_HALF_UP`, `ALL_PASSED`, `FAILED_SUBJECTS_ELIGIBLE`, `FAILED_SUBJECTS_EXCEED_LIMIT`, `ABSENCE_LIMIT_REACHED`, `EXCUSED_TO_SECOND_ROUND`, `EXCUSED_TO_SPECIAL_EXAM`, `SECOND_ROUND_FAIL_REPEAT_YEAR`.

### ترتيب المعالجة لكل مقرر (آلية ثابتة، قيمها من اللقطة)
1. تحقق المدخلات (علامة تتجاوز الكبرى ⇒ `MARK_EXCEEDS_MAX` خطأ لا قص).
2. إعفاء: يُقبل إن `rule.is_exemptible` و`exempt_requested` و(`!policy.exemption.require_medical_report` أو `ctx.medical_report_attached`)؛ يُستبعد المقرر من `total_max` والمجموع.
3. غياب/غش حسب الأعلام ⇒ حالة `ABSENT`/`CHEATING` (يدخل في عدّ الغياب) وتخطي ما بعده.
4. تجميع الفترات: `SUM_TERMS` ⇒ أعمال، امتحان، مجموع خام (أو `total_only`).
5. تقريب المجموع: `policy.total_rounding.mode`.
6. حد الامتحان: `NONE` | `PERCENT` (نسبة × مجموع كبرى الامتحانات، بالتقريب المحدد) | `ABSOLUTE`.
7. حكم الشروط: `require_total_min` ⇒ `total ≥ min_mark`؛ `require_exam_min` ⇒ `exam ≥ exam_min_effective`.
8. الرفع: إن فشل وكان النقص في النطاق `raise_scope` ≤ `raise_points` (عند `SUBJECT_TOTAL_AND_EXAM_MIN` — المبذور بقرار العميل C-12 — يُقاس نقص مجموع المقرر ونقص حد الامتحان 40% كلٌّ على حدة ويُرفع كلاهما إن كان كل نقص ≤ N، ويُعلَّم `RAISED_SUBJECT_TOTAL` و`RAISED_EXAM_MIN` معاً) وكان الدور يسمح (`FIRST` أو `raise_in_second_round`) ⇒ يُرفع ويُعاد الحكم ويُعلَّم `raised`؛ وإلا يُسجَّل سبب عدم الرفع.
9. الحكم النهائي للمقرر.

ثم تجميع المستوى: النسبة، التقدير، `overall_pass`، الغياب مقابل `absence_limit_by_type[type]`، معاملة الغائب بعذر، سقف المواد الراسبة، ونتيجة الدور الثاني حسب `fail_outcome`، و`overall_raise` إن ضُبط.

## معالجة الأخطاء
- قاعدة/سياسة غير صالحة ⇒ `InvalidRuleSnapshot` (لا يُتوقع عن لقطة منشورة؛ المدقق يمنع).
- نقص قاعدة لمقرر وُجدت له درجات ⇒ `SubjectResult.status=INCOMPLETE` + `RULE_MISSING` (لا استثناء) ليستمر العرض.
- لا يرمي المحرك استثناءات لمدخلات الطالب؛ يعيد `INCOMPLETE`/تحذيرات.

## الاستخدامات
- 003: `SimulationService`, `RuleImpactPreviewService`, الاختبارات الذهبية. 004: التحقق اللحظي أثناء الرصد (حدود، غياب). 005: النتائج والأدوار والترحيل. 007: الحساب الموازي للأعوام القديمة (Q-007a) بلقطة إصدار ذلك العام.
- من يستدعي المحرك يخزّن مع النتيجة `rule_set_version_id` و`content_hash` (FR-039).

## المدقق (`RuleSetValidator`) — الرموز
**أخطاء تمنع النشر**: `MIN_GT_MAX`, `NEGATIVE_VALUE`, `SPLIT_SUM_MISMATCH` (أعمال+امتحان≠كبرى), `EXAM_MIN_GT_EXAM_MAX`, `EXAM_MIN_PERCENT_REQUIRED`, `TERMS_SUM_MISMATCH` (FR-051), `LEVEL_TOTAL_MISMATCH` (FR-050، فقط للمستويات المصرَّح لها بإجمالي), `BANDS_NOT_COVERING` (أول حد≠0 أو غير متزايد أو >10000), `RULE_MISSING_FOR_ENROLLMENT_TYPE` (FR-053 للمقررات المعروضة), `ABSENCE_LIMIT_INVALID`, `APPEALS_INVALID`, `UNKNOWN_POLICY_KEY`, `SUBJECT_MISSING`.

**تحذيرات لا تمنع**: `LEVEL_HAS_NO_RULES` (Q-003a), `POLICY_VALUE_UNSET` (حد المواد الراسبة/الإعادة), `SUBJECT_DEACTIVATED_IN_CATALOG`, `EXAM_MIN_ROUNDING_DIFFERS_FROM_LEGACY`.

## ملكية القرار السنوي (محاذاة INTEGRATION.md §4.3)
`LevelResult.outcome` (`PASSED | SECOND_ROUND_ELIGIBLE | NOT_ELIGIBLE_ABSENCE | REPEAT_YEAR | SPECIAL_EXAM_ELIGIBLE | INCOMPLETE`) هو القرار السنوي الوحيد. 005 لا تعيد حساب النجاح/الغياب/الأهلية؛ `EnrollmentProgressionEvaluator` (005، نقي) يحوّلها إلى `PROMOTED/GRADUATED/SECOND_ROUND/SPECIAL_EXAM/REPEAT` ويضيف حقائق التاريخ (رسوب متتالٍ، سنة استثنائية) فقط. القيم المسموحة لـ `EvaluationContext.round`: `FIRST|SECOND|SPECIAL|SUPPLEMENTARY`.
