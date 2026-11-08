<?php

use App\Services\AdminRequests\Handlers\CoreDataChangeHandler;
use App\Services\AdminRequests\Handlers\DecisionCorrectionHandler;
use App\Services\AdminRequests\Handlers\DecisionOnlyHandler;
use App\Services\AdminRequests\Handlers\ExceptionalRegistrationHandler;
use App\Services\AdminRequests\Handlers\EnrollmentChangeHandler;
use App\Services\AdminRequests\Handlers\GradeUnlockHandler;
use App\Services\AdminRequests\Handlers\NullHandler;

/*
 | Administrative request type registry (feature 002, contracts/admin-request-types.md).
 | Adding a type = one entry here + one handler class (no migration, no list-UI change).
 |
 |  decide_permission : permission needed to decide the type (a type owned by another feature names ITS permission;
 |                      the registry never requires that permission to exist at boot - 004/005 create theirs).
 |  handler           : class implementing App\Services\AdminRequests\Handlers\RequestHandler.
 |  workflow_managed  : true = rows are inserted already decided by DecisionIssuer (no /decide endpoint).
 |  enabled_in_ui     : false = placeholder owned by a later feature.
 |
 | Registration types use ExceptionalRegistrationHandler (US3). EXCEPTIONAL_YEAR and DECISION_CORRECTION have their own
 | handlers (US4, T065): the first is decision-only (005 consumes the effect), the second refuses a correction whose
 | target decision does not exist.
 */
