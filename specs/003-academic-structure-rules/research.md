# Research: الهيكل الأكاديمي ومحرك القواعد (Phase 0)

كل بند: **القرار / السبب / البدائل المرفوضة**. المصادر: spec.md (+Clarifications)، `analysis/00_consolidated.md`، `01_excel_image.md`، والشيفرة المقروءة (`SettingsController` L181–1410، `LibyanOfficialGradingEngine`، `ModuleStateController`، `CheckOperationalWindow`، `OperationalWindow`، `BelongsToBranch`/`BranchScope`، ترحيلات الصلاحيات 10_14/10_15/10_17/10_27). لا بنود `NEEDS CLARIFICATION` متبقية.

---

## R1 — تمثيل القواعد: أعمدة مكتوبة + كتلة JSON للسياسات (لا DSL)

**القرار**
- `subject_rules` (صف لكل إصدار × مستوى × مقرر × صفة قيد) بـ **أعمدة مكتوبة** لكل ما يُستعلم/يُقارن/يُتحقق منه صفاً صفاً: `max_mark, min_mark, max_coursework, max_exam, exam_min_mode (NONE|PERCENT|ABSOLUTE), exam_min_percent_bp, exam_min_rounding, exam_min_value, require_total_min, require_exam_min, raise_points, raise_scope (NONE|SUBJECT_TOTAL|EXAM_MIN), raise_in_second_round, second_round_max_exam, is_exemptible, term_scheme (SINGLE|SEMESTRAL|PERIODS), combine_method (SUM_TERMS|…)`، و`terms` عمود JSON صغير (قائمة فترات المقرر) يُتحقق منه بـ `TermRule`.
- `rule_set_versions.policy` كتلة JSON واحدة لسياسات مستوى العام: `grade_bands`, `total_rounding`, `expected_totals`, `second_round {eligibility, absence_limit_by_type, excused_absence_treatment, fail_outcome}`, `repeat {max_consecutive_by_type, exceptional_year}`, `appeals`, `supplementary`, `exemption {require_medical_report}`, `registration_age {by type}`, `overall_raise`.
- التحقق: `YearPolicy::fromArray()` (PHP، يرمي `InvalidPolicy` بمسار الحقل بالعربية) هو **المنفِّذ**؛ ملف `contracts/year-policy.schema.json` عقد توثيقي/اختباري، و`schema_version` داخل الكتلة (1) لتطوير آمن.
- لا يُسمح بمفاتيح مجهولة (strict) حتى لا يمر خطأ إملائي صامتاً.

**السبب**
- التباين الموثّق في 2015–2027 (13/11/12 مقرراً، 160/80، فصلي/سنوي، 30/70 و40/60، حدود 22/19/11/10/6، 32 مقابل 40) كله تغيّر **قيم** وبضع **آليات** (مجموع الفصلين، نسبة مع تقريب، رفع بمقدار N) وليس **منطقاً عشوائياً**؛ آليات مُسمّاة بعدد صغير تكفي، وكل آلية جديدة = قيمة enum جديدة + إصدار `schema_version` + اختبار.
- الأعمدة تتيح الفهرسة والمقارنة قيمةً بقيمة (FR-040) والتحقق (FR-049..053) بوضوح وتحديد الخانة المعنية (FR-054)، والسياسات متداخلة (خرائط بصفة القيد) لا يُستعلم عنها فرادى → JSON.
- قابل للنقل إلى PostgreSQL (`json` عام، لا عوامل JSON خاصة).

**مرفوض**
- **DSL تعبيري** (مثل صيغ `if exam>=0.4*max and total>=…`): أمان (تنفيذ نص أدخله مستخدم)، صعوبة التحقق والمقارنة والتفسير بالعربية، يحتاج محللاً ومحرّراً وواجهة؛ ومُحرّر القواعد مستخدم غير تقني. لا حاجة له لأن كل حالات الإكسل تُغطى بالآليات أعلاه. يُعاد النظر فقط إذا ظهرت قاعدة لا تُغطى بآلية جديدة معقولة (معيار: ≥ 3 آليات جديدة في عام واحد).
- **EAV عام (مفتاح/قيمة لكل قاعدة)**: يفقد الأنواع والتحقق ويصعّب الفهرسة والتقارير.
- **أعمدة لكل سياسة**: 40+ عموداً وترحيلات متكررة مع كل سياسة جديدة.

