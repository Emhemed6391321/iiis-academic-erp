> **Aligned with INTEGRATION.md** (2026-11-06) - migrations `2026_11_20_0000NN`; `student_enrollments` gains `is_exceptional_year`, `created_by_decision_id`, source `REGISTRATION`; `seat_number` mirrors 004's `seat_numbers`; YearPolicy keys changed/added (see year-policy.schema.json); migration 13 creates only `hq_documents_unit_head`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model: الهيكل الأكاديمي ومحرك القواعد (Phase 1)

**قواعد عامة** (الدستور I, III, VIII): كل الجداول الجديدة `id` bigint؛ المفاتيح نحو سجلات أكاديمية `restrictOnDelete`؛ الحالات `string` تُتحقق في PHP؛ `json` للكتل؛ التواريخ `timestamps()`؛ الدرجات في DB `decimal(7,2)` وتُحوَّل إلى أعداد صحيحة بالمئوية داخل المحرك؛ النسب نقاط أساس `unsignedSmallInteger` (0..10000). كل ترحيل محروس بـ `hasTable/hasColumn` ومتكرر الأمان. الأسماء المشتركة مع الخارطة: `subjects`, `rule_sets`, `rule_set_versions`, `subject_rules`, `assessment_periods` (= توسعة `operational_windows`), `student_enrollments`.

## 1. توسعة الجداول القائمة (إضافات فقط)

### 1.1 `academic_years`
| عمود | نوع | ملاحظة |
|---|---|---|
| `lifecycle` | string(10) default `DRAFT` | DRAFT/ACTIVE/CLOSED — **المصدر**؛ فهرس |
| `label_gregorian` | string(9) nullable **unique** | `2018-2019`؛ تحقق: سنتان متتاليتان |
| `label_hijri` | string(9) nullable | `1440-1441`؛ غير فريد (الجدول الرسمي متعارض) |
| `label_hijri_is_proposed` | boolean default false | بذر مقترح لم يؤكده المكتب |
| `is_historical` | boolean default false | أعوام مبذورة للتاريخ (تُستبعد من قوائم الاختيار الافتراضية) |

المرآة: `is_current/is_locked/status` تُكتب بخدمة الدورة فقط (research §R6). الحالات: انتقالات مسموحة DRAFT→ACTIVE، ACTIVE→CLOSED، DRAFT→CLOSED؛ CLOSED→ACTIVE ممنوع (لا إعادة فتح عام مغلق دون مسار استثنائي لـ GM بسبب مدقَّق).

### 1.2 `departments` (= الشعبة)
`section_code` tinyint unsigned nullable **unique** — صف `DAWAH_USUL_ALDIN` ← 1.

### 1.3 `courses`
`subject_id` unsignedBigInteger nullable **index** (بلا FK؛ حارس تطبيقي + `academic:verify-links`).

### 1.4 `operational_windows` (= assessment_periods)
| عمود | نوع | ملاحظة |
|---|---|---|
| `period_key` | string(30) nullable | أحد 10 مفاتيح؛ **unique(academic_year_id, period_key)** |
| `level_scope` | string(3) default `ALL` | ALL / L12 / L3 |
| `sort_order` | unsignedTinyInteger nullable | ترتيب العرض 1..10 |

صفوف قديمة: `period_key` تُملأ بالمطابقة (research §R7)، `window_type` لا يُمس. `OperationalWindow::PERIOD_KEYS` ثابت تعريفي. دالة جديدة `provisionPeriodsForYear($yearId)` تنشئ الفترات العشر **معطّلة وبلا تواريخ فعلية** (نفس فلسفة `provisionMissingForYear`)، وتتخطى المفتاح الموجود.

### 1.5 `operational_window_exceptions` (= PeriodExtension)
لا أعمدة جديدة (يملك `window_id, branch_id, granted_by, extended_until, reason`). يُضاف للنموذج `BelongsToBranch`. الفرق الوحيد: التدقيق إجباري (FR-010).

### 1.6 `branches`
`exam_center_code` unsignedSmallInteger nullable **unique**؛ النطاق 201..320 في PHP.

## 2. جداول جديدة

