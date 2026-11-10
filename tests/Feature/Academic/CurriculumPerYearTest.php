<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\Course;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** Client decision 2026-11-10: every academic year has its own courses and properties; a closed year is read-only. */
class CurriculumPerYearTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // These two columns exist on the server but were never added by a migration (same arrangement as CourseSubjectLinkTest).
        if (! \Illuminate\Support\Facades\Schema::hasColumn('courses', 'course_type')) {
            \Illuminate\Support\Facades\Schema::table('courses', function ($t) {
                $t->string('course_type')->nullable();
                $t->unsignedTinyInteger('difficulty_level')->nullable();
            });
        }
    }

    private function course(?int $yearId, string $code, array $more = []): Course
    {
        return Course::forceCreate($more + [
            'academic_year_id' => $yearId, 'study_year_id' => DB::table('study_years')->value('id'), 'department_id' => DB::table('departments')->value('id'),
            'semester' => 1, 'code' => $code, 'name' => 'مقرر ' . $code, 'credit_hours' => 2, 'weekly_hours' => 2,
            'max_score' => 80, 'pass_min_score' => 40, 'min_final_exam_score' => 19.2, 'second_round_max' => 40,
        ]);
    }

    private function codes(int $yearId): array
    {
        return collect($this->actingAs($this->superAdmin(), 'web')->getJson("/api/v1/courses?academic_year_id={$yearId}")->assertOk()->json('data.courses'))
            ->pluck('code')->sort()->values()->all();
    }

    private function payload(array $more = []): array
    {
        return $more + [
            'name' => 'مقرر جديد', 'code' => 'NEW-1', 'study_year_id' => DB::table('study_years')->value('id'), 'department_id' => DB::table('departments')->value('id'),
            'semester' => 1, 'weekly_hours' => 2, 'assessment_system' => 'SEMESTER_SYSTEM', 'max_score' => 80, 'pass_min_score' => 40, 'second_round_max' => 40,
        ];
    }

    public function test_the_list_shows_the_courses_of_the_chosen_year_only(): void
    {
        $this->course($this->currentYear()->id, 'A-1');
        $this->course($this->otherYear()->id, 'B-1');

        $this->assertContains('A-1', $this->codes($this->currentYear()->id));
        $this->assertNotContains('B-1', $this->codes($this->currentYear()->id));
        $this->assertSame(['B-1'], $this->codes($this->otherYear()->id));
    }

    public function test_courses_with_no_year_count_as_the_current_year(): void
    {
        $this->course(null, 'OLD-1');

        $this->assertContains('OLD-1', $this->codes($this->currentYear()->id));
        $this->assertNotContains('OLD-1', $this->codes($this->otherYear()->id));
    }

    public function test_the_same_code_can_exist_in_two_years_but_not_twice_in_one(): void
    {
        $this->course($this->otherYear()->id, 'NEW-1');
        $user = $this->superAdmin();

        $this->actingAs($user, 'web')->postJson('/api/v1/courses', $this->payload(['academic_year_id' => $this->currentYear()->id]))->assertSuccessful();
        $this->actingAs($user, 'web')->postJson('/api/v1/courses', $this->payload(['academic_year_id' => $this->currentYear()->id]))->assertStatus(422);
        $this->assertSame((int) $this->currentYear()->id, (int) Course::where('code', 'NEW-1')->orderByDesc('id')->value('academic_year_id'));
    }

    public function test_copying_carries_the_regulation_and_the_book_and_leaves_the_source_alone(): void
    {
        $source = $this->course($this->currentYear()->id, 'C-1', ['max_score' => 40, 'pass_min_score' => 20, 'min_final_exam_score' => 9.6, 'second_round_max' => 20, 'weekly_hours' => 1]);
        DB::table('course_books')->insert(['course_id' => $source->id, 'title' => 'كتاب', 'file_path' => 'books/a.pdf', 'created_at' => now(), 'updated_at' => now()]);
        $target = $this->otherYear();
        DB::table('academic_years')->where('id', $target->id)->update(['is_locked' => false]);

        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/duplicate-courses', ['source_year_id' => $this->currentYear()->id, 'target_year_id' => $target->id])->assertOk();

        $copy = Course::where('academic_year_id', $target->id)->where('code', 'C-1')->firstOrFail();
        $this->assertNotSame($source->id, $copy->id);
        $this->assertEquals(40, $copy->max_score);
        $this->assertEquals(9.6, $copy->min_final_exam_score);
        $this->assertSame('books/a.pdf', DB::table('course_books')->where('course_id', $copy->id)->value('file_path'));
        $this->assertSame(1, DB::table('course_books')->where('course_id', $source->id)->count());
    }

    public function test_a_closed_year_is_read_only(): void
    {
        $year = $this->otherYear();
        DB::table('academic_years')->where('id', $year->id)->update(['is_locked' => true]);
        $course = $this->course($year->id, 'D-1');
        $user = $this->superAdmin();

        $this->actingAs($user, 'web')->postJson('/api/v1/courses', $this->payload(['academic_year_id' => $year->id]))->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->actingAs($user, 'web')->putJson("/api/v1/courses/{$course->id}", $this->payload(['code' => 'D-1']))->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->actingAs($user, 'web')->deleteJson("/api/v1/courses/{$course->id}")->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->assertNotNull(Course::find($course->id));
        $this->assertInstanceOf(AcademicYear::class, $course->academicYear);
    }

    public function test_the_screen_offers_the_year_picker_and_the_windows_tab_moved(): void
    {
        $html = $this->actingAs($this->superAdmin(), 'web')->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-curriculum-year', $html);
        $this->assertStringContainsString('data-curriculum-copy', $html);
        // navigation aids of the dashboard
        $this->assertStringContainsString('data-nav-back', $html);
        $this->assertStringContainsString('data-nav-recent', $html);
        $this->assertStringContainsString('js/nav-tools.js', $html);
        // the three old «قريباً» department buttons are marked for removal by the department page
        $this->assertSame(3, preg_match_all('/<button[^>]*data-studies-legacy-nav/', $html));
        // the grade distribution is edited in the rule editor; the form only points there
        $this->assertStringContainsString('data-curriculum-rules-moved', $html);
        $this->assertStringContainsString('2. الوعاء الزمني (عدد الحصص الأسبوعية)', $html);
        $this->assertStringNotContainsString('2. لائحة تقييم وتوزيع درجات المقرر', $html);
        $this->assertStringNotContainsString("settingsTab = 'windows'; loadOperationalWindows();", $html);
    }
}
