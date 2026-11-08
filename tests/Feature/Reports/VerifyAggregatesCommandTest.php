<?php

namespace Tests\Feature\Reports;

use App\Models\AggregateSlice;
use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\DB;

/** T017: stored aggregates are compared with a live recount; a difference is logged, the slice goes STALE and the next rebuild repairs it. */
class VerifyAggregatesCommandTest extends ReportsTestCase
{
    private function prepare(): void
    {
        [$s1] = $this->subjectIds(1);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'subjects' => [$s1 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
    }

    public function test_clean_aggregates_verify_with_zero_differences(): void
    {
        $this->prepare();

        $this->artisan('reports:verify-aggregates', ['--all' => true])->assertExitCode(0);
        $this->assertSame('OK', AggregateSlice::withoutGlobalScopes()->sole()->status);
    }

    public function test_introduced_student_level_corruption_is_detected_marked_stale_and_repaired(): void
    {
        $this->prepare();
        DB::table('result_aggregates')->where('outcome', 'PASSED')->update(['students_count' => 99]);

        $this->artisan('reports:verify-aggregates', ['--all' => true])->assertExitCode(1);
        $this->assertSame('STALE', AggregateSlice::withoutGlobalScopes()->sole()->status);

        $this->artisan('reports:rebuild-aggregates', ['--stale' => true])->assertExitCode(0);
        $this->assertSame(1, (int) DB::table('result_aggregates')->where('outcome', 'PASSED')->sum('students_count'));
        $this->artisan('reports:verify-aggregates', ['--all' => true])->assertExitCode(0);
    }

    public function test_introduced_subject_level_corruption_is_detected_and_repaired(): void
    {
        $this->prepare();
        DB::table('subject_result_aggregates')->update(['passed_count' => 5]);

        $this->artisan('reports:verify-aggregates', ['--all' => true])->assertExitCode(1);
        $this->artisan('reports:rebuild-aggregates', ['--stale' => true])->assertExitCode(0);
        $this->assertSame(1, (int) DB::table('subject_result_aggregates')->sum('passed_count'));
    }

    public function test_a_sample_verifies_only_that_many_slices(): void
    {
        $this->prepare();
        $this->makeResult($this->branchB);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        DB::table('result_aggregates')->update(['students_count' => 99]); // both slices are wrong

        $this->artisan('reports:verify-aggregates', ['--sample' => 1])->assertExitCode(1);
        $this->assertSame(1, AggregateSlice::withoutGlobalScopes()->where('status', 'STALE')->count());
    }

    public function test_verification_is_nightly_in_the_schedule(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $this->assertNotNull($events->first(fn ($e) => str_contains((string) $e->command, 'reports:verify-aggregates')));
    }
}
