# Quickstart — 008 Reports & Statistics

## 1. إعداد
```bash
php artisan migrate        # جداول 008 + فهارس المصدر + صلاحيات reports.* (تُربط بـ super_admin)
php artisan reports:rebuild-aggregates --all      # بناء المجاميع من كل النتائج الموجودة (idempotent)
php artisan queue:work --once                      # (محلياً) تنفيذ مهام إعادة البناء
```

## 2. بيانات اختبار الحمل (محلياً فقط)
```bash
DB_DATABASE=database/perf.sqlite php artisan migrate --force
DB_DATABASE=database/perf.sqlite php artisan db:seed --class="Database\Seeders\Dev\ReportsLoadSeeder"   # 23 فرعاً × 10 أعوام × 3 مستويات × ~150 طالباً × 12 مقرراً
DB_DATABASE=database/perf.sqlite php artisan reports:rebuild-aggregates --all
DB_DATABASE=database/perf.sqlite php artisan reports:bench
```
`reports:bench` يطبع: زمن بناء شريحة، المقارنة الأثقل (10×23)، تقرير فرع، قائمة 500 اسم، تصدير xlsx/pdf، ذروة الذاكرة. **معايير القبول**: مقارنة < 10 ث (مستهدف < 1.5)، فرع < 3 ث (< 0.5)، تصدير < 20 ث. الفشل ⇒ فحص `EXPLAIN QUERY PLAN` ثم فهارس ثم (قرار D14) تقييم PostgreSQL.

## 3. تحقق المطابقة
```bash
php artisan reports:verify-aggregates --sample=20     # يقارن المخزن مع عدّ حي؛ يجب صفر فروق (SC-002)
```

## 4. سيناريو يدوي
1. فرع بنتائج «اعتماد نهائي فرعي» فقط: المركز يرى الأرقام موسومة «أولي» عند تفعيل الخيار ولا تدخل المجاميع؛ تنبيه «3 فروع غير معتمدة».
2. اعتماد مركزي ⇒ بعد ثوانٍ تتحول الشريحة إلى «معتمد» ويظهر تاريخ آخر تحديث.
3. الفرع: طلب «ناجحون وراسبون» قبل الاعتماد المركزي ⇒ 422 برسالة؛ بعده ⇒ قائمة.
4. تصدير قائمة الأوائل Excel/PDF ⇒ نفس الأرقام، وصف في التدقيق.
5. فك اعتماد طالب (004) ⇒ إعادة بناء شريحته وتحديث الأرقام.
6. مدير معهد: جرّب `?branch_id=<آخر>` ⇒ 403/لا بيانات.

## 5. الاختبارات
```bash
php artisan test --filter=Reports
```
| الملف | يغطي |
|---|---|
| AggregateBuilderTest | تطابق المجاميع مع عدّ يدوي لبيانات صغيرة؛ idempotent؛ تصفير الصفوف المتقادمة؛ كفيف/منتسب/غائب بعذر |
| ApprovalStateTest | معتمد فقط؛ «أولي» خارج المجاميع؛ عدّاد الفروع غير المعتمدة (Q-008a) |
| TopStudentsTest | الدور الأول فقط؛ نسبة ثم مجموع امتحانات؛ تعادل مشترك وتوسّع الحد؛ N من حزمة العام (Q-008b) |
| ListsGateTest | رفض قبل الاعتماد المركزي، سماح للكشف العام بعد النهائي (SC-003) |
| BranchIsolationReportsTest | كل تقرير وكل تصدير: صفر تسرب (SC-004) |
| TotalsInvariantTest | الجنسان = الإجمالي؛ التقديرات = 100% (SC-006) |
| ExportParityTest | xlsx/pdf يطابق JSON (SC-005)؛ سقف الصفوف؛ تدقيق القوائم الاسمية |
| IndexUsageTest | EXPLAIN يستعمل الفهارس للاستعلامات الثقيلة |
| ReportsLoadTest (مجموعة منفصلة `--group=perf`) | معايير §2 |
| ReleaseVersionAndSopTest | changelog + SOP |

## 6. الإصدار
نسخة DB قبل `migrate --force` ⇒ نشر ⇒ `reports:rebuild-aggregates --all` (قد يستغرق دقائق؛ يعمل في Queue) ⇒ جدولة `reports:verify-aggregates` ليلياً ⇒ تفعيل مفتاح الوحدة تدريجياً. إضافة changelog وSOP.

## 7. الرجوع
أغلق مفتاح الوحدة؛ الجداول مشتقة ولا يؤثر بقاؤها؛ عند فساد المجاميع: `reports:rebuild-aggregates --all`؛ عند فشل الترحيل: استعادة DB من نسخة ما قبل migrate.