## R2 — مخطط JSON: عقد بلا مكتبة

لا إضافة Composer. ملفا المخطط في `contracts/` يُستعملان: (أ) توثيقاً للمطورين، (ب) اختبار عقد يتأكد أن كل مفتاح في المخطط يعالجه `YearPolicy`/`SubjectRule` وبالعكس، (ج) لاحقاً مرجعاً لواجهة المحرر. التحقق وقت التشغيل = أصناف PHP (readonly) بمُنشئات تتحقق. السبب: تجنب تبعية، والتحقق الدلالي (تغطية التقدير، جمع الفترات) يحتاج PHP أصلاً.

## R3 — الحساب: أعداد صحيحة بمقياس ثابت

- الدرجة = عدد صحيح بالمئوية (`48.5 → 4850`)، النسبة المئوية = **نقاط أساس** (`58.75% → 5875`)، لا `float` في المحرك.
- النسبة = `round_half_up(mark*10000 / max)` بحساب صحيح؛ مطابقة التقدير بضرب تبادلي (`mark*10000 >= from_bp*max`) بلا تقريب فيتحقق 517/880 = 5875 تماماً.
- حد الامتحان بنسبة: `exam_min = round(max_exam_sum * pct_bp / 10000, rounding)` — `NEAREST` (نصف لأعلى) يعطي 22/19/11/10/6 (28→11.2→11، 56→22.4→22، 48→19.2→19، 24→9.6→10، 14→5.6→6)، بينما المحرك الحالي يحتفظ بـ 22.40 دون تقريب → **اختلاف مقصود موثّق**: القيمة المحسوبة المعروضة في المواصفة (US5-4) هي المقرّبة، ويمكن اختيار `NONE` للحصول على السلوك القديم.
- لماذا لا `brick/math` أو `bcmath`: لا حاجة (الكسور قليلة) ولا تبعية ولا اعتماد على امتداد.
- مرفوض: `float` (أخطاء 0.1+0.2 قاتلة في قرار نجاح/رسوب).

## R4 — تصميم المحرك النقي وأثر الشرح

- نقي = دوال بلا آثار جانبية، بلا `now()`/`config()`/Eloquent/facades؛ الوقت والدور يأتيان في `EvaluationContext`. اختبار بنيوي يفحص أن `app/Domain/Rules` لا يستورد `Illuminate\*` ولا `App\Models`.
- **المدخل**: `RuleSetSnapshot` (قيم القواعد + السياسة + `version_id` + `content_hash`) + `StudentMarks` (لكل مقرر: درجات الفترات `TermMarks{coursework?, exam?}` أو `total_only`, علم غياب بعذر/بلا عذر لكل امتحان، علم غش/استبعاد، `exemption_claims`) + `EvaluationContext{study_year_level, enrollment_type, round, medical_report_attached}`.
- **ترتيب الحساب (ثابت كآلية، قيمه من البيانات)**: (1) تجميع الفترات حسب `combine_method` ← (2) تقريب المجموع حسب `total_rounding` ← (3) حد الامتحان (نسبة/مطلق) ← (4) حد المجموع ← (5) محاولة الرفع إن كان النقص ≤ N والنطاق مسموح (وفي الدور الثاني فقط إن `raise_in_second_round`) ← (6) حكم المقرر + السبب ← (7) تجميع المستوى (استثناء المعفى من المجموع الكبير) ← (8) النسبة والتقدير ← (9) الأهلية للدور الثاني (حد الغياب لكل صفة قيد، معاملة الغائب بعذر، سقف المواد الراسبة) ← (10) نتيجة الدور الثاني حسب `fail_outcome`.
- **الأثر**: قائمة `TraceStep{code, subject_key?, params[], message_ar}`؛ `code` ثابت (مثل `EXAM_MIN_FAILED`, `RAISED_SUBJECT_TOTAL`) لتبقى الاختبارات مستقلة عن النص، والنص العربي من ملف lang. يُخرَج دائماً (لا وضع "تفصيلي" اختياري) فهو أساس المعاينة (FR-065).
- وضع `total_only`: لكشف الدور الثاني (الصورة المرجعية لا تعرض الأعمال/الامتحان): حد الامتحان يُتخطى مع TraceStep `EXAM_SPLIT_UNKNOWN`، ولا يمكن استعماله في الإدخال الحقيقي (004 تمنعه) بل للمعاينة/الاستيراد التاريخي فقط.
- **لماذا خدمة جديدة ولا تعديل `LibyanOfficialGradingEngine`**: القديم مرتبط بـ `StudentGrade` (Eloquent) وبأرقام ثابتة (12/28، 0.40، 0.50) وبآلاف الأسطر المعتمدة عليها في المسارات المغلقة؛ إبقاؤه كما هو يحقق "لا كسر"، ويُستبدل في 004/005 بعد التكافؤ (اختبار تكافؤ يقارن المحركين على نفس الدرجات حيث تتطابق القواعد — في الخطة).

