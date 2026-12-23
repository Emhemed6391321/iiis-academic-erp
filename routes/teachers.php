<?php

use App\Http\Controllers\Api\Teachers\AssignmentController;
use App\Http\Controllers\Api\Teachers\AttendanceController;
use App\Http\Controllers\Api\Teachers\MovementController;
use App\Http\Controllers\Api\Teachers\PeriodController;
use App\Http\Controllers\Api\Teachers\ReportController;
use App\Http\Controllers\Api\Teachers\ReserveController;
use App\Http\Controllers\Api\Teachers\SettingsController;
use App\Http\Controllers\Api\Teachers\SubstitutionController;
use App\Http\Controllers\Api\Teachers\TeacherController;
use App\Http\Controllers\Api\Teachers\TeacherFileController;
use App\Http\Controllers\Api\Teachers\TeacherImportController;
use App\Http\Controllers\Api\Teachers\TeachingClassController;
use App\Http\Controllers\Api\Teachers\TimetableController;
use Illuminate\Support\Facades\Route;

/*
 | Teachers affairs (feature 010), included from routes/api.php INSIDE the authenticated /api/v1 group.
 | Every route: auth (outer group) -> module `teachers_affairs` (423 while closed) -> the permission it names. There is no delete route:
 | records are ended or cancelled. tests/Feature/Teachers/TeachersRouteInventoryTest walks every route of the group.
 */
