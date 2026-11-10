<?php

namespace Tests\Feature\Academic;

use App\Contracts\Academic\YearCloseGuard;
use App\Exceptions\Academic\AcademicYearException;
use App\Exceptions\Academic\RuleSetException;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\RuleSetVersion;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsRuleSets;

/** Review follow-up D1..D17: uploads, closed years, activation guard, year-filtered courses, link checks. */
class CurriculumFixesTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsRuleSets;

    private function course(?int $yearId, string $code, array $more = []): Course
    {
        return Course::forceCreate($more + [
            'academic_year_id' => $yearId, 'study_year_id' => DB::table('study_years')->value('id'), 'department_id' => DB::table('departments')->value('id'),
            'semester' => 1, 'code' => $code, 'name' => 'مقرر ' . $code, 'credit_hours' => 2, 'weekly_hours' => 2,
            'max_score' => 80, 'pass_min_score' => 40, 'min_final_exam_score' => 19.2, 'second_round_max' => 40,
        ]);
    }

    private function payload(array $more = []): array
    {
        return $more + [
            'name' => 'مقرر جديد', 'code' => 'NEW-1', 'study_year_id' => DB::table('study_years')->value('id'), 'department_id' => DB::table('departments')->value('id'),
            'semester' => 1, 'weekly_hours' => 2, 'assessment_system' => 'SEMESTER_SYSTEM', 'max_score' => 80, 'pass_min_score' => 40, 'second_round_max' => 40,
        ];
    }

    /** A real temp file (the fake factory reports the type from the file name, not from the content). */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function close(AcademicYear $year): void
    {
        DB::table('academic_years')->where('id', $year->id)->update(['is_locked' => true, 'is_historical' => false]);
    }

    // D1
    public function test_the_book_upload_refuses_a_script_named_as_a_pdf_and_a_cover_that_is_not_an_image(): void
    {
        $course = $this->course($this->currentYear()->id, 'B-1');
        $user = $this->superAdmin();

        $fakePdf = $this->upload('book.pdf', '<?php echo 1;');
        $this->actingAs($user, 'web')->post("/api/v1/courses/{$course->id}/book", ['book_title' => 'كتاب', 'book_pdf' => $fakePdf], ['Accept' => 'application/json'])->assertStatus(422);

        $fakeCover = $this->upload('cover.png', '<?php echo 1;');
        $this->actingAs($user, 'web')->post("/api/v1/courses/{$course->id}/book", ['book_title' => 'كتاب', 'book_cover' => $fakeCover], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, DB::table('course_books')->where('course_id', $course->id)->count());
    }

    public function test_a_real_pdf_and_a_real_image_are_saved_with_server_chosen_extensions(): void
    {
        $course = $this->course($this->currentYear()->id, 'B-2');
        $pdf = UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $png = $this->upload('cover.txt', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4//8/AwAI/AL+XJ/PnwAAAABJRU5ErkJggg=='));

        $this->actingAs($this->superAdmin(), 'web')->post("/api/v1/courses/{$course->id}/book", ['book_title' => 'كتاب', 'book_pdf' => $pdf, 'book_cover' => $png], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'success');

        $book = DB::table('course_books')->where('course_id', $course->id)->first();
        $this->assertStringEndsWith('.pdf', $book->file_path);
        $this->assertStringEndsWith('.png', $book->cover_image_path);
        @unlink(public_path($book->file_path));
        @unlink(public_path($book->cover_image_path));
    }

    // D2 + D3
    public function test_course_type_and_difficulty_are_stored_and_the_standalone_upload_needs_no_course_fields(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user, 'web')->postJson('/api/v1/courses', $this->payload(['course_type' => 'GENERAL', 'difficulty_level' => 7]))->assertSuccessful();
        $course = Course::where('code', 'NEW-1')->firstOrFail();
        $this->assertSame('GENERAL', $course->course_type);
        $this->assertSame(7, (int) $course->difficulty_level);

        $this->actingAs($user, 'web')->postJson("/api/v1/courses/{$course->id}/book", ['book_title' => 'عنوان فقط'])->assertOk();
        $this->assertSame('عنوان فقط', DB::table('course_books')->where('course_id', $course->id)->value('title'));
    }

    public function test_course_validation_messages_are_arabic(): void
    {
        $message = $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/courses', ['code' => 'X'])->assertStatus(422)->json('message');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message);
    }

    // D17
    public function test_a_course_cannot_be_saved_for_a_year_that_does_not_exist(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/courses', $this->payload(['academic_year_id' => 99999]))->assertStatus(422);
        $this->assertSame(0, Course::where('code', 'NEW-1')->count());
    }

    public function test_the_courses_lookup_counts_a_course_without_a_year_as_current(): void
    {
        $this->course(null, 'L-1');
        $codes = collect($this->actingAs($this->superAdmin(), 'web')->getJson('/api/v1/academic/courses-lookup?year_id=' . $this->currentYear()->id)->assertOk()->json('data'))->pluck('code')->all();
        $this->assertContains('L-1', $codes);
    }

    // D4
    public function test_copying_courses_carries_min_final_exam_score(): void
    {
        $this->course($this->currentYear()->id, 'K-1', ['min_final_exam_score' => 9.6]);
        $target = $this->otherYear();
        DB::table('academic_years')->where('id', $target->id)->update(['is_locked' => false]);
        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/duplicate-courses', ['source_year_id' => $this->currentYear()->id, 'target_year_id' => $target->id])->assertOk();
        $this->assertEquals(9.6, Course::where('academic_year_id', $target->id)->where('code', 'K-1')->value('min_final_exam_score'));
    }

    // D5
    public function test_a_closed_year_refuses_rule_changes(): void
    {
        $this->actingAs($this->superAdmin());
        $year = $this->otherYear();
        $versionId = $this->draftFromFixture((int) $year->id);
        $this->close($year);

        $service = app(RuleSetVersionService::class);
        $calls = [
            fn () => $service->publish(RuleSetVersion::findOrFail($versionId)),
            fn () => $service->createVersion($year, 'blank'),
            fn () => $service->updatePolicy(RuleSetVersion::findOrFail($versionId), ['schema_version' => 1], 1),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('the change must be refused');
            } catch (RuleSetException $e) {
                $this->assertSame('YEAR_CLOSED', $e->codeName);
            }
        }
        $this->assertSame('DRAFT', RuleSetVersion::findOrFail($versionId)->status);
    }

    public function test_a_closed_year_refuses_period_changes_and_subject_names(): void
    {
        $user = $this->superAdmin();
        $year = $this->otherYear();
        $this->close($year);

        $this->actingAs($user, 'web')->putJson("/api/v1/academic/years/{$year->id}/periods/REGISTRATION", ['is_active' => false])->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->actingAs($user, 'web')->postJson("/api/v1/academic/years/{$year->id}/periods/copy", ['source_year_id' => $this->currentYear()->id, 'shift_years' => 1])->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $subjectId = (int) DB::table('subjects')->value('id');
        $this->actingAs($user, 'web')->putJson("/api/v1/academic/subjects/{$subjectId}/names/{$year->id}", ['name' => 'اسم جديد'])->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
    }

    // D6
    public function test_activating_a_year_does_not_close_the_previous_one_when_the_close_guard_refuses(): void
    {
        $this->actingAs($this->superAdmin());
        $previous = AcademicYear::where('code', '2026-2027')->firstOrFail();
        $draft = app(AcademicYearLifecycleService::class)->create(['code' => '2029-2030', 'name' => 'عام تجريبي', 'start_date' => '2029-09-01', 'end_date' => '2030-06-30']);

        $this->app->instance(YearCloseGuard::class, new class implements YearCloseGuard {
            public function assertCanClose(AcademicYear $year): void
            {
                throw new AcademicYearException('ROLLOVER_INCOMPLETE', 'فروع لم يكتمل ترحيلها.');
            }
        });

        try {
            app(AcademicYearLifecycleService::class)->activate($draft);
            $this->fail('activation must be refused');
        } catch (AcademicYearException $e) {
            $this->assertSame('ROLLOVER_INCOMPLETE', $e->codeName);
        }
        $this->assertSame('ACTIVE', $previous->fresh()->lifecycle);
        $this->assertSame('DRAFT', $draft->fresh()->lifecycle);
    }

    // D11
    public function test_manual_link_refuses_a_missing_course_and_a_level_mismatch(): void
    {
        $user = $this->superAdmin();
        $subject = DB::table('subjects')->first();
        $this->actingAs($user, 'web')->postJson('/api/v1/academic/courses/99999/link-subject', ['subject_id' => $subject->id, 'reason' => 'ربط يدوي'])->assertStatus(422);

        $otherLevel = DB::table('study_years')->where('id', '!=', $subject->study_year_id)->value('id');
        $course = $this->course($this->currentYear()->id, 'LK-1', ['study_year_id' => $otherLevel]);
        $this->actingAs($user, 'web')->postJson("/api/v1/academic/courses/{$course->id}/link-subject", ['subject_id' => $subject->id, 'reason' => 'ربط يدوي'])->assertStatus(422)->assertJsonPath('code', 'LEVEL_MISMATCH');
        $this->assertNull($course->fresh()->subject_id);
    }
}
