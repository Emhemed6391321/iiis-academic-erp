> **Aligned with INTEGRATION.md** (2026-11-06) - provenance columns owned here for all six tables; `results` = `enrollment_results` + `subject_results` (`source=IMPORTED_OFFICIAL`); imported sheets use `mark_sheets.source='IMPORT'`; event `HistoricalImportExecuted`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model: 007 Historical Import

قواعد عامة: هجرات إضافية فقط، `Schema::hasTable/hasColumn`، أعمدة الحالة نصية (VIII)، جداول جديدة بمفاتيح `restrictOnDelete`، جداول موجودة بأعمدة بلا FK (قيد SQLite). الأسماء تتبع ROADMAP §2.2.

## 1. جداول الاستيراد (جديدة)

### import_batches
`id`, `public_no` (فريد، مثل IMP-2026-0001), `status` string: uploaded|parsing|parsed|validating|validated|needs_review|approved|executing|executed|failed|rejected|rolling_back|rolled_back, `template_type` (students|enrollments|marks), `template_version`, `original_file_path`, `original_file_name`, `file_sha256` (index), `spool_path`, `rows_total`, `years_json`, `result_mode_json` (سنة -> official_with_parallel|computed), `phase` (students|legacy|enrollments|marks|results|numbering|discrepancy|done), `cursor_row_id`, `committed_count`, `error_count`, `warning_count`, `parent_batch_id` (لإعادة الرفع المصحح), `uploaded_by`, `approved_by`, `approved_at`, `approval_note`, `warnings_ack_at`, `rejected_reason`, `backup_ledger_id`, `failed_phase`, `last_error`, `started_at`, `finished_at`, `rolled_back_by/at/reason`, timestamps.
فهارس: status، file_sha256، (phase, cursor_row_id).

### import_rows
`id`, `import_batch_id` FK restrict, `row_type`, `file_row_no`, `raw_json` (نص), `row_hash` char(64), `status`, `planned_action` (create|link|skip|hold), `match_status` (none|exact|needs_review|conflict|resolved), `matched_student_id` nullable, `identity_key` (فهرس: الوطني|الجواز|القديم المطبَّع)، `live_table`, `live_id`, timestamps.
فهارس: unique(import_batch_id, file_row_no)، (import_batch_id, status, id)، (import_batch_id, row_type, id)، identity_key.

### import_issues
`id`, `import_batch_id`, `import_row_id`, `column_name`, `code` (انظر contracts/validation-codes.md), `severity` (blocker|warning), `message_ar`, `value`, `resolved_at`. فهرس (import_batch_id, severity, code).

### import_row_keys (مؤقت لكل دفعة، يُفرَّغ بعد التحقق)
`import_batch_id`, `natural_key` char(64), `import_row_id`؛ unique(import_batch_id, natural_key).

### import_code_maps (جداول الرموز، FR-002)
`id`, `map_type` (branch|subject|enrollment_type|gender|section|year), `external_code` nullable, `historical_name` nullable, `academic_year_id` nullable (النطاق الزمني للاسم/الرمز), `target_type`, `target_id` (فرع/مقرر/…)، `internal_code` (H-xxxxx للقديم), `hijri_year`, `gregorian_year`, `is_active` bool, `note`, timestamps. unique(map_type, external_code, academic_year_id) حيث غير فارغ. لا حذف إن استُعمل (`used_count` أو فحص إشارة من import_rows)؛ التعطيل فقط. كل تعديل يُدقَّق (قديم/جديد/سبب).

### legacy_study_numbers (D8)
`id`, `student_id` FK restrict (ملاحظة: طالب جديد من نفس الدفعة، يُنشأ قبلها)، `number` string (نصاً بأصفاره)، `format` (9|8|other), `source` (import|manual), `first_seen_year_id`, `import_batch_id`, `import_row_id` (unique), `import_voided_at`, timestamps. فهارس: `number` (بحث تام وبادئة)، unique(student_id, number). لا يُحذف.

### import_discrepancies (Q-007a)
`id`, `import_batch_id`, `student_enrollment_id` FK restrict, `subject_id` nullable, `kind`, `official_value`, `computed_value`, `rule_set_version_id`, `review_status` (open|accepted_official|escalated), `reviewed_by/at`, `note`. فهرس (import_batch_id, review_status, kind).

### import_field_changes
`id`, `import_batch_id`, `import_row_id`, `student_id`, `field`, `old_value`, `new_value`, `decided_by`, `reverted_at`, `revert_conflict` bool.

### import_runtime_locks
`key` (pk 'import')، `token`, `batch_id`, `heartbeat_at`, `holder` (artisan:pid | http:user).

