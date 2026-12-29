<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\Auth\LoginController;

// ============================================================
// Authentication Routes (Enterprise Secure Login/Logout)
// ============================================================

// Guest-only routes: authenticated users are redirected to dashboard
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.post');
});

// Logout — supports both POST (secure forms) and GET (direct link / browser URL)
Route::match(['get', 'post'], '/logout', [LoginController::class, 'logout'])
    ->name('logout');

// ============================================================
// Security & Verification Routes (Password Policy)
// ============================================================
Route::middleware('auth')->group(function () {

    // Temporary acceptance password for the new studies-and-exams screens (config/test_gate.php).
    Route::get('/studies-test-access', [\App\Http\Controllers\TestGateController::class, 'show'])->name('test-gate.show');
    Route::post('/studies-test-access', [\App\Http\Controllers\TestGateController::class, 'unlock'])->name('test-gate.unlock');
    Route::post('/studies-test-access/end', [\App\Http\Controllers\TestGateController::class, 'lock'])->name('test-gate.lock');

    // The access code of the teachers department while it is closed (App\Support\Modules\ModuleCode).
    Route::get('/teachers-code', [\App\Http\Controllers\ModuleCodeController::class, 'show'])->name('teachers-code.show');
    Route::post('/teachers-code', [\App\Http\Controllers\ModuleCodeController::class, 'enter'])->name('teachers-code.enter');

    Route::get('/password/change', [\App\Http\Controllers\Auth\PasswordChangeController::class, 'showChangeForm'])->name('password.change');
    Route::post('/password/update', [\App\Http\Controllers\Auth\PasswordChangeController::class, 'updatePassword'])->name('password.update');
});

