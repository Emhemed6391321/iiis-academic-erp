<?php

namespace Tests\Feature\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Rollover\RolloverPlanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Results\BuildsAppeals;
use Tests\Support\CountsWrites;
use Tests\Support\Fingerprint;

/**
 * T074: the dry run. preview() writes nothing at all; plan() writes only the run and its items (plus the audit entry) and never an
 * enrollment. The outcome matrix and every block reason come from stored, centrally approved results and from the open work around
 * the enrollment; the failed-years limit comes from the year's policy.
 */
class RolloverPlannerTest extends RolloverTestCase
{
    use BuildsAppeals;
    use CountsWrites;

    private function planner(): RolloverPlanner
    {
        return app(RolloverPlanner::class);
    }

    /** @return array<int, array<string, mixed>> source enrollment id => decision */
    private function decisions(): array
    {
        $plan = $this->planner()->preview($this->branchA->id, $this->yearId, $this->yearBId);

        return collect($plan['items'])->keyBy('source_enrollment_id')->all();
    }

    private function change(StudentEnrollment $e, string $type, string $status): EnrollmentChangeRequest
    {
        return EnrollmentChangeRequest::withoutGlobalScopes()->create([
            'request_number' => 'EC-' . random_int(1000, 9999) . '-' . random_int(100000, 999999), 'branch_id' => $e->branch_id, 'student_id' => $e->student_id,
            'enrollment_id' => $e->id, 'type' => $type, 'status' => $status, 'origin' => 'MANUAL',
        ]);
    }