## R5 — الإصدارات والجمود واللقطة

- **تعديل 2.45.0 (قرار المالك 2026-12-29)**: إصدار `PUBLISHED` واحد لكل عام. النشر يسحب المنشور السابق إلى `DRAFT` وينقل كشوف العام غير المعتمدة نهائياً إلى الإصدار الجديد (`RuleVersionRollout`)، والسحب مسموح بعد الاستعمال ويمنعه التجميد وحده. الفعّال = المنشور، وإلا فأحدث مجمّد. ما يخالف ذلك أدناه ملغى.
- الحالات: `DRAFT → PUBLISHED → FROZEN` (نصوص). `superseded_at` يُعلَّم عند نشر إصدار أحدث فيصير "الفعّال" = الأعلى رقماً بين `PUBLISHED/FROZEN` غير المُستبدَل.
- **النشر**: معاملة واحدة: بناء لقطة من الصفوف ← `RuleSetValidator` (أخطاء تمنع / تحذيرات لا تمنع) ← تجزئة معيارية (مفاتيح مرتبة، أعداد صحيحة، JSON بلا مسافات، UTF-8) ← تخزين `snapshot` + `content_hash` ← الحالة PUBLISHED ← تدقيق. بعد النشر يقرأ المحرك **اللقطة** لا الصفوف.
- **التعديل بعد النشر** = `createAmendment()` ينسخ إلى مسودة برقم أعلى بسبب إلزامي. الإصدار المنشور يبقى نافذاً حتى نشر الجديد (Edge Case).
- **التجميد**: الحدث `CentralResultsApproved{academic_year_id, approval_ref}` ← المستمع يجمّد الإصدار الفعّال إن لم يكن مجمّداً (idempotent). التجميد لا يمنع إنشاء إصدار لاحق بسبب (الدستور II) لكنه يمنع **تعديل** المجمّد نفسه أو سحبه.
- **السحب** (PUBLISHED→DRAFT): فقط إذا `first_used_at IS NULL` (تضبطه 004 عند أول استعمال في الرصد) وبسبب وتدقيق.
- **الجمود**: حراسة على مستوى النموذج (`RuleSetVersion`/`SubjectRule` يرفضان `saving/deleting` إن كان الإصدار الأب غير DRAFT) + `rules:verify` (إعادة بناء اللقطة من الصفوف ومقارنة التجزئة) + التدقيق. لا triggers (مبدأ VIII). الخطر المتبقي: SQL مباشر؛ يكتشفه `rules:verify` المجدول يومياً.
- **التزامن**: `row_version` على `subject_rules` وعلى إصدار السياسة؛ التحديث `WHERE row_version = ?` وإلا 409 (Edge Case: تعديلان متزامنان).
- **النسخ**: `copyFrom(source_version, target_year)` ينسخ القواعد والسياسة والمقررات (بما فيها المعطّلة مع تنبيه) إلى مسودة؛ نسخ التواريخ خدمة منفصلة (FR-013).

## R6 — حالة العام الموحدة مع بقاء الأعلام القديمة

الواقع: ثلاثة أعلام (`is_current`, `is_locked`, `status`) و25+ ملفاً تقرؤها (`AcademicYear::current()`, `EnsureActiveAcademicYear`, `CheckOperationalWindow`, `AcademicNumberGeneratorService`…).