// ============================================================
// Protected Application Routes (auth + password check)
// ============================================================
Route::middleware(['auth', 'force.password_change'])->group(function () {

    // Feature 004 (module marks_entry, closed by default): the mark-entry screen; data comes from /api/v1/marks.
    Route::get('/marks/sheets', [\App\Http\Controllers\Marks\SheetsListPageController::class, 'show'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.sheets');
    Route::get('/marks/sheets/print-level', [\App\Http\Controllers\Marks\ReviewPrintPageController::class, 'level'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.print-level');
    Route::get('/marks/sheets/{id}', [\App\Http\Controllers\Marks\SheetPageController::class, 'show'])
        ->whereNumber('id')->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.sheet');
    // US2: by-student entry screen
    Route::get('/marks/by-student/{enrollment}', [\App\Http\Controllers\Marks\ByStudentPageController::class, 'show'])
        ->whereNumber('enrollment')->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.by-student');
    Route::get('/marks/central', [\App\Http\Controllers\Marks\CentralQueuePageController::class, 'show'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.approve_central'])->name('marks.central');
    // US6: central diploma entry, seat numbers, confidential numbers
    Route::get('/marks/diploma', [\App\Http\Controllers\Marks\SeatsPagesController::class, 'diploma'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.enter_diploma'])->name('marks.diploma');
    Route::get('/marks/seats', [\App\Http\Controllers\Marks\SeatsPagesController::class, 'seats'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.seats_branch|marks.seats_central'])->name('marks.seats');
    // Feature 011: exam halls and committees
    Route::get('/marks/control', [\App\Http\Controllers\Marks\SeatsPagesController::class, 'control'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.seats_branch|marks.seats_central'])->name('marks.control');
    Route::get('/marks/confidential', [\App\Http\Controllers\Marks\SeatsPagesController::class, 'confidential'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.confidential_manage'])->name('marks.confidential');
    // US5: unlock-request inbox (branch: own requests; studies-and-exams director: all, with the decision buttons)
    Route::get('/marks/unlock-requests', [\App\Http\Controllers\Marks\UnlockInboxPageController::class, 'show'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.unlock_request|marks.unlock_decide'])->name('marks.unlock-requests');
    Route::get('/marks/sheets/{id}/review-print', [\App\Http\Controllers\Marks\ReviewPrintPageController::class, 'show'])
        ->whereNumber('id')->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.review-print');

    // US9: read-only window onto the legacy grade tables
    Route::get('/marks/legacy', [\App\Http\Controllers\Marks\LegacyGradesPageController::class, 'show'])
        ->middleware(['module.closed:marks_entry', 'permission:marks.view'])->name('marks.legacy');

    // Feature 005 (module results_rollover, closed by default): computed results list and one enrollment's detail; data comes from /api/v1/results.
    Route::get('/results', [\App\Http\Controllers\Results\ResultsPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:results.view'])->name('results.index');
    Route::get('/results/enrollments/{id}', [\App\Http\Controllers\Results\ResultsPageController::class, 'show'])
        ->whereNumber('id')->middleware(['module.closed:results_rollover', 'permission:results.view'])->name('results.show');

    // Feature 005 (Q-003b): the central recompute screen (request a preview, approve, apply); data and actions use /api/v1/recompute-runs.
    Route::get('/results/recompute', [\App\Http\Controllers\Results\RecomputePageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:results.recompute_request|results.recompute_approve'])->name('results.recompute');

    // Feature 005 US2: who sits the second round / special exam / supplementary round; data comes from /api/v1/rounds/assignments.
    Route::get('/rounds', [\App\Http\Controllers\Results\RoundsPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:results.compute'])->name('rounds.index');
    // Feature 005 US3: the branch release page (state, request / announce) and the HQ central board; data and actions use /api/v1/releases.
    Route::get('/releases', [\App\Http\Controllers\Results\ReleasePageController::class, 'branch'])
        ->middleware(['module.closed:results_rollover', 'permission:results.view'])->name('releases.branch');
    Route::get('/releases/central-board', [\App\Http\Controllers\Results\ReleasePageController::class, 'board'])
        ->middleware(['module.closed:results_rollover', 'permission:results.approve_release'])->name('releases.board');
    // Feature 005 US4: appeals (file, branch review, central decision); data and actions use /api/v1/appeals.
    Route::get('/appeals', [\App\Http\Controllers\Results\AppealsPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:appeals.file|appeals.review|appeals.decide'])->name('appeals.index');

    // Feature 005 US5/US6: enrollment-change requests (exceptional year, suspension, resume, withdrawal, next-year type change); data and actions use /api/v1/enrollment-changes.
    Route::get('/enrollment-changes', [\App\Http\Controllers\Results\EnrollmentChangesPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:enrollment_changes.request|enrollment_changes.decide|enrollment_changes.apply_suspension|admin_requests.decide.exceptional_year'])->name('enrollment-changes.index');

    // Manual change of the annual status (head of the studies and exams office); data and action use /api/v1/enrollment-status.
    Route::get('/enrollment-status', [\App\Http\Controllers\Results\EnrollmentStatusPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:enrollments.change_status'])->name('enrollment-status.index');

    // Feature 005 US7: the yearly rollover console (dry run, blocked list, progress, reconciliation, revert), the HQ overdue board and the year close box.
    Route::get('/rollover', [\App\Http\Controllers\Results\RolloverPageController::class, 'index'])
        ->middleware(['module.closed:results_rollover', 'permission:rollover.plan|enrollment_changes.request'])->name('rollover.index');

    // The identity card of an employee, from the accounts screen; a teacher's card is in the teachers group below.
    Route::get('/staff/{id}/card', [\App\Http\Controllers\StaffCardController::class, 'employee'])->whereNumber('id')->middleware('permission:users.view|users.manage')->name('staff.card');
    Route::post('/staff/{id}/card/photo', [\App\Http\Controllers\StaffCardController::class, 'employeePhoto'])->whereNumber('id')->middleware('permission:users.manage')->name('staff.card.photo');

    // Feature 010 (module teachers_affairs, closed by default): the teachers department; data and actions use /api/v1/teachers (routes/teachers.php).
    Route::prefix('teachers')->middleware('module.closed:teachers_affairs')->name('teachers.')->group(function () {
        $records = \App\Http\Controllers\Teachers\TeacherPagesController::class;
        $movements = \App\Http\Controllers\Teachers\MovementPagesController::class;
        $timetable = \App\Http\Controllers\Teachers\TimetablePagesController::class;
        $daily = \App\Http\Controllers\Teachers\DailyPagesController::class;
        $reports = \App\Http\Controllers\Teachers\ReportPagesController::class;

        Route::get('/', [$reports, 'home'])->middleware('permission:teachers.view|teachers.timetable.view|teachers.attendance|teachers.transfers.request|teachers.transfers.decide|teachers.reports|teachers.settings')->name('home');
        Route::get('/reports', [$reports, 'index'])->middleware('permission:teachers.reports')->name('reports');
        Route::get('/reports/{key}', [$reports, 'show'])->where('key', '[a-z-]+')->middleware('permission:teachers.reports')->name('report');
        Route::get('/reports/{key}/print', [$reports, 'print'])->where('key', '[a-z-]+')->middleware('permission:teachers.reports')->name('report.print');
        Route::get('/settings', [$reports, 'settings'])->middleware('permission:teachers.settings|teachers.timetable.manage')->name('settings');

        Route::get('/list', [$records, 'index'])->middleware('permission:teachers.view')->name('list');
        Route::get('/new', [$records, 'create'])->middleware('permission:teachers.manage')->name('new');
        Route::get('/import', [$records, 'import'])->middleware('permission:teachers.manage')->name('import');
        Route::get('/{id}', [$records, 'show'])->whereNumber('id')->middleware('permission:teachers.view')->name('show');
        Route::get('/{id}/edit', [$records, 'edit'])->whereNumber('id')->middleware('permission:teachers.manage')->name('edit');
        Route::get('/{id}/print', [$records, 'print'])->whereNumber('id')->middleware('permission:teachers.view')->name('print');
        Route::get('/{id}/card', [\App\Http\Controllers\StaffCardController::class, 'teacher'])->whereNumber('id')->middleware('permission:teachers.view')->name('card');
        Route::post('/{id}/card/photo', [\App\Http\Controllers\StaffCardController::class, 'teacherPhoto'])->whereNumber('id')->middleware('permission:teachers.manage')->name('card.photo');

        // Contract item 3: the reports of the technical and field supervision
        $visits = \App\Http\Controllers\Teachers\VisitController::class;
        Route::middleware('permission:teachers.visits|teachers.reports')->group(function () use ($visits) {
            Route::get('/visits', [$visits, 'index'])->name('visits');
            Route::get('/visits/{id}', [$visits, 'show'])->whereNumber('id')->name('visit');
            Route::get('/visits/{id}/print', [$visits, 'print'])->whereNumber('id')->name('visit.print');
            Route::get('/visits/{id}/file', [$visits, 'file'])->whereNumber('id')->name('visit.file');
        });
        Route::middleware('permission:teachers.visits')->group(function () use ($visits) {
            Route::get('/visits/new', [$visits, 'form'])->name('visit.new');
            Route::post('/visits', [$visits, 'save'])->name('visit.save');
            Route::post('/visits/{id}/cancel', [$visits, 'cancel'])->whereNumber('id')->name('visit.cancel');
        });

        Route::get('/movements', [$movements, 'index'])->middleware('permission:teachers.transfers.request|teachers.transfers.decide')->name('movements');
        Route::get('/movements/{id}/print', [$movements, 'print'])->whereNumber('id')->middleware('permission:teachers.transfers.request|teachers.transfers.decide')->name('movement.print');

        Route::get('/classes', [$timetable, 'classes'])->middleware('permission:teachers.timetable.view')->name('classes');
        Route::get('/timetable', [$timetable, 'timetable'])->middleware('permission:teachers.timetable.view')->name('timetable');
        Route::get('/timetable/print', [$timetable, 'print'])->middleware('permission:teachers.timetable.view')->name('timetable.print');

        Route::get('/reserves', [$daily, 'reserves'])->middleware('permission:teachers.timetable.view')->name('reserves');
        Route::get('/reserves/print', [$daily, 'printReserves'])->middleware('permission:teachers.timetable.view')->name('reserves.print');
        Route::get('/attendance', [$daily, 'attendance'])->middleware('permission:teachers.attendance')->name('attendance');
        Route::get('/attendance/print', [$daily, 'printAttendance'])->middleware('permission:teachers.attendance')->name('attendance.print');
        Route::get('/substitutions', [$daily, 'substitutions'])->middleware('permission:teachers.attendance')->name('substitutions');
        Route::get('/substitutions/print', [$daily, 'printSubstitutions'])->middleware('permission:teachers.attendance')->name('substitutions.print');
    });

    // Feature 012 (module textbook_store, closed by default): the paper textbooks. Plain forms; there is no delete route.
    Route::prefix('books')->middleware('module.closed:textbook_store')->name('books.')->group(function () {
        $store = \App\Http\Controllers\Books\StoreController::class;
        $issues = \App\Http\Controllers\Books\IssueController::class;
        $students = \App\Http\Controllers\Books\StudentBooksController::class;
        $reports = \App\Http\Controllers\Books\BookReportController::class;

        Route::middleware('permission:books.view|books.central|books.branch')->group(function () use ($store, $issues, $students, $reports) {
            Route::get('/', [$store, 'index'])->name('home');
            Route::get('/movements', [$store, 'movements'])->name('movements');
            Route::get('/issues', [$issues, 'index'])->name('issues');
            Route::get('/issues/{id}', [$issues, 'show'])->whereNumber('id')->name('issues.show');
            Route::get('/issues/{id}/print', [$issues, 'print'])->whereNumber('id')->name('issues.print');
            Route::get('/students/print', [$students, 'print'])->name('students.print');
            Route::get('/reports', [$reports, 'index'])->name('reports');
            Route::get('/reports/print', [$reports, 'print'])->name('reports.print');
        });
        Route::middleware('permission:books.central')->group(function () use ($store, $issues) {
            Route::get('/titles', [$store, 'titles'])->name('titles');
            Route::post('/titles', [$store, 'saveTitle'])->name('titles.add');
            Route::post('/titles/curriculum', [$store, 'addCurriculumBooks'])->name('titles.curriculum');
            Route::post('/titles/{id}', [$store, 'saveTitle'])->whereNumber('id')->name('titles.update');
            Route::get('/supply', [$store, 'supplyForm'])->name('supply');
            Route::post('/supply', [$store, 'supply'])->name('supply.save');
            Route::get('/issues/new', [$issues, 'create'])->name('issues.new');
            Route::post('/issues', [$issues, 'store'])->name('issues.save');
            Route::post('/issues/{id}/cancel', [$issues, 'cancel'])->whereNumber('id')->name('issues.cancel');
        });
        Route::middleware('permission:books.branch')->group(function () use ($issues, $students) {
            Route::post('/issues/{id}/receive', [$issues, 'receive'])->whereNumber('id')->name('issues.receive');
            Route::get('/students', [$students, 'index'])->name('students');
            Route::post('/students', [$students, 'store'])->name('students.save');
            Route::post('/students/{id}/cancel', [$students, 'cancel'])->whereNumber('id')->name('students.cancel');
        });
        Route::middleware('permission:books.central|books.branch')->group(function () use ($store) {
            Route::get('/count', [$store, 'countForm'])->name('count');
            Route::post('/count', [$store, 'count'])->name('count.save');
        });
    });

    // Contract item 4 (module warehouse, closed by default): stores, permits and stocktaking by barcode. There is no delete route.
    Route::prefix('warehouse')->middleware('module.closed:warehouse')->name('warehouse.')->group(function () {
        $warehouse = \App\Http\Controllers\Warehouse\WarehouseController::class;
        $counts = \App\Http\Controllers\Warehouse\CountController::class;

        Route::middleware('permission:warehouse.view|warehouse.central|warehouse.branch')->group(function () use ($warehouse, $counts) {
            Route::get('/', [$warehouse, 'index'])->name('home');
            Route::get('/items/{id}', [$warehouse, 'card'])->whereNumber('id')->name('card');
            Route::get('/labels', [$warehouse, 'labels'])->name('labels');
            Route::get('/permits', [$warehouse, 'permits'])->name('permits');
            Route::get('/permits/{id}', [$warehouse, 'permit'])->whereNumber('id')->name('permits.show');
            Route::get('/permits/{id}/print', [$warehouse, 'printPermit'])->whereNumber('id')->name('permits.print');
            Route::get('/counts', [$counts, 'index'])->name('counts');
            Route::get('/counts/{id}', [$counts, 'show'])->whereNumber('id')->name('counts.show');
            Route::get('/counts/{id}/print', [$counts, 'print'])->whereNumber('id')->name('counts.print');
        });
        Route::middleware('permission:warehouse.central')->group(function () use ($warehouse) {
            Route::get('/items', [$warehouse, 'items'])->name('items');
            Route::post('/items', [$warehouse, 'saveItem'])->name('items.add');
            Route::post('/items/{id}', [$warehouse, 'saveItem'])->whereNumber('id')->name('items.update');
        });
        // which store: WarehouseController::keeps()
        Route::middleware('permission:warehouse.central|warehouse.branch')->group(function () use ($warehouse, $counts) {
            Route::get('/permits/new', [$warehouse, 'create'])->name('permits.new');
            Route::post('/permits', [$warehouse, 'store'])->name('permits.save');
            Route::post('/permits/{id}/receive', [$warehouse, 'receive'])->whereNumber('id')->name('permits.receive');
            Route::post('/permits/{id}/cancel', [$warehouse, 'cancel'])->whereNumber('id')->name('permits.cancel');
            Route::post('/counts', [$counts, 'start'])->name('counts.start');
            Route::post('/counts/{id}/items', [$counts, 'item'])->whereNumber('id')->name('counts.item');
            Route::post('/counts/{id}/close', [$counts, 'close'])->whereNumber('id')->name('counts.close');
            Route::post('/counts/{id}/cancel', [$counts, 'cancel'])->whereNumber('id')->name('counts.cancel');
        });
    });

    // Contract item 4 (module task_boards, closed by default): the task boards of the staff. There is no delete route.
    Route::prefix('tasks')->middleware('module.closed:task_boards')->name('tasks.')->group(function () {
        $tasks = \App\Http\Controllers\Tasks\TaskController::class;

        Route::middleware('permission:tasks.view|tasks.manage')->group(function () use ($tasks) {
            Route::get('/', [$tasks, 'index'])->name('home');
            Route::post('/{id}/move', [$tasks, 'move'])->whereNumber('id')->name('move'); // who may move it where: StaffTask::targetsFor()
        });
        Route::middleware('permission:tasks.manage')->group(function () use ($tasks) {
            Route::post('/', [$tasks, 'store'])->name('save');
            Route::post('/{id}', [$tasks, 'update'])->whereNumber('id')->name('update');
            Route::post('/{id}/cancel', [$tasks, 'cancel'])->whereNumber('id')->name('cancel');
        });
    });

    // Feature 013 (module video_portal, closed by default): the videos of the staff. There is no delete route and no address of a whole file.
    Route::prefix('videos')->middleware('module.closed:video_portal')->name('videos.')->group(function () {
        $videos = \App\Http\Controllers\Videos\VideoController::class;
        $admin = \App\Http\Controllers\Videos\VideoAdminController::class;

        Route::middleware('permission:videos.view|videos.manage')->group(function () use ($videos) {
            Route::get('/', [$videos, 'index'])->name('home');
            Route::get('/{id}', [$videos, 'show'])->whereNumber('id')->name('show');
            Route::get('/{id}/stream', [$videos, 'stream'])->whereNumber('id')->name('stream');
            Route::get('/{id}/poster', [$videos, 'poster'])->whereNumber('id')->name('poster');
            Route::post('/{id}/progress', [$videos, 'progress'])->whereNumber('id')->name('progress');
            Route::post('/{id}/like', [$videos, 'like'])->whereNumber('id')->name('like');
            Route::post('/{id}/comments', [$videos, 'addComment'])->whereNumber('id')->middleware('throttle:20,1,video-comments')->name('comments.add');
        });
        Route::middleware('permission:videos.manage')->group(function () use ($admin) {
            Route::get('/manage', [$admin, 'index'])->name('manage');
            Route::get('/new', [$admin, 'form'])->name('new');
            Route::post('/', [$admin, 'save'])->name('add');
            Route::get('/{id}/edit', [$admin, 'form'])->whereNumber('id')->name('edit');
            Route::post('/{id}', [$admin, 'save'])->whereNumber('id')->name('update');
            Route::post('/{id}/upload/start', [$admin, 'startUpload'])->whereNumber('id')->name('upload.start');
            Route::post('/{id}/upload', [$admin, 'addPart'])->whereNumber('id')->name('upload.part');
            Route::post('/comments/{id}/hide', [$admin, 'hideComment'])->whereNumber('id')->name('comments.hide');
        });
    });

    // The digital library (module digital_books, closed by default). There is no delete route.
    Route::prefix('digital-books')->middleware('module.closed:digital_books')->name('digital_books.')->group(function () {
        $digital = \App\Http\Controllers\DigitalBooks\DigitalBookController::class;

        Route::middleware('permission:digital_books.view|digital_books.manage|digital_books.approve')->group(function () use ($digital) {
            Route::get('/', [$digital, 'index'])->name('home');
            Route::get('/{id}/file', [$digital, 'file'])->whereNumber('id')->name('file');
            Route::get('/usage', [$digital, 'usage'])->name('usage'); // those who upload or approve
        });
        Route::middleware('permission:digital_books.manage')->group(function () use ($digital) {
            Route::get('/new', [$digital, 'form'])->name('new');
            Route::post('/', [$digital, 'save'])->name('add');
            Route::get('/categories', [$digital, 'categories'])->name('categories');
            Route::post('/categories', [$digital, 'saveCategory'])->name('categories.add');
            Route::post('/categories/{id}', [$digital, 'saveCategory'])->whereNumber('id')->name('categories.update');
            Route::get('/{id}/edit', [$digital, 'form'])->whereNumber('id')->name('edit');
            Route::post('/{id}', [$digital, 'save'])->whereNumber('id')->name('update');
        });
        Route::post('/{id}/status', [$digital, 'status'])->whereNumber('id')->middleware('permission:digital_books.approve')->name('status');
    });

    Route::get('/', function (Request $request) {
        $allAcademicYears = \App\Models\AcademicYear::selectable()->orderBy('id', 'desc')->get();
        $currentAcademicYear = \App\Models\AcademicYear::where('is_current', true)->first() ?: $allAcademicYears->first();

        return view('dashboard.index', [
            'initialSection'      => $request->query('section', 'dashboard'),
            'initialAction'       => $request->query('action', ''),
            'initialCourseId'     => max(1, (int) $request->query('course_id', $request->query('id', 1))),
            'initialSettingsTab'  => $request->query('tab', 'calendar'),
            'allAcademicYears'    => $allAcademicYears,
            'currentAcademicYear' => $currentAcademicYear,
            'instituteProfile'    => \App\Services\AdminSettingsService::getInstituteProfile(),
        ]);
    })->name('dashboard');

    // The procedures guide's script, cut out of its view so the browser keeps it; the address changes when the file does.
    Route::get('/sop-directory.js', function () {
        $view = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        $start = strpos($view, '<script>') + 8;

        return response(substr($view, $start, strrpos($view, '</script>') - $start), 200, [
            'Content-Type'  => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    })->name('sop-directory.js');

    // The dashboard's main script (its first <script> block), served the same way; per-user values come from dashBoot in the page.
    Route::get('/dashboard-scripts.js', function () {
        $view = file_get_contents(resource_path('views/dashboard/modals/scripts.blade.php'));
        $start = strpos($view, '<script>') + 8;

        return response(substr($view, $start, strpos($view, '</script>') - $start), 200, [
            'Content-Type'  => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    })->name('dashboard-scripts.js');

    Route::get('/settings', function (Request $request) {
        $tab = $request->query('tab', 'calendar');
        return redirect('/?section=settings&tab=' . urlencode($tab));
    });

    Route::get('/settings.php', function (Request $request) {
        $tab = $request->query('tab', 'calendar');
        return redirect('/?section=settings&tab=' . urlencode($tab));
    });

    Route::get('/edit_course', function (Request $request) {
        $id = $request->query('course_id', $request->query('id', 1));
        return redirect('/?section=curriculum&course_id=' . urlencode($id));
    });

    Route::get('/edit_course.php', function (Request $request) {
        $id = $request->query('course_id', $request->query('id', 1));
        return redirect('/?section=curriculum&course_id=' . urlencode($id));
    });

    Route::get('/study_and_exams', function (Request $request) {
        return redirect('/?section=study_and_exams');
    });

    Route::get('/study_and_exams.php', function (Request $request) {
        return redirect('/?section=study_and_exams');
    });

    Route::get('/data_quality', function (Request $request) {
        return redirect('/?section=data_quality');
    });

    Route::get('/data_quality.php', function (Request $request) {
        return redirect('/?section=data_quality');
    });

    Route::get('/student_workflow', function (Request $request) {
        return redirect('/?section=student_workflow');
    });

    Route::get('/student_workflow.php', function (Request $request) {
        return redirect('/?section=student_workflow');
    });

    Route::get('/branches', function (Request $request) {
        return redirect('/?section=branches_directory');
    });

    Route::get('/branches.php', function (Request $request) {
        return redirect('/?section=branches_directory');
    });

    Route::get('/branches_directory', function (Request $request) {
        return redirect('/?section=branches_directory');
    });

    Route::get('/add_branch', function (Request $request) {
        return redirect('/?section=branches_directory&action=new_branch');
    });

    Route::get('/add_branch.php', function (Request $request) {
        return redirect('/?section=branches_directory&action=new_branch');
    });
});

// ============================================================
// Public Cryptographic Document Verification Route (No Auth Required)
// ============================================================
Route::get('/results-lookup', [\App\Http\Controllers\PublicResultLookupController::class, 'form'])->name('results.lookup');
Route::post('/results-lookup', [\App\Http\Controllers\PublicResultLookupController::class, 'search'])
    ->middleware(['throttle:results-lookup', 'throttle:results-lookup-global'])
    ->name('results.lookup.search');
// 2.23.0: the first-semester / first-period report card, academic number plus national id (switch term_cards_lookup)
Route::get('/term-card-lookup', [\App\Http\Controllers\PublicTermCardLookupController::class, 'form'])->name('term-card.lookup');
Route::post('/term-card-lookup', [\App\Http\Controllers\PublicTermCardLookupController::class, 'search'])
    ->middleware(['throttle:results-lookup', 'throttle:results-lookup-global'])
    ->name('term-card.lookup.search');

Route::get('/verify/{uuid}', [\App\Http\Controllers\PublicVerificationController::class, 'show'])
    ->middleware(['throttle:15,1', 'throttle:verify-global'])
    ->name('document.verify');

// Feature 011: what the QR of an exam seat card opens (signed link). A whole hall may be scanned from one address in a few minutes.
Route::get('/exam-card/{seating}', [\App\Http\Controllers\ExamCardController::class, 'show'])
    ->whereNumber('seating')->middleware(['throttle:120,1', 'throttle:verify-global'])->name('exam-card.show');

// What the QR of a teacher's or an employee's identity card opens (signed link).
Route::get('/staff-card/{kind}/{id}', [\App\Http\Controllers\StaffCardController::class, 'check'])
    ->whereIn('kind', ['teacher', 'employee'])->whereNumber('id')->middleware(['throttle:60,1', 'throttle:verify-global'])->name('staff-card.check');

// Local QR images (feature 001 US5): generated server-side, no third-party service.
Route::get('/qr/verify-home.svg', [\App\Http\Controllers\Api\QrController::class, 'verifyHome'])
    ->middleware('throttle:60,1');
Route::get('/verify/{uuid}/qr.svg', [\App\Http\Controllers\Api\QrController::class, 'publicDocument'])
    ->where('uuid', '[0-9a-fA-F-]{36}')->middleware('throttle:15,1');


// ============================================================
// بوابة الأخطاء المخفية: مسار سري + كلمة سر مستقلة عن حسابات النظام.
// لا تُسجَّل المسارات إطلاقاً ما لم يُضبط ERROR_PORTAL_PASSWORD_HASH (فتعطي 404).
// ============================================================
if (config('error_portal.password_hash') !== '' && config('error_portal.path') !== '') {
    Route::prefix(config('error_portal.path'))->name('error-portal.')->group(function () {
        Route::get('/login', [\App\Http\Controllers\ErrorPortalController::class, 'showLogin'])->name('login');
        Route::post('/login', [\App\Http\Controllers\ErrorPortalController::class, 'login'])->name('login.post');

        Route::middleware(\App\Http\Middleware\EnsureErrorPortalUnlocked::class)->group(function () {
            Route::get('/', [\App\Http\Controllers\ErrorPortalController::class, 'index'])->name('index');
            Route::get('/logs/{log}', [\App\Http\Controllers\ErrorPortalController::class, 'show'])->name('show');
            Route::post('/logs/{log}/status', [\App\Http\Controllers\ErrorPortalController::class, 'updateStatus'])->name('status');
            Route::post('/logout', [\App\Http\Controllers\ErrorPortalController::class, 'logout'])->name('logout');
        });
    });
}
