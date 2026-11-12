<?php

namespace Tests\Feature\Documents;

use App\Models\Department;
use App\Models\Marks\SeatNumber;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Marks\BuildsSeats;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/** Owner decision 2026-11-12: printed sheets, old grades and student prints show a section user only the students of their sections. */
class SectionScopeSheetsTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    private Department $secA;

    private Department $secB;

    private function world(): array
    {
        $this->seatWorld();
        $this->publishRules();
        $this->openPeriod('S1_EXAM');
        FeatureSwitch::set('official_documents', true);
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
        $a = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'أحمدالأول', 'department_id' => $this->secA->id]);
        $b = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'بكرالثاني', 'department_id' => $this->secB->id]);
        $n = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'نونالثالث']);
        DB::table('student_enrollments')->where('id', $n->id)->update(['department_id' => null]);

        return [$a, $b, $n];
    }

    private function restricted(string $role = 'branch_manager'): User
    {
        $u = $this->branchUser($role);
        DB::table('user_sections')->insert(['user_id' => $u->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function grant(User $user, string $code): void
    {
        $id = \App\Models\Permission::where('code', $code)->value('id');
        DB::table('user_permissions')->insertOrIgnore(['user_id' => $user->id, 'permission_id' => $id, 'is_granted' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @isolates GET api/v1/documents/sheets/mark-sheet/{id} */
    public function test_the_mark_sheet_print_shows_only_the_own_sections(): void
    {
        $this->world();
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM'));
        $url = '/api/v1/documents/sheets/mark-sheet/' . $sheet->id;

        $html = $this->actingAs($this->restricted())->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('أحمدالأول', $html);
        $this->assertStringNotContainsString('بكرالثاني', $html);
        $this->assertStringNotContainsString('نونالثالث', $html, 'a student with no section is hidden');

        $all = $this->actingAs($this->branchUser('branch_manager'))->get($url)->assertOk()->getContent();
        foreach (['أحمدالأول', 'بكرالثاني', 'نونالثالث'] as $name) {
            $this->assertStringContainsString($name, $all);
        }
        $hq = $this->superAdmin();
        DB::table('user_sections')->insert(['user_id' => $hq->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('بكرالثاني', $this->actingAs($hq)->get($url)->assertOk()->getContent());
    }

    /**
     * @isolates GET api/v1/documents/sheets/seat-numbers
     * @isolates GET api/v1/marks/seats/candidates-sheet
     */
    public function test_the_seat_and_candidates_lists_show_only_the_own_sections(): void
    {
        [$a, $b, $n] = $this->world();
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $q = http_build_query(['year' => $this->yearId, 'level' => $this->level(1)->id]);
        $u = $this->restricted();

        foreach (['/api/v1/documents/sheets/seat-numbers?', '/api/v1/marks/seats/candidates-sheet?'] as $url) {
            $html = $this->actingAs($u)->get($url . $q)->assertOk()->getContent();
            $this->assertStringContainsString('أحمدالأول', $html);
            $this->assertStringNotContainsString('بكرالثاني', $html);
            $this->assertStringNotContainsString('نونالثالث', $html);
            $this->assertStringNotContainsString($this->seatOf($b), $html);

            $full = $this->actingAs($this->branchUser('branch_manager'))->get($url . $q)->assertOk()->getContent();
            $this->assertStringContainsString('بكرالثاني', $full);
            $this->assertStringContainsString('نونالثالث', $full);
        }
    }

    /** Creates one legacy batch holding a grade row per given enrollment; returns the batch id. */
    private function legacy(StudentEnrollment ...$enrollments): int
    {
        DB::table('academic_year_grade_systems')->updateOrInsert(['academic_year_id' => $this->yearId], ['system' => 'LEGACY', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'فتح للاختبار'])->assertOk();
        $dept = DB::table('departments')->value('id');
        $courseId = DB::table('courses')->insertGetId([
            'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id, 'department_id' => $dept, 'semester' => 1,
            'code' => 'LG1', 'name' => 'مادة قديمة', 'credit_hours' => 2, 'weekly_hours' => 2, 'max_score' => 100, 'pass_min_score' => 50,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $batch = DB::table('grade_batches')->insertGetId([
            'batch_code' => 'LB-S', 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id,
            'department_id' => $dept, 'semester' => 1, 'exam_type' => 'REGULAR', 'status' => 'HQ_APPROVED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($enrollments as $e) {
            DB::table('student_grades')->insert([
                'grade_batch_id' => $batch, 'student_id' => $e->student_id, 'course_id' => $courseId, 'coursework_grade' => 18.5,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $batch;
    }

    /**
     * @isolates GET /api/v1/marks/legacy/years
     * @isolates GET /api/v1/marks/legacy/grades
     */
    public function test_old_grades_are_filtered_by_the_enrollment_section_of_the_batch_year(): void
    {
        [$a, $b, $n] = $this->world();
        $this->legacy($a, $b, $n);
        $u = $this->restricted();

        $rows = $this->actingAs($u)->getJson("/api/v1/marks/legacy/grades?year={$this->yearId}")->assertOk();
        $this->assertSame([$a->student_id], collect($rows->json('data'))->pluck('student_id')->all());
        $this->assertSame(1, $rows->json('meta.total'));
        $years = collect($this->actingAs($u)->getJson('/api/v1/marks/legacy/years')->json('data'))->firstWhere('academic_year_id', $this->yearId);
        $this->assertSame(1, $years['legacy_batches']);

        $this->assertSame(3, $this->actingAs($this->branchUser('branch_manager'))->getJson("/api/v1/marks/legacy/grades?year={$this->yearId}")->json('meta.total'));
        $this->assertSame(3, $this->actingAs($this->superAdmin())->getJson("/api/v1/marks/legacy/grades?year={$this->yearId}")->json('meta.total'));
    }

    /** A restricted user whose sections hold none of the old rows sees an empty list and no batch count. */
    public function test_old_grades_of_other_sections_only_leave_the_list_empty(): void
    {
        [, $b] = $this->world();
        $this->legacy($b);
        $u = $this->restricted();

        $this->assertSame(0, $this->actingAs($u)->getJson("/api/v1/marks/legacy/grades?year={$this->yearId}")->json('meta.total'));
        $years = collect($this->actingAs($u)->getJson('/api/v1/marks/legacy/years')->json('data'))->firstWhere('academic_year_id', $this->yearId);
        $this->assertSame(0, $years['legacy_batches']);
    }

    /**
     * @isolates GET api/v1/students/{student}/confidential-report
     * @isolates GET api/v1/students/{student}/certificates/enrollment
     * @isolates GET api/v1/students/{student}/certificates/conduct
     */
    public function test_student_prints_are_404_outside_the_sections(): void
    {
        [$a, $b, $n] = $this->world();
        $u = $this->restricted();
        $this->grant($u, 'reports.print_official');

        foreach (['confidential-report', 'certificates/enrollment', 'certificates/conduct'] as $path) {
            $this->actingAs($u)->getJson("/api/v1/students/{$b->student_id}/{$path}")->assertStatus(404);
            $this->actingAs($u)->getJson("/api/v1/students/{$n->student_id}/{$path}")->assertStatus(404);
            $this->assertNotSame(404, $this->actingAs($u)->getJson("/api/v1/students/{$a->student_id}/{$path}")->status(), $path);
        }
        $free = $this->branchUser('branch_manager');
        $this->grant($free, 'reports.print_official');
        $this->assertNotSame(404, $this->actingAs($free)->getJson("/api/v1/students/{$b->student_id}/confidential-report")->status());
    }

    /**
     * The old grade sheet routes are closed for everyone (module "grading", shield), so the controller is called directly:
     * the section filter is a second lock behind them.
     */
    public function test_the_old_grade_sheet_filters_rows_and_refuses_a_foreign_save(): void
    {
        [$a, $b, $n] = $this->world();
        $batch = $this->legacy($a, $b, $n);
        $courseId = (int) DB::table('student_grades')->where('grade_batch_id', $batch)->value('course_id');
        DB::table('grade_batches')->where('id', $batch)->update(['status' => 'DRAFT']);
        \App\Models\OperationalWindow::where('window_type', 'S1_COURSEWORK')->delete();
        \App\Models\OperationalWindow::create([
            'academic_year_id' => \App\Models\AcademicYear::where('is_current', true)->value('id'), 'window_type' => 'S1_COURSEWORK', 'title' => 'رصد', 'is_active' => true,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
        $u = $this->restricted();
        \Illuminate\Support\Facades\Auth::login($u);
        $controller = app(\App\Http\Controllers\Api\FastGradeEntryController::class);

        $r = $controller->getGradeSheet(\Illuminate\Http\Request::create('/x', 'GET', ['academic_year_id' => $this->yearId, 'course_id' => $courseId, 'semester' => 1]))->getData(true);
        $this->assertSame([$a->student_id], collect($r['sheet'])->pluck('student_id')->all());

        $rowB = (int) DB::table('student_grades')->where('grade_batch_id', $batch)->where('student_id', $b->student_id)->value('id');
        $rowA = (int) DB::table('student_grades')->where('grade_batch_id', $batch)->where('student_id', $a->student_id)->value('id');
        $save = fn (int $row) => $controller->saveBatchGrades(\Illuminate\Http\Request::create('/x', 'POST', ['batch_id' => $batch, 'grades' => [['id' => $row, 'coursework' => 5]]]));
        try {
            $save($rowB);
            $this->fail('a foreign save must be refused');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('من خارج شعبك', $e->getMessage());
        }
        $this->assertEquals(18.5, DB::table('student_grades')->where('id', $rowB)->value('coursework_grade'), 'the foreign mark is untouched');
        $save($rowA);
        $this->assertEquals(5, DB::table('student_grades')->where('id', $rowA)->value('coursework_grade'), 'an own-section save still works');
    }
}
