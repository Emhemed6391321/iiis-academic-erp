<?php

namespace Tests\Feature\Teachers;

use App\Models\Branch;
use App\Models\StudyYear;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherDocument;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherQualification;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\User;
use App\Services\Teachers\TeacherPostingService;
use App\Services\Teachers\TeacherReports;
use Illuminate\Support\Facades\DB;

/** Branch A: a1, a2 and `shared` (primary B, additional A), plus one ended teacher. Branch B: b1 and `shared`. */
class TeacherReportsTest extends TeachersTestCase
{
    private Teacher $a1;
    private Teacher $a2;
    private Teacher $b1;
    private Teacher $shared;
    private Teacher $gone;
    private User $staffA;
    private User $central;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staffA = $this->staff();
        $this->central = $this->hq();
        $this->a1 = $this->teacher($this->branchA, [
            'full_name' => 'أحمد علي', 'birth_date' => '1960-01-01', 'is_verified' => true, 'external_service_years' => 2, 'weekly_quota' => 1,
            'phone' => '0911000001', 'job_title' => 'SENIOR_TEACHER', 'contract_type' => 'CONTRACT',
        ]);
        $this->a2 = $this->teacher($this->branchA, ['full_name' => 'سالمة عمر', 'gender' => 'FEMALE', 'birth_date' => '1990-06-01', 'weekly_quota' => 2, 'phone' => '0911000002']);
        $this->b1 = $this->teacher($this->branchB, ['full_name' => 'خالد منصور', 'phone' => '0911000003']);
        $this->shared = $this->teacher($this->branchB, ['full_name' => 'يوسف حسن', 'phone' => '0911000004']);
        app(TeacherPostingService::class)->openAdditional($this->shared, (int) $this->branchA->id, null);
        $this->gone = $this->teacher($this->branchA, ['full_name' => 'مفتاح سعيد', 'phone' => '0911000005']);
        app(TeacherPostingService::class)->endAll($this->gone, 'إنهاء الخدمة', $this->central);
        $this->gone->update(['status' => 'ENDED', 'ended_on' => '2027-01-15']);
    }

    public function test_teachers_list_counts_and_keeps_to_the_branch(): void
    {
        $report = $this->report($this->staffA, 'teachers');
        $this->assertEqualsCanonicalizing(['أحمد علي', 'سالمة عمر', 'يوسف حسن'], array_column($report['rows'], 'full_name'));
        $this->assertSame(['عدد المعلمين' => 3, 'ذكور' => 2, 'إناث' => 1, 'ملفات موثقة' => 1], $this->sum($report));
        $this->assertCount(3, $this->report($this->staffA, 'teachers', ['branch_id' => $this->branchB->id])['rows']);
        $this->assertSame(['مفتاح سعيد'], array_column($this->report($this->staffA, 'teachers', ['status' => 'ENDED'])['rows'], 'full_name'));
        $this->assertCount(4, $this->report($this->staffA, 'teachers', ['status' => 'ALL'])['rows']);
        $this->assertSame(['أحمد علي'], array_column($this->report($this->staffA, 'teachers', ['job_title' => 'SENIOR_TEACHER'])['rows'], 'full_name'));
        $this->assertSame(['سالمة عمر'], array_column($this->report($this->staffA, 'teachers', ['gender' => 'FEMALE'])['rows'], 'full_name'));
        $this->assertCount(4, $this->report($this->central, 'teachers')['rows']);

        // identity and phone only for those who may read the files
        $this->assertArrayHasKey('identity_number', $report['rows'][0]);
        $blind = $this->report($this->userWith(['teachers.reports'], $this->branchA), 'teachers');
        $this->assertArrayNotHasKey('identity_number', $blind['rows'][0]);
        $this->assertNotContains('phone', array_column($blind['columns'], 'key'));
    }

    public function test_branches_compare_only_for_the_general_administration(): void
    {
        $report = $this->report($this->central, 'branches');
        $a = collect($report['rows'])->firstWhere('branch', $this->branchA->name);
        $this->assertSame([3, 2, 1, 2, 1, 1], [$a['total'], $a['primary'], $a['additional'], $a['male'], $a['female'], $a['verified']]);
        $this->assertSame([2, 1], [$a['appointed'], $a['contract']]);
        $this->assertSame(2, collect($report['rows'])->firstWhere('branch', $this->branchB->name)['total']);
        $this->assertSame(['المعلمون دون تكرار' => 4, 'يعملون في أكثر من فرع' => 1, 'ملفات موثقة' => 1], $this->sum($report));

        $own = $this->report($this->staffA, 'branches', ['branch_id' => $this->branchB->id]);
        $this->assertSame([$this->branchA->name], array_column($own['rows'], 'branch'));
        $this->assertSame(1, $this->sum($own)['يعملون في أكثر من فرع']);
    }

    public function test_load_and_coverage(): void
    {
        $this->timetable();

        $rows = collect($this->report($this->staffA, 'load')['rows'])->keyBy('full_name');
        $this->assertCount(3, $rows);
        $this->assertSame([2, 2, 1, 1, 'زيادة'], $this->pick($rows['أحمد علي'], ['here', 'lessons', 'quota', 'difference', 'state']));
        $this->assertSame([2, 2, 2, 0, 'مكتمل'], $this->pick($rows['سالمة عمر'], ['here', 'lessons', 'quota', 'difference', 'state']));
        $this->assertSame([0, 1, 16, -15, 'أقل من النصاب'], $this->pick($rows['يوسف حسن'], ['here', 'lessons', 'quota', 'difference', 'state']));
        $all = $this->report($this->central, 'load');
        $this->assertSame(['بلا حصص' => 1, 'أقل من النصاب' => 1, 'مكتمل' => 1, 'زيادة' => 1], $this->sum($all));
        $this->assertArrayNotHasKey('here', $all['rows'][0]);

        $coverage = $this->report($this->staffA, 'coverage', ['branch_id' => $this->branchB->id]);
        $this->assertSame([['حصص ناقصة', 3, 2], ['بلا معلم', 2, 0]], array_map(fn ($r) => [$r['state'], $r['weekly'], $r['scheduled']], $coverage['rows']));
        $this->assertSame(['مقررات الفصول' => 3, 'مكتملة' => 1, 'بلا معلم' => 1, 'حصص ناقصة' => 1], $this->sum($coverage));
        $this->assertSame(['مقررات الفصول' => 6, 'مكتملة' => 2, 'بلا معلم' => 3, 'حصص ناقصة' => 1], $this->sum($this->report($this->central, 'coverage')));
    }

    public function test_qualifications_service_and_completeness(): void
    {
        $this->files();

        $report = $this->report($this->staffA, 'qualifications');
        $a1 = collect($report['rows'])->firstWhere('full_name', 'أحمد علي');
        $this->assertSame(['ماجستير', 2010, 1], $this->pick($a1, ['degree', 'year', 'courses']));
        $this->assertSame(['عدد المعلمين' => 3, 'ماجستير' => 1, 'دبلوم متوسط' => 1, 'بلا مؤهل مسجل' => 1], $this->sum($report));
        $this->assertSame(['يوسف حسن'], array_column($this->report($this->staffA, 'qualifications', ['degree_level' => 'NONE'])['rows'], 'full_name'));

        $service = $this->report($this->staffA, 'service');
        $this->assertSame(['أحمد علي', 'يوسف حسن', 'سالمة عمر'], array_column($service['rows'], 'full_name'));
        $this->assertSame([67, 11, 2, 13], $this->pick($service['rows'][0], ['age', 'years', 'external', 'total']));
        $sum = $this->sum($service);
        $this->assertSame([1, 1, 1], [$sum['من 30 إلى 39'], $sum['من 40 إلى 49'], $sum['60 فأكثر']]);

        $files = $this->report($this->staffA, 'completeness');
        $this->assertSame([['يوسف حسن', 33, 6], ['سالمة عمر', 44, 5], ['أحمد علي', 100, 0]], array_map(fn ($r) => $this->pick($r, ['full_name', 'percent', 'count']), $files['rows']));
        $this->assertSame(['عدد المعلمين' => 3, 'ملفات مكتملة' => 1, 'ملفات ناقصة' => 2, 'متوسط الاكتمال %' => 59], $this->sum($files));
    }

    public function test_movements_and_additional_branches(): void
    {
        $this->movements();

        $mine = $this->report($this->staffA, 'movements');
        $this->assertSame(['TM-2', 'TM-1'], array_column($mine['rows'], 'number'));
        $this->assertSame(['عدد الطلبات' => 2, 'بانتظار الفرع المستقبل' => 1, 'بانتظار الإدارة العامة' => 1], $this->sum($mine));
        $this->assertCount(3, $this->report($this->central, 'movements')['rows']);
        $this->assertSame(['TM-1'], array_column($this->report($this->staffA, 'movements', ['status' => 'PENDING_CENTRAL'])['rows'], 'number'));
        $this->assertSame([], $this->report($this->staffA, 'movements', ['from' => '2027-02-02'])['rows']);

        app(TeacherPostingService::class)->openAdditional($this->a2, (int) $this->branchB->id, null);
        app(TeacherPostingService::class)->openAdditional($this->b1, $this->third(), null);
        $additional = $this->report($this->staffA, 'additional', ['branch_id' => $this->branchB->id]);
        $this->assertEqualsCanonicalizing(['سالمة عمر', 'يوسف حسن'], array_column($additional['rows'], 'full_name'));
        $this->assertCount(3, $this->report($this->central, 'additional')['rows']);
    }

    public function test_the_movements_report_does_not_name_a_teacher_a_branch_only_asked_for(): void
    {
        TeacherMovement::create([
            'movement_number' => 'TM-9', 'teacher_id' => $this->a1->id, 'type' => 'ADDITIONAL', 'from_branch_id' => $this->branchA->id,
            'to_branch_id' => $this->branchB->id, 'reason' => 'سبب الطلب', 'status' => 'CANCELLED', 'requested_by' => $this->central->id,
        ]);
        $staffB = $this->staff($this->branchB);

        $row = $this->report($staffB, 'movements')['rows'][0];
        $this->assertSame([TeacherMovement::HIDDEN_NAME, ''], [$row['full_name'], $row['file_number']]);
        $this->get('/teachers/reports/movements/print')->assertOk()->assertSee(TeacherMovement::HIDDEN_NAME)->assertDontSee($this->a1->full_name);
        $this->assertSame($this->a1->full_name, $this->report($this->central, 'movements')['rows'][0]['full_name']);
        $this->assertSame($this->a1->full_name, $this->report($this->staffA, 'movements')['rows'][0]['full_name']);
    }

    public function test_attendance_and_substitutions_of_a_period(): void
    {
        $this->attendanceAndSubstitution();

        $now = $this->report($this->staffA, 'attendance', ['branch_id' => $this->branchB->id]);
        $this->assertSame(['أحمد علي' => [1, 0], 'يوسف حسن' => [0, 1]], $this->attendanceOf($now, ['present', 'absent']));
        $january = $this->report($this->staffA, 'attendance', ['month' => '2027-01']);
        $this->assertSame(['أحمد علي' => [1, 1, 10]], $this->attendanceOf($january, ['late', 'absent', 'minutes']));
        $this->assertSame($january['rows'], $this->report($this->staffA, 'attendance', ['from' => '2027-01-01', 'to' => '2027-01-31'])['rows']);
        $this->assertCount(3, $this->report($this->central, 'attendance')['rows']);

        $subs = $this->report($this->staffA, 'substitutions');
        $this->assertSame(['2027-02-01', 1, 'أحمد علي', 'سالمة عمر', 'نُفذت'], $this->pick($subs['rows'][0], ['date', 'period', 'absent', 'substitute', 'status']));
        $this->assertSame(1, $this->sum($subs)['نُفذت']);
        $this->assertSame([], $this->report($this->staff($this->branchB), 'substitutions')['rows']);
    }

    public function test_notes_and_applied_filters_reach_the_screen_and_the_print(): void
    {
        $this->timetable();
        $this->attendanceAndSubstitution();

        $this->assertStringContainsString('المعلمون دون تكرار', $this->report($this->central, 'branches')['notes'][0]);
        $this->actingAs($this->staffA)->get('/teachers/reports/attendance/print?month=2027-01')->assertOk()
            ->assertSee('الفترة من <span dir="ltr">2027-01-01</span> إلى <span dir="ltr">2027-01-31</span>', false)->assertDontSee('من تاريخ');

        $this->get('/teachers/reports/teachers/print?gender=FEMALE&job_title=TEACHER')->assertOk()
            ->assertSee('<strong>الحالة:</strong> على رأس العمل', false)->assertSee('<strong>الجنس:</strong> أنثى', false)
            ->assertSee('<strong>المسمى الوظيفي:</strong> معلم', false)->assertDontSee('<strong>نوع التعاقد:</strong>', false);
        $this->get('/teachers/reports/movements/print?type=TRANSFER&status=PENDING_CENTRAL&from=2027-01-01')->assertOk()
            ->assertSee('<strong>نوع الطلب:</strong> نقل', false)->assertSee('<strong>الحالة:</strong> بانتظار الإدارة العامة', false)
            ->assertSee('<strong>من تاريخ:</strong> <span dir="ltr">2027-01-01</span>', false);
    }

    public function test_only_an_end_date_reports_its_own_month_and_a_shared_teacher_counts_once(): void
    {
        $this->attendanceAndSubstitution();
        TeacherAttendance::create([
            'branch_id' => $this->branchB->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $this->shared->id,
            'record_date' => '2027-01-31', 'status' => 'ABSENT', 'recorded_by' => $this->central->id,
        ]);

        // the page prefills the month with the current one
        $report = $this->report($this->central, 'attendance', ['month' => '2027-02', 'to' => '2027-01-31']);
        $this->assertStringContainsString('الفترة من 2027-01-01 إلى 2027-01-31', $report['notes'][0]);
        $all = $this->report($this->central, 'attendance', ['from' => '2027-01-01', 'to' => '2027-02-28']);
        $this->assertSame(4, count($all['rows']));
        $this->assertSame(3, $this->sum($all)['عدد المعلمين']);
        $this->assertContains('دقائق التأخير', array_column($all['columns'], 'label'));
    }

    public function test_coverage_includes_a_course_of_no_year(): void
    {
        $level = StudyYear::create(['name' => 'سنة بلا عام', 'level_order' => 8]);
        $this->course(['study_year_id' => $level->id, 'academic_year_id' => null]);
        $this->teachingClass($this->branchA, ['study_year_id' => $level->id]);

        $this->assertSame(1, $this->sum($this->report($this->staffA, 'coverage'))['مقررات الفصول']);
    }

    public function test_duplicates_are_for_the_general_administration(): void
    {
        $this->teacher($this->branchB, ['full_name' => 'احمد على', 'birth_date' => '1960-01-01', 'phone' => '0911000009']);
        $this->teacher($this->branchB, ['full_name' => 'عبد الله سالم', 'birth_date' => '1970-05-05', 'phone' => '+218 91 100 0002']);

        $report = $this->report($this->central, 'duplicates');
        $this->assertSame(['تشابه في الاسم وتاريخ الميلاد' => 1, 'تشابه في رقم الهاتف' => 1], $this->sum($report));
        $this->assertSame([1, 1, 2, 2], array_column($report['rows'], 'group'));
        $this->assertSame(['أحمد علي', 'احمد على', 'سالمة عمر', 'عبد الله سالم'], array_column($report['rows'], 'full_name'));

        $this->actingAs($this->staffA)->getJson('/api/v1/teachers/reports/duplicates')->assertStatus(403)->assertJson(['success' => false, 'code' => 'forbidden']);
        $this->actingAs($this->staffA)->getJson('/api/v1/teachers/reports/duplicates/export')->assertStatus(403);
        $this->actingAs($this->staffA)->get('/teachers/reports/duplicates')->assertStatus(403);
        $this->actingAs($this->staffA)->get('/teachers/reports/duplicates/print')->assertStatus(403);
        $this->actingAs($this->staffA)->get('/teachers/reports')->assertOk()->assertSee('قائمة المعلمين')->assertDontSee('الملفات المتشابهة');
        $this->actingAs($this->central)->get('/teachers/reports')->assertOk()->assertSee('الملفات المتشابهة');
    }

    public function test_every_export_opens_with_the_rows_of_the_screen_and_every_page_renders(): void
    {
        $this->a2->update(['full_name' => '=1+1 <f>2+2</f>']);
        $this->timetable();
        $this->files();
        $this->movements();
        $this->attendanceAndSubstitution();
        $this->teacher($this->branchB, ['full_name' => 'أحمد علي', 'birth_date' => '1960-01-01', 'phone' => '0911000009']);
        \App\Models\Teachers\TeacherVisit::create(['kind' => 'FIELD', 'branch_id' => $this->branchA->id, 'visit_date' => '2027-02-01', 'supervisor_name' => 'موجه', 'findings' => 'ملاحظة', 'created_by' => $this->central->id]);

        foreach (TeacherReports::CATALOG as $key => $entry) {
            $report = $this->report($this->central, $key);
            $this->assertNotEmpty($report['rows'], $key);
            $this->assertSame([$key, $entry['title'], $entry['filters']], [$report['key'], $report['title'], $report['filters']]);

            $response = $this->actingAs($this->central)->get("/api/v1/teachers/reports/{$key}/export")->assertOk();
            $sheet = \Shuchkin\SimpleXLSX::parseData($response->getContent());
            $this->assertNotFalse($sheet, $key);
            $cells = $sheet->rows();
            $this->assertSame(array_column($report['columns'], 'label'), array_slice($cells[3], 0, count($report['columns'])), $key);
            foreach ($report['rows'] as $i => $row) {
                foreach ($report['columns'] as $c => $column) {
                    $this->assertSame((string) ($row[$column['key']] ?? ''), (string) $cells[4 + $i][$c], "{$key} row {$i} {$column['key']}");
                }
            }
            $this->assertSame('', (string) $cells[4 + count($report['rows'])][0], "{$key}: no extra data row");

            $this->actingAs($this->central)->get("/teachers/reports/{$key}")->assertOk()->assertSee($entry['title'])->assertSee('pageFn', false);
            $this->actingAs($this->central)->get("/teachers/reports/{$key}/print")->assertOk()->assertSee($entry['title']);
        }
        $this->assertStringNotContainsString('<f>', (string) $this->actingAs($this->central)->get('/teachers/reports/teachers/print')->getContent());
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'TEACHERS_LIST_EXPORTED')->count());
        $this->actingAs($this->staffA)->get('/teachers/reports/teachers/print?branch_id=' . $this->branchB->id)
            ->assertOk()->assertSee('يوسف حسن')->assertDontSee('خالد منصور');
    }

    public function test_refusals(): void
    {
        $viewer = $this->userWith(['teachers.view'], $this->branchA);
        foreach (['/api/v1/teachers/reports/teachers', '/api/v1/teachers/reports/teachers/export', '/teachers/reports', '/teachers/reports/teachers', '/teachers/reports/teachers/print'] as $url) {
            $this->actingAs($viewer)->getJson($url)->assertStatus(403);
        }
        foreach (['/api/v1/teachers/reports/nothing', '/api/v1/teachers/reports/nothing/export', '/teachers/reports/nothing', '/teachers/reports/nothing/print'] as $url) {
            $this->actingAs($this->central)->getJson($url)->assertStatus(404);
        }
        foreach (['teachers?branch_id=abc', 'teachers?status=GONE', 'movements?status=ACTIVE', 'attendance?month=2027', 'attendance?from=2027-02-02&to=2027-02-01', 'load?year_id=999999'] as $query) {
            $this->actingAs($this->central)->getJson('/api/v1/teachers/reports/' . $query)->assertStatus(422);
        }
    }

    // ------------------------------------------------------------------ data

    private function timetable(): void
    {
        $level = StudyYear::create(['name' => 'سنة التقارير', 'level_order' => 9]);
        [$k1, $k2, $k3] = array_map(fn ($h) => $this->course(['study_year_id' => $level->id, 'weekly_hours' => $h]), [2, 3, 2]);
        $periods = $this->periods();
        $class = $this->teachingClass($this->branchA, ['study_year_id' => $level->id]);
        $one = $this->assignment($this->a1, $class, $k1);
        $this->lesson($one, 1, $periods[1]);
        $this->lesson($one, 2, $periods[1]);
        $two = $this->assignment($this->a2, $class, $k2, 3);
        $this->lesson($two, 1, $periods[2]);
        $this->lesson($two, 2, $periods[2]);
        $there = $this->assignment($this->shared, $this->teachingClass($this->branchB, ['study_year_id' => $level->id]), $k1, 1);
        $this->lesson($there, 3, $this->periods($this->branchB)[1]);
    }

    private function files(): void
    {
        foreach ([[$this->a1, 'DEGREE', 'BACHELOR', 2000], [$this->a1, 'DEGREE', 'MASTER', 2010], [$this->a1, 'COURSE', null, 2012], [$this->a2, 'DEGREE', 'DIPLOMA', 2011]] as [$teacher, $kind, $level, $year]) {
            TeacherQualification::create(['teacher_id' => $teacher->id, 'kind' => $kind, 'degree_level' => $level, 'title' => 'مؤهل', 'year' => $year]);
        }
        $this->a1->update(['specialization' => 'الفقه', 'marital_status' => 'MARRIED', 'address' => 'طرابلس', 'emergency_phone' => '0910000000']);
        TeacherDocument::create(['teacher_id' => $this->a1->id, 'doc_type' => 'IDENTITY', 'vault_path' => 'x', 'mime' => 'image/png', 'uploaded_by' => $this->central->id]);
    }

    private function third(): int
    {
        return (int) Branch::query()->whereNotIn('id', [$this->branchA->id, $this->branchB->id])->value('id');
    }

    private function movements(): void
    {
        foreach ([['TM-1', $this->a1, $this->branchA->id, $this->branchB->id, 'PENDING_CENTRAL'], ['TM-2', $this->b1, $this->branchB->id, $this->branchA->id, 'PENDING_RECEIVER'],
            ['TM-3', $this->shared, $this->branchB->id, $this->third(), 'COMPLETED']] as [$number, $teacher, $from, $to, $status]) {
            TeacherMovement::create([
                'movement_number' => $number, 'teacher_id' => $teacher->id, 'type' => 'TRANSFER', 'from_branch_id' => $from, 'to_branch_id' => $to, 'reason' => 'سبب الطلب',
                'status' => $status, 'requested_by' => $this->central->id, 'active_slot' => $status === 'COMPLETED' ? null : 1,
            ]);
        }
    }

    private function attendanceAndSubstitution(): void
    {
        $a = $this->branchA->id;
        foreach ([[$this->a1, $a, '2027-02-01', 'PRESENT', 0], [$this->a1, $a, '2027-01-31', 'LATE', 10], [$this->a1, $a, '2027-01-28', 'ABSENT', 0],
            [$this->shared, $a, '2027-02-01', 'ABSENT', 0], [$this->b1, $this->branchB->id, '2027-02-01', 'PRESENT', 0]] as [$teacher, $branch, $date, $status, $late]) {
            TeacherAttendance::create([
                'branch_id' => $branch, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id, 'record_date' => $date, 'status' => $status,
                'late_minutes' => $late, 'recorded_by' => $this->central->id,
            ]);
        }
        $periods = DB::table('teaching_periods')->where('branch_id', $a)->exists()
            ? \App\Models\Teachers\TeachingPeriod::query()->where('branch_id', $a)->get()->keyBy('period_no') : collect($this->periods());
        $lesson = $this->lesson($this->assignment($this->a1, $this->teachingClass()), 4, $periods[1]);
        TeacherSubstitution::create([
            'branch_id' => $a, 'academic_year_id' => $this->year->id, 'record_date' => '2027-02-01', 'timetable_entry_id' => $lesson->id,
            'teaching_period_id' => $periods[1]->id, 'absent_teacher_id' => $this->a1->id, 'substitute_teacher_id' => $this->a2->id, 'status' => 'DONE',
            'created_by' => $this->central->id,
        ]);
    }

    private function report(User $user, string $key, array $query = []): array
    {
        return $this->actingAs($user)->getJson("/api/v1/teachers/reports/{$key}?" . http_build_query($query))->assertOk()->json('data');
    }

    private function sum(array $report): array
    {
        return array_column($report['summary'], 'value', 'label');
    }

    private function pick(array $row, array $keys): array
    {
        return array_map(fn ($k) => $row[$k], $keys);
    }

    private function attendanceOf(array $report, array $keys): array
    {
        return collect($report['rows'])->mapWithKeys(fn ($r) => [$r['full_name'] => $this->pick($r, $keys)])->all();
    }
}