Route::prefix('teachers')->middleware('module.closed:teachers_affairs')->group(function () {
    // Overview, reports and settings
    Route::get('/overview', [ReportController::class, 'overview'])->middleware('permission:teachers.view');
    Route::get('/reports/{key}', [ReportController::class, 'show'])->where('key', '[a-z-]+')->middleware('permission:teachers.reports');
    Route::get('/reports/{key}/export', [ReportController::class, 'export'])->where('key', '[a-z-]+')->middleware(['throttle:reports-export', 'permission:teachers.reports']);
    Route::get('/settings', [SettingsController::class, 'show'])->middleware('permission:teachers.settings');
    Route::put('/settings', [SettingsController::class, 'update'])->middleware('permission:teachers.settings');

    // Transfers and additional branches
    Route::get('/movements', [MovementController::class, 'index'])->middleware('permission:teachers.transfers.request|teachers.transfers.decide');
    Route::get('/movements/lookup', [MovementController::class, 'lookup'])->middleware('permission:teachers.transfers.request|teachers.transfers.decide');
    Route::post('/movements', [MovementController::class, 'store'])->middleware('permission:teachers.transfers.request|teachers.transfers.decide');
    Route::post('/movements/{id}/decide', [MovementController::class, 'decide'])->whereNumber('id')->middleware('permission:teachers.transfers.decide');
    Route::post('/movements/{id}/receive', [MovementController::class, 'receive'])->whereNumber('id')->middleware('permission:teachers.transfers.request');
    Route::post('/movements/{id}/cancel', [MovementController::class, 'cancel'])->whereNumber('id')->middleware('permission:teachers.transfers.request|teachers.transfers.decide');

    // Lesson times, classes, assignments and timetable
    Route::get('/periods', [PeriodController::class, 'index'])->middleware('permission:teachers.timetable.view');
    Route::put('/periods', [PeriodController::class, 'update'])->middleware('permission:teachers.timetable.manage');
    Route::get('/classes', [TeachingClassController::class, 'index'])->middleware('permission:teachers.timetable.view');
    Route::post('/classes', [TeachingClassController::class, 'store'])->middleware('permission:teachers.timetable.manage');
    Route::put('/classes/{id}', [TeachingClassController::class, 'update'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');
    Route::get('/assignments', [AssignmentController::class, 'index'])->middleware('permission:teachers.timetable.view');
    Route::post('/assignments', [AssignmentController::class, 'store'])->middleware('permission:teachers.timetable.manage');
    Route::put('/assignments/{id}', [AssignmentController::class, 'update'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');
    Route::post('/assignments/{id}/end', [AssignmentController::class, 'end'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');
    Route::post('/assignments/{id}/replace', [AssignmentController::class, 'replace'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');
    Route::get('/timetable', [TimetableController::class, 'show'])->middleware('permission:teachers.timetable.view');
    Route::get('/timetable/slot-options', [TimetableController::class, 'slotOptions'])->middleware('permission:teachers.timetable.manage');
    Route::post('/timetable', [TimetableController::class, 'store'])->middleware('permission:teachers.timetable.manage');
    Route::post('/timetable/{id}/end', [TimetableController::class, 'end'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');

    // Reserve roster, attendance and substitutions
    Route::get('/reserves', [ReserveController::class, 'index'])->middleware('permission:teachers.timetable.view');
    Route::post('/reserves', [ReserveController::class, 'store'])->middleware('permission:teachers.timetable.manage');
    Route::post('/reserves/{id}/end', [ReserveController::class, 'end'])->whereNumber('id')->middleware('permission:teachers.timetable.manage');
    Route::get('/attendance', [AttendanceController::class, 'day'])->middleware('permission:teachers.attendance');
    Route::post('/attendance', [AttendanceController::class, 'save'])->middleware('permission:teachers.attendance');
    Route::get('/attendance/month', [AttendanceController::class, 'month'])->middleware('permission:teachers.attendance|teachers.reports');
    Route::get('/substitutions', [SubstitutionController::class, 'day'])->middleware('permission:teachers.attendance');
    Route::get('/substitutions/candidates', [SubstitutionController::class, 'candidates'])->middleware('permission:teachers.attendance');
    Route::post('/substitutions', [SubstitutionController::class, 'store'])->middleware('permission:teachers.attendance');
    Route::put('/substitutions/{id}', [SubstitutionController::class, 'update'])->whereNumber('id')->middleware('permission:teachers.attendance');

    // Teacher files
    Route::get('/import/template', [TeacherImportController::class, 'template'])->middleware('permission:teachers.manage');
    Route::post('/import/check', [TeacherImportController::class, 'check'])->middleware('permission:teachers.manage');
    Route::post('/import', [TeacherImportController::class, 'store'])->middleware('permission:teachers.manage');
    Route::get('/export', [TeacherController::class, 'export'])->middleware(['throttle:reports-export', 'permission:teachers.view']);
    Route::get('/identity-check', [TeacherController::class, 'identityCheck'])->middleware('permission:teachers.manage');
    Route::get('/', [TeacherController::class, 'index'])->middleware('permission:teachers.view|teachers.timetable.manage|teachers.attendance');
    Route::post('/', [TeacherController::class, 'store'])->middleware('permission:teachers.manage');
    Route::get('/{id}', [TeacherController::class, 'show'])->whereNumber('id')->middleware('permission:teachers.view');
    Route::put('/{id}', [TeacherController::class, 'update'])->whereNumber('id')->middleware('permission:teachers.manage');
    Route::post('/{id}/verify', [TeacherController::class, 'verify'])->whereNumber('id')->middleware('permission:teachers.verify');
    Route::post('/{id}/end-service', [TeacherController::class, 'endService'])->whereNumber('id')->middleware('permission:teachers.archive');
    Route::post('/{id}/reinstate', [TeacherController::class, 'reinstate'])->whereNumber('id')->middleware('permission:teachers.archive');
    Route::get('/{id}/log', [TeacherController::class, 'log'])->whereNumber('id')->middleware('permission:teachers.view');
    Route::post('/{id}/qualifications', [TeacherFileController::class, 'storeQualification'])->whereNumber('id')->middleware('permission:teachers.manage');
    Route::put('/{id}/qualifications/{item}', [TeacherFileController::class, 'updateQualification'])->whereNumber(['id', 'item'])->middleware('permission:teachers.manage');
    Route::post('/{id}/qualifications/{item}/cancel', [TeacherFileController::class, 'cancelQualification'])->whereNumber(['id', 'item'])->middleware('permission:teachers.manage');
    Route::post('/{id}/documents', [TeacherFileController::class, 'storeDocument'])->whereNumber('id')->middleware('permission:teachers.manage');
    Route::get('/{id}/documents/{item}', [TeacherFileController::class, 'document'])->whereNumber(['id', 'item'])->middleware('permission:teachers.view');
    Route::post('/{id}/notes', [TeacherFileController::class, 'storeNote'])->whereNumber('id')->middleware('permission:teachers.notes');
    Route::post('/{id}/notes/{item}/cancel', [TeacherFileController::class, 'cancelNote'])->whereNumber(['id', 'item'])->middleware('permission:teachers.notes');
});
