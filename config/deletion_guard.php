<?php

/*
 | DeletionGuard registry (feature 001). Features 003-007 only APPEND rows here
 | (student_enrollments, rule_sets, subjects, mark_sheets, marks, enrollment_results,
 | issued_documents, legacy_study_numbers).
 |
 | blockers:         {table, fk, label, [where]} - rows in `table` whose `fk` points at the entity
 | blocker_columns:  {column, label}             - non-empty columns on the entity row itself
 | alternative:      what to do instead of deleting
 | Skeleton: verified and completed in the US2 phase (T045).
 */
return [
    'entities' => [
        'students' => [
            'table' => 'students',
            'blockers' => [
                ['table' => 'student_grades', 'fk' => 'student_id', 'label' => 'درجات'],
                ['table' => 'grade_logs', 'fk' => 'student_id', 'label' => 'سجلات تعديل الدرجات'],
                ['table' => 'student_attendance', 'fk' => 'student_id', 'label' => 'حضور وغياب'],
                ['table' => 'student_transfers', 'fk' => 'student_id', 'label' => 'تحويلات'],
                ['table' => 'enrollment_status_requests', 'fk' => 'student_id', 'label' => 'طلبات حالة القيد'],
                ['table' => 'study_type_change_requests', 'fk' => 'student_id', 'label' => 'طلبات صفة القيد'],
                ['table' => 'document_verifications', 'fk' => 'student_id', 'label' => 'وثائق صادرة'],
            ],
            'blocker_columns' => [
                ['column' => 'academic_number', 'label' => 'رقم قيد رسمي'],
            ],
            'alternative' => ['action' => 'archive', 'label' => 'أرشفة الطالب', 'endpoint' => 'POST /students/{id}/archive'],
        ],
        'academic_years' => [
            'table' => 'academic_years',
            'blockers' => [
                ['table' => 'grade_batches', 'fk' => 'academic_year_id', 'label' => 'دفعات درجات'],
                ['table' => 'students', 'fk' => 'enrolled_academic_year_id', 'label' => 'طلاب مقيدون'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'إغلاق السنة الدراسية بدل حذفها'],
        ],
        'study_years' => [
            'table' => 'study_years',
            'blockers' => [
                ['table' => 'courses', 'fk' => 'study_year_id', 'label' => 'مقررات'],
                ['table' => 'students', 'fk' => 'current_study_year_id', 'label' => 'طلاب'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل السنة الدراسية'],
        ],
        'departments' => [
            'table' => 'departments',
            'blockers' => [
                ['table' => 'courses', 'fk' => 'department_id', 'label' => 'مقررات'],
                ['table' => 'students', 'fk' => 'department_id', 'label' => 'طلاب'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل القسم'],
        ],
        'courses' => [
            'table' => 'courses',
            'blockers' => [
                ['table' => 'student_grades', 'fk' => 'course_id', 'label' => 'درجات'],
                ['table' => 'grade_logs', 'fk' => 'course_id', 'label' => 'سجلات تعديل الدرجات'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل المقرر'],
        ],
        'users' => [
            'table' => 'users',
            'blockers' => [
                ['table' => 'system_audit_trails', 'fk' => 'user_id', 'label' => 'سجلات تدقيق'],
                ['table' => 'grade_logs', 'fk' => 'user_id', 'label' => 'سجلات تعديل الدرجات'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل الحساب بدل حذفه'],
        ],
        'branches' => [
            'table' => 'branches',
            'blockers' => [
                ['table' => 'system_audit_trails', 'fk' => 'branch_id', 'label' => 'سجلات تدقيق'],
                ['table' => 'students', 'fk' => 'branch_id', 'label' => 'طلاب'],
                ['table' => 'grade_logs', 'fk' => 'branch_id', 'label' => 'سجلات تعديل الدرجات'],
            ],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'إغلاق الفرع بدل حذفه'],
        ],
        'branch_classes' => [
            'table' => 'branch_classes',
            'blockers' => [],
            'blocker_columns' => [],
            'alternative' => ['action' => 'deactivate', 'label' => 'تعطيل الفصل'],
        ],
    ],
];
