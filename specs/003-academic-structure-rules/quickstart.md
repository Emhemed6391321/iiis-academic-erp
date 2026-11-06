> **Aligned with INTEGRATION.md** (2026-11-06) - migrations `2026_11_20_*`, version 2.8.0. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Quickstart: التطوير والتحقق والبروفة (003)

> للمنفِّذ بعد `/speckit-tasks`. لا تُشغَّل هذه الأوامر أثناء التخطيط.

## 1. التشغيل المحلي
```powershell
php artisan migrate                 # 13 ترحيلاً إضافياً (2026_11_20_*) — محروسة ومتكررة الأمان
php artisan academic:verify-links   # courses.subject_id يتيمة=0، المرآة، عام نشط واحد، لقطات الإصدارات
php artisan academic:review-report  # عناصر المراجعة المفتوحة مجمّعة بالنوع
php artisan rules:verify            # إعادة بناء اللقطات ومقارنة التجزئة
php artisan enrollments:backfill --dry-run   # ثم بدونها؛ التكرار لا ينشئ شيئاً
php artisan test --filter=Rules        # Unit للمحرك (بلا DB)
php artisan test --filter=Academic     # Feature
php artisan test                       # الحزمة الكاملة (RolePermissionMatrix, ReleaseVersionAndSop, Alpine/Frontend contracts…)
```
قاعدة التطوير المحلية فيها 6 ترحيلات معلقة (10_22…11_05): شغّل `php artisan migrate` كاملاً أولاً ولا تفترض مخطط الإنتاج.

## 2. حزمة الاختبارات الذهبية (Golden) — `tests/Fixtures/academic/`

الهدف: إثبات SC-001 — قواعد الإكسل الثلاث + الكشف المرجعي كاملة **كبيانات** دون تعديل برمجي.

```
rulesets/y2015_16.json      # 13 مقرراً، مستوى ثالث، SINGLE، أصول الفقه 160/80، لا حد امتحان، إجمالي 1120
rulesets/y2017_18.json      # 11 مقرراً، إجمالي 960
rulesets/y2018_plus.json    # 3 مستويات × 12، SEMESTRAL (1،2) و PERIODS (3)، حد امتحان 40% NEAREST، إجمالي 880
                            #   متغيرات: ..._computer40.json (الحاسوب/الإنجليزي 40 كما في الإكسل)
marks/transcript_2023_24_round2.json   # الكشف المرجعي: 48,48,50,48,40,23,29,42,41,43,49,56 (total_only)
marks/transcript_2023_24_split.json    # نفس المجاميع بتوزيع أعمال/امتحان اصطناعي مستوفٍ للحدود
expected/*.json              # النتائج المتوقعة (رموز الأسباب لا النصوص)
```

