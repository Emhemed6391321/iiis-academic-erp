<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T121: academic:verify-links finds each kind of broken link; academic:review-report summarises open items. */
class VerifyLinksCommandTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private function clearPeriodWindows(): void
    {
        DB::table('operational_windows')->whereNotNull('period_key')->update(['is_active' => false]);
    }

    public function test_clean_database_passes(): void
    {
        $this->clearPeriodWindows();

        $this->artisan('academic:verify-links')->assertExitCode(0);
    }

    public function test_orphan_course_subject_is_reported(): void
    {
        $this->clearPeriodWindows();
        $courseId = DB::table('courses')->value('id');
        if ($courseId === null) {
            $this->markTestSkipped('No seeded course to orphan.');
        }
        DB::table('courses')->where('id', $courseId)->update(['subject_id' => 987654]);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain("مقرر #{$courseId}")
            ->assertExitCode(1);
    }

    public function test_mirror_drift_is_reported(): void
    {
        $this->clearPeriodWindows();
        $year = AcademicYear::where('lifecycle', 'ACTIVE')->firstOrFail();
        DB::table('academic_years')->where('id', $year->id)->update(['is_current' => 0]);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain('المرآة')
            ->assertExitCode(1);
    }

    public function test_two_active_years_are_reported(): void
    {
        $this->clearPeriodWindows();
        $other = AcademicYear::where('lifecycle', '!=', 'ACTIVE')->firstOrFail();
        DB::table('academic_years')->where('id', $other->id)->update(['lifecycle' => 'ACTIVE', 'is_current' => 1, 'is_locked' => 0, 'status' => 'ACTIVE']);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain('أعوام نشطة')
            ->assertExitCode(1);
    }

    public function test_published_version_without_snapshot_or_with_wrong_hash_is_reported(): void
    {
        $this->clearPeriodWindows();
        $versionId = $this->draftFromFixture($this->yearId('2018-2019'));
        DB::table('rule_set_versions')->where('id', $versionId)->update(['status' => 'PUBLISHED']);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain("إصدار قواعد #{$versionId}")
            ->assertExitCode(1);

        DB::table('rule_set_versions')->where('id', $versionId)->update(['snapshot' => json_encode(['x' => 1]), 'content_hash' => str_repeat('a', 64)]);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain('لا تطابق بصمتها')
            ->assertExitCode(1);
    }

    public function test_open_period_without_effective_rules_is_reported_but_registration_is_not(): void
    {
        $this->clearPeriodWindows();
        $this->actingAs($this->superAdmin());
        $year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);

        DB::table('operational_windows')->where('academic_year_id', $year->id)->where('period_key', 'REGISTRATION')->update(['is_active' => true]);
        $this->artisan('academic:verify-links')->assertExitCode(0);

        $window = OperationalWindow::where('academic_year_id', $year->id)->where('period_key', 'S1_COURSEWORK')->firstOrFail();
        DB::table('operational_windows')->where('id', $window->id)->update(['is_active' => true]);

        $this->artisan('academic:verify-links')
            ->expectsOutputToContain("فترة #{$window->id}")
            ->assertExitCode(1);
    }

    public function test_review_report_groups_open_items_by_kind_and_ignores_resolved(): void
    {
        DB::table('academic_review_items')->delete();
        AcademicReviewItem::create(['kind' => 'BACKFILL_EXCEPTION', 'entity_type' => 'student', 'entity_id' => 1, 'detail' => [], 'created_at' => now()]);
        AcademicReviewItem::create(['kind' => 'BACKFILL_EXCEPTION', 'entity_type' => 'student', 'entity_id' => 2, 'detail' => [], 'created_at' => now()]);
        $resolved = AcademicReviewItem::create(['kind' => 'SEED_ASSUMPTION', 'entity_type' => 'x', 'entity_id' => 3, 'detail' => [], 'created_at' => now()]);
        $resolved->resolve(null, 'ok');

        $before = DB::table('academic_review_items')->count();
        $this->artisan('academic:review-report')
            ->expectsOutputToContain('BACKFILL_EXCEPTION: 2')
            ->doesntExpectOutputToContain('SEED_ASSUMPTION')
            ->assertExitCode(0);
        $this->assertSame($before, DB::table('academic_review_items')->count(), 'report is read-only');
    }
}
