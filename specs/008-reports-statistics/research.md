> **Aligned with INTEGRATION.md** (2026-11-06) - see plan note: `ResultsReadModel`, `CentralResultsApproved`, `policy.reports.top_students_count`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Research — 008 Reports & Statistics

## R1. استراتيجية التجميع على SQLite
**القرار**: هجين.
| الفئة | الآلية | السبب |
|---|---|---|
| مقارنة فروع/سنوات، جنس، توزيع التقديرات، نجاح المقررات | جداول مجاميع مُعادة البناء لكل شريحة عند الاعتماد | مجموع ضخم متكرر؛ الأرقام تتغير فقط عند الاعتماد؛ زمن ثابت ≈ آلاف صفوف |
| قوائم ناجحين/راسبين/أوائل، غياب، أصفار، إكمال، شاذ، أعداد، دوري | استعلامات حية بفهارس مركبة وترقيم صفحات (فرع/عام/مستوى مطلوب في الغالب) | نطاقها ضيق؛ تحتاج صفوفاً اسمية لا مجاميع |
| أي نتيجة مجمّعة ثقيلة | `Cache` بمفتاح يتضمن `slice generation` | يبطل تلقائياً عند إعادة البناء |
**لماذا ليس حياً فقط**: ≈1.2M سطر مقرر؛ `GROUP BY` على فهرس تغطية في SQLite ≈ 0.5–3 ث، ويزداد كل عام ويتنافس مع كاتب واحد وقت الامتحانات. **لماذا ليس مجاميع فقط**: القوائم الاسمية والشذوذ تحتاج الصفوف.
**التحديث**: حدث `BranchResultsFinalized` ⇒ شريحة (year,branch,level,round) بحالة `PRELIMINARY`؛ `CentralResultsApproved` ⇒ `APPROVED`؛ `ResultsChanged` (فك اعتماد/طعن/إعادة حساب) ⇒ إعادة بناء. كلها عبر `RebuildAggregateSliceJob` (Queue، عامل واحد، معاملة قصيرة، idempotent). بناء الشريحة = استعلام تجميع واحد من المصدر ثم upsert دفعات 500 + تصفير المفاتيح غير الموجودة (لا DELETE).
**التحقق**: `reports:verify-aggregates` يقارن مجاميع حية ومخزنة لعينة/كل الشرائح؛ أي فرق ⇒ تنبيه وإعادة بناء.
**الحدود**: ليس قاعدة بيانات تحليلية؛ إن ثبت ضعف الأداء بعد الحمل يُنقل لـ PostgreSQL (D14) — الكود قياسي فيسهل ذلك.

## R2. «معتمد» مقابل «أولي» (Q-008a)
- الشريحة تحمل `approval_state` ∈ {`APPROVED`,`PRELIMINARY`}. التقارير الرسمية تستعلم `APPROVED` فقط.
- كل تقرير مقارنة يرجع `meta.unapproved_branches` (عدد وأسماء الفروع التي لا تملك شريحة معتمدة للمرشح) لعرض التنبيه (US1-4).
- مستخدم مركزي يملك `reports.view_preliminary` يستطيع تفعيل «إظهار الأولي»: تُعرض الأرقام الأولية في أعمدة/صفوف موسومة «أولي» **ولا تدخل** في المجاميع الرسمية ولا النسب المرجعية (حقل `include_preliminary` يُرسل وتُعاد القيمتان منفصلتين).
- فرع لا يرى إلا بياناته؛ ولا يرى قوائم ناجحين/راسبين/أوائل إلا بعد الاعتماد المركزي (FR-008): الحاجز في `ReportRegistry` على مستوى التعريف (`requires_central_approval=true`)، والكشف العام للنتيجة بعد الاعتماد النهائي للفرع يُمنح كتقرير مستقل.

## R3. الأوائل (Q-008b)
- المرشحون: ناجحون في الدور الأول فقط (`round=FIRST` ونتيجة نجاح) في شريحة معتمدة.
- الترتيب: `percentage DESC` ثم `exam_total DESC`؛ التعادل (نسبة ومجموع امتحانات متساويان) ⇒ الترتيب نفسه. ترتيب كثيف DENSE (1،2،2،3 — قرار العميل C-2؛ ليس التنافسي 1،2،2،4) يحسبه `TopStudentsRanker` في PHP (قابل للنقل بين قواعد البيانات).
- الحد: يُدرج كل من ترتيبه ≤ `N` (فقد يتجاوز العدد N عند التعادل في الحد)، ويُعلن ذلك في تذييل التقرير.
- `N` من حزمة قواعد العام `policy.reports.top_students_count` (افتراضي 10)؛ لكل **صف** (مستوى) داخل **كل معهد**.
- النسبة تُقارن بالقيمة المخزّنة من محرك النتائج (لا إعادة تقريب هنا).
- فهرس مصدر: `(academic_year_id, branch_id, study_level_id, round, outcome, percentage desc, exam_total desc)`.

