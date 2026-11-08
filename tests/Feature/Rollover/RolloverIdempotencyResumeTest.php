<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverExecutor;
use Illuminate\Support\Facades\DB;

/**
 * T076 / FR-038: running twice makes no duplicate enrollment; an interruption between chunks leaves only whole items done and
 * advance resumes from the PENDING ones; parallel advance calls do not double-create.
 */
class RolloverIdempotencyResumeTest extends RolloverTestCase
{
    /** More than one chunk (25) of promotions. */
    private function bigWorld(int $count = 30): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->enrolled($i % 3 === 0 ? 'REPEAT' : 'PROMOTED', 1);
        }
        $this->release($this->branchA);
    }

    private function targets(): int
    {
        return StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count();
    }

    public function test_running_twice_creates_no_duplicates(): void
    {
        $this->bigWorld(10);
        $run = $this->finish($this->startRun($this->plan()));
        $count = $this->targets();
        $this->assertSame(10, $count);

        $again = app(RolloverExecutor::class)->advance($run);   // a second call after the end only reads the result
        $this->assertSame(0, $again['pending']);
        $this->assertSame(10, $again['done']);
        $this->artisan('rollover:run', ['run' => $run->id])->assertSuccessful();   // the command on a finished run is a harmless no-op

        $this->assertSame($count, $this->targets());
        $this->assertSame(0, DB::table('student_enrollments')->where('academic_year_id', $this->yearBId)->groupBy('student_id')->havingRaw('count(*) > 1')->count());
    }

    public function test_a_second_plan_and_run_of_the_same_branch_and_years_is_refused(): void
    {
        $this->bigWorld(3);
        $this->finish($this->startRun($this->plan()));

        $this->expectException(\App\Exceptions\Results\ResultsException::class);
        $this->plan();
    }

    public function test_an_interruption_between_chunks_leaves_whole_items_and_advance_resumes(): void
    {
        $this->bigWorld(30);
        $run = $this->startRun($this->plan());

        // a "process" that only manages one chunk of 25 and dies
        $first = app(RolloverExecutor::class)->advance($run, 0);
        $this->assertSame(25, $first['done']);
        $this->assertSame(5, $first['pending']);
        $this->assertSame(25, $this->targets());
        $this->assertSame(0, RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->where('status', 'DONE')->whereNull('target_enrollment_id')->count(), 'no half-done item');

        // the "new process" resumes: only the pending items are touched
        $done = RolloverItem::withoutGlobalScopes()->where('status', 'DONE')->pluck('processed_at', 'id')->all();
        $run = $this->finish($run);

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(30, $this->targets());
        foreach ($done as $id => $at) {
            $this->assertEquals($at, RolloverItem::withoutGlobalScopes()->find($id)->processed_at, 'items finished before the interruption are not redone');
        }
    }

    public function test_an_exception_inside_an_item_leaves_a_consistent_state(): void
    {
        $this->bigWorld(5);
        $run = $this->startRun($this->plan());
        $victim = RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->orderBy('id')->skip(2)->first();

        // the ledger blows up for exactly one source enrollment, in the middle of the chunk
        $this->app->extend(EnrollmentLedger::class, fn (EnrollmentLedger $real) => new class($real, (int) $victim->source_enrollment_id) extends EnrollmentLedger
        {
            public function __construct(private readonly EnrollmentLedger $real, private readonly int $victim)
            {
                parent::__construct(app(\App\Services\Academic\AcademicAudit::class), app(\App\Services\Academic\ReviewItemRecorder::class));
            }

            public function createFollowUp(StudentEnrollment $source, int $studyYearId, string $enrollmentType, int $toAcademicYearId, array $opts = []): StudentEnrollment
            {
                if ((int) $source->id === $this->victim) {
                    throw new \RuntimeException('عطل مفتعل في الترحيل');
                }

                return parent::createFollowUp($source, $studyYearId, $enrollmentType, $toAcademicYearId, $opts);
            }
        });
        $run = $this->finish($run);

        $this->assertSame(RolloverRun::STATUS_COMPLETED_WITH_ERRORS, $run->status);
        $this->assertSame(4, $this->targets(), 'the other four are done');
        $item = RolloverItem::withoutGlobalScopes()->find($victim->id);
        $this->assertSame('ERROR', $item->status);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $victim->source_enrollment_id)->count(), 'the failed item left no partial rows');
        $this->assertSame('ENROLLED', StudentEnrollment::withoutGlobalScopes()->find($victim->source_enrollment_id)->annual_status);
    }

    public function test_two_parallel_advance_calls_do_not_double_create(): void
    {
        $this->bigWorld(8);
        $run = $this->startRun($this->plan());

        // both "requests" hold a stale copy of the run and call advance one after the other, each processing what it finds pending
        $a = app(RolloverExecutor::class)->advance($run, 0);
        $b = app(RolloverExecutor::class)->advance($run, 0);

        $this->assertSame(8, $this->targets());
        $this->assertSame(8, $a['done'] + ($b['done'] - $a['done']));
        $this->assertSame(0, DB::table('student_enrollments')->where('academic_year_id', $this->yearBId)->groupBy('student_id')->havingRaw('count(*) > 1')->count());
    }

    public function test_the_command_resumes_a_running_run_until_it_is_finished(): void
    {
        $this->bigWorld(30);
        $run = $this->startRun($this->plan());
        app(RolloverExecutor::class)->advance($run, 0);

        $this->artisan('rollover:run', ['run' => $run->id])->assertSuccessful();

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertSame(30, $this->targets());
    }
}