## 2. أعمدة provenance (إضافية بلا FK)
على `students`, `student_enrollments`, `mark_sheets`, `marks`, `enrollment_results`, `subject_results`: `import_batch_id` (index), `import_row_id` (**unique**, nullable), `import_voided_at` (nullable, index). قرار INTEGRATION: هجرة 007 هي المالك الوحيد لهذه الأعمدة (محروسة بـ hasColumn)؛ لا تضيفها 003/004/005.
حقول مساعدة: `enrollment_results.source`/`subject_results.source` (`COMPUTED|IMPORTED_OFFICIAL`) تضيفها 005؛ `subjects.kind='LEGACY'`/`equivalent_subject_id` من 003؛ `mark_sheets.source` (`ENTRY|IMPORT`) تضيفها 004.
فهرس مطلوب على `students.birth_date` إن غاب.

## 3. النماذج والنطاقات
`HasImportProvenance` trait: global scope `NotVoided` (`import_voided_at IS NULL`) وscope `imported()`. يتفاعل بعد `BranchScope` لا بدله. استعلامات التراجع والتقارير تستعمل `withoutGlobalScope(NotVoided::class)`.

## 4. آلة حالات الدفعة
uploaded -> parsing -> parsed -> validating -> validated -> (needs_review إن وجد تعارض/مطابقة معلقة) -> approved (بلا حاجب، بإقرار التحذيرات) -> executing <-> failed (استئناف) -> executed -> rolling_back -> rolled_back. rejected من أي حالة قبل approved. إعادة الرفع المصحح ينشئ دفعة جديدة `parent_batch_id`.

## 5. الصلاحيات والمفاتيح (تُنشأ في الهجرة وتُربط بـ super_admin + hq_it_office)
`import.view`, `import.upload`, `import.codes.manage`, `import.matches.resolve`, `import.approve`, `import.execute`, `import.rollback`, `import.discrepancies.review`. مفتاح وحدة `historical_import` (مقفل افتراضياً حتى القبول). الاعتماد/التنفيذ/التراجع تتطلب دوراً مركزياً (لا فرعياً) في الـpolicy ولو منحت الصلاحية خطأً.

## 6. عقد مع 003/004/005 (يُراجع قبل tasks.md)
| يحتاجه 007 | المصدر | ملاحظة |
|---|---|---|
| `subjects` (id, official_code, name, is_historical, equivalent_subject_id) | 003 | الاسم التاريخي لكل عام في جدول أسماء 003 أو `import_code_maps` |
| `student_enrollments` (student_id, academic_year_id, study_year_id, branch_id [المعهد التاريخي], enrollment_type, section_id, seat_number, annual_status) + provenance | 003 | `branch_id` تاريخي ولا يُعاد ترميزه (FR-026)، لا يحتاج `is_current` |
| `rule_set_versions` + `subject_rules` منشورة لكل عام | 003 | للتحقق وللحساب الموازي |
| `mark_sheets` + `marks` | 004 | محسوم: كشف مقفل `source='IMPORT'` (`status=central_approved`, `rule_set_version_id` و`operational_window_id` قابلان للفراغ لهذا المصدر) لكل (فرع، عام، مستوى، مقرر، `period_key`، دور)؛ `marks.raw_value + entry_status` فقط؛ إدراج مجمّع لا عبر `MarkWriter` |
| `enrollment_results` + `subject_results` (`source=IMPORTED_OFFICIAL`) + `RuleEngine::evaluate` النقي (003) | 005/003 | الاستدعاء بلا قراءة DB؛ الحساب الموازي يكتب `import_discrepancies` فقط |
| `system_audit_trails`/audit entries المحمي | 001 | حدث لكل دفعة وجزء |
| `backups_ledger` | القائم | سجل النسخة قبل التنفيذ |

## 7. قوالب الاستيراد: مفاتيح الربط
ملف الطلبة: صف لكل طالب بمفتاح هوية (`identity_key`). ملف القيود: يشير إلى الطالب بالهوية نفسها (وطني/جواز/رقم قديم)، ملف الدرجات يشير إلى القيد بـ(هوية الطالب + عام + مستوى). ترتيب التنفيذ يفرض: دفعة الطلبة قبل القيود قبل الدرجات (أو ملف واحد متعدد الأوراق لاحقاً؛ خارج النطاق).

## الحدث بعد التنفيذ
بعد كل دفعة منفَّذة أو متراجَع عنها يُطلق `HistoricalImportExecuted(batchId, academicYearIds[], branchIds[])` (INTEGRATION section 4.8) فتعيد 008 بناء شرائح المجاميع للأعوام المتأثرة.
