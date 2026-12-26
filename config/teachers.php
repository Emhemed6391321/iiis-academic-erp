<?php

/* Feature 010 (teachers affairs): stored codes and their Arabic labels. A label may change freely; a code never does. */
return [
    // contract item 3: a technical visit is about a teacher, a field visit about the institute
    'visit_kinds' => ['TECHNICAL' => 'توجيه فني', 'FIELD' => 'توجيه ميداني'],
    'visit_ratings' => ['EXCELLENT' => 'ممتاز', 'VERY_GOOD' => 'جيد جداً', 'GOOD' => 'جيد', 'FOLLOW_UP' => 'يحتاج إلى متابعة'],

    'job_titles' => [
        'TEACHER' => 'معلم', 'SENIOR_TEACHER' => 'معلم أول', 'SUPERVISOR' => 'مشرف', 'COORDINATOR' => 'منسق',
        'ADMINISTRATOR' => 'إداري', 'DEPUTY' => 'وكيل', 'DIRECTOR' => 'مدير',
    ],
    'contract_types' => ['APPOINTED' => 'تعيين', 'CONTRACT' => 'عقد', 'SECONDED' => 'ندب', 'VOLUNTEER' => 'تطوع'],
    'genders' => ['MALE' => 'ذكر', 'FEMALE' => 'أنثى'],
    'marital_statuses' => ['SINGLE' => 'أعزب / عزباء', 'MARRIED' => 'متزوج / متزوجة', 'DIVORCED' => 'مطلق / مطلقة', 'WIDOWED' => 'أرمل / أرملة'],
    'statuses' => ['ACTIVE' => 'على رأس العمل', 'ENDED' => 'منتهية خدمته'],
    'end_reasons' => [
        'RESIGNATION' => 'استقالة', 'CONTRACT_END' => 'انتهاء العقد', 'RETIREMENT' => 'تقاعد', 'OUTSIDE_TRANSFER' => 'نقل خارج المعهد',
        'DEATH' => 'وفاة', 'OTHER' => 'سبب آخر',
    ],
    // highest first: the reports take the first level found as the teacher's highest degree
    'degree_levels' => [
        'DOCTORATE' => 'دكتوراه', 'MASTER' => 'ماجستير', 'HIGHER_DIPLOMA' => 'دبلوم عالٍ', 'BACHELOR' => 'بكالوريوس / ليسانس',
        'DIPLOMA' => 'دبلوم متوسط', 'SECONDARY' => 'ثانوية', 'IJAZA' => 'إجازة شرعية', 'OTHER' => 'أخرى',
    ],
    'document_types' => [
        'IDENTITY' => 'إثبات الهوية', 'CV' => 'السيرة الذاتية', 'DEGREE' => 'المؤهل العلمي', 'CONTRACT' => 'قرار التعيين أو العقد',
        'EXPERIENCE' => 'شهادة خبرة', 'COURSE' => 'شهادة دورة تدريبية', 'OTHER' => 'أخرى',
    ],
    'note_kinds' => ['POSITIVE' => 'إيجابية', 'NEGATIVE' => 'سلبية', 'GENERAL' => 'عامة'],
    'class_genders' => ['MALE' => 'ذكور', 'FEMALE' => 'إناث', 'MIXED' => 'مختلط'],
    'movement_types' => ['TRANSFER' => 'نقل', 'ADDITIONAL' => 'تكليف في فرع إضافي', 'END_ADDITIONAL' => 'إنهاء تكليف إضافي'],
    'movement_statuses' => [
        'PENDING_CENTRAL' => 'بانتظار الإدارة العامة', 'PENDING_RECEIVER' => 'بانتظار الفرع المستقبل', 'COMPLETED' => 'منفذ',
        'REJECTED_CENTRAL' => 'رفضته الإدارة العامة', 'REJECTED_RECEIVER' => 'رفضه الفرع المستقبل', 'CANCELLED' => 'ملغى',
    ],
    'attendance_statuses' => [
        'PRESENT' => 'حاضر', 'LATE' => 'متأخر', 'ABSENT' => 'غائب', 'EXCUSED' => 'غائب بعذر', 'LEAVE' => 'إجازة', 'MISSION' => 'مهمة رسمية',
    ],
    // with one of these the teacher's lessons of the day need a substitute
    'away_statuses' => ['ABSENT', 'EXCUSED', 'LEAVE', 'MISSION'],
    'substitution_statuses' => ['ASSIGNED' => 'مكلف', 'DONE' => 'نُفذت', 'NOT_DONE' => 'لم تُنفذ', 'CANCELLED' => 'ملغى'],
    'weekdays' => [0 => 'الأحد', 1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت'],
];