## R4. العزل والصلاحيات
- صلاحية لكل تقرير: `reports.stats.comparison`, `.gender`, `.subjects`, `.grades`, `.top_students`, `.lists`, `.admin` (غياب/أصفار/إكمال/شاذ)، `.periodic`, `.export`, `reports.settings.manage`, `reports.view_preliminary`. تُنشأ في migration وتُربط بـ super_admin (III). الربط الافتراضي بالأدوار حسب D6 (مدير المكتب/رئيس الوحدة مركزياً؛ مدير المعهد/رئيس القسم فرعياً) وتُعدَّل من المصفوفة.
- جداول المجاميع تستعمل `BelongsToBranch`؛ الوظائف في الخلفية (بلا Auth) تستعمل `withoutGlobalScopes()` صراحة.
- مستخدم الفرع: أي مرشح `branch_id` آخر يُتجاهل/يُرفض 403؛ الفروع المتعددة (المركزي) مسموحة.
- لا PII في المجاميع. القوائم الاسمية تعرض الاسم + رقم الجلوس/الأكاديمي فقط (بلا رقم وطني/عنوان — FR-023).

## R5. التصدير
- **Excel**: `Shuchkin\SimpleXLSXGen::fromArray($rows)->setRightToLeft(true)`؛ نسخة التحميل الاحتياطية في `AppServiceProvider` موجودة. أول صفوف: عنوان التقرير، المرشحات، تاريخ التوليد، المنفِّذ، «آخر تحديث»، ثم الجدول. أرقام كأعداد لا نصوص. اسم الملف بالعربية آمن (`streamDownload`).
- **PDF**: `PdfRenderer` المشترك من 006 (mPDF, Cairo, RTL) بقالب Blade لكل تقرير، A4 (عمودي، وأفقي للجداول العريضة).
- **مصدر واحد**: `ReportQuery::run($filters)` ⇒ مصفوفة موحّدة تُغذّي الشاشة/Excel/PDF (يضمن تطابق الأرقام، SC-005).
- **السقف**: ≤ 20,000 صف متزامن؛ فوقه رسالة تضييق/تقسيم أوراق (حد 1M صف لورقة xlsx لا يُلامس). مستقبلاً Queue + ملف على قرص خاص برابط موقّع.
- **التدقيق**: تصدير/طباعة أي قائمة اسمية (ناجحون، راسبون، أوائل، أصفار، غياب باسم) ⇒ إدخال تدقيق محمي (من، متى، المرشحات، عدد الصفوف، الصيغة) — داخل نفس الطلب وفشله يمنع التصدير.
- **بديل مرفوض**: CSV فقط — لا يدعم RTL/تنسيق ولا يلبي FR-018.

## R6. الذاكرة المؤقتة
مفتاح: `rep:{report}:{hash(filters, user_scope)}:{slice_generation_max}`؛ TTL 10 دقائق. `slice_generation` عدّاد في `aggregate_slices` يزيد عند كل إعادة بناء، فيبطل الكاش دون حذف يدوي. لا كاش للقوائم الاسمية (أمان/حداثة). النطاق يدخل في المفتاح لمنع تسرب بين فروع.

## R7. التقارير الإدارية
- **غياب/أصفار**: من درجات 004 (قيمة الغياب علامة منفصلة عن الصفر؛ الصفر بسبب غياب يُميَّز).
- **إكمال الرصد**: `mark_sheets` المتوقعة (فرع×مستوى×مقرر×فترة×دور) مقابل المعتمدة/المرصودة؛ الفترات من `assessment_periods` (003).
- **الشاذ**: لكل طالب/عام: متوسط بقية مقرراته؛ يُعلَّم المقرر إن `|mark% − avg_other%| > threshold` (الافتراضي 30 نقطة مئوية، `report_settings.outlier_threshold` قابل للتعديل). يُحسب في PHP بالدفعات (chunk) لفرع+عام (مطلوبان) ولا يُحسب على مستوى المركز كله دفعة واحدة.
- **أعداد الطلبة/المتعثرون/كشف الدرجات**: استعلامات على `student_enrollments`/`results`.
- **دوري**: جدول `periodic_branch_reports` يملؤه الفرع (تاريخ بدء فعلي، امتحانات جزئية/فصلية، عدد الداخلين، عدد الفصول لكل مرحلة)، والمركز يقرأ؛ غير المسجل = «غير مسجل»؛ تأخر = لا سجل بعد موعد مضبوط.
- **مطابقة ما بعد الترحيل (FR-009)**: مقارنة أعداد الناجحين/الراسبين في عام N مع الأعداد المرحّلة إلى عام N+1 (قيود جديدة) مع قائمة الفروق.
- لا إنذار مبكر (FR-016).

