<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\HQDashboardController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentFileController;
use App\Http\Controllers\Api\FastGradeEntryController;
use App\Http\Controllers\Api\PermissionMatrixController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\ExamApprovalController;
use App\Http\Controllers\Api\TranscriptEngineController;
use App\Http\Controllers\Api\BranchOperationsController;
use App\Http\Controllers\Api\StudentRegistryReportController;
use App\Http\Controllers\Api\StudentAttendanceController;

// ============================================================
// 🔓 Public API Routes — لا تتطلب مصادقة
// ============================================================

Route::prefix('v1')->middleware('throttle:30,1')->group(function () {
    // مسار التحقق من صحة الوثائق الرسمية (عام - بدون تسجيل دخول)
    Route::get('/verify/{uuid}', [\App\Http\Controllers\PublicVerificationController::class, 'show'])->middleware('throttle:verify-global');

    // استقبال أخطاء الواجهة الأمامية (يُسمح دون مصادقة لضمان التسجيل دائماً)
    Route::post('/system-errors/report-js', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'reportJs']);

    // نماذج استيراد البيانات القياسية المعتمدة (قوالب إكسل و CSV عامة لا تحتوي بيانات خاصة)
    Route::get('/branches/sample-template-xlsx', [BranchOperationsController::class, 'downloadBranchesSampleXlsx']);
    Route::get('/students/sample-template', [StudentController::class, 'downloadSampleTemplate']);
    Route::get('/students/sample-template-xlsx', [StudentController::class, 'downloadSampleXlsx']);
    Route::get('/students/sample-template-csv', [StudentController::class, 'downloadSampleCsv']);
});

// ============================================================
// 🔒 Protected API Routes — تتطلب مصادقة (auth middleware)
// ============================================================