return [
    'types' => [
        'AGE_EXCEPTION' => [
            'label' => 'سن خارج المسموح',
            'decide_permission' => 'admin_requests.decide.age_exception',
            'handler' => ExceptionalRegistrationHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد طلب سن استثنائي|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.{academic_number_sentence}', 'rejected' => 'رفض طلب سن استثنائي|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'GRADE_LEVEL_ENROLLMENT' => [
            'label' => 'تسجيل في الصف الثاني/الثالث',
            'decide_permission' => 'admin_requests.decide.grade_level',
            'handler' => ExceptionalRegistrationHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد طلب تسجيل في صف متقدم|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.{academic_number_sentence}', 'rejected' => 'رفض طلب تسجيل في صف متقدم|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'LATE_REGISTRATION' => [
            'label' => 'تسجيل متأخر (الصف الأول)',
            'decide_permission' => 'admin_requests.decide.late_registration',
            'handler' => ExceptionalRegistrationHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد طلب تسجيل متأخر|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.{academic_number_sentence}', 'rejected' => 'رفض طلب تسجيل متأخر|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'NON_LIBYAN_REGISTRATION' => [
            'label' => 'تسجيل طالب غير ليبي',
            'decide_permission' => 'admin_requests.decide.non_libyan',
            'handler' => ExceptionalRegistrationHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد تسجيل طالب غير ليبي|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.{academic_number_sentence}', 'rejected' => 'رفض تسجيل طالب غير ليبي|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'LEGACY_REGISTRATION_REVIEW' => [
            'label' => 'مراجعة ملف تسجيل قائم',
            'decide_permission' => 'admin_requests.decide.non_libyan',
            'handler' => ExceptionalRegistrationHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'اعتماد ملف تسجيل|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.{academic_number_sentence}', 'rejected' => 'رفض ملف تسجيل|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'CORE_DATA_CHANGE' => [
            'label' => 'تعديل بيانات أساسية',
            'decide_permission' => 'admin_requests.decide.core_data_change',
            'handler' => CoreDataChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد تعديل بيانات أساسية|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.', 'rejected' => 'رفض تعديل بيانات أساسية|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'ENROLLMENT_TYPE_CHANGE' => [
            'label' => 'تغيير صفة القيد (نظامي/انتساب)',
            'decide_permission' => 'admin_requests.decide.enrollment_type_change',
            'handler' => DecisionOnlyHandler::class,
            'requires_student' => true,
            'workflow_managed' => true,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'قرار تغيير صفة القيد|صدر القرار {decision_no} بالموافقة.', 'rejected' => 'قرار تغيير صفة القيد|صدر القرار {decision_no} بعدم الموافقة: {notes}'],
        ],
        'ENROLLMENT_STATUS_CHANGE' => [
            'label' => 'تغيير حالة القيد (إيقاف/تجديد)',
            'decide_permission' => 'admin_requests.decide.enrollment_status_change',
            'handler' => DecisionOnlyHandler::class,
            'requires_student' => true,
            'workflow_managed' => true,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'قرار تغيير حالة القيد|صدر القرار {decision_no} بالموافقة.', 'rejected' => 'قرار تغيير حالة القيد|صدر القرار {decision_no} بعدم الموافقة: {notes}'],
        ],
        'TRANSFER' => [
            'label' => 'نقل طالب بين المعاهد',
            'decide_permission' => 'admin_requests.decide.transfer',
            'handler' => DecisionOnlyHandler::class,
            'requires_student' => true,
            'workflow_managed' => true,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'قرار نقل طالب|صدر القرار {decision_no} بالموافقة على النقل.', 'rejected' => 'قرار نقل طالب|صدر القرار {decision_no} بعدم الموافقة على النقل: {notes}'],
        ],
        'EXCEPTIONAL_YEAR' => [
            'label' => 'سنة استثنائية',
            'decide_permission' => 'admin_requests.decide.exceptional_year',
            'handler' => EnrollmentChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'اعتماد سنة استثنائية|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}.', 'rejected' => 'رفض سنة استثنائية|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'DECISION_CORRECTION' => [
            'label' => 'تصحيح قرار سابق',
            'decide_permission' => 'admin_requests.decide.core_data_change',
            'handler' => DecisionCorrectionHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => true,
            'notice' => ['approved' => 'تصحيح قرار سابق|صدر القرار {decision_no} بتصحيح قرار سابق.', 'rejected' => 'رفض تصحيح قرار|لم يُعتمد طلب التصحيح ({request_no}): {notes}'],
        ],

        // Types owned by later features; they decide with THEIR permission. GRADE_UNLOCK (004 US5) has its handler; RESULTS_APPROVAL (005) is a placeholder; EXCEPTIONAL_YEAR and the four enrollment-change types mirror their decision onto enrollment_change_requests through EnrollmentChangeHandler (005 US5/US6).
        'GRADE_UNLOCK' => [
            'label' => 'فك اعتماد درجات',
            'decide_permission' => 'marks.unlock_decide',
            'handler' => GradeUnlockHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'فك اعتماد درجة|تمت الموافقة على طلب فك الاعتماد ({request_no}) بالقرار {decision_no}. يمكنكم تعديل الدرجة ثم إعادة الاعتماد.', 'rejected' => 'رفض فك اعتماد درجة|لم تتم الموافقة على طلب فك الاعتماد ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'RESULTS_APPROVAL' => [
            'label' => 'اعتماد النتائج',
            'decide_permission' => 'results.approve_release',
            'handler' => NullHandler::class,
            'requires_student' => false,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => '', 'rejected' => ''],
        ],
        'ENROLLMENT_SUSPENSION' => [
            'label' => 'إيقاف قيد',
            'decide_permission' => 'enrollment_changes.decide',
            'handler' => EnrollmentChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'اعتماد إيقاف قيد|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}. يعتمد رئيس الدراسة والامتحانات الإيقاف نهائياً من شاشة طلبات تغيير القيد.', 'rejected' => 'رفض إيقاف قيد|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'ENROLLMENT_RESUME' => [
            'label' => 'استئناف قيد',
            'decide_permission' => 'enrollment_changes.decide',
            'handler' => EnrollmentChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'اعتماد استئناف قيد|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}. يُنفَّذ الاستئناف من شاشة طلبات تغيير القيد.', 'rejected' => 'رفض استئناف قيد|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'FILE_WITHDRAWAL' => [
            'label' => 'سحب ملف',
            'decide_permission' => 'enrollment_changes.decide',
            'handler' => EnrollmentChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'اعتماد سحب ملف|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}. يُنفَّذ السحب من شاشة طلبات تغيير القيد.', 'rejected' => 'رفض سحب ملف|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
        'NEXT_YEAR_TYPE_CHANGE' => [
            'label' => 'تغيير صفة القيد للعام القادم',
            'decide_permission' => 'enrollment_changes.decide',
            'handler' => EnrollmentChangeHandler::class,
            'requires_student' => true,
            'workflow_managed' => false,
            'enabled_in_ui' => false,
            'notice' => ['approved' => 'اعتماد تغيير صفة القيد|تمت الموافقة على الطلب ({request_no}) بالقرار {decision_no}. يُنفَّذ التغيير من شاشة طلبات تغيير القيد.', 'rejected' => 'رفض تغيير صفة القيد|لم تتم الموافقة على الطلب ({request_no}) بالقرار {decision_no}: {notes}'],
        ],
    ],
];