### 2.1 `academic_review_items` (تقرير مراجعة موحد)
| عمود | نوع |
|---|---|
| `id` | |
| `kind` | string(40) — `YEAR_LABEL_INVALID`, `AMBIGUOUS_YEAR_STATE`, `COURSE_SUBJECT_UNMATCHED`, `COURSE_SUBJECT_AMBIGUOUS`, `BRANCH_CODE_UNMATCHED`, `BACKFILL_EXCEPTION`, `SEED_ASSUMPTION`, `WINDOW_KEY_CONFLICT` |
| `entity_type`, `entity_id` | string(40), unsignedBigInteger nullable |
| `detail` | json |
| `resolved_at`, `resolved_by`, `resolution_note` | nullable |
| `created_at` | |
فهرس `(kind, resolved_at)`. فريد منطقي `(kind, entity_type, entity_id)` للتكرار الآمن (فحص قبل الإدراج). لا حذف تطبيقياً.

### 2.2 `subjects`
| عمود | نوع | ملاحظة |
|---|---|---|
| `official_code` | unsignedSmallInteger nullable **unique** | 1101..3112 |
| `internal_code` | string(40) **unique** | `S1101` للرسمي؛ `LEG-FIQH-MUQARAN` للتاريخي |
| `study_year_id` | foreignId restrict | المستوى |
| `department_id` | foreignId nullable restrict | NULL = كل الشعب |
| `kind` | string(10) | CURRENT / LEGACY |
| `default_name` | string(150) | |
| `equivalent_subject_id` | nullable (self) restrict | ربط تكافؤ يدوي (إحصاء فقط) |
| `is_active` | boolean default true | |
| `notes`, timestamps | | |

### 2.3 `subject_year_names`
`subject_id` restrict، `academic_year_id` restrict، `name` string(150)؛ **unique(subject_id, academic_year_id)**.

### 2.4 `rule_sets`
`academic_year_id` foreignId restrict **unique** (حزمة واحدة لكل عام)، `notes`، timestamps.

### 2.5 `rule_set_versions`
| عمود | نوع | ملاحظة |
|---|---|---|
| `rule_set_id` | restrict | |
| `version_no` | unsignedSmallInteger | **unique(rule_set_id, version_no)** |
| `status` | string(10) | DRAFT / PUBLISHED / FROZEN |
| `policy` | json | YearPolicy (انظر §3) |
| `policy_schema_version` | unsignedSmallInteger default 1 | |
| `snapshot` | json nullable | لقطة معيارية تُخزَّن عند النشر |
| `content_hash` | string(64) nullable | SHA-256 للقطة |
| `row_version` | unsignedInteger default 1 | تزامن متفائل |
| `copied_from_version_id` | nullable | تتبع الأصل |
| `change_reason` | text nullable | إلزامي إن `version_no>1` |
| `created_by`, `published_by`, `frozen_by` | nullable users | |
| `published_at`, `frozen_at`, `superseded_at`, `first_used_at` | nullable datetime | |
| `freeze_ref` | string(60) nullable | مرجع الاعتماد المركزي |
| `notes` | text nullable | |
الإصدار الفعّال = أعلى `version_no` بين `PUBLISHED/FROZEN` و`superseded_at IS NULL`.

### 2.6 `subject_rules`
| عمود | نوع | ملاحظة |
|---|---|---|
| `rule_set_version_id` | foreignId restrict | |
| `study_year_id` | restrict | المستوى |
| `subject_id` | restrict | |
| `enrollment_type` | string(10) | REGULAR / INTISAB — **unique(rule_set_version_id, study_year_id, subject_id, enrollment_type)** |
| `max_mark`, `min_mark` | decimal(7,2) | الكبرى/الصغرى (مطلقة) |
| `max_coursework`, `max_exam` | decimal(7,2) | مجموعهما = `max_mark` |
| `exam_min_mode` | string(10) | NONE / PERCENT / ABSOLUTE |
| `exam_min_percent_bp` | unsignedSmallInteger nullable | 4000 = 40% |
| `exam_min_rounding` | string(10) nullable | NEAREST / UP / DOWN / NONE |
| `exam_min_value` | decimal(7,2) nullable | عند ABSOLUTE (أو المخزن المحسوب للعرض) |
| `require_total_min`, `require_exam_min` | boolean | شروط النجاح |
| `raise_points` | decimal(5,2) nullable | N |
| `raise_scope` | string(30) | NONE / SUBJECT_TOTAL / EXAM_MIN / SUBJECT_TOTAL_AND_EXAM_MIN (seeded SUBJECT_TOTAL_AND_EXAM_MIN - client C-12: the +N raise covers the subject total AND the final-exam minimum condition) |
| `raise_in_second_round` | boolean default false | |
| `second_round_max_exam` | decimal(7,2) nullable | سقف امتحان الدور الثاني (يقابل `courses.second_round_max`) |
| `is_exemptible` | boolean default false | إعفاء الكفيف (الحاسوب) |
| `term_scheme` | string(10) | SINGLE / SEMESTRAL / PERIODS |
| `combine_method` | string(15) | SUM_TERMS (قابل للتوسعة) |
| `terms` | json | قائمة `TermRule` (انظر §3.2) |
| `row_version` | unsignedInteger default 1 | |
| `notes`, timestamps | | |
فهارس: `(rule_set_version_id, study_year_id)`, `subject_id`.

