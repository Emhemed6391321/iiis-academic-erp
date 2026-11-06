> **Aligned with INTEGRATION.md** (2026-11-06) - `enrollment_id` -> `student_enrollments` (003); permissions per INTEGRATION.md catalog; migrations `2026_12_20_*`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model — 006 Official Documents

كل الجداول جديدة وإضافية (guarded بـ `hasTable`)، مفاتيحها الأجنبية `restrictOnDelete`، حالات نصية تُتحقق في PHP (VIII). لا `SoftDeletes` ولا حذف.

## document_types (مرجعية، تُزرع في migration بشكل idempotent)
| عمود | نوع | ملاحظات |
|---|---|---|
| id | pk | |
| code | string(40) unique | مثال `DIPLOMA_PASS_STATEMENT` |
| serial_prefix | string(8) unique | `DPS`, `DPF`, `TGT`… |
| name_ar | string(120) | |
| scope | string(10) | `BRANCH` / `CENTRAL` |
| signatory_document_code | string(60) | مفتاح `official_document_signatories.document_code` |
| requires_results_approval | bool | بوابة 005 |
| requires_central_approval | bool | كشف سنوات النقل فقط |
| requires_signatories | json | قائمة `slot_key` المطلوبة |
| template_view | string(80) | اسم Blade |
| is_active | bool | |
الأنواع المزروعة (11): `TRANSFER_GENERAL_TRANSCRIPT`(فرع، اعتماد مركزي)، `TRANSFER_PASS_FORM`(فرع)، `CONDUCT_CERTIFICATE`(فرع)، `STUDENT_ID_LETTER`(فرع)، `SEAT_NUMBERS_LIST`(فرع)، `MARK_SHEET`(فرع)، `DIPLOMA_GENERAL_TRANSCRIPT`(مركزي)، `DIPLOMA_PASS_STATEMENT`(مركزي، نصية)، `DIPLOMA_PASS_FORM`(مركزي، جدولية — منفصلة، Q-006a)، `GRADE3_PASS_STATEMENT`(مركزي)، `GRADE3_TRANSCRIPT`(مركزي). تماثل مسمّيات «الصف الثالث/الدبلوم» يُثبَّت مع العميل عند بناء القالب (تغيير بيانات لا كود).

## document_templates
| عمود | نوع | |
|---|---|---|
| id | pk | |
| document_type_id | fk restrict | |
| academic_year_id | fk restrict, **nullable** | null = الافتراضي للنوع |
| version | unsigned int | |
| status | string(12) | `DRAFT` / `PUBLISHED` / `RETIRED` |
| config | json | وفق `contracts/template-config.schema.json` |
| created_by, published_by, published_at, timestamps | | |
قيود: unique `(document_type_id, academic_year_id, version)`؛ نسخة منشورة واحدة لكل (نوع، عام) — تُتحقق في PHP. القالب المستخدم لا يُعدَّل (إصدار جديد).

## issued_documents
| عمود | نوع | |
|---|---|---|
| id | pk | |
| document_uuid | string(36) **unique** | معرّف QR العام |
| document_type_id | fk restrict | |
| serial_year | smallint | سنة ميلادية |
| serial_no | unsigned int | |
| serial_label | string(40) **unique** | `DPS-2025-00042` |
| branch_id | fk restrict | فرع الطالب (يستعمل `BelongsToBranch`) |
| student_id | fk restrict | |
| enrollment_id | fk restrict, nullable | `student_enrollments` (003) |
| academic_year_id | fk restrict | |
| round | string(16) nullable | `FIRST`/`SECOND`… |
| status | string(20) | `ISSUING`/`PENDING_CENTRAL`/`VALID`/`REVOKED`/`REISSUED`/`VOID` |
| supersedes_id | fk self restrict, nullable | الوثيقة التي حلّت محلها |
| result_label | string(80) nullable | «نتيجة/نطاق تقدير» للعرض العام (مثال «ناجح - جيد جداً») |
| file_path | string(255) nullable | على القرص الخاص |
| file_sha256 | string(64) nullable | |
| file_size | unsigned int nullable | |
| hash_signature | string(64) | HMAC-SHA256 |
| issued_by | fk users restrict | |
| issued_at | datetime | |
| approved_central_by / approved_central_at | fk users nullable / datetime nullable | |
| revoked_by / revoked_at | nullable | |
| revoke_reason | text nullable | داخلي، لا يظهر علناً |
| source_changed_at | datetime nullable | تنبيه تغيّر النتيجة |
| print_count | unsigned int default 0 | |
| timestamps | | |
**فهارس**: unique `(document_type_id, serial_year, serial_no)`؛ `(student_id, document_type_id, status)`؛ `(branch_id, document_type_id, issued_at)`؛ `(status)`.
**الثابت**: بعد `VALID` لا يتغير شيء سوى `status`/`revoked_*`/`approved_central_*`/`source_changed_at`/`print_count` (يفرضه `IssuedDocument::updating` بقائمة سماح).

## issued_document_snapshots (إضافة فقط)
| عمود | |
|---|---|
| id, issued_document_id (fk restrict, **unique**) | |
| payload | longText JSON: بيانات معروضة (بدون رقم وطني في النسخة العامة؛ الكامل للأرشيف الداخلي)، نتائج، تواريخ هجري/ميلادي |
| signatories | JSON: الخانات المحلولة (slot_key, title, name, show_*) |
| template_id + template_version + template_config | JSON نسخة مطبقة |
| rule_set_version_id | nullable |
| renderer | `mpdf`/`html` + `renderer_version` |
| payload_sha256 | string(64) |
| created_at | |
النموذج يرفض `update` و`delete` (استثناء) ويُغطّى باختبار.

## issued_document_events (إضافة فقط)
`id, issued_document_id (fk restrict), event` (`ISSUED`,`PRINTED`,`DOWNLOADED`,`CENTRAL_APPROVED`,`REISSUED`,`REVOKED`,`VOIDED`,`SOURCE_CHANGED`,`INTEGRITY_FAILED`)`, actor_id (nullable fk), reason (text nullable), request_no (string nullable), meta (json), audit_entry_id (nullable), created_at`. فهرس `(issued_document_id, created_at)`. السجل المحمي الكامل هو في جدول التدقيق من 001؛ هذا الجدول تتبّع محلي سريع.

## تعديلات إضافية
- `official_document_signatories.custom_name_override` string(150) nullable (يُقرأ في `AdminSettingsService::getSignatoriesFor` بأولوية: user ثم custom_name_override ثم التسكين).
- خانات توقيع جديدة تُزرع في migration (`firstOrCreate` كما في `OfficialSignatoriesSeeder`).
- صلاحيات `documents.*` (R12) في migration واحد + ربط بـ super_admin.
- مفتاح إعداد `documents.renderer` (`mpdf` افتراضي) و`documents.use_new_issuance` (false).
- **لا تغيير** على `document_verifications`.

## العلاقات
`document_types 1—* issued_documents`، `issued_documents 1—1 snapshots`، `1—* events`، `issued_documents.supersedes_id` ذاتية، `document_templates *—1 document_types`، `students/branches/users` بـ restrict.

## آلة الحالات
```
ISSUING -> VALID | PENDING_CENTRAL | VOID
PENDING_CENTRAL -> VALID (approve_central) | REVOKED
VALID -> REVOKED | REISSUED
REVOKED, REISSUED, VOID : نهائية
```
