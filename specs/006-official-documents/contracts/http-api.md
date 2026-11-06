> **Aligned with INTEGRATION.md** (2026-11-06) - `ResultsChanged` payload per INTEGRATION.md section 4.8. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# HTTP Contracts — 006 Official Documents

كل المسارات تحت `/api/v1` بجلسة الكوكي الحالية (نمط المشروع)، والاستجابات `{ success, message?, data? }`. كل مسار يفحص صلاحية محددة + عزل الفرع عبر `BranchScope` (اختبار IDOR إلزامي لكل مسار). الرسائل بالعربية.

## إدارة الوثائق (مصادق)
| الطريقة والمسار | الصلاحية | الوصف |
|---|---|---|
| GET `/documents/types` | `documents.issue_branch` أو `issue_central` | الأنواع المتاحة للمستخدم |
| POST `/documents/preflight` | حسب النوع | `{document_type, student_id, enrollment_id?, round?, params?}` ← `{allowed, reasons[], missing_signatories[]}` دون ترقيم |
| POST `/documents/issue` | `documents.issue_branch`/`issue_central` حسب `scope` | يُنشئ الوثيقة. 201 `{data:{id, serial_label, status, download_url}}`. 422 بسبب بوابة (مفتاح `gate`: `RESULTS_NOT_APPROVED`, `SIGNATORY_MISSING`, `NO_TEMPLATE`, `WRONG_BRANCH`, `NOT_ENROLLED`). 409 عند استنفاد إعادة المحاولة (نادر) |
| POST `/documents/batch` | نفسها | `{document_type, student_ids[≤200], ...}` ← 202 `{batch_id}` (Queue) |
| GET `/documents/batch/{id}` | نفسها | تقدم: `{total, done, failed[]}` |
| GET `/documents` | `documents.archive.view` | بحث/ترشيح (نوع، عام، فرع، حالة، رقم تسلسلي، طالب) + ترقيم صفحات |
| GET `/documents/{id}` | `documents.archive.view` | تفاصيل + أحداث |
| GET `/documents/{id}/file` | `documents.reprint` (فروع: وثائق فرعها فقط؛ `hq_documents_unit_head`: الوثائق المركزية — N-3) | **إعادة طباعة**: يبث الملف المخزَّن نفسه بعد فحص SHA-256، `Content-Disposition: inline`، يسجّل `PRINTED` + تدقيق + `print_count++` |
| POST `/documents/{id}/reissue` | `documents.reissue` | `{reason}` إلزامي ← وثيقة جديدة + القديمة `REISSUED` |
| POST `/documents/{id}/revoke` | `documents.revoke` | `{reason (≥10 أحرف)}` ← `REVOKED` |
| POST `/documents/{id}/approve-central` | `documents.approve_central` | لـ `PENDING_CENTRAL` فقط ← `VALID` |
| GET `/documents/stale` | `documents.archive.view` | وثائق `source_changed_at` غير فارغ |
لا توجد مسارات PUT/PATCH/DELETE على الوثائق أو اللقطات.

## القوالب
| GET `/documents/templates?type=&year=` | `documents.templates.manage` | |
| POST `/documents/templates` | نفسها | ينشئ مسودة (نسخة من منشور) ويتحقق من المخطط |
| POST `/documents/templates/{id}/publish` | نفسها | ينشر ويحيل السابق `RETIRED` (تدقيق) |
| POST `/documents/templates/{id}/preview` | نفسها | PDF معاينة بعلامة مائية «معاينة» دون ترقيم أو أرشفة |

## التحقق العام (بلا مصادقة)
`GET /verify/{uuid}` (HTML) و`GET /api/v1/verify/{uuid}` (JSON). Middleware: `throttle:15,1` + `throttle:verify-global`. ترويسات: `Cache-Control: no-store`, `X-Robots-Tag: noindex`.

استجابة JSON للوثيقة الجديدة (قائمة بيضاء ثابتة، لا تُوسَّع دون تعديل العقد والاختبار):
```json
{ "success": true,
  "data": { "exists": true, "status": "VALID|PENDING_CENTRAL|REVOKED|REISSUED|TAMPERED",
    "is_valid": true,
    "document": {
      "type": "إفادة نجاح الدبلوم", "serial": "DPS-2025-00042",
      "student_name": "الاسم الكامل", "result": "ناجح - جيد جداً",
      "academic_year": "2025/2026", "issuer": "المعهد التخصصي للدراسات الإسلامية - المرج",
      "issued_on": "2026-11-01", "revoked_on": null, "reissued": false } } }
```
غير موجود: 404 `{success:false, data:{exists:false,status:"NOT_FOUND"}}` بنص موحّد. لا تُرجَع حقول: الرقم الوطني، العنوان، الهاتف، الدرجات، `hash`، `student_id`، سبب الإلغاء.

## الأحداث/الأوامر
- Console: `documents:verify-archive {--year=}` ← تقرير تلف.
- Event مستهلك من 005: `ResultsChanged(academicYearId, branchId, ?studyLevelId, round, enrollmentIds[], cause)` ← `source_changed_at` للوثائق السارية.
