<?php

namespace Tests\Feature\Safety;

use App\Models\AcademicYear;
use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/** US2 / FR-010: duplicateCourses is purely additive; `overwrite` is accepted and ignored. */
class DuplicateCoursesNeverDeletesTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    private AcademicYear $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDeletionFixtures();
        // A course with no year counts as the current year's, so only this test's own courses may be in the source.
        DB::table('courses')->whereNull('academic_year_id')->delete();
        $this->target = AcademicYear::create([
            'code' => '2032-2033', 'name' => '2032/2033', 'start_date' => '2032-09-01', 'end_date' => '2033-06-30',
            'is_current' => false, 'is_locked' => false, 'status' => 'DRAFT',
        ]);
    }

    private function dup(array $extra = [])
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/settings/duplicate-courses', array_merge([
            'source_year_id' => $this->year->id, 'target_year_id' => $this->target->id,
        ], $extra));
    }

    public function test_empty_target_receives_the_copies_and_report_has_the_new_shape(): void
    {
        $this->makeCourse($this->year->id, 'A1');
        $this->makeCourse($this->year->id, 'A2');

        $this->dup()->assertOk()
            ->assertJsonPath('status', 'success')->assertJsonPath('copied', 2)->assertJsonPath('skipped', 0)
            ->assertJsonPath('skipped_codes', [])->assertJsonPath('overwrite_ignored', false);
        $this->assertSame(2, Course::where('academic_year_id', $this->target->id)->count());
    }

    public function test_overwrite_true_never_deletes_target_courses_even_with_grades(): void
    {
        $this->makeCourse($this->year->id, 'B1');
        $existing = $this->makeCourse($this->target->id, 'B1'); // same offering in target, has grades
        $this->makeGrade($this->makeStudent(), $existing, $this->target->id);
        $untouched = $this->makeCourse($this->target->id, 'ONLY-TARGET');

        $r = $this->dup(['overwrite' => true]);

        $r->assertOk()->assertJsonPath('overwrite_ignored', true)->assertJsonPath('copied', 0)
            ->assertJsonPath('skipped', 1)->assertJsonPath('skipped_codes', ['B1']);
        $this->assertNotNull(Course::find($existing->id));
        $this->assertNotNull(Course::find($untouched->id));
        $this->assertSame(1, DB::table('student_grades')->where('course_id', $existing->id)->count());
    }

    public function test_overwrite_with_a_non_empty_target_without_grades_still_keeps_everything(): void
    {
        $this->makeCourse($this->year->id, 'C1');
        $keep = $this->makeCourse($this->target->id, 'C9');

        $this->dup(['overwrite' => true])->assertOk()->assertJsonPath('copied', 1);

        $this->assertNotNull(Course::find($keep->id));
        $this->assertSame(2, Course::where('academic_year_id', $this->target->id)->count());
    }
}