**القرار**: عمود `lifecycle` (DRAFT|ACTIVE|CLOSED) هو **المصدر**، و`AcademicYearLifecycleService` هو **الكاتب الوحيد** ويكتب المرآة: `ACTIVE ⇒ is_current=1,is_locked=0,status=ACTIVE`، `CLOSED ⇒ is_current=0,is_locked=1,status=LOCKED` (أو `ARCHIVED` إن كان كذلك أصلاً)، `DRAFT ⇒ 0,0,DRAFT`. `SettingsController::createYear/activateYear/lockYear/updateYear` تستدعي الخدمة (تغيير رقيق)، فتصير المعاملة واحدة والتدقيق إجبارياً (تُزال `catch (\Exception $e) {}` الحالية التي تبتلع فشل التدقيق).

**جدول التحويل (للتعبئة الرجعية)**

| الحالة القديمة | lifecycle | ملاحظة |
|---|---|---|
| `is_current=1` و`is_locked=0` | ACTIVE | إن وُجد أكثر من واحد: الأحدث `activated_at` ACTIVE والبقية CLOSED + عنصر مراجعة |
| `is_locked=1` أو `status IN (LOCKED, ARCHIVED)` | CLOSED | `status` الأصلي يُحفظ |
| `status=ACTIVE` و`is_current=0` (مثل 2027-2028 محلياً) | DRAFT | عنصر مراجعة `AMBIGUOUS_YEAR_STATE` (لا يُخمَّن) |
| `status=DRAFT` | DRAFT | |
| عام برمز/اسم غير صالح (`code='27'`، `name='2027-2026'`) | حسب القواعد أعلاه | `label_gregorian=NULL` + عنصر مراجعة `YEAR_LABEL_INVALID`؛ لا يُصحَّح آلياً |

- عام نشط واحد: يُنفَّذ في الخدمة داخل معاملة IMMEDIATE + فحص في `academic:verify-links` (فهرس فريد جزئي غير محمول فلا يُستعمل).
- **التسميات**: `label_gregorian` (فريد عند وجوده، صيغة `YYYY-YYYY` متتالية) و`label_hijri` (`1437-1438`). البذر: ميلادي من 2015-2016 إلى 2027-2028 (إضافة المفقود بما فيه 2018-2019)، هجري مقترح `h = start_year − 578` (2015→1437 … 2026→1448) مع علامة "مقترح" وعنصر مراجعة، لأن جدول المحضر مزاح (C12). `name`/`code` القائمان لا يُعدَّلان للأعوام الموجودة.

## R7 — الفترات العشر فوق `operational_windows`

الواقع: `window_type` نصي، والنماذج تعرّف 6 أنواع بينما صفوف قاعدة التطوير فيها `S1_EXAM`, `S2_FINAL_EXAM`, `APPEALS`, `TRANSFERS` (انجراف تسمية)؛ الحارس `check.window:TYPE` يطابق النوع حرفياً؛ استثناءات الفرع في `operational_window_exceptions` (لها `reason NOT NULL`).

