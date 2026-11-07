<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Subject;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\CourseSubjectLinker;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T047 / data-model 4.1 step 06 / research R8: courses.subject_id is additive, never guessed, copied on year copy. */
class CourseSubjectLinkTest extends AcademicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Pre-existing drift (not created by any migration in the repo): CourseController::store writes these two columns.
        if (! \Illuminate\Support\Facades\Schema::hasColumn('courses', 'course_type')) {
            \Illuminate\Support\Facades\Schema::table('courses', function ($t) {
                $t->string('course_type')->nullable();
                $t->unsignedTinyInteger('difficulty_level')->nullable();
            });
        }
        // The seeder creates courses without an academic year: bind them to the operational year for the copy tests.
        DB::table('courses')->update(['academic_year_id' => AcademicYear::where('code', '2026-2027')->value('id')]);
    }

    /** courses without subject_id, so a before/after comparison shows only the new column */
    private function courseRowsWithoutSubject(): array
    {
        return DB::table('courses')->orderBy('id')->get()->map(function ($r) {
            $a = (array) $r;
            unset($a['subject_id']);

            return $a;
        })->all();
    }

    public function test_linking_is_additive_and_changes_only_subject_id(): void
    {
        $before = $this->courseRowsWithoutSubject();
        $grades = DB::table('student_grades')->count();

        app(CourseSubjectLinker::class)->linkAll();

        $this->assertSame($before, $this->courseRowsWithoutSubject());
        $this->assertSame($grades, DB::table('student_grades')->count());
    }

    public function test_prefix_codes_link_to_the_official_subject_of_their_level(): void
    {
        app(CourseSubjectLinker::class)->linkAll();

        $qrn1 = Course::where('code', 'QRN101')->firstOrFail();
        $this->assertSame(Subject::where('official_code', 1101)->value('id'), $qrn1->subject_id);

        $hisLevel3 = Course::where('code', 'HIS301')->firstOrFail();
        $this->assertSame(Subject::where('official_code', 3108)->value('id'), $hisLevel3->subject_id);
    }

    public function test_unmatched_course_is_never_linked_and_becomes_a_review_item(): void
    {
        $studyYear = DB::table('study_years')->where('level_order', 1)->value('id');
        $dept = DB::table('departments')->value('id');
        $course = Course::create([
            'academic_year_id' => AcademicYear::where('code', '2026-2027')->value('id'),
            'study_year_id' => $studyYear, 'department_id' => $dept, 'semester' => 1,
            'code' => 'ZZZ101', 'name' => 'مادة غير معروفة', 'credit_hours' => 2, 'weekly_hours' => 2,
            'max_score' => 80, 'pass_min_score' => 40, 'is_active' => true,
        ]);

        app(CourseSubjectLinker::class)->linkAll();

        $this->assertNull($course->fresh()->subject_id);
        $this->assertNotNull(AcademicReviewItem::where('kind', 'COURSE_SUBJECT_UNMATCHED')->where('entity_id', $course->id)->first());
    }

    public function test_no_link_points_at_a_missing_subject(): void
    {
        app(CourseSubjectLinker::class)->linkAll();

        $orphans = DB::table('courses')->whereNotNull('subject_id')
            ->whereNotIn('subject_id', DB::table('subjects')->select('id'))->count();
        $this->assertSame(0, $orphans);
    }

    public function test_duplicate_courses_copies_subject_id(): void
    {
        app(CourseSubjectLinker::class)->linkAll();
        $this->actingAs($this->superAdmin());
        $target = app(AcademicYearLifecycleService::class)->create([
            'code' => '2033-2034', 'name' => 'عام نسخ', 'start_date' => '2033-09-01', 'end_date' => '2034-06-30',
        ]);
        $sourceId = AcademicYear::where('code', '2026-2027')->value('id');

        $this->postJson('/api/v1/settings/duplicate-courses', ['source_year_id' => $sourceId, 'target_year_id' => $target->id])
            ->assertOk();

        $copied = Course::where('academic_year_id', $target->id)->where('code', 'QRN101')->firstOrFail();
        $this->assertSame(Subject::where('official_code', 1101)->value('id'), $copied->subject_id);
    }

    public function test_create_year_copies_subject_id(): void
    {
        app(CourseSubjectLinker::class)->linkAll();
        $this->actingAs($this->superAdmin());
        $sourceId = AcademicYear::where('code', '2026-2027')->value('id');

        $this->postJson('/api/v1/settings/create-year', [
            'code' => '2035-2036', 'name' => 'عام بنسخ المقررات', 'start_date' => '2035-09-01', 'end_date' => '2036-06-30',
            'copy_courses' => true, 'source_year_id' => $sourceId,
        ])->assertCreated();

        $newYear = AcademicYear::where('code', '2035-2036')->value('id');
        $this->assertGreaterThan(0, Course::where('academic_year_id', $newYear)->count(), 'courses were copied');
        $this->assertSame(
            Course::where('academic_year_id', $sourceId)->whereNotNull('subject_id')->count(),
            Course::where('academic_year_id', $newYear)->whereNotNull('subject_id')->count(),
        );
    }

    public function test_course_store_links_automatically(): void
    {
        $this->actingAs($this->superAdmin());
        $deptId = DB::table('departments')->value('id');
        $studyYear = DB::table('study_years')->where('level_order', 1)->value('id');

        $this->postJson('/api/v1/courses', [
            'name' => 'مقرر اختباري', 'code' => 'QRN199', 'department_id' => $deptId, 'study_year_id' => $studyYear,
            'weekly_hours' => 2, 'semester' => 1,
        ])->assertSuccessful();

        $this->assertSame(Subject::where('official_code', 1101)->value('id'), Course::where('code', 'QRN199')->value('subject_id'));
    }
}
