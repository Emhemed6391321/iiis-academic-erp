> **Aligned with INTEGRATION.md** (2026-11-06) - role `hq_studies_exams_office_director` is created by 002 migration `2026_11_12_000003`; this migration creates only `hq_documents_unit_head` and ATTACHES permissions to the director role (fails if 002 is not released). See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: الأدوار والصلاحيات الجديدة

الترحيل `2026_11_20_000013_add_studies_exams_roles_and_permissions` (إدراج فقط؛ لا حذف ولا إعادة إدراج لصلاحيات أدوار قائمة؛ لا تغيير لأي `roles.name`). يُكرَّر الإدراج نفسه في `AcademicSystemSeeder` (بيئات الاختبار/التطوير الجديدة) و`super_admin` يُلحَق بكل الصلاحيات الجديدة في الترحيل نفسه.

## الأدوار
| name | display_name | scope_type | الصفة الوظيفية |
|---|---|---|---|
| `hq_studies_exams_office_director` | مدير مكتب الدراسة والامتحانات | GLOBAL_SCOPE | **ينشئه ترحيل 002 (`_000003`)**؛ هنا يُربط بالصلاحيات فقط (`firstOrFail`) |
| `hq_documents_unit_head` | رئيس وحدة الوثائق | GLOBAL_SCOPE | `ROLE_HQ_DOCUMENTS_UNIT_HEAD` |
(تسمية "وحدة/قسم" الوثائق: C17 تُترك قابلة للتعديل عبر `display_name`.)

## الصلاحيات (9)
| code | module | الوصف | من يملكها افتراضياً |
|---|---|---|---|
| `academic_years.manage` | academic | إدارة الأعوام وتسمياتها وتفعيلها وإغلاقها | super_admin، مدير المكتب |
| `periods.manage` | academic | ضبط تواريخ الفترات العشر والتمديدات | super_admin، مدير المكتب |
| `catalog.manage` | academic | الكتالوج والأسماء والشُّعب وربط المقررات | super_admin، مدير المكتب |
| `rules.view` | academic | عرض الحزم والمعاينة والمقارنة | super_admin، مدير المكتب، `hq_exams_director`، `branch_manager`، `branch_exams_officer` |
| `rules.edit` | academic | تحرير المسودات وإنشاء الإصدارات | super_admin، مدير المكتب، `hq_exams_director` |
| `rules.publish` | academic | نشر وسحب الإصدارات | super_admin، مدير المكتب |
| `rules.impact_preview` | academic | معاينة أثر إصدار جديد على النتائج المخزنة (Q-003b) | super_admin، مدير المكتب |
| `branch_exam_codes.manage` | academic | تعيين الرموز الامتحانية للفروع | super_admin، مدير المكتب |
| `enrollments.view` | academic | عرض سجلات القيد السنوي (نطاق الفرع تلقائياً) | super_admin، مدير المكتب، `hq_exams_director`، `hq_documents_unit_head`، `branch_manager`، `branch_exams_officer`، `hq_student_affairs` |

التمديد لفرع يقبل `windows.grant_exception|periods.manage`. المسارات القديمة تحت `windows.manage` تبقى كما هي.

## فصل المهام
- من يصيغ (`rules.edit`) ≠ من ينشر (`rules.publish`) افتراضياً؛ المستخدم بـ edit دون publish يُمنع من النشر (US10-3).
- `hq_it_office` لا يحصل على أي من هذه (لا حقوق قواعد/درجات).

## اختبارات مطلوبة
- بعد الترحيل: الأدوار الجديدة موجودة، الأدوار القديمة دون تغيير `name`، `super_admin` يملك كل صلاحيات الجدول، صلاحيات الأدوار القديمة (عدد وهوية) غير متغيرة (مقارنة لقطة قبل/بعد).
- لكل نقطة في `contracts/api.md`: 403 بلا الصلاحية، 200 بها، ومستخدم فرع آخر لا يرى/لا يكتب بيانات فرع غيره (التمديدات، القيود).
- تحديث `RolePermissionMatrixTest` و`BranchManagerPermissionsTest` عند الحاجة (الأخير يتوقع مجموعات صلاحيات محددة لمدير الفرع).