**القرار** (إضافات فقط):
- أعمدة جديدة على `operational_windows`: `period_key` (من 10 مفاتيح قانونية)، `level_scope` (`ALL|L12|L3`)، `sort_order`. فهرس فريد `(academic_year_id, period_key)` (NULL متعددة مسموحة → الصفوف القديمة بلا مفتاح لا تتعارض).
- المفاتيح العشرة: `REGISTRATION`, `S1_COURSEWORK`, `P1_COURSEWORK`, `P2_COURSEWORK`, `S1_EXAM`, `S2_COURSEWORK`, `S2_EXAM`, `DIPLOMA_FINAL`, `SECOND_ROUND`, `SECOND_ROUND_DIPLOMA`.
- **جدول مطابقة المسميات القديمة** (في الكود كثابت تعريفي لا قيمة أكاديمية): `S1_FINAL→S1_EXAM`, `S2_FINAL`/`S2_FINAL_EXAM→S2_EXAM`, `SECOND_ROUND→SECOND_ROUND` (للمستويين 1–2)، وما عداها (`APPEALS`, `TRANSFERS`) يبقى بلا `period_key`. التعبئة تضع `period_key` على الصف القديم عند تطابق وحيد؛ عند التكرار (صفان لنفس المفتاح) يبقى الثاني بلا مفتاح + عنصر مراجعة. لا حذف ولا تعديل لـ `window_type`.
- **الحارس القائم** `CheckOperationalWindow` يُوسَّع بمنطق بحث واحد: يجد النافذة بـ `window_type = X` **أو** `period_key = alias(X)` فيعمل كل ما يستعمل `check.window:S1_FINAL` كما كان (اختبارا `OperationalWindowGovernanceTest` و`TimeWindowEnforcementTest` يمران دون تعديل).
- `PeriodAvailabilityService::isOpen(periodKey, branchId, level, at)` يطبّق: النافذة موجودة ومفعّلة ← ضمن [فتح، إغلاق] أو تمديد فرع ساري ← `level_scope` يشمل المستوى. وهو ما تستهلكه 004 (FR-012).
- **قيد "لا فترة بلا حزمة منشورة"** (US4-5): تفعيل نافذة بمفتاح غير `REGISTRATION` لعام بلا إصدار فعّال يُرفض (التسجيل مستثنى لأنه يسبق القواعد).
- التمديد = صف في `operational_window_exceptions` الموجود (السبب إلزامي أصلاً)؛ يُضاف لنموذجه `BelongsToBranch` (قراءة فرع لا ترى تمديدات غيره).
- نسخ التواريخ من عام سابق بإزاحة سنوات اختيارية (FR-013).

## R8 — كتالوج المقررات والشُّعب

- `subjects`: هوية ثابتة (`id`)، `official_code` فريد (1101..3112) أو NULL للتاريخي، `internal_code` فريد (للتاريخي `LEG-<slug>`)، `study_year_id` (المستوى؛ الرمز الرسمي يُرمّز المستوى)، `department_id` (الشعبة، NULL = كل الشعب)، `kind` (`CURRENT|LEGACY`)، `default_name`، `equivalent_subject_id` (ربط تكافؤ اختياري للإحصاء فقط — Q-007c)، `is_active`.
- `subject_year_names(subject_id, academic_year_id, name)` فريد؛ يُبذر للأعوام 2015–2017 أسماء "القرآن الكريم وأحكامه" و"أصول الفقه وقواعده" وغيرها.
- **قاعدة الهوية** (حسم تعارض US3 مع Q-007c): تُحفظ الهوية الواحدة فقط عند **إعادة تسمية صريحة بنفس المضمون** (القرآن: وأحكامه → وأحكام التجويد، وهو نص US3-1؛ أصول الفقه وقواعده → أصول الفقه). ما عداها (الفقه المقارن، النحو والصرف، الأدب العربي، التاريخ، السيرة النبوية في الثالثة) **مقررات تاريخية مستقلة** `LEG-*` بلا رمز رسمي (FR-019) مع `equivalent_subject_id` فارغ تُعبّئه الإدارة يدوياً إن أرادت (لا تكافؤ آلي: النحو↔الدراسات اللغوية يقرّره المكتب). تُسجَّل هذه القاعدة كعنصر مراجعة `SEED_ASSUMPTION` لتأكيد مدير المكتب.
- **الشعبة**: لا جدول جديد. `departments` هو الشعبة؛ يُضاف `section_code` (tinyint فريد nullable) ويُضبط 1 لصف "الدعوة وأصول الدين" (مطابقة بـ `code='DAWAH_USUL_ALDIN'` فقط، وإلا عنصر مراجعة). إضافة/تعطيل الشعب من الواجهة (FR-020) عبر `departments` القائم (`is_active`).
- **الربط بـ `courses`**: `courses.subject_id` (nullable، فهرس، بلا FK). المطابقة بخريطة بيانات `(بادئة الرمز + مستوى الصف) → subject` (QRN→x101، TAF→x102، AQD→x103، FQH→x104، USL→x105، HAD→x106، DAW→x107 …)، وللتي لا تطابق: مطابقة الاسم الطبيعي (تطبيع الهمزات والتشكيل والـ ـ) داخل المستوى؛ غير المطابق أو المتعدد → `academic_review_items` ولا يُربط. لا يُعدَّل أي حقل آخر في `courses`. المتحكمات التي تنسخ مقررات (`createYear` و`duplicateCourses`) تنسخ `subject_id` أيضاً؛ و`CourseController::store` يحاول الربط التلقائي.
- حذف مقرر/شعبة مرتبطة ممنوع (FR-021): `SubjectCatalogService` يعد استعمالاته في الحزم والقيود والـ courses ويرفض بسبب عربي.