### 2.7 `student_enrollments`
| عمود | نوع | ملاحظة |
|---|---|---|
| `student_id` | restrict | |
| `academic_year_id` | restrict | |
| `study_year_id` | restrict | المستوى كما كان |
| `branch_id` | restrict | `BelongsToBranch` |
| `enrollment_type` | string(10) | كما كان في ذلك العام |
| `department_id` | nullable restrict | الشعبة |
| `seat_number` | string(20) nullable | مرآة لـ `seat_numbers` (004)؛ يكتبها `SeatNumberGenerator` فقط |
| `annual_status` | string(20) | ENROLLED (= الجدول النشط) / PROVISIONAL (قيد منتسب مؤقت ينشئه الترحيل حتى يؤكده الفرع - N-2؛ لا يظهر في الجداول النشطة ولا يُحتسب مسجلاً) / SUSPENDED / DISCONTINUED / TRANSFERRED / PROMOTED / HELD_BACK / FAILED / GRADUATED (النتائج تكتبها 005 فقط) |
| `source` | string(12) | BACKFILL / PROMOTION / MANUAL / REGISTRATION / IMPORT |
| `previous_enrollment_id` | nullable | |
| `active_slot` | unsignedTinyInteger nullable | 1 أو NULL (إلغاء) |
| `voided_at`, `voided_by`, `void_reason` | nullable | |
| `status_changed_at` | | |
| `is_exceptional_year` | boolean default false | سنة استثنائية معتمدة (005) — ليست حالة |
| `created_by_decision_id` | unsignedBigInteger nullable | القرار الإداري المنشئ (سنة استثنائية/استئناف) — بلا FK |
فهارس فريدة: **(student_id, academic_year_id, active_slot)**؛ **(academic_year_id, branch_id, study_year_id, seat_number)**. فهرس `(branch_id, academic_year_id)`.

### 2.8 `enrollment_status_changes` (مضاف فقط)
`enrollment_id` restrict، `from_status` nullable، `to_status`، `reason` nullable، `changed_by` nullable، `created_at`. نموذجه يمنع update/delete.

### 2.9 `rule_simulation_cases`
`name` (فريد)، `study_year_id` restrict، `enrollment_type`، `round` (FIRST/SECOND)، `marks` json، `flags` json، `expected` json nullable، `is_golden` boolean، `created_by`، timestamps. لا ارتباط بطالب حقيقي.

## 3. كتل JSON

### 3.1 `rule_set_versions.policy` (YearPolicy v1) — المخطط الكامل في `contracts/year-policy.schema.json`

```json
{
  "schema_version": 1,
  "total_rounding": { "mode": "HALF_UP" },
  "grade_bands": [
    {"key":"FAIL","label":"راسب","from_bp":0},
    {"key":"ACCEPTABLE","label":"مقبول","from_bp":5000},
    {"key":"GOOD","label":"جيد","from_bp":6500},
    {"key":"VERY_GOOD","label":"جيد جداً","from_bp":7500},
    {"key":"EXCELLENT","label":"ممتاز","from_bp":8500}
  ],
  "expected_totals": { "1": 88000, "2": 88000, "3": 88000 },
  "overall_pass": "ALL_SUBJECTS",
  "second_round": {
    "enabled": true,
    "max_failed_subjects": null,
    "absence_limit_by_type": { "REGULAR": 4, "INTISAB": 3 },
    "excused_absence_treatment": "SECOND_ROUND",
    "fail_outcome": "REPEAT_YEAR_ANY_FAIL"
  },
  "repeat": {
    "max_consecutive_by_type": { "REGULAR": null, "INTISAB": null },
    "exceptional_year": { "enabled": true, "count": 1, "then": "CONVERT_TO_INTISAB" }
  },
  "appeals": { "max_subjects": 3, "deadline_days": 3, "day_counting": "ANNOUNCEMENT_IS_DAY_1", "failed_only": true },
  "central_approval": { "required_period_keys": ["S2_EXAM","DIPLOMA_FINAL","SECOND_ROUND","SECOND_ROUND_DIPLOMA"] },
  "enrollment_changes": { "suspension_window_days": null },
  "reports": { "top_students_count": 10, "tie_mode": "DENSE" },
  "supplementary": { "enabled": false, "max_subjects": null },
  "exemption": { "require_medical_report": true },
  "registration_age": { "intisab_min_age": 19 },
  "overall_raise": { "points": null, "target": "NONE" }
}
```
`expected_totals` بالمئوية (88000 = 880.00) لكل مستوى، ويُحذف مفتاح المستوى الذي لا يُصرَّح له بإجمالٍ (Q-003a). `grade_bands` يعرّف **الحد الأدنى فقط** لكل تقدير (النطاق = [from, التالي)، والأخير حتى 10000 شاملاً) فيستحيل الفجوة/التداخل بالبناء (FR-052)؛ الشاشة تعرض "إلى" محسوبة (64.99).

