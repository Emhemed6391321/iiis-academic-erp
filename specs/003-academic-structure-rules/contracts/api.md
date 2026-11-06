> **Aligned with INTEGRATION.md** (2026-11-06) - response envelope + `YearCloseGuard` + no `AssessmentPeriod` class. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: HTTP API (`/api/v1/academic/*`)

كل المسارات: جلسة المستخدم المعتادة، `permission:` محدد، **بلا** `module.closed:*` ولا داخل مجموعة `ShieldedFeatureMiddleware` (FR-074). الاستجابات JSON بنمط الشيفرة القائمة: `{status:"success"|"error", message, ...}` برسائل عربية؛ أخطاء التحقق `422` بصيغة `{status:"error", message, errors:[{path, code, message}]}` حيث `path` يحدد الخانة (مثل `levels.3.subjects.3105.REGULAR.min_mark`) لتلوينها في الواجهة (FR-054). تعارض التزامن `409 {code:"STALE_ROW_VERSION"}`. كل كتابة تمرّ بمعاملة تتضمن التدقيق؛ فشل التدقيق ⇒ `500 {code:"AUDIT_FAILED"}` وتراجع.

## الأعوام الدراسية (`academic_years.manage` للكتابة؛ `windows.view|academic_years.manage` للقراءة)
| الطريقة والمسار | الوصف | ملاحظات |
|---|---|---|
| `GET /academic/years` | قائمة الأعوام + lifecycle + التسميتان + إحصاء (إصدار فعّال؟ قيود؟) | `?include_historical=1` |
| `POST /academic/years` | إنشاء عام (DRAFT) | `label_gregorian` فريد |
| `PATCH /academic/years/{id}/labels` | تعديل الميلادي/الهجري | `reason` إلزامي؛ يدوّن القيمتين |
| `POST /academic/years/{id}/activate` | DRAFT→ACTIVE ويغلق الحالي | `confirm=true`؛ معاملة واحدة |
| `POST /academic/years/{id}/close` | ACTIVE/DRAFT→CLOSED | `reason` |
| `DELETE /academic/years/{id}` | **يرفض دائماً إن وُجدت مراجع** (يتفوق عليه `StudyYearDeletionService`) | 409 مع الأعداد |
المسارات القديمة `/settings/activate-year|lock-year|create-year|years/{id}` تبقى وتستدعي الخدمة نفسها (توافق الواجهة القائمة).

## الفترات العشر (`periods.manage`؛ القراءة `windows.view|periods.manage`)
| `GET /academic/years/{id}/periods` | الفترات العشر + حالة كل فرع (اختياري `?branch_id=`) | |
| `PUT /academic/years/{id}/periods/{period_key}` | فتح/إغلاق/تفعيل | يرفض إغلاق<فتح؛ يرفض التفعيل لغير REGISTRATION بلا إصدار فعّال |
| `POST /academic/years/{id}/periods/copy` | نسخ تواريخ من عام آخر `{source_year_id, shift_years}` | |
| `POST /academic/periods/{window_id}/extensions` | تمديد لفرع `{branch_id, extended_until, reason}` | `windows.grant_exception|periods.manage`؛ يدوّن |
| `DELETE /academic/periods/extensions/{id}` | سحب تمديد (يُسجَّل كسحب، ويُحفظ الصف بتدقيقه) | |
| `GET /academic/periods/availability` | `?period_key&branch_id&level&at` ⇒ `{open:bool, reason_code, until}` | الاستعلام الموحد FR-012 |
مستخدم الفرع يرى فترات عامة وتمديدات فرعه فقط (BranchScope على الاستثناءات).

## الكتالوج والشُّعب (`catalog.manage`؛ القراءة `rules.view|catalog.manage`)
| `GET /academic/subjects?year_id=&level=&kind=` | الكتالوج؛ مع `year_id` يعرض الاسم التاريخي | |
| `POST /academic/subjects` / `PATCH /academic/subjects/{id}` | إضافة/تعديل/تعطيل (`is_active`) / رمز | تدقيق؛ لا حذف |
| `PUT /academic/subjects/{id}/names/{year_id}` | اسم المقرر في عام | |
| `PUT /academic/subjects/{id}/equivalent` | ربط تكافؤ يدوي لتاريخي | |
| `GET/POST/PATCH /academic/sections` | الشعب (على `departments`) + `section_code` + تعطيل | |
| `GET /academic/review-items?kind=&resolved=` | عناصر المراجعة | `catalog.manage|academic_years.manage|branch_exam_codes.manage` حسب النوع |
| `POST /academic/review-items/{id}/resolve` | إغلاق عنصر بملاحظة | |
| `POST /academic/courses/{id}/link-subject` | ربط يدوي لمقرر قديم | يدوّن |