## R9 — سجل القيد السنوي

- **ماذا يخزَّن**: طالب، عام، مستوى (`study_year_id`)، فرع، `enrollment_type` (REGULAR/INTISAB كنص)، شعبة، `seat_number` (مخزّن فقط)، `annual_status` (نص من قائمة قابلة للتوسعة)، `source` (`BACKFILL|PROMOTION|MANUAL|IMPORT`)، `previous_enrollment_id`، `active_slot`.
- **فعّال واحد**: `active_slot` (tinyint، 1 أو NULL) مع فهرس فريد `(student_id, academic_year_id, active_slot)`؛ الإلغاء يضع NULL (يسمح بسجلات ملغاة متعددة دون حذف) — حيلة محمولة بين SQLite وPostgreSQL/MySQL بدل فهرس جزئي.
- **رقم الجلوس**: فريد `(academic_year_id, branch_id, study_year_id, seat_number)` مع NULL (FR-030).
- **ثبات الفرع والصفة (FR-032)**: النموذج يرفض تعديل `branch_id` و`enrollment_type` و`study_year_id` و`academic_year_id` بعد الإنشاء؛ تغيير الصفة/النقل في منتصف العام يخلق سجلاً جديداً عبر مسار 005 (`void` القديم + `previous_enrollment_id`) — خارج 003 وموثق كعقد.
- **سلسلة الحالة**: `enrollment_status_changes` (مضافة فقط): من/إلى/سبب/المستخدم/الوقت + سجل تدقيق.
- **عزل الفروع**: `BelongsToBranch`. ملاحظة: `BranchScope` يفلتر `branch_id` للمستخدم غير المركزي؛ جداول بلا `branch_id` لا تُستعمل مع الـ trait (لذلك `student_grades` الحالي بلا فرع — خارج النطاق).
- **التعبئة الرجعية** (`EnrollmentBackfillService`):
  - من يُعبَّأ: الطلبة بحالة `ENROLLED_ACTIVE` أو `SUSPENDED` ولهم `current_study_year_id` و`branch_id` معروفان. لا تُعبَّأ `NEW_DRAFT/PENDING_HQ/REJECTED_REVISION` (لم يُقيدوا بعد)، ولا `GRADUATED/EXPELLED/TRANSFERRED` (يُذكرون في التقرير؛ سجلاتهم التاريخية تأتي من 007).
  - العام: `students.enrolled_academic_year_id` إن وُجد وصحّ، وإلا العام النشط. (الترحيل الحالي يكتب فوق `enrolled_academic_year_id` فلا يُعرف عام التسجيل الأصلي → لا يُخمَّن؛ يُلتقط من أحداث `PROMOTION` في `student_status_history.meta` إن حملت أعواماً ومستويات، وإلا يُسجَّل في التقرير. هذا تنفيذ لعبارة "إن عُرف" في FR-027.)
  - أمان: `SELECT` للطلبة بدفعات 200 (`chunkById`)، كل دفعة معاملة قصيرة، كل طالب يُفحص وجود سجل فعّال مسبق (idempotent)، لا كتابة في `students`. `--dry-run` يطبع الأعداد فقط. الاستثناءات (بلا فرع/مستوى/عام) تُكتب في `academic_review_items`.
  - التنفيذ: ترحيل `..._backfill_student_enrollments` يستدعي الخدمة نفسها التي يستدعيها الأمر `enrollments:backfill` (لإعادة التشغيل اليدوي).
