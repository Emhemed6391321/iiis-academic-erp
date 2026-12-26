<?php

/*
 | DeletionGuard registry (feature 001). Features 003-007 only APPEND rows here
 | (student_enrollments, rule_sets, subjects, mark_sheets, marks, enrollment_results,
 | issued_documents, legacy_study_numbers).
 |
 | label:            Arabic entity noun used in the 409 message
 | blockers:         {table, fk, label, [where], [via]} - rows in `table` whose `fk` points at the entity
 |                   `via` = {table, fk}: instead count rows whose `fk` points at an id of `via.table`
 |                   that belongs to the entity (e.g. grades of the courses of an academic year)
 | blocker_columns:  {column, label} - non-empty (not null / '' / 0) columns on the entity row itself
 | alternative:      what to do instead of deleting ({action,label[,method,endpoint]})
 |
 | Counts are always unscoped DB::table queries (a branch scope must never produce a false "empty").
 | Verified in the US2 phase (T045).
 */
return [
    'entities' => [
        'students' => [
            'label' => 'الطالب',
            'table' => 'students',
            'blockers' => [
                ['table' => 'student_grades', 'fk' => 'student_id', 'label' => 'درجات'],
                ['table' => 'grade_logs', 'fk' => 'student_id', 'label' => 'سجلات تعديل الدرجات'],
                ['table' => 'student_attendance', 'fk' => 'student_id', 'label' => 'حضور وغياب'],
                ['table' => 'student_transfers', 'fk' => 'student_id', 'label' => 'تحويلات'],
                ['table' => 'enrollment_status_requests', 'fk' => 'student_id', 'label' => 'طلبات حالة القيد'],
                ['table' => 'study_type_change_requests', 'fk' => 'student_id', 'label' => 'طلبات صفة القيد'],
                ['table' => 'document_verifications', 'fk' => 'student_id', 'label' => 'وثائق صادرة'],
                ['table' => 'issued_documents', 'fk' => 'student_id', 'label' => 'وثائق رسمية مؤرشفة'],
                ['table' => 'student_enrollments', 'fk' => 'student_id', 'label' => 'سجلات قيد سنوي'],
                ['table' => 'marks', 'fk' => 'enrollment_id', 'via' => ['table' => 'student_enrollments', 'fk' => 'student_id'], 'label' => 'درجات مرصودة'],
                // feature 007: old study numbers are kept forever (client decision)
                ['table' => 'legacy_study_numbers', 'fk' => 'student_id', 'label' => 'أرقام قيد قديمة'],
                ['table' => 'textbook_handouts', 'fk' => 'student_id', 'label' => 'كتب مستلمة'],
            ],
            'blocker_columns' => [
                ['column' => 'academic_number', 'label' => 'رقم قيد رسمي'],
            ],
            'alternative' => ['action' => 'archive', 'label' => 'أرشفة الطالب', 'method' => 'POST', 'endpoint' => '/api/v1/students/{id}/archive'],
        ],
        'academic_years' => [
            'label' => 'العام الدراسي',
            'table' => 'academic_years',
            'blockers' => [
                ['table' => 'grade_batches', 'fk' => 'academic_year_id', 'label' => 'دفعات درجات'],
                ['table' => 'students', 'fk' => 'enrolled_academic_year_id', 'label' => 'طلاب مقيدون'],
                ['table' => 'student_grades', 'fk' => 'course_id', 'via' => ['table' => 'courses', 'fk' => 'academic_year_id'], 'label' => 'درجات مقررات العام'],
                ['table' => 'grade_logs', 'fk' => 'course_id', 'via' => ['table' => 'courses', 'fk' => 'academic_year_id'], 'label' => 'سجلات تعديل درجات مقررات العام'],
                ['table' => 'student_attendance', 'fk' => 'academic_year_id', 'label' => 'سجلات حضور وغياب'],
                ['table' => 'attendance_warning_notices', 'fk' => 'academic_year_id', 'label' => 'إنذارات غياب'],
                ['table' => 'rule_sets', 'fk' => 'academic_year_id', 'label' => 'حزمة قواعد التقويم'],
                ['table' => 'student_enrollments', 'fk' => 'academic_year_id', 'label' => 'سجلات قيد سنوي'],
                ['table' => 'mark_sheets', 'fk' => 'academic_year_id', 'label' => 'كشوف درجات'],
                ['table' => 'seat_numbers', 'fk' => 'academic_year_id', 'label' => 'أرقام جلوس'],
                ['table' => 'exam_committees', 'fk' => 'academic_year_id', 'label' => 'لجان امتحان'],
                ['table' => 'textbook_handouts', 'fk' => 'academic_year_id', 'label' => 'كتب مسلّمة للطلبة'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'إغلاق السنة الدراسية بدل حذفها'],
        ],
        'study_years' => [
            'label' => 'المرحلة الدراسية',
            'table' => 'study_years',
            'blockers' => [
                ['table' => 'courses', 'fk' => 'study_year_id', 'label' => 'مقررات'],
                ['table' => 'students', 'fk' => 'current_study_year_id', 'label' => 'طلاب'],
                ['table' => 'student_enrollments', 'fk' => 'study_year_id', 'label' => 'سجلات قيد سنوي'],
                ['table' => 'mark_sheets', 'fk' => 'study_level_id', 'label' => 'كشوف درجات'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل السنة الدراسية'],
        ],
        'departments' => [
            'label' => 'القسم',
            'table' => 'departments',
            'blockers' => [
                ['table' => 'courses', 'fk' => 'department_id', 'label' => 'مقررات'],
                ['table' => 'students', 'fk' => 'department_id', 'label' => 'طلاب'],
                ['table' => 'student_enrollments', 'fk' => 'department_id', 'label' => 'سجلات قيد سنوي'],
                ['table' => 'user_sections', 'fk' => 'department_id', 'label' => 'مستخدمون مُسندة إليهم الشعبة'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل القسم'],
        ],
        'courses' => [
            'label' => 'المقرر',
            'table' => 'courses',
            'blockers' => [
                ['table' => 'student_grades', 'fk' => 'course_id', 'label' => 'درجات'],
                ['table' => 'grade_logs', 'fk' => 'course_id', 'label' => 'سجلات تعديل الدرجات'],
                ['table' => 'course_books', 'fk' => 'course_id', 'label' => 'كتب المقرر'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل المقرر'],
        ],
        'users' => [
            'label' => 'الحساب',
            'table' => 'users',
            'blockers' => [
                ['table' => 'system_audit_trails', 'fk' => 'user_id', 'label' => 'سجلات تدقيق'],
                ['table' => 'grade_logs', 'fk' => 'user_id', 'label' => 'سجلات تعديل الدرجات'],
                ['table' => 'request_discussions', 'fk' => 'user_id', 'label' => 'رسائل نقاش الطلبات'],
                ['table' => 'report_runs', 'fk' => 'user_id', 'label' => 'سجل تشغيل وتصدير التقارير'],
                ['table' => 'videos', 'fk' => 'uploaded_by', 'label' => 'فيديوهات رفعها'],
                ['table' => 'teacher_visits', 'fk' => 'created_by', 'label' => 'تقارير توجيه سجلها'],
                ['table' => 'staff_tasks', 'fk' => 'created_by', 'label' => 'مهام أضافها'],
                ['table' => 'staff_tasks', 'fk' => 'assignee_id', 'label' => 'مهام مسندة إليه'],
                ['table' => 'warehouse_permits', 'fk' => 'created_by', 'label' => 'أذونات مخازن سجلها'],
                ['table' => 'warehouse_counts', 'fk' => 'created_by', 'label' => 'عمليات جرد بدأها'],
                ['table' => 'digital_books', 'fk' => 'uploaded_by', 'label' => 'كتب رقمية رفعها'],
                ['table' => 'digital_books', 'fk' => 'approved_by', 'label' => 'كتب رقمية اعتمدها'],
                ['table' => 'digital_book_accesses', 'fk' => 'user_id', 'label' => 'وثائق فتحها في المكتبة'],
                ['table' => 'video_comments', 'fk' => 'user_id', 'label' => 'تعليقات على الفيديوهات'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل الحساب بدل حذفه'],
        ],
        'branches' => [
            'label' => 'الفرع',
            'table' => 'branches',
            'blockers' => [
                ['table' => 'system_audit_trails', 'fk' => 'branch_id', 'label' => 'سجلات تدقيق'],
                ['table' => 'students', 'fk' => 'branch_id', 'label' => 'طلاب'],
                ['table' => 'student_enrollments', 'fk' => 'branch_id', 'label' => 'سجلات قيد سنوي'],
                ['table' => 'mark_sheets', 'fk' => 'branch_id', 'label' => 'كشوف درجات'],
                ['table' => 'exam_halls', 'fk' => 'branch_id', 'label' => 'قاعات امتحان'],
                ['table' => 'exam_committees', 'fk' => 'branch_id', 'label' => 'لجان امتحان'],
                ['table' => 'grade_logs', 'fk' => 'branch_id', 'label' => 'سجلات تعديل الدرجات'],
                ['table' => 'student_attendance', 'fk' => 'branch_id', 'label' => 'سجلات حضور وغياب'],
                ['table' => 'attendance_warning_notices', 'fk' => 'branch_id', 'label' => 'إنذارات غياب'],
                ['table' => 'branch_contracts', 'fk' => 'branch_id', 'label' => 'عقود'],
                ['table' => 'branch_requests', 'fk' => 'branch_id', 'label' => 'طلبات الفرع'],
                ['table' => 'branch_assessments', 'fk' => 'branch_id', 'label' => 'تقييمات'],
                ['table' => 'field_inspections', 'fk' => 'branch_id', 'label' => 'زيارات تفتيش'],
                ['table' => 'document_verifications', 'fk' => 'branch_id', 'label' => 'وثائق صادرة'],
                ['table' => 'circular_recipients', 'fk' => 'branch_id', 'label' => 'تعاميم مستلمة'],
                // feature 008: aggregate_slices / result_aggregates / subject_result_aggregates are DERIVED and rebuildable
                // (never a blocker); the periodic report is a record the branch submitted.
                ['table' => 'periodic_branch_reports', 'fk' => 'branch_id', 'label' => 'تقارير دورية للفرع'],
                ['table' => 'textbook_issues', 'fk' => 'branch_id', 'label' => 'أذونات صرف كتب'],
                ['table' => 'textbook_movements', 'fk' => 'branch_id', 'label' => 'حركات مخزن الكتب'],
                ['table' => 'staff_tasks', 'fk' => 'branch_id', 'label' => 'مهام الفرع'],
                ['table' => 'warehouse_permits', 'fk' => 'branch_id', 'label' => 'أذونات مخزن الفرع'],
                ['table' => 'warehouse_permits', 'fk' => 'to_branch_id', 'label' => 'تحويلات إلى مخزن الفرع'],
                ['table' => 'warehouse_counts', 'fk' => 'branch_id', 'label' => 'جرد مخزن الفرع'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'إغلاق الفرع بدل حذفه'],
        ],
        'branch_classes' => [
            'label' => 'الفصل',
            'table' => 'branch_classes',
            'blockers' => [],
            'blocker_columns' => [
                ['column' => 'current_students', 'label' => 'طلاب مقيدون حالياً'],
            ],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل الفصل'],
        ],
        'subjects' => [
            'label' => 'المقرر',
            'table' => 'subjects',
            'blockers' => [
                ['table' => 'courses', 'fk' => 'subject_id', 'label' => 'مقررات مرتبطة بالكتالوج'],
                ['table' => 'subject_year_names', 'fk' => 'subject_id', 'label' => 'أسماء المقرر في الأعوام'],
                ['table' => 'subjects', 'fk' => 'equivalent_subject_id', 'label' => 'مقررات مكافئة له'],
                ['table' => 'mark_sheets', 'fk' => 'subject_id', 'label' => 'كشوف درجات'],
                ['table' => 'exam_committees', 'fk' => 'subject_id', 'label' => 'لجان تصحيح'],
                ['table' => 'textbooks', 'fk' => 'subject_id', 'label' => 'كتب مدرسية'],
                ['table' => 'videos', 'fk' => 'subject_id', 'label' => 'فيديوهات'],
                ['table' => 'digital_books', 'fk' => 'subject_id', 'label' => 'كتب رقمية'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل المقرر بدل حذفه'],
        ],
        // feature 004: an enrollment that owns marks or seat numbers is never deleted (voiding is the only path)
        'student_enrollments' => [
            'label' => 'سجل القيد السنوي',
            'table' => 'student_enrollments',
            'blockers' => [
                ['table' => 'marks', 'fk' => 'enrollment_id', 'label' => 'درجات مرصودة'],
                ['table' => 'seat_numbers', 'fk' => 'enrollment_id', 'label' => 'أرقام جلوس'],
                ['table' => 'exam_seatings', 'fk' => 'enrollment_id', 'label' => 'أماكن في قاعات الامتحان'],
                ['table' => 'confidential_numbers', 'fk' => 'enrollment_id', 'label' => 'أرقام سرية'],
                // feature 005: derived results, appeals and rollover items point at the enrollment
                ['table' => 'enrollment_results', 'fk' => 'enrollment_id', 'label' => 'نتائج سنوية'],
                ['table' => 'subject_results', 'fk' => 'enrollment_id', 'label' => 'نتائج مقررات'],
                ['table' => 'appeals', 'fk' => 'enrollment_id', 'label' => 'طعون'],
                ['table' => 'rollover_items', 'fk' => 'source_enrollment_id', 'label' => 'بنود ترحيل سنوي'],
                // feature 007: official-vs-computed discrepancies of an imported year
                ['table' => 'import_discrepancies', 'fk' => 'student_enrollment_id', 'label' => 'فروق نتائج مستوردة'],
                // feature 006: an enrollment that has an archived official document is never deleted
                ['table' => 'issued_documents', 'fk' => 'enrollment_id', 'label' => 'وثائق رسمية مؤرشفة'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'void', 'label' => 'إلغاء سجل القيد مع ذكر السبب بدل حذفه'],
        ],
        // feature 007: an import batch with any staged row, issue or live record is never deleted (roll it back instead)
        'import_batches' => [
            'label' => 'دفعة الاستيراد',
            'table' => 'import_batches',
            'blockers' => [
                ['table' => 'import_rows', 'fk' => 'import_batch_id', 'label' => 'صفوف مرحّلة'],
                ['table' => 'import_issues', 'fk' => 'import_batch_id', 'label' => 'ملاحظات تحقق'],
                ['table' => 'import_discrepancies', 'fk' => 'import_batch_id', 'label' => 'فروق نتائج'],
                ['table' => 'import_field_changes', 'fk' => 'import_batch_id', 'label' => 'تعديلات حقول'],
                ['table' => 'legacy_study_numbers', 'fk' => 'import_batch_id', 'label' => 'أرقام قيد قديمة'],
                ['table' => 'students', 'fk' => 'import_batch_id', 'label' => 'طلبة مستوردون'],
                ['table' => 'student_enrollments', 'fk' => 'import_batch_id', 'label' => 'قيود مستوردة'],
                ['table' => 'mark_sheets', 'fk' => 'import_batch_id', 'label' => 'كشوف درجات مستوردة'],
                ['table' => 'marks', 'fk' => 'import_batch_id', 'label' => 'درجات مستوردة'],
                ['table' => 'enrollment_results', 'fk' => 'import_batch_id', 'label' => 'نتائج مستوردة'],
                ['table' => 'subject_results', 'fk' => 'import_batch_id', 'label' => 'نتائج مقررات مستوردة'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'rollback', 'label' => 'التراجع عن الدفعة بسبب مكتوب بدل حذفها'],
        ],
        // feature 006: an issued document is never deleted; revoking or re-issuing is the only path (the archive is append-only)
        'issued_documents' => [
            'label' => 'الوثيقة الرسمية الصادرة',
            'table' => 'issued_documents',
            'blockers' => [
                ['table' => 'issued_document_snapshots', 'fk' => 'issued_document_id', 'label' => 'لقطة أرشيفية'],
                ['table' => 'issued_document_events', 'fk' => 'issued_document_id', 'label' => 'أحداث الوثيقة'],
            ],
            'blocker_columns' => [
                ['column' => 'file_sha256', 'label' => 'ملف مؤرشف'],
                ['column' => 'serial_no', 'label' => 'رقم تسلسلي مستهلك'],
            ],
            'alternative' => ['action' => 'revoke', 'label' => 'إلغاء الوثيقة مع ذكر السبب بدل حذفها'],
        ],
        'rule_sets' => [
            'label' => 'حزمة قواعد التقويم',
            'table' => 'rule_sets',
            'blockers' => [
                ['table' => 'rule_set_versions', 'fk' => 'rule_set_id', 'label' => 'إصدارات قواعد'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'withdraw', 'label' => 'سحب الإصدار غير المستعمل إلى مسودة بدل حذف الحزمة'],
        ],
    ],
];
