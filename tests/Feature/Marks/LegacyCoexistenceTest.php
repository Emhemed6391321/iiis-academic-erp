<?php

namespace Tests\Feature\Marks;

use App\Models\AcademicYear;
use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Tests\Support\DbSnapshot;

/**
 * T088 / US9 / SC-007 / FR-032: the legacy grade tables stay untouched and are only ever read, branch-scoped, labelled
 * with the system that owns the year (academic_year_grade_systems); legacy write routes stay closed under `grading`.
 */
class LegacyCoexistenceTest extends MarksTestCase
{
    private const LEGACY_TABLES = ['grade_batches', 'student_grades', 'grade_logs'];

    private AcademicYear $legacyYear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->legacyYear = $this->currentYear();
        DB::table('academic_year_grade_systems')->updateOrInsert(
            ['academic_year_id' => $this->legacyYear->id],
            ['system' => 'LEGACY', 'created_at' => now(), 'updated_at' => now()]
        );
        // The module is closed until a super_admin opens it; the routes below sit behind module.closed:marks_entry.
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'فتح للاختبار'])->assertOk();
    }

    /** @return array{batch: int, grade: int, student: int} */
    private function legacyBatch(Branch $branch, int $semester = 1, string $status = 'HQ_APPROVED'): array
    {
        $dept = DB::table('departments')->value('id');
        $student = $this->enrollStudent($branch);
        $courseId = DB::table('courses')->insertGetId([
            'academic_year_id' => $this->legacyYear->id, 'study_year_id' => $this->level(1)->id, 'department_id' => $dept,
            'semester' => $semester, 'code' => 'LG' . random_int(1000, 9999) . $branch->id, 'name' => 'مادة قديمة',
            'credit_hours' => 2, 'weekly_hours' => 2, 'max_score' => 100, 'pass_min_score' => 50, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $batch = DB::table('grade_batches')->insertGetId([
            'batch_code' => 'LB-' . $branch->id . '-' . random_int(100000, 999999), 'branch_id' => $branch->id,
            'academic_year_id' => $this->legacyYear->id, 'study_year_id' => $this->level(1)->id, 'department_id' => $dept,
            'semester' => $semester, 'exam_type' => 'REGULAR', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $grade = DB::table('student_grades')->insertGetId([
            'grade_batch_id' => $batch, 'student_id' => $student->id, 'course_id' => $courseId,
            'coursework_grade' => 18.5, 'final_exam_grade' => 61, 'year_end_exam' => 70, 'period1_exam' => 12,
            'total_grade' => 79.5, 'letter_grade' => 'B', 'status' => 'PASS', 'period1_total' => 33, 'semester_total' => 80,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['batch' => $batch, 'grade' => $grade, 'student' => $student->id];
    }

    public function test_marks_migrations_leave_the_legacy_tables_byte_identical(): void
    {
        $this->legacyBatch($this->branchA);
        $before = DbSnapshot::capture(self::LEGACY_TABLES);

        // Re-running the backfill migration (idempotent, reads grade_batches only) must not touch the legacy tables.
        $migration = require base_path('database/migrations/2026_12_01_000004_create_academic_year_grade_systems_table.php');
        $migration->up();

        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES));
        $this->assertSame(1, DB::table('grade_batches')->count());
    }

    /** @isolates GET /api/v1/marks/legacy/years */
    public function test_years_are_branch_scoped_and_labelled_with_the_owning_system(): void
    {
        $this->legacyBatch($this->branchA);
        $this->legacyBatch($this->branchB);
        $before = DbSnapshot::capture(self::LEGACY_TABLES);

        $res = $this->actingAs($this->branchUser('branch_manager', $this->branchA))->getJson('/api/v1/marks/legacy/years')->assertOk();

        $rows = collect($res->json('data'))->keyBy('academic_year_id');
        $this->assertSame('LEGACY', $rows[$this->legacyYear->id]['system']);
        $this->assertTrue($rows[$this->legacyYear->id]['read_only']);
        $this->assertSame(1, $rows[$this->legacyYear->id]['legacy_batches'], 'only the caller branch batches are counted');
        $this->assertSame('MARKS', $rows[$this->yearId]['system'], 'a year with no stored decision belongs to the new system');
        $this->assertFalse($rows[$this->yearId]['read_only']);
        $this->assertSame(0, $rows[$this->yearId]['legacy_batches']);
        $this->assertNotEmpty($rows[$this->legacyYear->id]['system_label']);
        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES), 'GET is SELECT-only');

        // HQ sees every branch.
        $hq = $this->actingAs($this->superAdmin())->getJson('/api/v1/marks/legacy/years')->assertOk();
        $this->assertSame(2, collect($hq->json('data'))->firstWhere('academic_year_id', $this->legacyYear->id)['legacy_batches']);
    }

    /** @isolates GET /api/v1/marks/legacy/grades */
    public function test_grades_are_mapped_read_only_branch_scoped_and_never_expose_derived_columns(): void
    {
        $a = $this->legacyBatch($this->branchA);
        $this->legacyBatch($this->branchB);
        $before = DbSnapshot::capture(self::LEGACY_TABLES);
        $user = $this->branchUser('branch_manager', $this->branchA);

        $res = $this->actingAs($user)->getJson("/api/v1/marks/legacy/grades?year={$this->legacyYear->id}")->assertOk();
        $res->assertJsonPath('system', 'LEGACY')->assertJsonPath('read_only', true);
        $rows = $res->json('data');
        $this->assertCount(1, $rows, 'branch B legacy grades never leak');
        $this->assertSame($a['student'], $rows[0]['student_id']);

        $marks = collect($rows[0]['marks']);
        $this->assertEqualsWithDelta(18.5, (float) $marks->firstWhere('source_column', 'coursework_grade')['value'], 0.001);
        $this->assertSame('COURSEWORK', $marks->firstWhere('source_column', 'coursework_grade')['component']);
        $this->assertSame('EXAM', $marks->firstWhere('source_column', 'final_exam_grade')['component']);
        $this->assertSame('DIPLOMA_EXAM', $marks->firstWhere('source_column', 'year_end_exam')['component']);
        $this->assertSame('PERIOD', $marks->firstWhere('source_column', 'period1_exam')['component']);
        foreach (['total_grade', 'letter_grade', 'period1_total', 'semester_total'] as $derived) {
            $this->assertNull($marks->firstWhere('source_column', $derived), "{$derived} is derived and never mapped");
        }
        $this->assertStringNotContainsString('79.5', json_encode($rows), 'derived totals are not echoed');

        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES), 'GET is SELECT-only');
    }

    /** @isolates GET /api/v1/marks/legacy/grades */
    public function test_a_branch_user_asking_for_another_branch_gets_404_and_hq_may_filter(): void
    {
        $this->legacyBatch($this->branchA);
        $b = $this->legacyBatch($this->branchB);
        $user = $this->branchUser('branch_manager', $this->branchA);

        $this->actingAs($user)->getJson("/api/v1/marks/legacy/grades?year={$this->legacyYear->id}&branch={$this->branchB->id}")->assertStatus(404);
        $this->actingAs($user)->getJson("/api/v1/marks/legacy/grades?year={$this->legacyYear->id}&branch={$this->branchA->id}")->assertOk();

        $hq = $this->actingAs($this->superAdmin())->getJson("/api/v1/marks/legacy/grades?year={$this->legacyYear->id}&branch={$this->branchB->id}")->assertOk();
        $this->assertSame([$b['student']], array_column($hq->json('data'), 'student_id'));
        $this->actingAs($this->superAdmin())->getJson("/api/v1/marks/legacy/grades?year={$this->legacyYear->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    /** @isolates GET /api/v1/marks/legacy/grades */
    public function test_search_covers_the_whole_year_by_student_or_course_and_stays_branch_scoped(): void
    {
        $a = $this->legacyBatch($this->branchA);
        $this->legacyBatch($this->branchA);
        $this->legacyBatch($this->branchB);
        $student = \App\Models\Student::withoutGlobalScopes()->find($a['student']);
        $url = "/api/v1/marks/legacy/grades?year={$this->legacyYear->id}&per_page=1&q=";

        $byNumber = $this->actingAs($this->superAdmin())->getJson($url . urlencode((string) $student->academic_number))->assertOk();
        $this->assertSame([$a['student']], array_column($byNumber->json('data'), 'student_id'));
        $this->assertSame(1, $byNumber->json('meta.total'), 'the total counts the matches of the whole year');
        $byName = $this->actingAs($this->superAdmin())->getJson($url . urlencode($student->first_name . ' ' . $student->family_name))->assertOk();
        $this->assertContains($a['student'], array_column($byName->json('data'), 'student_id'));
        $this->assertSame(3, $this->actingAs($this->superAdmin())->getJson($url . urlencode('مادة قديمة'))->json('meta.total'), 'course name');
        $branch = $this->actingAs($this->branchUser('branch_manager', $this->branchA))->getJson($url . urlencode('مادة قديمة'))->assertOk();
        $this->assertSame(2, $branch->json('meta.total'), 'the search never crosses the branch scope');
        $this->assertSame(0, $this->actingAs($this->superAdmin())->getJson($url . 'zzzz-none')->json('meta.total'));
    }

    public function test_year_is_required_and_unknown_year_is_404(): void
    {
        $this->actingAs($this->superAdmin())->getJson('/api/v1/marks/legacy/grades')->assertStatus(422);
        $this->actingAs($this->superAdmin())->getJson('/api/v1/marks/legacy/grades?year=999999')->assertStatus(404);
    }

    public function test_a_marks_year_is_labelled_marks_and_not_read_only(): void
    {
        $res = $this->actingAs($this->superAdmin())->getJson("/api/v1/marks/legacy/grades?year={$this->yearId}")->assertOk();
        $res->assertJsonPath('system', 'MARKS')->assertJsonPath('read_only', false)->assertJsonCount(0, 'data');
    }

    /** @isolates GET /api/v1/marks/legacy/years */
    public function test_permission_and_closed_module_are_enforced(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/marks/legacy/years')->assertStatus(403);

        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();
        $this->actingAs($this->userWithRole('hq_exams_director'))->getJson('/api/v1/marks/legacy/years')->assertStatus(423);
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertNotSame(423, $this->actingAs($this->superAdmin())->getJson('/api/v1/marks/legacy/years')->getStatusCode());
    }

    public function test_legacy_write_routes_stay_closed_under_the_grading_module(): void
    {
        $batch = $this->legacyBatch($this->branchA)['batch'];
        $before = DbSnapshot::capture(self::LEGACY_TABLES);
        $su = $this->actingAs($this->superAdmin());
        $su->postJson('/api/v1/grades/batch-save', [])->assertStatus(423)->assertJson(['code' => 'MODULE_CLOSED']);
        $su->postJson("/api/v1/grades/batches/{$batch}/submit-hq")->assertStatus(423);
        $su->postJson("/api/v1/grades/batches/{$batch}/approve-hq")->assertStatus(423);
        $su->getJson('/api/v1/grades/sheet')->assertStatus(423);
        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES));
        $su->postJson("/api/v1/exams/batches/{$batch}/reject")->assertStatus(423);
    }
}