### 3.2 `subject_rules.terms` (TermRule[])
```json
[
 {"key":"S1","kind":"SEMESTER","label":"الفصل الأول","max_coursework":12,"max_exam":28,"min_total":20,"min_exam":11},
 {"key":"S2","kind":"SEMESTER","label":"الفصل الثاني","max_coursework":12,"max_exam":28,"min_total":20,"min_exam":11}
]
```
- `min_total/min_exam` على الفترة **معلوماتية** للطباعة ولا تدخل حكم النجاح (الحكم على مجموع السنة؛ بند 4 مفتوح في تحليل الإكسل).
- الحقول الاختيارية قد تكون `null` (الصف الثالث: `P1`, `P2` بلا سقف فردي، و`FINAL` للامتحان المركزي).
- قيود التحقق: مجموع `max_coursework` للفترات (غير الـ null) ≤ `max_coursework` للمقرر، وعند اكتمال كل الأسقف يساوي؛ كذلك للامتحان؛ ومجموع الفترات = الكبرى (FR-051).
- `term_scheme=SINGLE` ⇒ فترة واحدة `Y` (قواعد 2015–2018).

## 4. التحويلات والبذر

### 4.1 ترتيب الترحيلات (كلها `2026_11_20_0000NN_*`)

| # | الاسم | المحتوى | نوع البيانات |
|---|---|---|---|
| 01 | `create_academic_review_items_table` | الجدول | بنية |
| 02 | `extend_academic_years_with_lifecycle_and_labels` | الأعمدة + تعبئة `lifecycle` من جدول التحويل + `label_gregorian` من `name`/`code` الصالحين + عناصر مراجعة | تعبئة (UPDATE على أعمدة جديدة فقط) |
| 03 | `seed_historical_academic_years` | إدراج 2015-2016 … 2027-2028 المفقودة (بما فيه 2018-2019) `lifecycle=CLOSED` (أو DRAFT للمستقبلي بعد 2027-2028) `is_historical=1`، تسمية هجرية مقترحة؛ التكرار بفحص `label_gregorian`/`code` | إدراج |
| 04 | `add_section_code_to_departments` | العمود + ضبط 1 | |
| 05 | `create_subject_catalog_tables` | `subjects`, `subject_year_names` + بذر 36 رسمي + المقررات التاريخية + الأسماء | إدراج |
| 06 | `add_subject_id_to_courses_and_link` | العمود + ربط بالخريطة/الاسم + عناصر مراجعة | UPDATE على `subject_id` فقط |
| 07 | `create_rule_set_tables` | `rule_sets`, `rule_set_versions`, `subject_rules`, `rule_simulation_cases` | بنية |
| 08 | `seed_rule_set_drafts` | حزمة لكل عام (13) + إصدار 1 **DRAFT** من `rulepack_*`؛ حالة "كشف 2023-2024" | إدراج |
| 09 | `extend_operational_windows_with_periods` | الأعمدة + مطابقة `period_key` + عناصر مراجعة التعارض | UPDATE على أعمدة جديدة فقط |
| 10 | `create_student_enrollments_tables` | الجدولان | بنية |
| 11 | `backfill_student_enrollments` | استدعاء `EnrollmentBackfillService` | إدراج |
| 12 | `add_exam_center_code_to_branches` | العمود + بذر بالمطابقة + مراجعة | UPDATE على العمود الجديد فقط |
| 13 | `add_studies_exams_roles_and_permissions` | دور `hq_documents_unit_head` + صفة وظيفية + 9 صلاحيات + إلحاق `super_admin` + إسناد الأدوار (بما فيها ربط دور المدير الذي تنشئه 002) | إدراج |