## R8. أداء وبيانات الاختبار
- `ReportsLoadSeeder` (dev/test فقط، لا يُنشر ولا يُدرج في قائمة بذور النشر): 23 فرعاً × 10 أعوام × 3 مستويات × ~150 طالباً × 12 مقرراً، توزيع واقعي (نجاح ~75%، غياب 3%، نسب موزعة)، إدراج دفعي عبر `DB::table()->insert` chunks 1000 داخل معاملات؛ SQLite ملف WAL منفصل (`database/perf.sqlite`) لا يمس قاعدة التطوير.
- مقاييس مطلوبة: زمن إعادة بناء شريحة، تقرير المقارنة الأثقل (10×23)، تقرير فرع، قائمة ناجحين (500 صف)، تصدير xlsx/pdf، ذاكرة الذروة. تُسجَّل في `quickstart.md` كقيم مرجعية بعد أول تشغيل.
- الفهارس المصدرية المقترحة (تضاف لجداول 005 بـ migration إضافي): `results(academic_year_id, branch_id, study_level_id, round, approval_state)`، `result_lines(result_id, subject_id)`، `(subject_id, academic_year_id)`.
- استعلامات `EXPLAIN QUERY PLAN` ضمن اختبار يتأكد من استعمال الفهرس (يتجنب Full Scan).

## R9. التسعير على الحالات الحدية
- مقرر بلا داخلين: `null` ⇒ «لا ينطبق». قسمة النسبة تحميها `NULLIF`‑مكافئ في PHP لا في SQL.
- كفيف (11 مادة) ومنتسب: النسب على المقررات الفعلية فقط (الصف في `result_lines` غير موجود لا يعدّ غياباً).
- الغائب بعذر: عمود `absent_excused` منفصل يُصنَّف حسب إعداد العام (D12) ولا يُحسب راسباً.
- بيانات تاريخية جزئية (007): `AggregateSlice.is_partial=true` ⇒ شارة «بيانات جزئية».

## R11. Source mapping (confirmed against the shipped 005 code, T003/T011)
- 003 `YearPolicy` already carries `reports.top_students_count` and `reports.tie_mode` (`app/Domain/Rules/Snapshot/YearPolicy.php`, `PolicyShapeValidator`): no blocker; 008 adds nothing to the policy.
- `ResultRow` (via `ResultsReadModel::slice`): `approval_state` = `PRELIMINARY` (release BRANCH_READY) or `APPROVED` (CENTRAL_APPROVED, ANNOUNCED); a branch/round with no release yields NO rows. `stat_outcome` = `PASSED|FAILED|ABSENT|ABSENT_EXCUSED|TRANSFERRED|PENDING`; `band_code` = `enrollment_results.grade_band`; `source` = `COMPUTED|IMPORTED_OFFICIAL`; `study_level_id` = `student_enrollments.study_year_id`.
- `subjectRows(enrollmentId, round)` lines: `outcome` = `PASS|FAIL|ABSENT|EXEMPT|PENDING_ROUND`; an excused absence is `ABSENT` with `detail.reason_codes` containing `ABSENT_EXCUSED`; `detail.percentage` is the subject mark %.
- Indexes added by migration 000003: `enrollment_results (academic_year_id, branch_id, round, outcome, percentage)` and `(academic_year_id, round, source)`; `subject_results (subject_id, round, outcome)` (`subject_results` has no `academic_year_id`).
- Vocabulary decisions: `pass_pct = passed / (passed + failed)` (client decision K-2, INTEGRATION 17: absentees, excused or not, transferred and undecided results count as students but stay out of the denominator); subject rate uses the same formula.

## R10. لماذا ليس لوحة BI خارجية/عرض مادي
ممنوع إرسال بيانات لخدمات خارجية، وSQLite بلا Materialized Views؛ الجداول المُعاد بناؤها تؤدي الدور نفسه بقيود الدستور (VIII).