| # | الحالة | التوقع |
|---|---|---|
| G1 | 2018+ مستوى 3، الكشف المرجعي total_only | `total_mark=51700`, `total_max=88000`, `percent_bp=5875` (`"58.75"`), band=`ACCEPTABLE` «مقبول»، كل المقررات PASS، `EXAM_SPLIT_UNKNOWN` في الأثر، outcome=`PASSED` |
| G2 | G1 بتوزيع اصطناعي | نفس الإجمالي ونفس الحكم + حد الامتحان الفعّال 19 (و10 لعلوم الحديث/الدعوة) |
| G3 | الحاسوب 49 من 80 | نجاح بصغرى 32؛ وبصغرى 40 (المتغير) نجاح أيضاً؛ وعند 35: نجاح بـ32 وفشل بـ40 (إثبات أن القيمة بيانات) |
| G4 | 2015-16: أصول الفقه 79/160 | فشل (`TOTAL_MIN_NOT_MET`، الصغرى 80)؛ 80 ⇒ نجاح؛ لا حد امتحان؛ `total_max=1120` |
| G5 | 2017-18 | 11 مقرراً، `total_max=960`، غياب السيرة والفقه المقارن |
| G6 | 2018+ مستوى 1: S1 (12/28) + S2 (12/28) | مجموع السنة 24/56=80؛ حد الامتحان 22 على مجموع الامتحانين (56)؛ 21 ⇒ فشل `EXAM_MIN_NOT_MET` رغم مجموع≥40 |
| G7 | رفع: مجموع 39 من حد 40 | ينجح ويُعلَّم `RAISED_SUBJECT_TOTAL`؛ عند 38 لا رفع (`RAISE_DEFICIT_TOO_LARGE`)؛ في الدور الثاني بلا `raise_in_second_round` ⇒ `RAISE_NOT_APPLICABLE_ROUND` |
| G8 | رفع على حد الامتحان | امتحان 18 من حد 19 يُرفع ويُعلَّم؛ 17 لا |
| G8b | رفع بنطاق `SUBJECT_TOTAL_AND_EXAM_MIN` (C-12) | امتحان أقل بدرجة واحدة من حد الامتحان 40% مع نقص المجموع ≤ N ⇒ يُرفعان معاً وينجح (`RAISED_SUBJECT_TOTAL` + `RAISED_EXAM_MIN`)؛ أقل بدرجتين ⇒ `RAISE_DEFICIT_TOO_LARGE` |
| G9 | تقريب | 39.5 ⇒ 40 (نصف لأعلى) ⇒ نجاح `ROUNDED_HALF_UP`؛ `total_rounding=NONE` ⇒ فشل |
| G10 | كفيف: إعفاء الحاسوب مع تقرير | `total_max=80000` (أي 800.00 = 880−80)، النسبة على 800؛ بلا تقرير ⇒ `EXEMPT_REJECTED_NO_REPORT` ولا إعفاء |
| G11 | غياب بعدد مواد = الحد (4 ثم 3) | `blocks_second_round` حسب الإعداد؛ تغيير الحد في اللقطة يغيّر النتيجة بلا تعديل كود |
| G12 | غائب بعذر | `SECOND_ROUND` ⇒ outcome=`SECOND_ROUND_ELIGIBLE`؛ `SPECIAL_EXAM` ⇒ `SPECIAL_EXAM_ELIGIBLE` |
| G13 | رسوب الدور الثاني | `REPEAT_YEAR_ANY_FAIL` ⇒ `REPEAT_YEAR` لأي رسوب؛ `..._IF_UNEXCUSED_ABSENT_AND_FAIL` ⇒ فقط مع غياب بلا عذر |
| G14 | الانتساب | أعمال=0، امتحان=الكبرى، لا أعمال سنة؛ قاعدة مستقلة عن النظامي |
| G15 | تقدير: حدود 49.99/50/64.99/65/74.99/75/84.99/85/100 | راسب/مقبول/مقبول/جيد/جيد/جيد جداً/جيد جداً/ممتاز/ممتاز بالضرب التبادلي |
| G16 | سلم بفجوة/أول حد≠0 | المدقق `BANDS_NOT_COVERING` |
| G17 | **تطابق البذر**: لقطة الحزمة المبذورة من `database/data/academic/rulepack_*` تساوي (تجزئة) الـ fixtures | يمنع انحراف البذر عن الإكسل |
| G18 | **ثبات**: تشغيل المحرك مرتين / بترتيب مدخلات مختلف ⇒ نفس JSON حرفياً | نقاء المحرك |
| G19 | **تكافؤ مع القديم** (معلومات): حيث تتطابق القواعد (L1/2 بحدود 22.4 دون تقريب) يُوثَّق الفرق المقصود بالتقريب | اختبار توثيقي |
| G20 | بنيوي: لا `Illuminate\`/`App\Models` في `app/Domain/Rules`؛ لا أرقام أكاديمية حرفية | SC-002 |

الكشف المرجعي يُبذر أيضاً كـ `rule_simulation_cases` باسم «كشف 2023-2024 المرجعي» ويُشغَّل من الواجهة (FR-067).

## 3. اختبارات Feature الأساسية
- **الأعوام**: تحويل الحالات (جدول research §R6) بما فيه الحالات الشاذة؛ عام نشط واحد دائماً؛ تفعيل في معاملة واحدة؛ المرآة تتطابق؛ `createYear/activateYear/lockYear` القديمة تعمل وتمر بالخدمة؛ فشل التدقيق يتراجع؛ منع حذف عام له مراجع؛ تعديل التسمية بسبب.
- **الفترات**: عشر فترات؛ رفض إغلاق<فتح؛ تمديد فرع يفتح لذلك الفرع وحده؛ مستخدم فرع آخر لا يرى التمديد؛ `S1_FINAL` القديمة تُحل إلى `S1_EXAM`؛ `OperationalWindowGovernanceTest` و`TimeWindowEnforcementTest` يمران دون تعديل؛ لا تفعيل بلا إصدار فعّال.
- **الكتالوج**: بذر 36؛ إعادة تسمية تحافظ على الهوية؛ تاريخي بلا رمز؛ ربط `courses` بلا تغيير أي صف/درجة؛ حذف مرتبط ممنوع؛ شعبة جديدة بلا كود.
- **الحزم**: نسخ من عام سابق لا يمس المصدر؛ تعديل مسودة مدقَّق؛ نشر يفشل بمخالفة (SC-010)؛ تعديل منشورة مباشرة مرفوض؛ إصدار جديد بسبب؛ الحدث `CentralResultsApproved` يجمّد؛ تعديل المجمّد مرفوض (SC-005)؛ تعديلان متزامنان ⇒ 409؛ `rules:verify` يكشف تلاعب SQL مباشر.
- **المحاكاة**: لا كتابة (عدّاد استعلامات)؛ مقارنة حزمتين؛ حالة مسماة.
- **القيود**: التعبئة (SC-006) وعدم تغيير `students`؛ تكرارها 0؛ الاستثناءات في المراجعة؛ ترحيل بالخدمة القديمة يترك سجلين (SC-007)؛ فريد (طالب،عام)؛ رقم جلوس فريد؛ عزل الفروع؛ لا حذف.
- **رموز الفروع**: النطاق، الفريد، عدم لمس `code`، المطابقة 1:1 فقط، التكرار 0.
- **الأدوار**: انظر contracts/permissions.md.
- **التعايش**: `/academic/*` يعمل و`/grades/sheet` ما زال 423؛ `CLOSED_MODULES` ثابت.

## 4. سيناريو يدوي (مدير عام + مدير فرع)
1. المدير العام: الأعوام ← تصحيح هجري 2018-2019 بسبب ← يظهر في التدقيق.
2. الحزم ← عام 2026-2027 ← نسخ من 2025-2026 (مسودة) ← تعديل 5 قيم ← تحقق (خطأ مقصود: صغرى>كبرى) ← تصحيح ← نشر (قياس زمن SC-003 < 10 دقائق).
3. المعاينة: ألصق درجات الكشف المرجعي ⇒ 517/880 = 58.75% مقبول؛ قارنها مع 2015-16.
4. الفترات: ضبط S1_COURSEWORK ثم تمديد لفرع واحد؛ سجّل الدخول كمدير ذلك الفرع (مفتوحة) ثم فرع آخر (مغلقة).
5. مدير فرع: يرى الحزم قراءة فقط، لا زر تحرير/نشر؛ يرى قيود فرعه فقط.
6. قوائم الفروع: تنبيه «بلا رمز امتحاني» لطرابلس/الغرب؛ إدخال 205 ثم تكراره لفرع آخر يُرفض.

## 5. بروفة الترحيل على نسخة الإنتاج (إلزامية قبل النشر)
تفصيلها في `plan.md` §Migration rehearsal. ملخص التنفيذ:
```powershell
# يعتمد أمر 001 لاستعادة آخر نسخة في موقع معزول
php artisan backup:restore-rehearsal --latest --db=storage/rehearsal/prod.sqlite   # (اسم الأمر النهائي من 001)
$env:DB_DATABASE="storage/rehearsal/prod.sqlite"
php artisan academic:snapshot-counts --out=before.json    # صفوف + sha256 للجداول المحمية
php artisan migrate --force                                # قياس زمن كل ترحيل
php artisan academic:snapshot-counts --out=after.json
php artisan academic:diff-counts before.json after.json    # المسموح فقط: academic_years/roles/permissions/role_permissions/job_positions/جداول جديدة
php artisan migrate --force; php artisan enrollments:backfill   # يجب 0 تغيير
php artisan academic:verify-links; php artisan rules:verify; php artisan academic:review-report
```
معيار القبول: SC-008 (لا فرق في `students/student_grades/grade_batches/grade_logs/courses` عدداً ومحتوى)، كل ترحيل < 30 ث، التعبئة < 60 ث، وتقرير المراجعة مفحوص يدوياً قبل النشر الفعلي.

## 6. التسليم
- `SystemChangelogSeeder`: إصدار جديد (مقترح v2.8.0) يصف الهيكل الأكاديمي والقواعد.
- `procedures.blade.php`: إدخالات SOP — إدارة الأعوام والتسميات، ضبط الفترات والتمديد، إدارة الكتالوج، إنشاء/نسخ/نشر حزمة القواعد، المعاينة، مراجعة عناصر المراجعة، رموز الفروع. `ReleaseVersionAndSopTest` يجب أن ينجح.
- لا نشر إنتاجي قبل: 001 (النسخة قبل `migrate` + خدمة التدقيق) وبروفة ناجحة.