عند التعارض بين خطوتين (مثلاً 06 تحتاج 05) الترتيب بالأرقام؛ لا ترحيل يعتمد على صفوف من الخطوات اللاحقة.

### 4.2 ملفات البيانات (`database/data/academic/`) — ثابتة بعد الإصدار
- `subjects.php`: 36 مقرراً (الكود الرسمي، المستوى، الاسم الحالي، `apply_from_year` 2018 فما بعد) + التاريخية + `names_by_year`.
- `rulepack_2015.php` (13 مقرراً، مستوى ثالث)، `rulepack_2017.php` (11)، `rulepack_2018plus.php` (3 مستويات × 12): كل مقرر × صفة قيد (REGULAR كاملة؛ INTISAB: أعمال=0، امتحان=الكبرى، **مسودة للمراجعة**).
- أعوام 2015-16 و2016-17 ← `rulepack_2015`؛ 2017-18 ← `rulepack_2017`؛ 2018-19…2027-28 ← `rulepack_2018plus` (نفس المحتوى، تعدّل كل سنة بإصدارها).

### 4.3 جداول المرجع الذهبي (يُبذر منها ويُختبر عليها — القيم من `01_excel_image.md`)

| الحزمة | مقررات | كبرى/صغرى | أعمال/امتحان | حد الامتحان | إجمالي المستوى 3 |
|---|---|---|---|---|---|
| 2015-16 & 2016-17 | 13 (SINGLE) | 80/40؛ أصول الفقه 160/80 | 32/48؛ 64/96 | لا (`NONE`) | 1120 |
| 2017-18 | 11 (SINGLE) | 80/40؛ أصول 160/80 | 32/48؛ 64/96 | لا | 960 |
| 2018+ المستوى 1/2 | 12 (SEMESTRAL: S1+S2) | 80/40 (علوم الحديث ومنهج الدعوة 40/20)؛ الحاسوب والإنجليزي صغرى 32 (لكل سنة/مقرر، C-7) | 24/56 (12/28 لكل فصل)؛ 12/28 (6/14) | PERCENT 40% NEAREST ⇒ 22 / 11 | 880 |
| 2018+ المستوى 3 | 12 (PERIODS: P1,P2,FINAL) | 80/40 (40/20)؛ الحاسوب/الإنجليزي **32** (بذر المحضر والصورة؛ لكل سنة ولكل مقرر وقابل للتعديل — C-7؛ 40 في الإكسل = قيمة تُضبط في حزمة تلك السنة) | 32/48؛ 16/24 | PERCENT 40% ⇒ 19 / 10 | 880 |

## 5. قواعد الحالة والتكامل

- **نموذج `RuleSetVersion`/`SubjectRule`**: `saving/deleting` يرفض إن لم يكن الإصدار DRAFT (إلا عبر `RuleSetVersionService` لحقول الانتقال المسموحة). `SubjectRule` يرفع `row_version` عند كل تحديث ويفحصه.
- **`StudentEnrollment`**: يرفض `delete` (استثناء + رسالة)، ويرفض تعديل `student_id, academic_year_id, study_year_id, branch_id, enrollment_type`.
- **`EnrollmentStatusChange`/`AcademicReviewItem`(الحذف)**: `deleting` يرمي استثناء.
- **حذف عام/مقرر/شعبة/فرع** له مراجع: يرفضه التطبيق برسالة عربية (وتحميه FKs `restrict` في الجداول الجديدة).
- **الاتساق**: `academic:verify-links` يفحص: (1) `courses.subject_id` يتيم = 0؛ (2) تطابق المرآة مع `lifecycle` لكل عام؛ (3) عام نشط واحد؛ (4) لكل إصدار PUBLISHED/FROZEN لقطة وتجزئة؛ (5) لا فترة مفتوحة لعام بلا إصدار فعّال (غير التسجيل).

## 6. الكيانات ← الخارطة (التسمية المشتركة)

| الخارطة | هنا |
|---|---|
| `subjects` | `subjects` + `subject_year_names` |
| `rule_sets`/`rule_set_versions` | كما هو |
| `subject_rules` | كما هو + `terms` + `policy` على الإصدار |
| `assessment_periods` | `operational_windows` (+ `period_key`, `level_scope`) |
| `student_enrollments` | كما هو |
| (يستهلكها 004) `mark_sheets` | تحمل `rule_set_version_id` + `subject_id` + `period_key` |
| (يستهلكها 005) `results` | تحمل `rule_set_version_id` + `content_hash` |