    public function test_preview_writes_nothing_at_all(): void
    {
        $this->cohortWorld();
        $before = Fingerprint::take();
        $rows = ['rollover_runs' => DB::table('rollover_runs')->count(), 'rollover_items' => DB::table('rollover_items')->count()];

        $this->startWriteCounter();
        $plan = $this->planner()->preview($this->branchA->id, $this->yearId, $this->yearBId);

        $this->assertSame([], $this->writes(), 'the dry run issues no INSERT / UPDATE / DELETE');
        $this->assertSame(3, $plan['summary']['source_total']);
        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take()));
        $this->assertSame($rows, ['rollover_runs' => DB::table('rollover_runs')->count(), 'rollover_items' => DB::table('rollover_items')->count()]);
    }

    public function test_the_preview_endpoint_is_read_only_too(): void
    {
        $this->cohortWorld();
        $director = $this->director();
        $this->startWriteCounter();
        $this->actingAs($director)->getJson("/api/v1/rollover/preview?branch={$this->branchA->id}&from_year={$this->yearId}&to_year={$this->yearBId}")
            ->assertOk()->assertJsonPath('data.summary.source_total', 3)->assertJsonPath('data.summary.totals.PROMOTE', 1);
        $writes = array_filter($this->writes(), fn ($sql) => ! preg_match('/sessions|personal_access_tokens|cache/i', $sql));
        $this->assertSame([], array_values($writes));
    }

    public function test_plan_writes_only_the_run_and_its_items(): void
    {
        $this->cohortWorld();
        $before = Fingerprint::take(['students', 'student_enrollments', 'grade_batches', 'student_grades']);
        $this->director();

        $this->startWriteCounter();
        $run = $this->plan();

        foreach ($this->writes() as $sql) {
            $this->assertMatchesRegularExpression('/\b(rollover_runs|rollover_items|system_audit_trails)\b/', $sql, 'unexpected write: ' . $sql);
        }
        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(['students', 'student_enrollments', 'grade_batches', 'student_grades'])));
        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->status);
        $this->assertSame(3, RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->count());
        $this->assertSame(3, $run->plan_summary['source_total']);
    }

    public function test_the_outcome_matrix(): void
    {
        $promoted = $this->enrolled('PROMOTED', 1);
        $repeat = $this->enrolled('REPEAT', 1);
        $failed = $this->enrolled('FAILED', 2);
        $graduate = $this->enrolled('GRADUATED', 3);
        $this->release($this->branchA);

        $d = $this->decisions();

        $this->assertSame('PROMOTE', $d[$promoted->id]['outcome']);
        $this->assertSame('REPEAT', $d[$repeat->id]['outcome']);
        $this->assertSame('REPEAT', $d[$failed->id]['outcome']);
        $this->assertSame('GRADUATE', $d[$graduate->id]['outcome']);
    }

    public function test_blocked_reasons(): void
    {
        $noResult = $this->enrollIn($this->yearId, $this->branchA);
        $pendingRound = $this->enrolled('SECOND_ROUND');
        $appeal = $this->enrolled('REPEAT');
        $changePending = $this->enrolled('PROMOTED');
        $dropout = $this->enrolled('PROMOTED');
        $provisional = $this->enrolled('PROMOTED');
        $this->release($this->branchA);

        $rel = ResultRelease::withoutGlobalScopes()->first();
        Appeal::withoutGlobalScopes()->create([
            'appeal_number' => 'AP-2031-000001', 'branch_id' => $this->branchA->id, 'enrollment_id' => $appeal->id, 'release_id' => $rel->id,
            'round' => 'FIRST', 'filed_by' => $this->superAdmin()->id, 'filed_at' => now(), 'status' => 'FILED',
        ]);
        $this->change($changePending, 'WITHDRAWAL', 'PENDING_HQ');
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($dropout, 'DISCONTINUED', 'انقطاع الطالب عن الدراسة');
        DB::table('student_enrollments')->where('id', $provisional->id)->update(['annual_status' => 'PROVISIONAL']);

        $d = $this->decisions();

        foreach ([[$noResult, 'INCOMPLETE'], [$pendingRound, 'INCOMPLETE'], [$appeal, 'OPEN_APPEAL'], [$changePending, 'PENDING_CHANGE_REQUEST'], [$dropout, 'DROPOUT'], [$provisional, 'DROPOUT']] as [$e, $reason]) {
            $this->assertSame('BLOCKED', $d[$e->id]['outcome'], "enrollment {$e->id}");
            $this->assertSame($reason, $d[$e->id]['block_reason'], "enrollment {$e->id}");
        }
    }

    public function test_a_result_of_a_round_that_was_not_centrally_approved_blocks_the_student(): void
    {
        $first = $this->enrolled('PROMOTED');
        $sat = $this->enrollIn($this->yearId, $this->branchA);
        $this->storeResult($sat, 'REPEAT', 'FIRST');
        $this->storeResult($sat, 'PROMOTED', 'SECOND');   // sat the second round; its release was never approved
        $this->release($this->branchA, null, 'FIRST');

        $d = $this->decisions();

        $this->assertSame('PROMOTE', $d[$first->id]['outcome']);
        $this->assertSame('BLOCKED', $d[$sat->id]['outcome']);
        $this->assertSame('NOT_CENTRAL_APPROVED', $d[$sat->id]['block_reason']);
    }

    public function test_two_consecutive_failed_years_block_unless_a_decision_approved_an_exceptional_year(): void
    {
        $twice = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        $once = $this->enrolledAfter(['PROMOTED'], 'REPEAT');
        $approved = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        $this->change($approved, 'EXCEPTIONAL_YEAR', 'APPROVED');
        $this->release($this->branchA);

        $d = $this->decisions();

        $this->assertSame('TWO_CONSECUTIVE_FAILS', $d[$twice->id]['block_reason']);
        $this->assertSame(2, $d[$twice->id]['consecutive_fails']);
        $this->assertSame('REPEAT', $d[$once->id]['outcome'], 'one failed year before a pass is a plain repeat');
        $this->assertSame('EXCEPTIONAL', $d[$approved->id]['outcome']);
    }

    public function test_the_failed_years_limit_comes_from_the_year_policy(): void
    {
        // the fixture policy tolerates two failed years for REGULAR and no limit for INTISAB: the same history gives different verdicts
        $regular = $this->enrolledAfter(['REPEAT'], 'REPEAT', 1, 'REGULAR');
        $intisab = $this->enrolledAfter(['REPEAT'], 'REPEAT', 1, 'INTISAB');
        $this->release($this->branchA);

        $d = $this->decisions();

        $this->assertSame('BLOCKED', $d[$regular->id]['outcome']);
        $this->assertSame('REPEAT', $d[$intisab->id]['outcome']);
        $this->assertSame(2, $d[$intisab->id]['consecutive_fails']);
    }

    public function test_suspended_students_resume_or_wait(): void
    {
        $resume = $this->enrolled('PROMOTED');
        $wait = $this->enrolled('PROMOTED');
        $left = $this->enrolled('PROMOTED');
        foreach ([$resume, $wait] as $e) {
            app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($e, 'SUSPENDED', 'إيقاف قيد بقرار مركزي');
        }
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($left, 'TRANSFERRED', 'انتقل إلى فرع آخر بقرار');
        $this->change($resume, 'RESUME', 'APPROVED');
        $this->release($this->branchA);

        $d = $this->decisions();

        $this->assertSame('RESUME', $d[$resume->id]['outcome']);
        $this->assertSame('DEFER', $d[$wait->id]['outcome']);
        $this->assertSame('NONE', $d[$left->id]['outcome']);
    }

    public function test_a_pre_system_history_is_not_blocked_but_flagged(): void
    {
        $e = $this->enrolled('REPEAT', 2);   // level 2 with no earlier enrollment and no previous link: the history is unknown (C-17)
        $this->release($this->branchA);

        $d = $this->decisions()[$e->id];

        $this->assertSame('REPEAT', $d['outcome']);
        $this->assertFalse($d['consecutive_fails'] >= 2);
    }

    public function test_a_backfilled_level_two_enrollment_is_flagged_as_unknown_history(): void
    {
        $e = $this->enrolled('PROMOTED', 2);
        DB::table('student_enrollments')->where('id', $e->id)->update(['source' => 'BACKFILL']);
        $this->release($this->branchA);

        $plan = $this->planner()->preview($this->branchA->id, $this->yearId, $this->yearBId);

        $this->assertSame(1, $plan['summary']['history_unknown_count']);
        $this->assertContains($e->id, $plan['summary']['history_unknown_ids']);
        $this->assertSame('PROMOTE', collect($plan['items'])->firstWhere('source_enrollment_id', $e->id)['outcome']);
    }

    public function test_a_branch_without_central_approval_is_refused_as_a_whole(): void
    {
        $this->enrolled('PROMOTED');
        $this->release($this->branchA, null, 'FIRST', 'BRANCH_READY');   // sent, not approved

        try {
            $this->planner()->preview($this->branchA->id, $this->yearId, $this->yearBId);
            $this->fail('the branch must be refused');
        } catch (ResultsException $e) {
            $this->assertSame('blocked', $e->errorCode);
        }
        $this->actingAs($this->director())->postJson('/api/v1/rollover/runs', ['branch' => $this->branchA->id, 'from_year' => $this->yearId, 'to_year' => $this->yearBId])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->assertSame(0, RolloverRun::withoutGlobalScopes()->count());
    }

    public function test_a_stale_result_blocks_until_it_is_recomputed(): void
    {
        $e = $this->enrolled('PROMOTED');
        $this->release($this->branchA);
        DB::table('enrollment_results')->where('enrollment_id', $e->id)->update(['state' => 'STALE']);

        $d = $this->decisions()[$e->id];

        $this->assertSame('BLOCKED', $d['outcome']);
        $this->assertSame('INCOMPLETE', $d['block_reason']);
    }

    public function test_a_decided_appeal_with_a_pending_correction_blocks_until_the_recompute(): void
    {
        Storage::fake('local');
        $student = $this->firstRound($this->branchA, ['fail1' => 'fail1', 'pass' => 'pass'])['fail1']; // rules are already published by the fixture
        $this->announce($this->branchA, $this->yearId);
        $this->openMarksModule();
        $subjectId = $this->failedSubjects($student)[0];
        $mark = Mark::withoutGlobalScopes()->where('enrollment_id', $student->id)
            ->whereIn('mark_sheet_id', MarkSheet::withoutGlobalScopes()->where('subject_id', $subjectId)->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
        [$appealId] = $this->escalatedAppeal($student, 'CORRECTION', $mark->id, (string) (floor((float) $mark->raw_value) + 1));
        $this->assertSame('OPEN_APPEAL', $this->decisions()[$student->id]['block_reason']);

        // the CORRECTION decision opens a real unlock request: the appeal is DECIDED, yet the correction has not happened
        $this->decide($appealId, 'CORRECTION')->assertOk();
        $unlockId = (int) AppealSubject::where('appeal_id', $appealId)->value('unlock_request_id');
        $this->assertSame('DECIDED', $this->appealRow($appealId)->status);
        $this->assertSame('PENDING', UnlockRequest::withoutGlobalScopes()->find($unlockId)->status);
        $this->assertSame('OPEN_APPEAL', $this->decisions()[$student->id]['block_reason'], 'a PENDING unlock keeps the enrollment blocked');

        $this->actingAs($this->director())->postJson("/api/v1/marks/unlock-requests/{$unlockId}/decide", ['outcome' => 'APPROVED'])->assertOk();
        $this->assertSame('APPROVED', UnlockRequest::withoutGlobalScopes()->find($unlockId)->status);
        $this->assertSame('OPEN_APPEAL', $this->decisions()[$student->id]['block_reason'], 'an APPROVED unlock keeps the enrollment blocked');

        // the cycle completes: cell saved, sheet re-approved -> unlock CONSUMED, result recomputed
        $manager = $this->filer();
        $fresh = Mark::withoutGlobalScopes()->findOrFail($mark->id);
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$mark->mark_sheet_id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $fresh->id, 'value' => floor((float) $mark->raw_value) + 1, 'expected_version' => $fresh->version]],
        ])->assertOk();
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$mark->mark_sheet_id}/reapprove", ['version' => MarkSheet::withoutGlobalScopes()->find($mark->mark_sheet_id)->version])->assertOk();

        $this->assertSame('CONSUMED', UnlockRequest::withoutGlobalScopes()->find($unlockId)->status);
        $this->assertNotSame('OPEN_APPEAL', $this->decisions()[$student->id]['block_reason'] ?? null, 'once the recompute finished the appeal no longer blocks');
    }

    public function test_the_target_must_be_a_later_open_year(): void
    {
        $this->cohortWorld();

        $this->expectException(ResultsException::class);
        $this->planner()->preview($this->branchA->id, $this->yearBId, $this->yearId);
    }

    public function test_replanning_refreshes_pending_items_and_keeps_done_ones(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->plan();
        $this->assertSame('PENDING', $this->item($promoted)->status);

        $late = $this->enrolled('PROMOTED');
        $this->planner()->plan($run);

        $this->assertSame(4, RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->count());
        $this->assertSame('PROMOTE', $this->item($late)->outcome);
    }
}