- **ربط الترحيل الحالي** (`SettingsController::executeStudentProgression`، L1209–1300): داخل المعاملة نفسها وبعد كل `$student->update(...)` يُستدعى `EnrollmentLedger::recordPromotion($student, $fromYear, $toYear, $action, $levelBefore)` الذي: (أ) يضمن وجود سجل المصدر (يُنشأ من الحالة قبل التحديث إن لم يوجد) ويضع `annual_status` النتيجة (PROMOTED/GRADUATED/HELD_BACK/SECOND_ROUND)، (ب) ينشئ سجل الهدف للأفعال التي تُبقي الطالب مقيداً (مستوى جديد أو إعادة). لا يُغيَّر منطق القرار (الأرقام الثابتة max_second_round… تبقى لـ 005). مغلَّف بمفتاح `academic.enrollment_ledger_on_promotion`.
- `StudyYearDeletionService` يُضاف إليه فحص القيود/الحزم/الفترات قبل الحذف حتى لا يظهر خطأ FK خاماً (FR-005).

## R10 — التعايش مع `courses` والمحرك القديم

| العنصر القديم | في 003 | لاحقاً |
|---|---|---|
| `courses` | يبقى بكل أعمدته وشاشاته؛ يُضاف `subject_id` فقط | 004 يبني الرصد على `subjects`+الإصدار؛ `courses` تُقرأ للعرض التاريخي |
| `LibyanOfficialGradingEngine` / `GradeCalculationEngineService` | لا تغيير | يُستبدل في 004/005 بعد اختبار تكافؤ |
| `student_grades`/`grade_batches` | لا تغيير | 004 يقرر الاستخراج/الربط |
| `operational_windows` والحارس | توسعة إضافية + مطابقة أسماء | 004 تستهلك `PeriodAvailabilityService` |
| `duplicateCourses` | ينسخ `subject_id` فقط (حذفه للمقررات من اختصاص 001-FR-010) | |
| `AdmissionRulesService` (قواعد العمر 002) | لا تغيير؛ حدود العمر تُخزَّن في الحزمة | 005/002 تقرأ من الإصدار الفعّال |

## R11 — الأدوار والصلاحيات

- ترحيل واحد `..._add_studies_exams_roles_and_permissions`: `Role` جديدان `hq_studies_exams_office_director` (`GLOBAL_SCOPE`) و`hq_documents_unit_head` (`GLOBAL_SCOPE`) بإدراج إن لم يوجدا (لا تغيير `name` لأي دور)، مع **صفة وظيفية** لكل منهما (`job_positions.code = ROLE_<NAME>`, `role_id`) كما فعل ترحيل 10_17 وإلا تعرض الصفات ناقصة.
- 9 صلاحيات بصيغة `module.action`: `academic_years.manage`, `periods.manage`, `catalog.manage`, `rules.view`, `rules.edit`, `rules.publish`, `rules.impact_preview`, `branch_exam_codes.manage`, `enrollments.view`. تُنشأ بـ `insertOrIgnore`-بالفحص وتُلحق بـ `super_admin` في الترحيل نفسه (المبدأ III)، **وتُضاف أيضاً إلى قوائم `AcademicSystemSeeder`** لأن الاختبارات تشغّل الترحيلات قبل الزرع (دور `super_admin` غير موجود وقت الترحيل في `:memory:`)؛ اختبار يثبت أن `super_admin` يملك كل صلاحيات الجدول.
- الإسناد (المصفوفة في contracts/permissions.md): المكتب = الكل عدا ما ليس له؛ `hq_exams_director` = `rules.view`+`rules.edit`+`enrollments.view` (يحرّر ولا ينشر — فصل الصياغة عن النشر)؛ `branch_exams_officer`/`branch_manager` = `rules.view`+`enrollments.view` فقط؛ `hq_documents_unit_head` = `enrollments.view` + `reports.print_official`.
- ممنوع نمط ترحيل 10_14 (حذف وإعادة إدراج صلاحيات دور) — إدراج فقط.

## R12 — رمز الفرع الامتحاني