// MED-7: Rate limiting — 60 requests per minute for all authenticated routes
Route::prefix('v1')->middleware(['auth', 'force.password_change', 'throttle:60,1'])->group(function () {

    // 0. Central Auth & User Context Payload for RBAC & SPA State
    Route::get('/auth/me', [\App\Http\Controllers\Api\UserProfileController::class, 'me']);

    // 0b. Secure File Vault Signed Download
    Route::get('/secure-vault/download', [\App\Http\Controllers\Api\SecureVaultDownloadController::class, 'download'])->withoutMiddleware('throttle:60,1')->middleware(['throttle:vault-download', 'permission:students.view|reports.print_official'])->name('secure.vault.download');

    // 1. HQ Central Command & Dashboard
    Route::get('/hq/dashboard', [HQDashboardController::class, 'getSummary'])->middleware('permission:branches.view|windows.view');

    // 2. Permission Matrix Module
    Route::get('/permissions/matrix', [PermissionMatrixController::class, 'getMatrix'])->middleware('permission:permissions.manage|MANAGE_ROLES');
    Route::post('/permissions/toggle', [PermissionMatrixController::class, 'toggleRolePermission'])->middleware('permission:permissions.manage|MANAGE_ROLES');
    Route::put('/permissions/roles/{role}/title', [PermissionMatrixController::class, 'updateRoleTitle'])->middleware('permission:permissions.manage|MANAGE_ROLES');

    // 2b. Module on/off switches (الوحدات المقفلة "قريباً") — القراءة لكل مستخدم والتعديل للمدير العام
    Route::get('/modules/states', [\App\Http\Controllers\Api\ModuleStateController::class, 'index']);
    Route::post('/modules/states', [\App\Http\Controllers\Api\ModuleStateController::class, 'update']);

    // 3. Central Student Registry & Official Documentation Engine (سجل الطلاب العام والخدمات المستندية الرسمية)
    Route::get('/students/registry', [StudentRegistryReportController::class, 'index'])->middleware('permission:students.view');
    Route::get('/students/registry/export', [StudentRegistryReportController::class, 'exportRegistry'])->middleware('permission:students.view');
    Route::get('/students/registry/official', [StudentRegistryReportController::class, 'officialRegistry'])->middleware('permission:students.view');
    // يجب أن يسبق مسار {student} أدناه لئلا يُفسَّر "form-options" كمعرّف طالب
    Route::get('/students/form-options', [StudentController::class, 'formOptions'])->middleware('permission:students.view|students.create');
    Route::get('/students/{student}/confidential-report', [StudentRegistryReportController::class, 'getConfidentialReport'])->middleware('permission:reports.print_official');
    Route::get('/students/{student}/certificates/enrollment', [StudentRegistryReportController::class, 'getEnrollmentCertificate'])->middleware('permission:reports.print_official');
    Route::get('/students/{student}/certificates/conduct', [StudentRegistryReportController::class, 'getGoodConductCertificate'])->middleware('permission:reports.print_official');

    // Shielded Documentation & Examination Routes (حجب الاستدعاء المباشر لوحدات قريباً وفق البند 15 و 16)
    Route::middleware(\App\Http\Middleware\ShieldedFeatureMiddleware::class)->group(function () {
        Route::get('/students/{student}/transcript', [\App\Http\Controllers\Api\TranscriptEngineController::class, 'generate'])->middleware('module.closed:transcripts')->middleware('permission:reports.print_official');
        Route::get('/transcripts/students/{student}', [\App\Http\Controllers\Api\TranscriptEngineController::class, 'generate'])->middleware('module.closed:transcripts')->middleware('permission:reports.print_official');
        Route::get('/exams/pending-batches', [\App\Http\Controllers\Api\ExamApprovalController::class, 'getPendingBatches'])->middleware('module.closed:grading')->middleware('permission:grades.approve_hq');
        Route::post('/exams/batches/{batch}/reject', [\App\Http\Controllers\Api\ExamApprovalController::class, 'rejectBatch'])->middleware('module.closed:grading')->middleware('permission:grades.approve_hq');
    });

    // 3a. Central Student Attendance & Departure Hub (وحدة حضور وانصراف الطلاب المركزية)
    Route::prefix('attendance')->group(function () {
        Route::get('/sheet', [StudentAttendanceController::class, 'getDailySheet'])->middleware('permission:attendance.view');
        Route::post('/batch-save', [StudentAttendanceController::class, 'batchSave'])->middleware('permission:attendance.record');
        Route::post('/single-record/{student}', [StudentAttendanceController::class, 'singleRecord'])->middleware('permission:attendance.record');
        Route::post('/batch-departure', [StudentAttendanceController::class, 'batchDeparture'])->middleware('permission:attendance.record');
        Route::get('/student/{student}', [StudentAttendanceController::class, 'getStudentAttendanceHistory'])->middleware('permission:attendance.view');
        Route::get('/dashboard-stats', [StudentAttendanceController::class, 'getDashboardStats'])->middleware('permission:attendance.view');
        Route::get('/at-risk-students', [StudentAttendanceController::class, 'getAtRiskStudents'])->middleware('permission:attendance.view');
        Route::post('/issue-warning/{student}', [StudentAttendanceController::class, 'issueWarningNotice'])->middleware('permission:attendance.reports');
        Route::get('/reports', [StudentAttendanceController::class, 'getOfficialAttendanceReport'])->middleware('permission:attendance.view');
        Route::post('/scan', [StudentAttendanceController::class, 'scanQrOrBarcode'])->middleware('permission:attendance.record');
        Route::post('/early-permission/{student}', [StudentAttendanceController::class, 'issueEarlyDeparturePermission'])->middleware('permission:attendance.record');
        Route::post('/biometric-sync', [StudentAttendanceController::class, 'syncBiometricLogs'])->middleware('permission:attendance.record');
        Route::post('/batch-sync', [StudentAttendanceController::class, 'batchSync'])->middleware('permission:attendance.record');
        Route::post('/sync', [StudentAttendanceController::class, 'sync'])->middleware('permission:attendance.record');
    });

    // 3b. Student Affairs & Lifecycle (List + Register + Batch Import + Card + HQ Workflow)
    Route::get('/students', [StudentController::class, 'index'])->middleware('permission:students.view');
    // 002: the REGISTRATION window no longer answers 403 here; a closed window routes the case to the exceptional path (RegistrationRoutingService).
    Route::post('/students', [StudentController::class, 'store'])->middleware(['academic.year.active', 'permission:students.create']);
    Route::post('/students/exceptional-registration', [\App\Http\Controllers\Api\ExceptionalRegistrationController::class, 'store'])->middleware(['academic.year.active', 'permission:students.create']);
    Route::post('/students/import-batch', [StudentController::class, 'importBatch'])->middleware(['academic.year.active', 'permission:students.create']);
    // Temporary: second- and third-year students from one Excel/CSV file, general manager only (checked in the controller).
    Route::get('/continuing-students/template', [\App\Http\Controllers\Api\ContinuingStudentImportController::class, 'template']);
    Route::post('/continuing-students/check', [\App\Http\Controllers\Api\ContinuingStudentImportController::class, 'check'])->middleware('academic.year.active');
    Route::post('/continuing-students/import', [\App\Http\Controllers\Api\ContinuingStudentImportController::class, 'import'])->middleware('academic.year.active');
    // Declared before /students/{student} so the literal path is not read as a student id.
    Route::get('/students/pending-registrations', [StudentController::class, 'pendingRegistrations'])->middleware('permission:students.approve_hq');
    Route::get('/students/non-libyan/pending', [StudentController::class, 'nonLibyanPending'])->middleware('permission:students.approve_hq');

    // 002 registration wizard: requirements as data (US2) and drafts. Literal paths, declared before /students/{student}.
    Route::get('/students/registration-requirements', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'show'])->middleware('permission:students.create|admin_settings.view');
    Route::post('/students/registration-requirements/resolve', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'resolve'])->middleware('permission:students.create');
    Route::get('/settings/registration-requirements', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'settingsShow'])->middleware('permission:admin_settings.view|admin_settings.manage');
    Route::put('/settings/registration-requirements', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'settingsUpdate'])->middleware('permission:admin_settings.manage');
    Route::get('/settings/registration-core-fields', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'coreFieldsShow'])->middleware('permission:admin_settings.view|admin_settings.manage');
    Route::put('/settings/registration-core-fields', [\App\Http\Controllers\Api\RegistrationRequirementController::class, 'coreFieldsUpdate'])->middleware('permission:admin_settings.manage');
    // US5 / T074: deadline banners (any signed-in user, branch-scoped inside the controller) and the alert settings.
    Route::get('/deadline-banners', [\App\Http\Controllers\Api\DeadlineBannerController::class, 'index']);
    Route::get('/settings/deadline-alerts', [\App\Http\Controllers\Api\DeadlineBannerController::class, 'settingsShow'])->middleware('permission:windows.view|windows.manage');
    Route::put('/settings/deadline-alerts', [\App\Http\Controllers\Api\DeadlineBannerController::class, 'settingsUpdate'])->middleware('permission:windows.manage');
    Route::get('/registration-drafts', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'index'])->middleware('permission:students.create');
    Route::post('/registration-drafts', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'store'])->middleware('permission:students.create');
    Route::get('/registration-drafts/{draft}', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'show'])->middleware('permission:students.create')->whereNumber('draft');
    Route::put('/registration-drafts/{draft}', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'update'])->middleware('permission:students.create')->whereNumber('draft');
    Route::post('/registration-drafts/{draft}/files', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'uploadFile'])->middleware('permission:students.create')->whereNumber('draft');
    Route::delete('/registration-drafts/{draft}/files/{fileId}', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'deleteFile'])->middleware('permission:students.create')->whereNumber(['draft', 'fileId']);
    Route::post('/registration-drafts/{draft}/discard', [\App\Http\Controllers\Api\RegistrationDraftController::class, 'discard'])->middleware('permission:students.create')->whereNumber('draft');

    // Branch notices: outcomes of HQ decisions on the branch's files. Each user sees only its own branch's notices.
    Route::get('/notices', [\App\Http\Controllers\Api\BranchNoticeController::class, 'index']);
    Route::post('/notices/read-all', [\App\Http\Controllers\Api\BranchNoticeController::class, 'markAllRead']);
    Route::post('/notices/{notice}/read', [\App\Http\Controllers\Api\BranchNoticeController::class, 'markRead'])->whereNumber('notice');
    Route::get('/students/{student}', [StudentController::class, 'show'])->middleware('permission:students.view');
    Route::match(['put', 'patch', 'post'], '/students/{student}', [StudentController::class, 'update'])->middleware('permission:students.create');
    Route::get('/students/{student}/card', [StudentController::class, 'getCard'])->middleware('permission:students.view');
    Route::get('/qr/document/{uuid}.svg', [\App\Http\Controllers\Api\QrController::class, 'document'])
        ->where('uuid', '[0-9a-fA-F-]{36}')->middleware('permission:students.view|reports.print_official');
    Route::post('/students/{student}/archive', [StudentController::class, 'archive'])->middleware('permission:students.archive|students.create');
    Route::post('/students/{student}/restore', [StudentController::class, 'restore'])->middleware('permission:students.archive|students.create');
    Route::delete('/students/{student}', [StudentController::class, 'destroy'])->middleware('permission:students.delete');
    Route::post('/students/{student}/resubmit-exceptional', [\App\Http\Controllers\Api\ExceptionalRegistrationController::class, 'resubmit'])->middleware('permission:students.create')->whereNumber('student');
    // US7: core-data change requests of an approved student (branch: request; the lock itself is in StudentController::update).
    Route::post('/students/{student}/core-change-requests', [\App\Http\Controllers\Api\CoreDataChangeController::class, 'store'])->middleware('permission:students.create')->whereNumber('student');
    Route::get('/students/{student}/core-change-requests', [\App\Http\Controllers\Api\CoreDataChangeController::class, 'index'])->middleware('permission:students.view')->whereNumber('student');
    Route::post('/students/{student}/submit-hq', [StudentController::class, 'submitToHq'])->middleware('permission:students.submit_hq');
    Route::post('/students/{student}/approve-hq', [StudentController::class, 'approveByHq'])->middleware('permission:students.approve_hq');
    Route::post('/students/{student}/reject-hq', [StudentController::class, 'rejectByHq'])->middleware('permission:students.approve_hq');

    // 3c. Central Excuses Management Hub
    Route::get('/excuses', [StudentFileController::class, 'getAllExcuses'])->middleware('permission:students.view');
    Route::post('/excuses/{excuse}/review', [StudentFileController::class, 'reviewExcuse'])->middleware('permission:APPROVE_STUDENT_DATA|students.approve_hq');

    // =========================================================
    // 3d. Student File Management Module — وحدة إدارة ملف الطالب
    // =========================================================
    Route::prefix('students/{student}/file')->group(function () {
        Route::get('/', [StudentFileController::class, 'show'])->middleware('permission:students.view');
        Route::get('/timeline', [StudentFileController::class, 'getTimeline'])->middleware('permission:students.view');
        Route::get('/notes', [StudentFileController::class, 'getNotes'])->middleware('permission:students.view');
        Route::post('/notes', [StudentFileController::class, 'addNote'])->middleware('permission:students.create');
        Route::get('/behaviors', [StudentFileController::class, 'getBehaviors'])->middleware('permission:students.view');
        Route::post('/behaviors', [StudentFileController::class, 'addBehavior'])->middleware('permission:students.create');
        Route::get('/excuses', [StudentFileController::class, 'getExcuses'])->middleware('permission:students.view');
        Route::post('/excuses', [StudentFileController::class, 'addExcuse'])->middleware('permission:students.create');
        Route::get('/attendance', [StudentFileController::class, 'getAttendance'])->middleware('permission:students.view');
        Route::post('/attendance', [StudentFileController::class, 'addAttendance'])->middleware('permission:attendance.record');
        Route::post('/documents', [StudentFileController::class, 'uploadDocument'])->middleware('permission:students.create');
        Route::delete('/documents/{document}', [StudentFileController::class, 'deleteDocument'])->middleware('permission:students.create|students.archive');
        Route::post('/change-status', [StudentFileController::class, 'changeStatus'])->middleware('permission:CHANGE_STUDENT_STATUS');
        Route::post('/change-study-type', [StudentFileController::class, 'changeStudyType'])->middleware('permission:CHANGE_STUDENT_STATUS');
        Route::post('/change-placement', [StudentFileController::class, 'changeAcademicPlacement'])->middleware('permission:CHANGE_STUDENT_STATUS');
        Route::get('/status-requests', [StudentFileController::class, 'getStatusRequests'])->middleware('permission:students.view');
        Route::post('/status-requests', [StudentFileController::class, 'submitStatusRequest'])->middleware('permission:students.create');
        Route::post('/approve', [StudentFileController::class, 'approveData'])->middleware('permission:APPROVE_STUDENT_DATA');
        Route::post('/revoke', [StudentFileController::class, 'revokeData'])->middleware('permission:APPROVE_STUDENT_DATA');
        Route::post('/verify', [StudentFileController::class, 'verifyData'])->middleware('permission:APPROVE_STUDENT_DATA');
        Route::post('/transfer', [StudentFileController::class, 'transferStudent'])->middleware('permission:students.transfer');
        Route::post('/send-guardian-sms', [StudentFileController::class, 'sendGuardianCredentials'])->middleware('permission:students.view');
    });

    // 4. Control & Fast Tabular Grade Entry
    // مقفل حالياً: قسم الدراسة والامتحانات والكنترول (قريباً)
    Route::middleware(\App\Http\Middleware\ShieldedFeatureMiddleware::class)->group(function () {
        Route::get('/grades/sheet', [FastGradeEntryController::class, 'getGradeSheet'])->middleware('module.closed:grading')->middleware('permission:grades.view');
        Route::post('/grades/batch-save', [FastGradeEntryController::class, 'saveBatchGrades'])->middleware('module.closed:grading')->middleware(['academic.year.active', 'permission:grades.enter_coursework|grades.enter_final']);
        Route::post('/grades/batches/{batch}/submit-hq', [FastGradeEntryController::class, 'submitBatchToHq'])->middleware('module.closed:grading')->middleware(['academic.year.active', 'permission:grades.submit_batch']);
        Route::post('/grades/batches/{batch}/approve-hq', [FastGradeEntryController::class, 'approveBatchByHq'])->middleware('module.closed:grading')->middleware('permission:grades.approve_hq');
    });

    // 5. User Management & IAM
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view|users.manage');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users.manage');
    Route::match(['put', 'patch', 'post'], '/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage');
    Route::post('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->middleware('permission:users.manage');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware(['throttle:account-admin', 'permission:users.manage']);
    // MED-7: Tighter rate limit on password reset (max 10 per minute)
    Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware(['throttle:account-admin', 'permission:users.manage']);
    Route::get('/users/{user}/permissions', [UserController::class, 'getUserPermissions'])->middleware('permission:MANAGE_USER_PERMISSIONS');
    Route::post('/users/{user}/permissions', [UserController::class, 'updateUserPermissions'])->middleware('permission:MANAGE_USER_PERMISSIONS');

    // 6. Forensic Audit Logs & Activity Monitoring
    Route::get('/audit/grade-logs', [AuditLogController::class, 'getGradeLogs'])->middleware('permission:audit.view');
    Route::get('/audit/system-trails', [AuditLogController::class, 'getSystemAuditTrails'])->middleware('permission:audit.view');
    Route::get('/audit/live-notifications', [AuditLogController::class, 'getLiveNotificationsAndAlerts'])->middleware('permission:audit.view');

    // 9. Branch Operations & Infrastructure Integration
    Route::get('/branches/overview', [BranchOperationsController::class, 'getOverview'])->middleware('permission:branches.view');
    Route::get('/branches/directory', [BranchOperationsController::class, 'getBranches'])->middleware('permission:branches.view');
    Route::post('/branches/import-excel', [BranchOperationsController::class, 'importBranchesExcel'])->middleware('permission:branches.manage');
    Route::get('/branches/requests', [BranchOperationsController::class, 'getRequests'])->middleware('permission:branches.view');
    Route::post('/branches/requests', [BranchOperationsController::class, 'storeRequest'])->middleware('permission:branches.view');
    Route::post('/branches', [BranchOperationsController::class, 'storeBranch'])->middleware('permission:branches.manage');
    Route::put('/branches/{id}', [BranchOperationsController::class, 'updateBranch'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}', [BranchOperationsController::class, 'updateBranch'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}/photos', [BranchOperationsController::class, 'uploadBranchPhoto'])->middleware('permission:branches.manage');
    Route::delete('/branches/{id}/photos/{photoIndex}', [BranchOperationsController::class, 'deleteBranchPhoto'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}/classes', [BranchOperationsController::class, 'storeBranchClass'])->middleware('permission:branches.manage');
    Route::put('/branches/{id}/classes/{classId}', [BranchOperationsController::class, 'updateBranchClass'])->middleware('permission:branches.manage');
    Route::delete('/branches/{id}/classes/{classId}', [BranchOperationsController::class, 'deleteBranchClass'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}/suspend', [BranchOperationsController::class, 'suspendBranch'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}/activate', [BranchOperationsController::class, 'activateBranch'])->middleware('permission:branches.manage');
    Route::delete('/branches/{id}', [BranchOperationsController::class, 'safeDeleteBranch'])->middleware('permission:branches.manage');
    Route::get('/branches/{id}/details', [BranchOperationsController::class, 'getBranchDetails'])->middleware('permission:branches.view');
    Route::post('/branches/{id}/assessments', [BranchOperationsController::class, 'storeAssessment'])->middleware('permission:branches.manage');
    Route::post('/branches/{id}/coordinates', [BranchOperationsController::class, 'updateCoordinates'])->middleware('permission:branches.manage');
    Route::patch('/branches/requests/{id}/status', [BranchOperationsController::class, 'updateRequestStatus'])->whereNumber('id')->middleware('permission:branches.manage');
    Route::get('/branches/contracts', [BranchOperationsController::class, 'getContracts'])->middleware('permission:branches.view');

    // 9b. Properties & Buildings Module (العقارات والمقرات)
    Route::get('/properties', [\App\Http\Controllers\Api\PropertyContractController::class, 'listProperties'])->middleware('permission:branches.view');
    Route::post('/properties', [\App\Http\Controllers\Api\PropertyContractController::class, 'storeProperty'])->middleware('permission:branches.manage');
    Route::get('/properties/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'showProperty'])->middleware('permission:branches.view');
    Route::put('/properties/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'updateProperty'])->middleware('permission:branches.manage');
    Route::delete('/properties/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'deleteProperty'])->middleware('permission:branches.manage');

    // 9c. Contracts Lifecycle & Financial Management (نظام العقود والمالية)
    Route::get('/contracts', [\App\Http\Controllers\Api\PropertyContractController::class, 'listContracts'])->middleware('permission:branches.view');
    Route::post('/contracts', [\App\Http\Controllers\Api\PropertyContractController::class, 'storeContract'])->middleware('permission:branches.manage');
    Route::get('/contracts/alerts', [\App\Http\Controllers\Api\PropertyContractController::class, 'getAlerts'])->middleware('permission:branches.view');
    Route::get('/contracts/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'showContract'])->middleware('permission:branches.view');
    Route::post('/contracts/{id}/approve', [\App\Http\Controllers\Api\PropertyContractController::class, 'approveContract'])->middleware('permission:branches.manage');
    Route::post('/contracts/{id}/suspend', [\App\Http\Controllers\Api\PropertyContractController::class, 'suspendContract'])->middleware('permission:branches.manage');
    Route::post('/contracts/{id}/activate', [\App\Http\Controllers\Api\PropertyContractController::class, 'activateContract'])->middleware('permission:branches.manage');
    Route::post('/contracts/{id}/terminate', [\App\Http\Controllers\Api\PropertyContractController::class, 'terminateContract'])->middleware('permission:branches.manage');
    Route::delete('/contracts/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'destroyContract'])->middleware('permission:branches.manage');
    Route::post('/contracts/{id}/payments', [\App\Http\Controllers\Api\PropertyContractController::class, 'recordPayment'])->middleware('permission:branches.manage');

    // 9d. Financial Statements Engine
    Route::get('/financial/property/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'getPropertyStatement'])->middleware('permission:branches.view');
    Route::get('/financial/branch/{id}', [\App\Http\Controllers\Api\PropertyContractController::class, 'getBranchStatement'])->middleware('permission:branches.view');
    Route::get('/financial/central', [\App\Http\Controllers\Api\PropertyContractController::class, 'getCentralStatement'])->middleware('permission:branches.view');

    // 10. Universal Command Palette Search (Ctrl + K)
    Route::get('/search/universal', [BranchOperationsController::class, 'universalSearch']);

    // 11. Courses & Curriculum Management
    Route::get('/courses', [\App\Http\Controllers\Api\CourseController::class, 'index'])->middleware('permission:curriculum.view');
    Route::post('/courses', [\App\Http\Controllers\Api\CourseController::class, 'store'])->middleware(['academic.year.active', 'permission:curriculum.manage']);
    Route::get('/courses/{id}', [\App\Http\Controllers\Api\CourseController::class, 'show'])->middleware('permission:curriculum.view');
    Route::post('/courses/{id}', [\App\Http\Controllers\Api\CourseController::class, 'update'])->middleware(['academic.year.active', 'permission:curriculum.manage']);
    Route::put('/courses/{id}', [\App\Http\Controllers\Api\CourseController::class, 'update'])->middleware(['academic.year.active', 'permission:curriculum.manage']);
    Route::post('/courses/{id}/book', [\App\Http\Controllers\Api\CourseController::class, 'uploadBook'])->middleware(['academic.year.active', 'permission:curriculum.manage']);
    Route::delete('/courses/{id}', [\App\Http\Controllers\Api\CourseController::class, 'destroy'])->middleware(['academic.year.active', 'permission:curriculum.manage']);

    // 12. Central Settings & Academic Calendar
    Route::get('/settings/calendar-data', [\App\Http\Controllers\Api\SettingsController::class, 'getCalendarData'])->middleware('permission:windows.view|windows.manage');
    Route::post('/settings/update-year-dates', [\App\Http\Controllers\Api\SettingsController::class, 'updateYearDates'])->middleware('permission:windows.manage');
    Route::post('/settings/calendar-event', [\App\Http\Controllers\Api\SettingsController::class, 'addCalendarEvent'])->middleware('permission:windows.manage');
    Route::delete('/settings/calendar-event/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'deleteCalendarEvent'])->middleware('permission:windows.manage');
    Route::post('/settings/schedule-event', [\App\Http\Controllers\Api\SettingsController::class, 'addScheduleEvent'])->middleware('permission:windows.manage');
    Route::delete('/settings/schedule-event/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'deleteScheduleEvent'])->middleware('permission:windows.manage');
    Route::post('/settings/set-active-year', [\App\Http\Controllers\Api\SettingsController::class, 'setActiveYear'])->middleware('permission:windows.manage');
    Route::post('/settings/create-year', [\App\Http\Controllers\Api\SettingsController::class, 'createYear'])->middleware('permission:windows.manage');
    Route::post('/settings/academic-years', [\App\Http\Controllers\Api\SettingsController::class, 'createYear'])->middleware('permission:windows.manage');
    Route::put('/settings/years/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'updateYear'])->middleware('permission:windows.manage');
    Route::get('/settings/years/{id}/inspect', [\App\Http\Controllers\Api\SettingsController::class, 'inspectYear'])->middleware('permission:windows.view|windows.manage');
    Route::delete('/settings/years/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'deleteYear'])->middleware('permission:windows.manage');

    // Academic Year Engine & Lifecycle
    Route::post('/settings/activate-year', [\App\Http\Controllers\Api\SettingsController::class, 'activateYear'])->middleware('permission:windows.manage');
    Route::post('/settings/lock-year', [\App\Http\Controllers\Api\SettingsController::class, 'lockYear'])->middleware('permission:windows.manage');
    Route::post('/settings/duplicate-courses', [\App\Http\Controllers\Api\SettingsController::class, 'duplicateCourses'])->middleware('permission:windows.manage');
    Route::get('/settings/year-status', [\App\Http\Controllers\Api\SettingsController::class, 'getYearStatus'])->middleware('permission:windows.view|windows.manage');

    // Operational Windows Engine & Branch Exceptions
    Route::get('/settings/operational-windows', [\App\Http\Controllers\Api\SettingsController::class, 'getOperationalWindows'])->middleware('permission:windows.view|windows.manage');
    Route::post('/settings/operational-windows', [\App\Http\Controllers\Api\SettingsController::class, 'saveOperationalWindow'])->middleware('permission:windows.manage');
    Route::post('/settings/operational-windows/toggle', [\App\Http\Controllers\Api\SettingsController::class, 'toggleOperationalWindow'])->middleware('permission:windows.manage');
    Route::post('/settings/operational-windows/exception', [\App\Http\Controllers\Api\SettingsController::class, 'addWindowException'])->middleware('permission:windows.grant_exception|windows.manage');
    Route::delete('/settings/operational-windows/exception/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'deleteWindowException'])->middleware('permission:windows.grant_exception|windows.manage');

    // Student Progression & Rollover Engine
    Route::post('/settings/progression/simulate', [\App\Http\Controllers\Api\SettingsController::class, 'simulateStudentProgression'])->middleware('permission:windows.manage');
    Route::post('/settings/progression/execute', [\App\Http\Controllers\Api\SettingsController::class, 'executeStudentProgression'])->middleware('permission:windows.manage');
    Route::get('/settings/progression/logs', [\App\Http\Controllers\Api\SettingsController::class, 'getRolloverLogs'])->middleware('permission:windows.view|windows.manage');

    Route::post('/settings/student-services', [\App\Http\Controllers\Api\SettingsController::class, 'saveStudentServices'])->middleware('permission:windows.manage');
    Route::post('/settings/admin-periods', [\App\Http\Controllers\Api\SettingsController::class, 'saveAdminPeriods'])->middleware('permission:windows.manage');
    Route::post('/settings/results-gateways', [\App\Http\Controllers\Api\SettingsController::class, 'updateResultsGateways'])->middleware('permission:windows.manage');
    Route::post('/settings/positions', [\App\Http\Controllers\Api\SettingsController::class, 'addPosition'])->middleware('permission:admin_settings.manage');
    Route::put('/settings/positions/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'updatePosition'])->middleware('permission:admin_settings.manage');
    Route::delete('/settings/positions/{id}', [\App\Http\Controllers\Api\SettingsController::class, 'deletePosition'])->middleware('permission:admin_settings.manage');

    // 13. Study and Examinations Department (قسم الدراسة والامتحانات)
    Route::middleware(\App\Http\Middleware\ShieldedFeatureMiddleware::class)->get('/study-and-exams/dashboard', [\App\Http\Controllers\Api\StudyAndExamsController::class, 'getDashboardData'])->middleware('module.closed:study_and_exams')->middleware('permission:grades.view');

    // 14. Student Data Quality & Deficiency Audit Hub (جودة البيانات ونواقص الطلاب)
    Route::post('/students/data-quality/audit', [\App\Http\Controllers\Api\StudentDataQualityController::class, 'auditDeficiencies'])->middleware('permission:students.view');
    Route::get('/students/data-quality/export', [\App\Http\Controllers\Api\StudentDataQualityController::class, 'exportCsv'])->middleware('permission:students.view');

    // 15. Student Administrative & Academic Workflow Center (مركز قيادة وسير عمل طلبات الطلاب)
    Route::get('/student-workflow/summary', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'getSummaryCounters'])->middleware('permission:students.view');
    Route::get('/student-workflow/requests', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'getRequests'])->middleware('permission:students.view');
    Route::post('/student-workflow/status-request/{id}/action', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'handleStatusAction'])->whereNumber('id')->middleware('permission:CHANGE_STUDENT_STATUS|students.approve_hq');
    Route::post('/student-workflow/system-request/{id}/action', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'handleSystemAction'])->whereNumber('id')->middleware('permission:CHANGE_STUDENT_STATUS|students.approve_hq');
    Route::post('/student-workflow/transfer-request/{id}/step', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'handleTransferStep'])->whereNumber('id')->middleware('permission:students.transfer');
    Route::get('/student-workflow/requests/{type}/{id}/comments', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'getComments'])->middleware('permission:students.view');
    Route::post('/student-workflow/requests/{type}/{id}/comments', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'addComment'])->middleware('permission:students.view');
    Route::get('/student-workflow/transfers/export', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'exportTransferFollowup'])->middleware('permission:students.view');
    Route::post('/student-workflow/submit', [\App\Http\Controllers\Api\StudentWorkflowController::class, 'submitBranchRequest'])->middleware('permission:students.requests.submit|CHANGE_STUDENT_STATUS');

    // 16. Central Administrative Settings & Org Structure Engine (الإعدادات الإدارية المركزية والهيكل التنظيمي)
    Route::prefix('admin/settings')->group(function () {
        Route::get('/all', [\App\Http\Controllers\Api\AdminSettingsController::class, 'getMasterSettings'])->middleware('permission:admin_settings.view|admin_settings.manage');
        Route::post('/institute-profile', [\App\Http\Controllers\Api\AdminSettingsController::class, 'updateInstituteProfile'])->middleware('permission:admin_settings.manage');
        Route::get('/appearance/preview', [\App\Http\Controllers\Api\AdminSettingsController::class, 'previewAppearance'])->middleware('permission:admin_settings.manage');
        Route::post('/appearance', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveAppearance'])->middleware('permission:admin_settings.manage');
        Route::post('/org-unit/save', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveOrgUnit'])->middleware('permission:admin_settings.manage');
        Route::delete('/org-unit/{id}', [\App\Http\Controllers\Api\AdminSettingsController::class, 'deleteOrgUnit'])->middleware('permission:admin_settings.manage');
        Route::post('/job-position/save', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveJobPosition'])->middleware('permission:admin_settings.manage');
        Route::delete('/job-position/{id}', [\App\Http\Controllers\Api\AdminSettingsController::class, 'deleteJobPosition'])->middleware('permission:admin_settings.manage');
        Route::post('/placement/save', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveEmployeePlacement'])->middleware('permission:admin_settings.manage');
        Route::delete('/placement/{id}', [\App\Http\Controllers\Api\AdminSettingsController::class, 'deleteEmployeePlacement'])->middleware('permission:admin_settings.manage');
        Route::post('/signatories/save', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveDocumentSignatories'])->middleware('permission:admin_settings.manage');
        Route::get('/admission-rules', [\App\Http\Controllers\Api\AdmissionRulesController::class, 'show'])->middleware('permission:admin_settings.view|admin_settings.manage');
        Route::post('/admission-rules', [\App\Http\Controllers\Api\AdmissionRulesController::class, 'save'])->middleware('permission:admin_settings.manage');
        Route::get('/nationalities', [\App\Http\Controllers\Api\NationalityController::class, 'index'])->middleware('permission:admin_settings.view|admin_settings.manage');
        Route::post('/nationalities', [\App\Http\Controllers\Api\NationalityController::class, 'store'])->middleware('permission:admin_settings.manage');
        Route::put('/nationalities/{nationality}', [\App\Http\Controllers\Api\NationalityController::class, 'update'])->middleware('permission:admin_settings.manage');
    });

    // Official approval path: branches submit, HQ decides (the controller also enforces HQ-only decisions).
    Route::get('/admin-requests/types', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'types'])->middleware('permission:students.view');
    Route::get('/admin-requests/central', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'central'])->middleware('permission:admin_requests.view_central');
    Route::get('/admin-requests', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'index'])->middleware('permission:students.view');
    Route::get('/admin-requests/{id}', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'show'])->whereNumber('id')->middleware('permission:students.view');
    Route::post('/admin-requests', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'store'])->middleware('permission:students.create');
    Route::post('/admin-requests/{id}/decide', [\App\Http\Controllers\Api\AdministrativeRequestController::class, 'decide'])->whereNumber('id')->middleware('permission:students.approve_hq|admin_requests.view_central');

    // Numbered decisions (US4.9/4.10): read-only. There is deliberately no PUT/PATCH/DELETE (FR-026).
    Route::get('/admin-decisions', [\App\Http\Controllers\Api\AdministrativeDecisionController::class, 'index'])->middleware('permission:students.view');
    Route::get('/admin-decisions/{number}', [\App\Http\Controllers\Api\AdministrativeDecisionController::class, 'show'])->where('number', 'AD-[0-9]{4}-[0-9]{6}')->middleware('permission:students.view');

    // =========================================================================
    // =========================================================================
    // Feature 003 (academic structure): years, subject catalogue, sections, review items. Not behind a module
    // switch (FR-074): no module.closed and no ShieldedFeatureMiddleware. Every route names its permission.
    // =========================================================================
    Route::prefix('academic')->middleware('test.gate')->group(function () {
        $years = \App\Http\Controllers\Api\Academic\AcademicYearController::class;
        $catalog = \App\Http\Controllers\Api\Academic\SubjectCatalogController::class;
        Route::get('/years', [$years, 'index'])->middleware('permission:windows.view|academic_years.manage|rules.view|enrollments.view|catalog.manage|periods.manage');
        Route::post('/years', [$years, 'store'])->middleware('permission:academic_years.manage');
        Route::patch('/years/{id}', [$years, 'update'])->whereNumber('id')->middleware('permission:academic_years.manage');
        Route::patch('/years/{id}/labels', [$years, 'labels'])->middleware('permission:academic_years.manage');
        Route::post('/years/{id}/activate', [$years, 'activate'])->middleware('permission:academic_years.manage');
        Route::post('/years/{id}/close', [$years, 'close'])->middleware('permission:academic_years.manage');
        Route::delete('/years/{id}', [$years, 'destroy'])->middleware('permission:academic_years.manage');

        Route::get('/subjects', [$catalog, 'index'])->middleware('permission:rules.view|catalog.manage');
        Route::post('/subjects', [$catalog, 'store'])->middleware('permission:catalog.manage');
        Route::patch('/subjects/{id}', [$catalog, 'update'])->middleware('permission:catalog.manage');
        Route::put('/subjects/{id}/names/{yearId}', [$catalog, 'setName'])->middleware('permission:catalog.manage');
        Route::put('/subjects/{id}/equivalent', [$catalog, 'equivalent'])->middleware('permission:catalog.manage');
        Route::get('/sections', [$catalog, 'sections'])->middleware('permission:rules.view|catalog.manage');
        Route::post('/sections', [$catalog, 'storeSection'])->middleware('permission:catalog.manage');
        Route::patch('/sections/{id}', [$catalog, 'updateSection'])->middleware('permission:catalog.manage');
        Route::get('/review-items', [$catalog, 'reviewItems'])->middleware('permission:catalog.manage|academic_years.manage|branch_exam_codes.manage');
        Route::post('/review-items/{id}/resolve', [$catalog, 'resolveReviewItem'])->middleware('permission:catalog.manage|academic_years.manage|branch_exam_codes.manage');
        Route::post('/courses/{id}/link-subject', [$catalog, 'linkCourse'])->middleware('permission:catalog.manage');

        // Light lookups for the academic screens (no dependence on curriculum.view / branches.view).
        $lookups = \App\Http\Controllers\Api\Academic\AcademicLookupController::class;
        Route::get('/study-levels', [$lookups, 'studyLevels'])->middleware('permission:catalog.manage|rules.view');
        Route::get('/branches-lookup', [$lookups, 'branches'])->middleware('permission:periods.manage|windows.grant_exception');
        Route::get('/courses-lookup', [$lookups, 'courses'])->middleware('permission:catalog.manage');

        // Branch exam center codes 201..320 (US9). Reads: branches.view|branch_exam_codes.manage.
        $examCodes = \App\Http\Controllers\Api\Academic\BranchExamCodeController::class;
        Route::get('/branch-exam-codes', [$examCodes, 'index'])->middleware('permission:branches.view|branch_exam_codes.manage');
        Route::put('/branch-exam-codes/{branchId}', [$examCodes, 'update'])->whereNumber('branchId')->middleware('permission:branch_exam_codes.manage');

        // The ten assessment periods and branch extensions (US2). Reads: windows.view|periods.manage.
        $periods = \App\Http\Controllers\Api\Academic\AssessmentPeriodController::class;
        Route::get('/years/{id}/periods', [$periods, 'index'])->whereNumber('id')->middleware('permission:windows.view|periods.manage');
        Route::put('/years/{id}/periods/{periodKey}', [$periods, 'update'])->whereNumber('id')->middleware('permission:periods.manage');
        Route::post('/years/{id}/periods/copy', [$periods, 'copy'])->whereNumber('id')->middleware('permission:periods.manage');
        Route::post('/periods/{windowId}/extensions', [$periods, 'extend'])->whereNumber('windowId')->middleware('permission:windows.grant_exception|periods.manage');
        Route::delete('/periods/extensions/{id}', [$periods, 'revoke'])->whereNumber('id')->middleware('permission:windows.grant_exception|periods.manage');
        Route::get('/periods/availability', [$periods, 'availability'])->middleware('permission:windows.view|periods.manage|rules.view');

        // Versioned rule sets (US4). No freeze route exists: freezing is the CentralResultsApproved listener only.
        $ruleSets = \App\Http\Controllers\Api\Academic\RuleSetController::class;
        Route::get('/rule-sets', [$ruleSets, 'index'])->middleware('permission:rules.view');
        Route::post('/rule-sets/{yearId}/versions', [$ruleSets, 'store'])->whereNumber('yearId')->middleware('permission:rules.edit');
        Route::post('/rule-sets/{yearId}/default-rules', [$ruleSets, 'installDefault'])->whereNumber('yearId')->middleware('permission:rules.edit');
        Route::get('/rule-versions/compare', [$ruleSets, 'compare'])->middleware('permission:rules.view');
        Route::get('/rule-versions/{id}', [$ruleSets, 'show'])->whereNumber('id')->middleware('permission:rules.view');
        Route::put('/rule-versions/{id}/policy', [$ruleSets, 'updatePolicy'])->whereNumber('id')->middleware('permission:rules.edit');
        Route::put('/rule-versions/{id}/rules', [$ruleSets, 'saveRules'])->whereNumber('id')->middleware('permission:rules.edit');
        Route::get('/rule-versions/{id}/import-template', [$ruleSets, 'importTemplate'])->whereNumber('id')->middleware('permission:rules.edit');
        Route::post('/rule-versions/{id}/import', [$ruleSets, 'importForm'])->whereNumber('id')->middleware('permission:rules.edit');
        Route::delete('/rule-versions/{id}/rules/{ruleId}', [$ruleSets, 'deleteRule'])->whereNumber('id')->whereNumber('ruleId')->middleware('permission:rules.edit');
        Route::post('/rule-versions/{id}/validate', [$ruleSets, 'validateVersion'])->whereNumber('id')->middleware('permission:rules.view');
        Route::post('/rule-versions/{id}/publish', [$ruleSets, 'publish'])->whereNumber('id')->middleware('permission:rules.publish');
        Route::post('/rule-versions/{id}/withdraw', [$ruleSets, 'withdraw'])->whereNumber('id')->middleware('permission:rules.publish');
        Route::get('/rule-versions/{id}/print', [$ruleSets, 'print'])->whereNumber('id')->middleware('permission:rules.view');

        // Simulation, named cases and impact preview (US7). Simulation and preview write nothing; only case writes do.
        $simulation = \App\Http\Controllers\Api\Academic\RuleSimulationController::class;
        Route::post('/rule-versions/{id}/simulate', [$simulation, 'simulate'])->whereNumber('id')->middleware('permission:rules.view');
        Route::post('/rule-versions/{id}/impact-preview', [$simulation, 'impactPreview'])->whereNumber('id')->middleware('permission:rules.impact_preview');
        Route::get('/simulation-cases', [$simulation, 'cases'])->middleware('permission:rules.view');
        Route::post('/simulation-cases', [$simulation, 'storeCase'])->middleware('permission:rules.edit');
        Route::delete('/simulation-cases/{id}', [$simulation, 'destroyCase'])->whereNumber('id')->middleware('permission:rules.edit');
        Route::post('/simulation-cases/{id}/run', [$simulation, 'runCase'])->whereNumber('id')->middleware('permission:rules.view');

        // Enrollment ledger (US8): READ ONLY. The ledger is written by EnrollmentLedger only (promotion, backfill, registration).
        $enrollments = \App\Http\Controllers\Api\Academic\EnrollmentController::class;
        Route::get('/enrollments', [$enrollments, 'index'])->middleware('permission:enrollments.view');
        Route::get('/enrollments/review', [$enrollments, 'review'])->middleware('permission:enrollments.view');
        Route::get('/students/{student}/enrollments', [$enrollments, 'forStudent'])->whereNumber('student')->middleware('permission:enrollments.view');
    });

    // 17. Academic Structure, Stages, Departments & Classes (الهيكل الأكاديمي والمراحل والشعب)
    // =========================================================================
    Route::prefix('academic-structure')->group(function () {
        Route::get('/overview', [\App\Http\Controllers\Api\AcademicStructureController::class, 'getOverview'])->middleware('permission:curriculum.view');

        // Study Years / Stages
        Route::post('/study-years', [\App\Http\Controllers\Api\AcademicStructureController::class, 'storeStudyYear'])->middleware('permission:curriculum.manage');
        Route::put('/study-years/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'updateStudyYear'])->middleware('permission:curriculum.manage');
        Route::delete('/study-years/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'destroyStudyYear'])->middleware('permission:curriculum.manage');

        // Departments & Majors
        Route::post('/departments', [\App\Http\Controllers\Api\AcademicStructureController::class, 'storeDepartment'])->middleware('permission:curriculum.manage');
        Route::put('/departments/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'updateDepartment'])->middleware('permission:curriculum.manage');
        Route::post('/departments/{id}/toggle-status', [\App\Http\Controllers\Api\AcademicStructureController::class, 'toggleDepartmentStatus'])->middleware('permission:curriculum.manage');
        Route::delete('/departments/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'destroyDepartment'])->middleware('permission:curriculum.manage');

        // Branch Classes & Sections
        Route::post('/classes', [\App\Http\Controllers\Api\AcademicStructureController::class, 'storeBranchClass'])->middleware('permission:curriculum.manage');
        Route::put('/classes/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'updateBranchClass'])->middleware('permission:curriculum.manage');
        Route::delete('/classes/{id}', [\App\Http\Controllers\Api\AcademicStructureController::class, 'destroyBranchClass'])->middleware('permission:curriculum.manage');
    });

    // =========================================================================
    // 18. System Error Monitoring Center (مركز مراقبة أخطاء النظام - حصري للمستخدم الرئيسي)
    // =========================================================================
    Route::prefix('system-errors')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'index'])->middleware('permission:system.monitor');
        Route::get('/{id}', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'show'])->where('id', '[0-9]+')->middleware('permission:system.monitor');
        Route::post('/{id}/status', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'updateStatus'])->where('id', '[0-9]+')->middleware('permission:system.monitor');
        Route::post('/trigger-test', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'triggerTestError'])->middleware('permission:system.monitor');
        Route::delete('/clear-test-logs', [\App\Http\Controllers\Api\SystemErrorMonitoringController::class, 'clearTestLogs'])->middleware('permission:system.monitor');
    });

    // 19. User Profile & Account Management
    Route::get('/user/profile', [\App\Http\Controllers\Api\UserProfileController::class, 'getProfile']);
    Route::post('/user/profile', [\App\Http\Controllers\Api\UserProfileController::class, 'updateProfile']);
    Route::post('/user/password', [\App\Http\Controllers\Api\UserProfileController::class, 'updatePassword']);

    // 20. Enterprise System Health & Ops Monitoring
    Route::get('/health', [\App\Http\Controllers\Api\SystemHealthController::class, 'check']);

    // 21. System Changelog (سجل الإصدارات)
    Route::get('/changelog', [\App\Http\Controllers\Api\SystemChangelogController::class, 'index']);
    Route::post('/changelog', [\App\Http\Controllers\Api\SystemChangelogController::class, 'store'])->middleware('permission:system.monitor');
    Route::patch('/changelog/{changelog}', [\App\Http\Controllers\Api\SystemChangelogController::class, 'update'])->middleware('permission:system.monitor');
    Route::delete('/changelog/{changelog}', [\App\Http\Controllers\Api\SystemChangelogController::class, 'destroy'])->middleware('permission:system.monitor');

    // 22. Bug Reports (بلاغات الأخطاء)
    Route::get('/bug-reports', [\App\Http\Controllers\Api\BugReportController::class, 'index']);
    Route::post('/bug-reports', [\App\Http\Controllers\Api\BugReportController::class, 'store']);
    Route::patch('/bug-reports/{bugReport}', [\App\Http\Controllers\Api\BugReportController::class, 'update'])->middleware('permission:system.monitor');
    Route::delete('/bug-reports/{bugReport}', [\App\Http\Controllers\Api\BugReportController::class, 'destroy'])->middleware('permission:system.monitor');

    // =========================================================================
    // 23. Enterprise Backup & Disaster Recovery (منظومة النسخ الاحتياطي المشفر)
    // =========================================================================
    Route::prefix('backups')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\BackupController::class, 'index'])->middleware('permission:backups.manage');
        Route::post('/manual', [\App\Http\Controllers\Api\BackupController::class, 'createManualBackup'])->middleware('permission:backups.manage');
        Route::get('/{id}/download', [\App\Http\Controllers\Api\BackupController::class, 'downloadBackup'])->where('id', '[0-9]+')->middleware('permission:backups.manage');
        Route::get('/{id}/verify', [\App\Http\Controllers\Api\BackupController::class, 'verifyIntegrity'])->where('id', '[0-9]+')->middleware('permission:backups.manage');
        Route::post('/{id}/restore', [\App\Http\Controllers\Api\BackupController::class, 'restoreBackup'])->where('id', '[0-9]+')->middleware('permission:backups.manage');
        Route::delete('/{id}', [\App\Http\Controllers\Api\BackupController::class, 'destroy'])->where('id', '[0-9]+')->middleware('permission:backups.manage');
    });

    // =========================================================================
    // 24. Feature (module) switches - feature 004 owns them (INTEGRATION 2); super_admin only, reason mandatory, audited
    // =========================================================================
    Route::get('/system/feature-switches', [\App\Http\Controllers\Api\System\FeatureSwitchController::class, 'index'])->middleware('permission:admin_settings.view');
    Route::put('/system/feature-switches/{key}', [\App\Http\Controllers\Api\System\FeatureSwitchController::class, 'update'])->middleware('permission:admin_settings.manage');

    // =========================================================================
    // 25. Grade entry and staged approval (feature 004, module marks_entry; closed until a super_admin opens it).
    //     Routes are added by the story phases; every one carries `permission:<marks.*>` (contracts/marks-api.md).
    // =========================================================================
    Route::prefix('marks')->middleware('module.closed:marks_entry')->group(function () {
        // US1: sheets and raw-mark entry. Permission middleware runs first; branch scope and the diploma exam are checked in the controllers.
        Route::get('/sheets', [\App\Http\Controllers\Api\Marks\MarkSheetController::class, 'index'])->middleware('permission:marks.view');
        Route::post('/sheets', [\App\Http\Controllers\Api\Marks\MarkSheetController::class, 'store'])->middleware('permission:marks.enter|marks.enter_diploma');
        Route::post('/sheets/bulk', [\App\Http\Controllers\Api\Marks\MarkSheetController::class, 'storeBulk'])->middleware('permission:marks.enter|marks.enter_diploma');
        Route::post('/sheets/approve-bulk', [\App\Http\Controllers\Api\Marks\SheetApprovalController::class, 'approveBulk'])->middleware('permission:marks.approve_branch');
        Route::get('/sheets/{id}', [\App\Http\Controllers\Api\Marks\MarkSheetController::class, 'show'])->whereNumber('id')->middleware('permission:marks.view');
        Route::post('/sheets/{id}/marks', [\App\Http\Controllers\Api\Marks\MarkEntryController::class, 'save'])->whereNumber('id')->middleware('permission:marks.enter|marks.enter_diploma');
        // US2 entry modes: by-student (several sheets, one transaction) and roster sync
        Route::get('/by-student/{enrollment}', [\App\Http\Controllers\Api\Marks\MarkEntryController::class, 'showByStudent'])->whereNumber('enrollment')->middleware('permission:marks.view');
        Route::post('/by-student', [\App\Http\Controllers\Api\Marks\MarkEntryController::class, 'saveByStudent'])->middleware('permission:marks.enter|marks.enter_diploma');
        Route::post('/by-student/{enrollment}/prepare', [\App\Http\Controllers\Api\Marks\MarkEntryController::class, 'prepareByStudent'])->whereNumber('enrollment')->middleware('permission:marks.enter|marks.enter_diploma');
        Route::post('/sheets/{id}/sync-roster', [\App\Http\Controllers\Api\Marks\MarkEntryController::class, 'syncRoster'])->whereNumber('id')->middleware('permission:marks.enter|marks.enter_diploma');
        // US3: branch final approval and the printable review sheet
        Route::post('/sheets/{id}/approve-branch', [\App\Http\Controllers\Api\Marks\SheetApprovalController::class, 'approveBranch'])->whereNumber('id')->middleware('permission:marks.approve_branch');
        Route::get('/sheets/{id}/review-print', [\App\Http\Controllers\Api\Marks\SheetApprovalController::class, 'reviewPrint'])->whereNumber('id')->middleware('permission:marks.view');

        // US4: central approval queue (HQ only; branch roles are also refused in the controller).
        Route::get('/central/queue', [\App\Http\Controllers\Api\Marks\CentralApprovalController::class, 'queue'])->middleware('permission:marks.approve_central');
        Route::post('/central/sheets/approve-bulk', [\App\Http\Controllers\Api\Marks\CentralApprovalController::class, 'approveBulk'])->middleware('permission:marks.approve_central');
        Route::post('/central/sheets/{id}/approve', [\App\Http\Controllers\Api\Marks\CentralApprovalController::class, 'approve'])->whereNumber('id')->middleware('permission:marks.approve_central');
        Route::post('/central/sheets/{id}/return', [\App\Http\Controllers\Api\Marks\CentralApprovalController::class, 'return'])->whereNumber('id')->middleware('permission:marks.approve_central');
        // US6: seat numbers (branch generation, central diploma numbering) and the committee's confidential numbers
        Route::post('/seats/generate', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'generate'])->middleware('permission:marks.seats_branch');
        Route::post('/seats/generate-central', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'generateCentral'])->middleware('permission:marks.seats_central');
        Route::post('/seats/send-central', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'sendCentral'])->middleware('permission:marks.seats_central');
        Route::get('/seats/pattern', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'showPattern'])->middleware('permission:marks.seats_branch|marks.seats_central');
        Route::put('/seats/pattern', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'savePattern'])->middleware('permission:marks.seats_central');
        Route::get('/seats/summary', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'summary'])->middleware('permission:marks.seats_branch|marks.seats_central');
        Route::get('/seats/candidates-sheet', [\App\Http\Controllers\Api\Marks\SeatNumberController::class, 'candidatesSheet'])->middleware('permission:marks.seats_branch|marks.seats_central');
        // Feature 011: exam halls, distribution, committees and their prints
        $control = \App\Http\Controllers\Api\Marks\ExamControlController::class;
        Route::prefix('control')->middleware('permission:marks.seats_branch|marks.seats_central')->group(function () use ($control) {
            Route::get('/', [$control, 'index']);
            Route::get('/print', [$control, 'print']);
            Route::post('/halls', [$control, 'saveHall']);
            Route::put('/halls/{id}', [$control, 'saveHall'])->whereNumber('id');
            Route::post('/distribute', [$control, 'distribute']);
            Route::post('/clear', [$control, 'clear']);
            Route::put('/seat', [$control, 'move']);
            Route::post('/committees', [$control, 'saveCommittee']);
            Route::put('/committees/{id}', [$control, 'saveCommittee'])->whereNumber('id');
        });
        Route::get('/confidential/sheet', [\App\Http\Controllers\Api\Marks\ConfidentialNumberController::class, 'sheet'])->middleware('permission:marks.confidential_manage');
        Route::get('/confidential', [\App\Http\Controllers\Api\Marks\ConfidentialNumberController::class, 'index'])->middleware('permission:marks.confidential_manage');
        Route::put('/confidential/{enrollment}', [\App\Http\Controllers\Api\Marks\ConfidentialNumberController::class, 'set'])->whereNumber('enrollment')->middleware('permission:marks.confidential_manage');
        // US5: single-cell unlock requests (branch asks, the studies-and-exams director decides) and the re-lock after the edit
        Route::get('/unlock-requests', [\App\Http\Controllers\Api\Marks\UnlockRequestController::class, 'index'])->middleware('permission:marks.unlock_request|marks.unlock_decide');
        Route::post('/unlock-requests', [\App\Http\Controllers\Api\Marks\UnlockRequestController::class, 'store'])->middleware('permission:marks.unlock_request');
        Route::post('/unlock-requests/{id}/decide', [\App\Http\Controllers\Api\Marks\UnlockRequestController::class, 'decide'])->whereNumber('id')->middleware('permission:marks.unlock_decide');
        Route::post('/unlock-requests/{id}/cancel', [\App\Http\Controllers\Api\Marks\UnlockRequestController::class, 'cancel'])->whereNumber('id')->middleware('permission:marks.unlock_request');
        Route::post('/sheets/{id}/reapprove', [\App\Http\Controllers\Api\Marks\SheetApprovalController::class, 'reapprove'])->whereNumber('id')->middleware('permission:marks.approve_branch');
        // US8: history of a cell or sheet from the protected audit ledger (read only)
        Route::get('/audit', [\App\Http\Controllers\Api\Marks\MarksAuditController::class, 'index'])->middleware('permission:marks.audit_view');
        // US9 legacy coexistence (read-only; SELECTs only through LegacyGradeReader)
        Route::get('/legacy/years', [\App\Http\Controllers\Api\Marks\LegacyGradesController::class, 'years'])->middleware('permission:marks.view');
        Route::get('/legacy/grades', [\App\Http\Controllers\Api\Marks\LegacyGradesController::class, 'grades'])->middleware('permission:marks.view');
    });

    // Historical import (feature 007, module historical_import; central roles only): /api/v1/import/* lives in routes/import.php.
    require __DIR__ . '/import.php';

    // Teachers affairs (feature 010, module teachers_affairs): /api/v1/teachers/* lives in routes/teachers.php.
    require __DIR__ . '/teachers.php';

    // =========================================================================
    // 26. Results, rounds, appeals, enrollment changes and yearly rollover (feature 005, module results_rollover; closed
    //     until a super_admin opens it). The story phases add the routes inside these groups; every route carries
    //     `permission:<code>` (contracts/results-api.md) and a foreign-branch test. Module closed = 423 MODULE_CLOSED.
    // =========================================================================
    Route::middleware('module.closed:results_rollover')->group(function () {
        // /results/*, /rounds/*, /releases/*, /appeals/*, /enrollment-changes/*, /rollover/*, /recompute-runs/*

        // US1: compute with the rule engine, list, enrollment detail. No route accepts a result value (Principle V).
        Route::post('/results/compute', [\App\Http\Controllers\Api\Results\ResultController::class, 'compute'])->middleware(['throttle:results-compute', 'permission:results.compute']);
        Route::get('/results', [\App\Http\Controllers\Api\Results\ResultController::class, 'index'])->middleware('permission:results.view');
        Route::get('/results/enrollments/{id}', [\App\Http\Controllers\Api\Results\ResultController::class, 'show'])->whereNumber('id')->middleware('permission:results.view');
        // US1 / Q-003b: recompute after a rule-set change only by explicit central request -> preview -> approval -> apply
        Route::post('/recompute-runs', [\App\Http\Controllers\Api\Results\RecomputeRunController::class, 'store'])->middleware('permission:results.recompute_request');
        Route::get('/recompute-runs/{id}', [\App\Http\Controllers\Api\Results\RecomputeRunController::class, 'show'])->whereNumber('id')->middleware('permission:results.recompute_request|results.recompute_approve');
        Route::post('/recompute-runs/{id}/approve', [\App\Http\Controllers\Api\Results\RecomputeRunController::class, 'approve'])->whereNumber('id')->middleware('permission:results.recompute_approve');
        Route::post('/recompute-runs/{id}/apply', [\App\Http\Controllers\Api\Results\RecomputeRunController::class, 'apply'])->whereNumber('id')->middleware('permission:results.recompute_approve');

        // US2: second round / special exam / supplementary. Proposals come from stored results; confirming only changes their status.
        Route::get('/rounds/assignments', [\App\Http\Controllers\Api\Results\RoundAssignmentController::class, 'index'])->middleware('permission:results.compute');
        Route::post('/rounds/assignments/propose', [\App\Http\Controllers\Api\Results\RoundAssignmentController::class, 'propose'])->middleware('permission:results.compute');
        Route::post('/rounds/assignments/confirm', [\App\Http\Controllers\Api\Results\RoundAssignmentController::class, 'confirm'])->middleware('permission:results.compute');
        // US3: release states, branch request -> central approval -> announcement; the gate decides what each state opens (SC-003)
        $release = \App\Http\Controllers\Api\Results\ReleaseController::class;
        Route::post('/releases/request', [$release, 'request'])->middleware('permission:results.request_release');
        Route::get('/releases/general-sheet', [$release, 'generalSheet'])->middleware(['permission:results.view', 'result.gate:GENERAL_SHEET']);
        Route::get('/releases/lists', [$release, 'lists'])->middleware(['permission:results.view', 'result.gate:PASS_FAIL_LISTS']);
        Route::get('/releases/success-sheets', [$release, 'successSheets'])->middleware(['permission:results.view', 'result.gate:SUCCESS_SHEETS']);
        Route::get('/releases/central-board', [$release, 'centralBoard'])->middleware('permission:results.approve_release');
        Route::post('/releases/{id}/approve-central', [$release, 'approveCentral'])->whereNumber('id')->middleware('permission:results.approve_release');
        Route::post('/releases/{id}/announce', [$release, 'announce'])->whereNumber('id')->middleware('permission:results.announce');
        // Student lookup for the appeal and enrollment-change filing forms (read only, same branch scope as the pages).
        Route::get('/enrollment-lookup', [\App\Http\Controllers\Api\Results\EnrollmentLookupController::class, 'index'])->middleware('permission:appeals.file|enrollment_changes.request|enrollments.change_status');

        // Manual change of the annual status by the head of the studies and exams office (reason required, audited).
        Route::get('/enrollment-status/{enrollment}', [\App\Http\Controllers\Api\Results\EnrollmentStatusController::class, 'show'])->whereNumber('enrollment')->middleware('permission:enrollments.change_status');
        Route::post('/enrollment-status/{enrollment}', [\App\Http\Controllers\Api\Results\EnrollmentStatusController::class, 'change'])->whereNumber('enrollment')->middleware('permission:enrollments.change_status');

        // US4: appeals. Filing is gated by the release (ANNOUNCED and before the stored deadline); review and decision are separate permissions.
        $appeal = \App\Http\Controllers\Api\Results\AppealController::class;
        Route::post('/appeals', [$appeal, 'store'])->middleware(['permission:appeals.file', 'result.gate:APPEAL_FILING']);
        Route::get('/appeals', [$appeal, 'index'])->middleware('permission:appeals.file|appeals.review|appeals.decide');
        Route::get('/appeals/eligible-subjects', [$appeal, 'eligible'])->middleware('permission:appeals.file');
        Route::get('/appeals/{id}', [$appeal, 'show'])->whereNumber('id')->middleware('permission:appeals.file|appeals.review|appeals.decide');
        Route::get('/appeals/{id}/report', [$appeal, 'report'])->whereNumber('id')->middleware('permission:appeals.review|appeals.decide');
        Route::put('/appeals/{id}/review', [$appeal, 'review'])->whereNumber('id')->middleware('permission:appeals.review');
        Route::post('/appeals/{id}/submit-report', [$appeal, 'submitReport'])->whereNumber('id')->middleware('permission:appeals.review');
        Route::post('/appeals/{id}/decide', [$appeal, 'decide'])->whereNumber('id')->middleware('permission:appeals.decide');

        // US5/US6: exceptional year, suspension, resume, file withdrawal and the next-year enrollment-type change. Branch requests, the
        // central decision (enrollment_changes.decide; an exceptional year keeps 002's admin_requests.decide.exceptional_year) and the
        // one call with an effect (/apply; a suspension is finalized by the branch exams head, enrollment_changes.apply_suspension).
        $change = \App\Http\Controllers\Api\Results\EnrollmentChangeController::class;
        $changeViewers = 'permission:enrollment_changes.request|enrollment_changes.decide|enrollment_changes.apply_suspension|admin_requests.decide.exceptional_year';
        Route::post('/enrollment-changes', [$change, 'store'])->middleware('permission:enrollment_changes.request');
        Route::get('/enrollment-changes', [$change, 'index'])->middleware($changeViewers);
        Route::get('/enrollment-changes/suggested', [$change, 'suggested'])->middleware($changeViewers);
        Route::get('/enrollment-changes/{id}', [$change, 'show'])->whereNumber('id')->middleware($changeViewers);
        Route::post('/enrollment-changes/{id}/decide', [$change, 'decide'])->whereNumber('id')->middleware('permission:enrollment_changes.decide|admin_requests.decide.exceptional_year');
        Route::post('/enrollment-changes/{id}/apply', [$change, 'apply'])->whereNumber('id')->middleware('permission:enrollment_changes.apply_suspension|enrollment_changes.request|enrollment_changes.decide');
        Route::post('/enrollment-changes/{id}/cancel', [$change, 'cancel'])->whereNumber('id')->middleware('permission:enrollment_changes.request|enrollment_changes.decide');

        // US7: yearly rollover of one branch (dry run -> run -> reconciliation -> revert) and the year close / reopen.
        $rollover = \App\Http\Controllers\Api\Rollover\RolloverController::class;
        Route::get('/rollover/preview', [$rollover, 'preview'])->middleware('permission:rollover.plan');
        Route::get('/rollover/overdue', [$rollover, 'overdue'])->middleware('permission:rollover.plan');
        Route::post('/rollover/runs', [$rollover, 'store'])->middleware('permission:rollover.plan');
        Route::get('/rollover/runs/{id}', [$rollover, 'show'])->whereNumber('id')->middleware('permission:rollover.plan');
        Route::get('/rollover/runs/{id}/items', [$rollover, 'items'])->whereNumber('id')->middleware('permission:rollover.plan');
        Route::get('/rollover/runs/{id}/reconciliation', [$rollover, 'reconciliation'])->whereNumber('id')->middleware('permission:rollover.plan');
        Route::post('/rollover/runs/{id}/start', [$rollover, 'start'])->whereNumber('id')->middleware('permission:rollover.run');
        Route::post('/rollover/runs/{id}/advance', [$rollover, 'advance'])->whereNumber('id')->middleware(['throttle:rollover-advance', 'permission:rollover.run']);
        Route::post('/rollover/runs/{id}/pause', [$rollover, 'pause'])->whereNumber('id')->middleware('permission:rollover.run');
        Route::post('/rollover/runs/{id}/cancel', [$rollover, 'cancel'])->whereNumber('id')->middleware('permission:rollover.run');
        Route::post('/rollover/runs/{id}/revert', [$rollover, 'revert'])->whereNumber('id')->middleware('permission:rollover.override');
        Route::post('/rollover/items/{id}/retry', [$rollover, 'retry'])->whereNumber('id')->middleware('permission:rollover.run');
        Route::post('/rollover/items/{id}/exceptional', [$rollover, 'exceptional'])->whereNumber('id')->middleware('permission:rollover.run');
        Route::post('/rollover/students/{id}/movement-exception', [$rollover, 'movementException'])->whereNumber('id')->middleware('permission:rollover.override');
        $yearClose = \App\Http\Controllers\Api\Rollover\YearCloseController::class;
        // N-2 / M-20: Intisab renewal (pending list; confirm one / several). enrollment_changes.request is the branch registration-side permission (no new code).
        $renewal = \App\Http\Controllers\Api\Rollover\IntisabRenewalController::class;
        Route::get('/rollover/intisab/pending', [$renewal, 'pending'])->middleware('permission:enrollment_changes.request|rollover.plan');
        Route::post('/rollover/intisab/confirm', [$renewal, 'confirmMany'])->middleware(['throttle:intisab-confirm', 'permission:enrollment_changes.request|enrollment_changes.decide']);
        Route::post('/rollover/intisab/{id}/confirm', [$renewal, 'confirm'])->whereNumber('id')->middleware('permission:enrollment_changes.request|enrollment_changes.decide');
        Route::get('/rollover/years/{id}/status', [$yearClose, 'status'])->whereNumber('id')->middleware('permission:year.close');
        Route::post('/rollover/years/{id}/close', [$yearClose, 'close'])->whereNumber('id')->middleware('permission:year.close');
        Route::post('/rollover/years/{id}/reopen', [$yearClose, 'reopen'])->whereNumber('id')->middleware('permission:year.close');
    });

    // ==================================================================    // 27. Official documents (feature 006, module official_documents; closed until a super_admin opens it -> 423 MODULE_CLOSED).
    //     Every route carries `permission:<code>`. NO PUT / PATCH / DELETE exists: archived documents and snapshots are never edited.
    //     The public verification routes (/verify/{uuid}) are outside this group and stay open for legacy documents.
    // =========================================================================
    Route::prefix('documents')->middleware('module.closed:official_documents')->group(function () {
        $docs = \App\Http\Controllers\Api\OfficialDocumentController::class;
        $issuer = 'permission:documents.issue_branch|documents.issue_central';
        Route::get('/types', [$docs, 'types'])->middleware($issuer);
        Route::get('/readiness', [$docs, 'readiness'])->middleware($issuer);
        Route::post('/preflight', [$docs, 'preflight'])->middleware($issuer);
        Route::post('/issue', [$docs, 'issue'])->middleware($issuer);
        Route::post('/batch', [$docs, 'batch'])->middleware($issuer);
        Route::get('/batch-candidates', [$docs, 'batchCandidates'])->middleware($issuer);
        Route::get('/batch/{id}', [$docs, 'batchStatus'])->whereNumber('id')->middleware($issuer);
        Route::post('/batch/{id}/run', [$docs, 'batchRun'])->whereNumber('id')->middleware($issuer);
        // US6: template versions (central reference data). Static paths first so they never meet the numeric {id} routes.
        $templates = \App\Http\Controllers\Api\DocumentTemplateController::class;
        Route::get('/templates', [$templates, 'index'])->middleware('permission:documents.templates.manage');
        Route::post('/templates', [$templates, 'store'])->middleware('permission:documents.templates.manage');
        Route::post('/templates/{id}/publish', [$templates, 'publish'])->whereNumber('id')->middleware('permission:documents.templates.manage');
        Route::post('/templates/{id}/preview', [$templates, 'previewTemplate'])->whereNumber('id')->middleware('permission:documents.templates.manage');
        // K-1: print-only operational sheets (no archive row, no serial). Static paths before the numeric {id} routes.
        $sheets = \App\Http\Controllers\Api\OperationalSheetController::class;
        Route::get('/sheets/seat-numbers', [$sheets, 'seatNumbers'])->middleware($issuer);
        Route::get('/sheets/mark-sheet/{id}', [$sheets, 'markSheet'])->whereNumber('id')->middleware($issuer);
        Route::get('/sheets/student-names', [$sheets, 'studentNames'])->middleware($issuer);
        Route::get('/sheets/term-marks', [$sheets, 'termMarks'])->middleware($issuer);
        Route::get('/sheets/roll-call/{id}', [$sheets, 'rollCall'])->whereNumber('id')->middleware($issuer);
        Route::get('/sheets/coursework-detail/{id}', [$sheets, 'courseworkDetail'])->whereNumber('id')->middleware($issuer);
        Route::get('/stale', [$docs, 'stale'])->middleware('permission:documents.archive.view');
        Route::get('/', [$docs, 'index'])->middleware('permission:documents.archive.view');
        Route::get('/{id}', [$docs, 'show'])->whereNumber('id')->middleware('permission:documents.archive.view');
        Route::get('/{id}/file', [$docs, 'file'])->whereNumber('id')->middleware('permission:documents.reprint');
        Route::post('/{id}/reissue', [$docs, 'reissue'])->whereNumber('id')->middleware('permission:documents.reissue');
        Route::post('/{id}/revoke', [$docs, 'revoke'])->whereNumber('id')->middleware('permission:documents.revoke');
        Route::post('/{id}/approve-central', [$docs, 'approveCentral'])->whereNumber('id')->middleware('permission:documents.approve_central');
    });

    // 28. Reports and statistics (feature 008, module reports_statistics, closed by default). Read-only over live data: GET only,
    //     except the settings update. Every report names its OWN permission; a foreign branch is 403; module closed = 423 MODULE_CLOSED.
    Route::prefix('reports')->middleware('module.closed:reports_statistics')->group(function () {
        $reports = \App\Http\Controllers\Api\ReportController::class;
        $settings = \App\Http\Controllers\Api\ReportSettingController::class;
        Route::get('/catalog', [$reports, 'catalog']);
        Route::get('/overview', \App\Http\Controllers\Api\Reports\OverviewController::class)->middleware('permission:' . \App\Services\Reports\ReportRegistry::VIEW_PERMISSIONS);
        Route::get('/settings', [$settings, 'show'])->middleware('permission:reports.settings.manage');
        Route::put('/settings', [$settings, 'update'])->middleware('permission:reports.settings.manage');
        foreach ([
            'comparison/branches' => ['comparison.branches', 'reports.stats.comparison'],
            'comparison/years' => ['comparison.years', 'reports.stats.comparison'],
            'comparison/subjects' => ['comparison.subjects', 'reports.stats.comparison'],
            'gender' => ['gender', 'reports.stats.gender'],
            'subjects' => ['subjects', 'reports.stats.subjects'],
            'lists/passed' => ['lists.passed', 'reports.stats.lists'],
            'lists/failed' => ['lists.failed', 'reports.stats.lists'],
            'lists/general-result' => ['lists.general-result', 'reports.stats.lists'],
            'lists/branch-marks' => ['lists.branch-marks', 'reports.stats.lists'],
            'lists/suspended' => ['lists.suspended', 'reports.stats.lists'],
            'lists/exceptional-year' => ['lists.exceptional-year', 'reports.stats.lists'],
            'lists/failed-subjects' => ['lists.failed-subjects', 'reports.stats.lists'],
            'lists/exhausted-years' => ['lists.exhausted-years', 'reports.stats.lists'],
            'grade-bands' => ['grade-bands', 'reports.stats.grades'],
            'top-students' => ['top-students', 'reports.stats.top_students'],
            'admin/absence' => ['admin.absence', 'reports.stats.admin'],
            'admin/zeros' => ['admin.zeros', 'reports.stats.admin'],
            'admin/completion' => ['admin.completion', 'reports.stats.admin'],
            'admin/outliers' => ['admin.outliers', 'reports.stats.admin'],
            'admin/student-counts' => ['admin.student-counts', 'reports.stats.admin'],
            'admin/struggling' => ['admin.struggling', 'reports.stats.admin'],
            'reconciliation/post-promotion' => ['reconciliation.post-promotion', 'reports.stats.admin'],
            'periodic' => ['periodic', 'reports.stats.periodic'],
        ] as $path => [$code, $permission]) {
            Route::get('/' . $path, [$reports, 'show'])->defaults('code', $code)->middleware('permission:' . $permission);
        }
        // a branch registers its own periodic report (own branch only; the account decides the branch)
        $periodic = \App\Http\Controllers\Api\PeriodicReportController::class;
        Route::post('/periodic', [$periodic, 'save'])->middleware('permission:reports.stats.periodic.submit');
        Route::put('/periodic', [$periodic, 'save'])->middleware('permission:reports.stats.periodic.submit');
        // the same numbers as the screen, as a file (xlsx | pdf | print); the report's own permission is checked inside as well
        Route::get('/{code}/export', [\App\Http\Controllers\Api\ReportExportController::class, 'export'])->where('code', '[a-z][a-z0-9.-]*')->middleware(['throttle:reports-export', 'permission:reports.export']);
    });
});

