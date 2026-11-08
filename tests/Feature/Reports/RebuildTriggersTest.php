<?php

namespace Tests\Feature\Reports;

use App\Contracts\Results\ResultsReadModel;
use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\ResultsChanged;
use App\Models\AggregateSlice;
use App\Models\ResultAggregate;
use App\Models\Results\ResultRelease;
use DateTimeImmutable;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/** T007: events refresh the slices; with no queue worker the stale marker plus the scheduled command do the work. */
class RebuildTriggersTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // CentralResultsApproved also triggers 003's rule-set freeze; these tests are about the aggregate refresh only.
        $this->app->instance(\App\Listeners\FreezeRuleSetOnCentralApproval::class, new class {
            public function handle(CentralResultsApproved $event): void {}
        });
    }

    private function slices(): \Illuminate\Support\Collection
    {
        return AggregateSlice::withoutGlobalScopes()->orderBy('id')->get();
    }

    private function approvedEvent(?int $branch = null): CentralResultsApproved
    {
        return new CentralResultsApproved($this->yearId, 'REF-1', null, new DateTimeImmutable, null, $branch ?? $this->branchA->id, 'FIRST', null);
    }

    public function test_branch_finalized_creates_a_preliminary_slice(): void
    {
        $this->makeResult($this->branchA, ['stat' => 'PASSED']);
        $this->makeResult($this->branchA, ['stat' => 'FAILED']);
        $release = $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);

        Event::dispatch(new BranchResultsFinalized($this->yearId, $this->branchA->id, 'FIRST', $release->id, [$this->level(1)->id]));

        $slice = $this->slices()->sole();
        $this->assertSame(['PRELIMINARY', 'OK'], [$slice->approval_state, $slice->status]);
        $this->assertSame(2, (int) ResultAggregate::withoutGlobalScopes()->sum('students_count'));
    }

    public function test_central_approval_turns_the_slice_approved(): void
    {
        $this->makeResult($this->branchA);
        $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);
        Event::dispatch(new BranchResultsFinalized($this->yearId, $this->branchA->id, 'FIRST', 1, [$this->level(1)->id]));
        $gen = $this->slices()->sole()->generation;

        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        Event::dispatch($this->approvedEvent());

        $slice = $this->slices()->sole();
        $this->assertSame('APPROVED', $slice->approval_state);
        $this->assertGreaterThan($gen, $slice->generation);
        $this->assertSame(['APPROVED'], ResultAggregate::withoutGlobalScopes()->pluck('approval_state')->unique()->values()->all());
    }

    public function test_central_approval_without_a_branch_covers_every_approved_release_of_the_year(): void
    {
        $this->makeResult($this->branchA);
        $this->makeResult($this->branchB);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchB, ResultRelease::STATE_BRANCH_READY);

        Event::dispatch(new CentralResultsApproved($this->yearId, 'REF-2', null, new DateTimeImmutable));

        $states = $this->slices()->pluck('approval_state', 'branch_id')->all();
        $this->assertSame('APPROVED', $states[$this->branchA->id]);
        $this->assertSame('PRELIMINARY', $states[$this->branchB->id]);
    }

    public function test_results_changed_rebuilds_the_slice_and_is_idempotent(): void
    {
        $e = $this->makeResult($this->branchA, ['stat' => 'FAILED']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        Event::dispatch($this->approvedEvent());
        $this->assertSame(0, (int) ResultAggregate::withoutGlobalScopes()->where('outcome', 'PASSED')->sum('students_count'));

        \Illuminate\Support\Facades\DB::table('enrollment_results')->where('enrollment_id', $e->id)->update(['outcome' => 'PROMOTED', 'updated_at' => now()->addMinute()]);
        $changed = new ResultsChanged($this->yearId, $this->branchA->id, null, 'FIRST', [$e->id], ResultsChanged::CAUSE_APPEAL);
        Event::dispatch($changed);
        $gen = $this->slices()->sole()->generation;
        Event::dispatch($changed);

        $this->assertSame(1, (int) ResultAggregate::withoutGlobalScopes()->where('outcome', 'PASSED')->sum('students_count'));
        $this->assertSame(0, (int) ResultAggregate::withoutGlobalScopes()->where('outcome', 'FAILED')->sum('students_count'));
        $this->assertSame($gen, $this->slices()->sole()->generation, 'a repeated event changes nothing');
    }

    public function test_historical_import_rebuilds_years_by_branches_for_every_level_and_round(): void
    {
        $this->makeResult($this->branchA, ['year' => $this->year2Id, 'level' => 1]);
        $this->makeResult($this->branchA, ['year' => $this->year2Id, 'level' => 2, 'round' => 'SECOND']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED, 'FIRST', $this->year2Id);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED, 'SECOND', $this->year2Id);

        $class = 'App\\Events\\HistoricalImportExecuted';
        $payload = class_exists($class)
            ? new $class(1, [$this->year2Id], [$this->branchA->id])
            : (object) ['batchId' => 1, 'academicYearIds' => [$this->year2Id], 'branchIds' => [$this->branchA->id]];
        class_exists($class) ? Event::dispatch($payload) : Event::dispatch($class, [$payload]);

        $keys = $this->slices()->map(fn ($s) => $s->study_level_id . ':' . $s->round)->sort()->values()->all();
        $this->assertSame([$this->level(1)->id . ':FIRST', $this->level(2)->id . ':SECOND'], $keys);
        $this->assertSame(['APPROVED'], $this->slices()->pluck('approval_state')->unique()->values()->all());
    }

    public function test_a_failing_rebuild_leaves_the_slice_failed_and_never_breaks_the_caller(): void
    {
        $this->makeResult($this->branchA);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->app->bind(ResultsReadModel::class, fn () => new class implements ResultsReadModel {
            public function centralApproved(int $enrollmentId, string $round): bool { return false; }
            public function forDocument(int $enrollmentId, string $round): \App\Contracts\Results\ResultView { throw new RuntimeException('x'); }
            public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable { throw new RuntimeException('boom'); }
            public function subjectRows(int $enrollmentId, string $round): iterable { return []; }
        });

        Event::dispatch($this->approvedEvent()); // must not throw

        $slice = $this->slices()->first();
        $this->assertNotNull($slice);
        $this->assertContains($slice->status, ['FAILED', 'STALE']);
    }

    public function test_without_a_worker_the_listener_only_marks_stale_and_the_command_finishes_the_job(): void
    {
        config(['reports.inline_rebuild' => false]);
        $this->makeResult($this->branchA);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);

        Event::dispatch($this->approvedEvent());

        $this->assertSame('STALE', $this->slices()->sole()->status);
        $this->assertSame(0, ResultAggregate::withoutGlobalScopes()->count());

        $this->artisan('reports:rebuild-aggregates', ['--stale' => true])->assertExitCode(0);

        $this->assertSame(['OK', 'APPROVED'], [$this->slices()->sole()->status, $this->slices()->sole()->approval_state]);
        $this->assertSame(1, (int) ResultAggregate::withoutGlobalScopes()->sum('students_count'));

        $this->artisan('reports:rebuild-aggregates', ['--stale' => true])->assertExitCode(0); // idempotent
    }

    public function test_the_command_exits_non_zero_when_a_slice_fails(): void
    {
        config(['reports.inline_rebuild' => false]);
        $this->makeResult($this->branchA);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        Event::dispatch($this->approvedEvent());
        $this->app->bind(ResultsReadModel::class, fn () => new class implements ResultsReadModel {
            public function centralApproved(int $enrollmentId, string $round): bool { return false; }
            public function forDocument(int $enrollmentId, string $round): \App\Contracts\Results\ResultView { throw new RuntimeException('x'); }
            public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable { throw new RuntimeException('boom'); }
            public function subjectRows(int $enrollmentId, string $round): iterable { return []; }
        });

        $this->artisan('reports:rebuild-aggregates', ['--stale' => true])->assertExitCode(1);
        $this->assertSame('FAILED', $this->slices()->sole()->status);
    }

    public function test_the_scheduler_runs_the_stale_rebuild_every_five_minutes_and_never_the_full_one(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $stale = $events->first(fn ($e) => str_contains((string) $e->command, 'reports:rebuild-aggregates') && str_contains((string) $e->command, '--stale'));

        $this->assertNotNull($stale);
        $this->assertSame('*/5 * * * *', $stale->expression);
        $this->assertNull($events->first(fn ($e) => str_contains((string) $e->command, 'reports:rebuild-aggregates') && str_contains((string) $e->command, '--all')));
    }
}