- `branches.exam_center_code` smallint unsigned nullable **فريد**، النطاق 201..320 يُتحقق منه في PHP (لا CHECK). لا لمس لـ `branches.code`.
- **البذر** من `database/data/academic/branch_exam_codes.php` (23 صفاً من المحضر: الجفرة 201، سبها 202، 204 أوباري، … 320 عمر المختار). المطابقة: تطبيع عربي (إزالة التشكيل والتطويل، توحيد ألف/همزة/ياء/تاء مربوطة، إزالة بادئة "المعهد التخصصي للدراسات الإسلامية -") ثم مساواة تامة؛ **تُطبَّق فقط عند تطابق 1:1** (صف رسمي واحد ↔ فرع واحد) ولا تكتب فوق قيمة غير فارغة. "بنين/بنات" جزء من الاسم فلا تتطابق "بنغازي" مع "بنغازي بنين" آلياً. كل ما لم يُطابَق (طرابلس/الغرب غير موجودين بالجدول؛ 203 غير مستعمل؛ التجريبية 01..08) → `academic_review_items` من نوع `BRANCH_CODE_UNMATCHED` يظهر في قائمة الفروع كتنبيه "بلا رمز امتحاني".
- متكرر الأمان: إعادة التشغيل لا تغير شيئاً.

## R13 — المعاينة والمقارنة وحالات الاختبار المسماة

- `SimulationService` يبني اللقطة (من إصدار منشور/مجمّد = المخزنة، ومن مسودة = حية)، يمرر المدخلات للمحرك، ويعيد النتيجة والأثر. **لا كتابة** إطلاقاً (اختبار: عدّاد الاستعلامات `INSERT/UPDATE` = 0 خارج سجل التدقيق).
- `rule_simulation_cases` تحفظ حالة مسماة (مستوى، صفة قيد، دور، درجات، أعلام، نتيجة متوقعة اختيارية) تُعاد على أي إصدار؛ تُبذر حالة "كشف 2023-2024 المرجعي" (FR-067).
- `RuleSetComparer` مقارنة قيمةً بقيمة للقطتين (مفاتيح مسطّحة `levels.3.subjects.3105.regular.max_mark`) مع نوع الفرق (مضاف/محذوف/متغير).
- `RuleImpactPreviewService` (Q-003b): واجهة `MarkSetProvider` (تنفذها 005) تُرجع مجموعات الدرجات المخزنة لعام؛ الخدمة تشغّل المحرك بإصدارين وتُخرج المتأثرين (تغيّر حكم مقرر أو نتيجة عامة) — بلا كتابة ولا إعادة حساب فعلية؛ في 003 تُختبر بمزوّد وهمي من الـ fixtures.

## R14 — الواجهة

شاشات Blade جديدة كأقسام مستقلة + مكوّن Alpine مستقل في `academic_scripts.blade.php` (لا تضخيم `scripts.blade.php` ذي 9.7k سطر؛ خطأ JS واحد هناك يكسر اللوحة). مجموعة شريط جانبي خاصة تُظهرها `hasPermission()`. تُحدَّث اختبارات العقد (`AlpineStateContractTest`, `FrontendApiContractTest`, `ApiRoutesSmokeTest`). محرر القواعد: شبكة (مقرر × حقل) لكل مستوى وصفة قيد، تحقق فوري بالعربية بتحديد الخانة (FR-054)، وعرض شامل قابل للطباعة (FR-048) يعتمد `window.print` كالعرف الحالي.

## ثغرات/افتراضات مفتوحة (لا تمنع التنفيذ — تُسجَّل كعناصر مراجعة)

1. توزيع أعمال الصف الثالث بين الفترتين (غير معروف): تُبذر `terms` بلا سقف فردي للفترتين (السقف على مستوى المقرر 32).
2. قيمة حد الغياب لصفة الانتساب، وحد المواد الراسبة المؤهِّل للدور الثاني، وحدود الإعادة: تُبذر `null` (غير محدد) ببند تحذير في التحقق لا يمنع النشر، ما عدا حد الغياب للنظامي (4 من المحضر).
3. معاملة الغائب بعذر (C5): الافتراضي المبذور `SECOND_ROUND` (PDF الموقّع أعلى مرجعية D1) ويراجعه المكتب.
4. محسوم (C-12): نطاق "الرفع" المبذور `SUBJECT_TOTAL_AND_EXAM_MIN` بمقدار 1 (يشمل مجموع المقرر وشرط حد الامتحان 40%)، ويسري في الدورين ما لم يضبط إعداد العام غير ذلك (`raise_in_second_round` مبذور true) — مسودة قابلة للتعديل.
5. 19 للانتساب: يبدأ من 2026-2027 افتراضاً (Q-005b)، يؤكده المكتب.
