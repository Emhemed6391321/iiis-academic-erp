> **Aligned with INTEGRATION.md** (2026-11-06) - source layer is 005's `ResultsReadModel` (fields listed there); events `BranchResultsFinalized`, `CentralResultsApproved`, `ResultsChanged`, `HistoricalImportExecuted`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Data Model — 008 Reports & Statistics

جداول جديدة إضافية (`hasTable`)، مشتقة قابلة لإعادة البناء، FKs بـ `restrictOnDelete`، حالات نصية. لا تعديل لجداول 003–005 سوى فهارس إضافية (مقترحة في research R8).

## aggregate_slices (تتبّع الشرائح)
| عمود | |
|---|---|
| id | pk |
| academic_year_id, branch_id, study_level_id | fk restrict |
| round | string(16) |
| approval_state | string(14): `APPROVED` / `PRELIMINARY` / `NONE` |
| generation | unsigned int (يزيد عند كل بناء) — أساس إبطال الكاش |
| source_fingerprint | string(64): hash(count, max(updated_at), approval_state) |
| is_partial | bool (بيانات تاريخية ناقصة) |
| built_at, built_by (nullable), status (`OK`/`FAILED`/`BUILDING`), error (text nullable) | |
unique `(academic_year_id, branch_id, study_level_id, round)`. يستعمل `BelongsToBranch`.

## result_aggregates (مستوى الطالب الكلي)
المفتاح الطبيعي (فريد): `(slice_id, gender, enrollment_type, is_blind, band_code, outcome)`
| عمود | |
|---|---|
| slice_id fk restrict; + أعمدة مكررة للفلترة السريعة: academic_year_id, branch_id, study_level_id, round, approval_state | |
| gender | `MALE`/`FEMALE` |
| enrollment_type | `REGULAR`/`INTISAB` |
| is_blind | bool |
| band_code | string(30) من نطاقات حزمة قواعد العام (مثلاً EXCELLENT…) أو `NONE` |
| outcome | string(20): `PASSED`/`FAILED`/`ABSENT`/`ABSENT_EXCUSED`/`TRANSFERRED`/`PENDING` |
| students_count | unsigned int |
| sum_percentage | decimal(14,4) | (للمتوسط) |
| sum_exam_total | decimal(14,2) | |
فهارس: unique المفتاح الطبيعي؛ `(academic_year_id, approval_state, branch_id, study_level_id, round)`؛ `(branch_id, academic_year_id)`. يستعمل `BelongsToBranch`.

## subject_result_aggregates (مستوى المقرر)
المفتاح الطبيعي: `(slice_id, subject_id, gender, enrollment_type)`
| عمود | |
|---|---|
| slice_id, academic_year_id, branch_id, study_level_id, round, approval_state (مكرر للفهرسة) | |
| subject_id | fk restrict (كتالوج 003) |
| entered_count, passed_count, failed_count, absent_count, absent_excused_count | unsigned int |
| sum_mark_pct | decimal(14,4) |
فهارس: unique الطبيعي؛ `(academic_year_id, subject_id, approval_state)`؛ `(branch_id, academic_year_id, study_level_id)`. نسبة النجاح = passed / (passed + failed) (قرار العميل K-2: الغائبون بعذر أو بدونه والمنقولون خارج المقام) تُحسب عند القراءة، `null` عند قاسم صفر.

## report_settings
`id, key (string 60), academic_year_id (nullable fk restrict), value (json), updated_by, timestamps`; unique `(key, academic_year_id)`. مفاتيح: `outlier_threshold` (افتراضي 30)، `export_row_cap` (20000)، `periodic_due_days`. **عدد الأوائل ليس هنا**: يُقرأ من حزمة قواعد العام (`policy.reports.top_students_count`، افتراضي 10) وفق Principle II. تغييرات الإعداد مدقَّقة.

## report_runs (سجل التشغيل/التصدير)
`id, user_id fk restrict, report_code, filters json, format (screen|xlsx|pdf), row_count, duration_ms, is_named_list bool, audit_entry_id nullable, created_at`. فهرس `(user_id, created_at)`, `(report_code, created_at)`. إضافة فقط؛ لا حذف. للقوائم الاسمية يُنشأ معه إدخال التدقيق المحمي.

## periodic_branch_reports
`id, branch_id fk restrict (BelongsToBranch), academic_year_id fk restrict, actual_start_date (nullable), partial_exams (json: [{name,date}]), final_exam_entrants (unsigned int nullable), classes_per_stage (json {level_id: count}), submitted_by, submitted_at, timestamps`; unique `(branch_id, academic_year_id)`. التعديل يُحفظ في التدقيق (السجل نفسه قابل للتحديث؛ ليس سجلاً أكاديمياً حرجاً).

## مصدر القراءة (من 005/004/003 — واجهة `ResultsReadModel` التي تملكها 005)
| مفهوم | حقول مطلوبة |
|---|---|
| نتيجة القيد | enrollment_id, academic_year_id, branch_id, study_level_id, round, gender (من الطالب), enrollment_type, is_blind, percentage, exam_total, band_code, outcome, approval_state (`BRANCH_FINAL`/`CENTRAL_APPROVED`), updated_at |
| سطر المقرر | result_id/enrollment_id, subject_id, mark, pass flag, absent flag, excused flag |
| كشف الرصد | branch, level, subject, period, round, status (draft/branch_final/central) |
أي اختلاف في الأسماء يُحَل داخل `ResultsReadModel` (005) فقط.

## الأحداث المستهلكة
`BranchResultsFinalized`, `CentralResultsApproved`, `ResultsChanged`, `HistoricalImportExecuted` ⇒ `RebuildAggregateSliceJob` (+ بديل بلا worker: `reports:rebuild-aggregates` مجدول) (فريد لكل شريحة، `ShouldBeUnique`).

## العلاقات
`aggregate_slices 1—* result_aggregates`، `1—* subject_result_aggregates`، `subjects/branches/academic_years/study_levels` بـ restrict، `report_runs *—1 users`.
