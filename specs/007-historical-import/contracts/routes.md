> **Aligned with INTEGRATION.md** (2026-11-06) - prefix `/api/v1/import`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract: HTTP API (prefix `/api/v1/import`, middleware: auth + module `historical_import` + central-role policy)

كل نقطة تتحقق من صلاحية محددة؛ مستخدم الفرع يُرفض 403 (اختبار لكل نقطة، المبدأ III). الاستجابات JSON `{success, data, message}` على نمط المشروع.

| Method | Path | Permission | الغرض |
|---|---|---|---|
| GET | /templates | import.view | قائمة القوالب وإصداراتها |
| GET | /templates/{type}/download | import.view | xlsx بورقة تعليمات + رموز (type: students\|enrollments\|marks) |
| GET/POST/PUT | /code-maps[/{id}] | import.codes.manage | عرض/إضافة/تعديل رمز (يُدقَّق، لا DELETE) |
| POST | /code-maps/{id}/deactivate | import.codes.manage | تعطيل |
| POST | /code-maps/bulk-link-subjects | import.codes.manage | ربط الأسماء القديمة غير المرمّزة بمقررات الكتالوج |
| POST | /batches | import.upload | رفع ملف (multipart) أو `inbox_file`؛ ينشئ دفعة ويبدأ التحويل (≤ 20k صف مباشرة، غيره ينتظر `import:run`) |
| GET | /batches | import.view | قائمة |
| GET | /batches/{id} | import.view | الحالة، المرحلة، العدادات، ETA، هل الأمر ينتظر تشغيلاً، أمر artisan الجاهز |
| POST | /batches/{id}/run-slice | import.execute | شريحة ≤ 15ث (للدفعات الصغيرة فقط؛ 409 إن تجاوزت `http_max_rows`) |
| GET | /batches/{id}/rows | import.view | صفوف مع فلاتر (status, row_type, severity, code, match_status) وترقيم |
| GET | /batches/{id}/issues/report | import.view | xlsx تقرير الأخطاء والتحذيرات بأرقام صفوف الملف الأصلي |
| POST | /batches/{id}/resubmit | import.upload | رفع تصحيح كدفعة بنت (`parent_batch_id`) |
| GET | /batches/{id}/matches | import.matches.resolve | صفوف المطابقة المعلقة مع الفروقات |
| POST | /batches/{id}/matches/{row}/resolve | import.matches.resolve | body: `{decision: link\|create\|skip, student_id?, fields: {field: keep\|overwrite}}` |
| POST | /batches/{id}/approve | import.approve | body: `{ack_warnings: true, note, result_modes: {year: ...}}`؛ 422 إن وُجد حاجب أو مطابقة معلقة؛ يتحقق من النسخة الاحتياطية والمساحة |
| POST | /batches/{id}/reject | import.approve | body: `{reason}` إلزامي |
| POST | /batches/{id}/rollback | import.rollback | body: `{reason}`؛ 422 مع أسباب المنع إن استُخدمت السجلات |
| GET | /batches/{id}/discrepancies | import.discrepancies.review | قائمة الفروق |
| GET | /batches/{id}/discrepancies/report | import.discrepancies.review | xlsx مقارنة |
| POST | /discrepancies/{id}/review | import.discrepancies.review | `{review_status, note}`؛ لا يغيّر النتيجة الرسمية |
| GET | /students/search?legacy_number= | students.view | بحث بالرقم القديم (تام/بادئة)، BranchScope مطبق |

أخطاء: 409 دفعة قيد التنفيذ/قفل مأخوذ؛ 422 تحقق؛ 413 حجم؛ 423 خارج النافذة الزمنية (لـrun-slice المحصور بساعات `import.allowed_hours` ما لم يوجد `force`، للدفعات الصغيرة مسموح دائماً).
كل حدث (رفع، اعتماد، رفض، بدء، فشل، اكتمال، تراجع، تعديل رمز) يكتب تدقيقاً مسلسلاً بالحقول السبعة.
