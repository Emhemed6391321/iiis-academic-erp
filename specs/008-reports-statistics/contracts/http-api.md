# HTTP Contracts — 008 Reports

كل المسارات `/api/v1/reports/*` بجلسة الكوكي، GET فقط (قراءة)، باستثناء إدارة الإعدادات. صلاحية محددة لكل تقرير + `BranchScope`. رمز 403 للفروع الأخرى، 422 للمرشحات غير الصالحة، 423 لوحدة مغلقة.

## المرشحات المشتركة (Query)
`academic_year_id` (أو `year_from`/`year_to` للمقارنة بين السنوات)، `branch_id` (مستخدم الفرع: يُفرض فرعه)، `study_level_id`، `subject_id`، `gender` (`MALE|FEMALE|ALL`)، `enrollment_type`، `round` (`FIRST|SECOND|ALL`)، `include_preliminary` (يتطلب `reports.view_preliminary`)، `page`/`per_page` (للقوائم، ≤ 200).

## الكتالوج
| المسار | الصلاحية | ملاحظات |
|---|---|---|
| GET `/reports/catalog` | أي تقرير | التقارير المتاحة للمستخدم (SC-007) |
| GET `/reports/comparison/branches` | `reports.stats.comparison` | عدد الطلبة/ناجحين/راسبين/نسب لكل فرع |
| GET `/reports/comparison/years` | نفسها | مع الفرق عن العام السابق |
| GET `/reports/comparison/subjects` | نفسها | |
| GET `/reports/gender` | `reports.stats.gender` | ذكور/إناث/الكل + مجموع عام |
| GET `/reports/subjects` | `reports.stats.subjects` | لكل مقرر: داخلون/ناجحون/راسبون/غائبون/نسبة |
| GET `/reports/grade-bands` | `reports.stats.grades` | نسبة كل تقدير لكل معهد، مجموعها 100% |
| GET `/reports/top-students` | `reports.stats.top_students` | محجوب قبل الاعتماد المركزي للفرع |
| GET `/reports/lists/passed` ، `/failed` | `reports.stats.lists` | محجوبة قبل الاعتماد المركزي (422 `NOT_CENTRALLY_APPROVED`) |
| GET `/reports/lists/general-result` | `reports.stats.lists` | يسمح به بعد الاعتماد النهائي للفرع |
| GET `/reports/admin/absence` ، `/zeros` ، `/completion` ، `/outliers` | `reports.stats.admin` | `outliers` يتطلب `branch_id`+`academic_year_id` |
| GET `/reports/admin/student-counts` ، `/struggling` | `reports.stats.admin` | |
| GET `/reports/periodic` | `reports.stats.periodic` | |
| POST/PUT `/reports/periodic` | `reports.stats.periodic.submit` (فرع) | يسجل الفرع بياناته |
| GET `/reports/reconciliation/post-promotion` | `reports.stats.admin` | FR-009 |
| GET `/reports/{code}/export?format=xlsx|pdf` + المرشحات نفسها | `reports.export` + صلاحية التقرير | تحميل؛ 413-مكافئ 422 `ROW_CAP_EXCEEDED` فوق السقف |
| GET/PUT `/reports/settings` | `reports.settings.manage` | `outlier_threshold`, `export_row_cap`, `periodic_due_days` |

## شكل الاستجابة الموحّد (الشاشة)
```json
{ "success": true,
  "data": {
    "report": "comparison.branches",
    "title": "مقارنة النجاح والرسوب بين الفروع",
    "columns": [{"key":"branch","label":"الفرع"},{"key":"students","label":"الطلبة","type":"int"},{"key":"pass_pct","label":"نسبة النجاح","type":"pct"}],
    "rows": [{"branch":"المرج","students":412,"pass_pct":78.4,"state":"APPROVED"}],
    "totals": {"students":4120,"pass_pct":75.1},
    "meta": {
      "filters": {}, "generated_at": "2026-11-06T10:00:00+02:00", "data_as_of": "2026-11-05T21:14:00+02:00",
      "approval": {"approved_branches": 20, "unapproved_branches": 3, "unapproved_names": ["…"]},
      "includes_preliminary": false, "is_partial": false,
      "notes": ["ترتيب كثيف: المتعادلون بالترتيب نفسه والذي يليهم يأخذ الرتبة التالية مباشرة (1،2،2،3)"] },
    "pagination": null } }
```
`pct` يُعاد رقماً (منزلتان)؛ لا قيمة 0 مضللة: `null` + `"na": true` للقاسم الصفري. صف «أولي»: `"state":"PRELIMINARY"` ويُستبعد من `totals` الرسمية.

## ضمانات إلزامية (يختبرها العقد)
1. `sum(gender rows) == total` و`sum(bands) == 100.00` لكل تقرير ذي صلة.
2. مستخدم الفرع لا يستلم أي صف لفرع آخر مهما كانت المرشحات (حتى `branch_id` يدوي).
3. التصدير يعيد الصفوف نفسها (`columns`+`rows`+`meta`) المعروضة، وحقل `meta` يُطبع في أعلى الملف.
4. كل قائمة اسمية مُصدَّرة أو مطبوعة تُنشئ `report_runs.is_named_list=true` وإدخال تدقيق.