## رموز الفروع (`branch_exam_codes.manage`؛ القراءة `branches.view`)
| `GET /academic/branch-exam-codes` | الفروع + الرمز + اقتراحات المطابقة الرسمية (23) | |
| `PUT /academic/branch-exam-codes/{branch_id}` | `{exam_center_code|null}` | 201..320 فريد؛ لا يمس `branches.code`؛ تدقيق |

## حزم القواعد (`rules.*`)
| `GET /academic/rule-sets?year_id=` | الحزمة وإصداراتها وحالاتها | `rules.view` |
| `POST /academic/rule-sets/{year_id}/versions` | إنشاء: `{mode:"blank"|"copy", source_version_id?, reason?}` | `rules.edit`؛ السبب إلزامي إن `version_no>1` |
| `GET /academic/rule-versions/{id}` | الإصدار كاملاً (policy + قواعد مجمّعة بالمستوى) + نتيجة التحقق الحية | `rules.view` |
| `PUT /academic/rule-versions/{id}/policy` | تعديل السياسة (مسودة فقط) `{policy, row_version}` | `rules.edit` |
| `PUT /academic/rule-versions/{id}/rules` | حفظ دفعة قواعد `{rules:[{level, subject_id, enrollment_type, ...fields, row_version?}]}` | `rules.edit`؛ دفعات ≤ 100؛ جزئي مرفوض كله |
| `DELETE /academic/rule-versions/{id}/rules/{rule_id}` | حذف قاعدة من **مسودة** (الصف ليس سجلاً أكاديمياً) | يُدوَّن؛ مسموح في DRAFT فقط |
| `POST /academic/rule-versions/{id}/validate` | تشغيل المدقق ⇒ `{errors:[…], warnings:[…]}` | `rules.view` |
| `POST /academic/rule-versions/{id}/publish` | نشر | `rules.publish`؛ يمنع عند أي خطأ |
| `POST /academic/rule-versions/{id}/withdraw` | سحب إلى مسودة | `rules.publish`؛ `reason`؛ يرفض المجمّد/المستعمل |
| `GET /academic/rule-versions/{id}/print` | عرض شامل للمستوى قابل للطباعة (FR-048) | `rules.view` |
| `GET /academic/rule-versions/compare?a=&b=` | فروقات قيمةً بقيمة | `rules.view` |
| `POST /academic/rule-versions/{id}/impact-preview` | Q-003b: `{against_version_id}` ⇒ المتأثرون | `rules.impact_preview`؛ يتطلب مزود درجات (005)، في 003 يرجع `501 NOT_AVAILABLE_YET` عند غياب المزود |
لا يوجد نقطة "تجميد" عامة: التجميد حدث داخلي فقط.

## المعاينة والمحاكاة (`rules.view`)
| `POST /academic/rule-versions/{id}/simulate` | `{level, enrollment_type, round, marks, flags}` ⇒ ناتج المحرك + trace | لا كتابة؛ `?compare_with={id}` يعيد النتيجتين جنباً إلى جنب |
| `GET/POST/DELETE /academic/simulation-cases` | حالات مسماة | `rules.edit` للكتابة؛ يُمنع حذف `is_golden` |
| `POST /academic/simulation-cases/{id}/run` | `{version_id}` | |

## سجل القيد (`enrollments.view` للقراءة؛ BranchScope)
| `GET /academic/enrollments?year_id=&branch_id=&level=&status=` | قائمة ببيانات الفرع فقط لغير المركزي | |
| `GET /academic/students/{student}/enrollments` | تاريخ الطالب | 404 (لا 403) لطالب فرع آخر |
| `GET /academic/enrollments/review` | استثناءات التعبئة | مركزي فقط |
لا نقاط كتابة للقيود في 003: الإنشاء وتغيير الحالة السنوية يتمان بخدمة `EnrollmentLedger` فقط (الترحيل الحالي، التعبئة، لاحقاً 005/007)، وتغطيهما الاختبارات على مستوى الخدمة (FR-028/029)؛ نقطة تغيير الحالة تخرج مع 005.

## صلاحية القراءة لمستخدمي الفروع
`rules.view` و`enrollments.view` فقط؛ الأرقام داخل الحزم ليست بيانات فرع. أي كتابة تتطلب صلاحية لا يملكها دور فرع.

## محاذاة INTEGRATION.md
بادئة كل المسارات `/api/v1/academic/*`؛ غلاف الاستجابة `{success, status, message, data?, errors?, code?}` (الحقلان `success` و`status` يُرسلان معاً). `POST /academic/years/{id}/close` يستشير `YearCloseGuard` (تربطه 005؛ قبلها no-op). لا يوجد صنف `AssessmentPeriod`: الفترة = صف `operational_windows` بمفتاح `period_key`.
