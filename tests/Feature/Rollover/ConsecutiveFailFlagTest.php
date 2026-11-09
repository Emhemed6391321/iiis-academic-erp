<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/**
 * T085 (SC-007 / SC-008): every student who failed two years in a row carries consecutive_fails = 2 in the branch and the central
 * lists and in the rollover console, and is never rolled without an approved exceptional decision (a numbered central decision).
 */
class ConsecutiveFailFlagTest extends RolloverTestCase
{
    /** @return StudentEnrollment[] */
    private function twiceFailed(int $n = 4): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        }
        $this->release($this->branchA);

        return $out;
    }

    public function test_every_twice_failed_student_is_flagged_in_the_branch_and_central_lists(): void
    {
        $failed = $this->twiceFailed(4);
        $ok = $this->enrolledAfter(['PROMOTED'], 'REPEAT');   // failed once only
        $manager = $this->resultsUser('branch_manager', $this->branchA);

        foreach ([[$manager, ''], [$this->director(), "&branch={$this->branchA->id}"]] as [$user, $branchQuery]) {
            $rows = collect($this->actingAs($user)->getJson("/api/v1/results?year={$this->yearId}&round=FIRST{$branchQuery}")->assertOk()->json('data.rows'))->keyBy('enrollment_id');
            foreach ($failed as $e) {
                $this->assertSame(2, $rows[$e->id]['consecutive_fails']);
                $this->assertTrue($rows[$e->id]['consecutive_fails_flag'], "enrollment {$e->id} is flagged");
            }
            $this->assertFalse($rows[$ok->id]['consecutive_fails_flag']);
        }
    }

    public function test_they_are_flagged_in_the_rollover_console_data_and_never_rolled(): void
    {
        $failed = $this->twiceFailed(3);
        $this->enrolled('PROMOTED');

        $rows = collect($this->actingAs($this->director())->getJson("/api/v1/rollover/preview?branch={$this->branchA->id}&from_year={$this->yearId}&to_year={$this->yearBId}")->assertOk()->json('data.rows'))->keyBy('source_enrollment_id');
        foreach ($failed as $e) {
            $this->assertSame(2, $rows[$e->id]['consecutive_fails']);
            $this->assertTrue($rows[$e->id]['consecutive_fails_flag']);
            $this->assertSame('TWO_CONSECUTIVE_FAILS', $rows[$e->id]['block_reason']);
            $this->assertSame('رسوب عامين متتاليين', $rows[$e->id]['block_reason_label']);
        }

        $run = $this->finish($this->startRun($this->plan()));

        foreach ($failed as $e) {
            $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->count(), 'not rolled');
            $this->assertSame('ENROLLED', $e->fresh()->annual_status);
            $this->assertSame('SKIPPED', $this->item($e)->status);
        }
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(3, $run->reconciliation['blocked_by_reason']['TWO_CONSECUTIVE_FAILS']);
        $this->assertSame(3, $run->plan_summary['two_consecutive_fails']);
    }

    public function test_a_central_exceptional_decision_lets_one_student_through(): void
    {
        [$first, $second] = $this->twiceFailed(2);
        $run = $this->finish($this->startRun($this->plan()));
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $item = $this->item($first);

        $this->actingAs($this->userWithPermissions(['rollover.plan', 'rollover.run'], $this->branchA))->postJson("/api/v1/rollover/items/{$item->id}/exceptional", ['notes' => 'قرار استثنائي'])->assertForbidden();
        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$item->id}/exceptional", ['notes' => ''])->assertStatus(422)->assertJsonValidationErrors('notes');
        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$item->id}/exceptional", ['notes' => 'سنة استثنائية بتوصية لجنة الدراسات'])
            ->assertOk()->assertJsonPath('data.outcome', 'EXCEPTIONAL')->assertJsonPath('data.status', 'PENDING');

        $this->assertSame(RolloverRun::STATUS_RUNNING, $run->fresh()->status, 'a finished run reopens to carry the decision out');
        $run = $this->finish($run);

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $target = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $first->id)->firstOrFail();
        $this->assertTrue((bool) $target->is_exceptional_year);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $second->id)->count(), 'the other student is still held back');
        $decision = DB::table('administrative_requests')->where('source_type', 'rollover_item')->where('source_id', $item->id)->first();
        $this->assertSame('RESULTS_APPROVAL', $decision->request_type);
        $this->assertSame('ROLLOVER_EXCEPTIONAL', json_decode($decision->payload, true)['kind']);
        $entry = DB::table('system_audit_trails')->where('event_type', 'ROLLOVER_EXCEPTIONAL_DECIDED')->where('entity_id', $item->id)->first();
        $this->assertNotNull($entry);
        $this->assertStringStartsWith('AD-', $entry->request_no);
        $this->assertSame(1, $run->reconciliation['counts']['exceptional']);
        $this->assertTrue($run->reconciliation['balanced']);
    }

    public function test_the_exceptional_decision_covers_only_students_blocked_for_two_failed_years(): void
    {
        $this->cohortWorld();
        $this->enrollIn($this->yearId, $this->branchA);   // no result: blocked as incomplete
        $run = $this->plan();
        $promoted = RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->where('outcome', 'PROMOTE')->firstOrFail();
        $incomplete = RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->where('block_reason', 'INCOMPLETE')->firstOrFail();

        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$promoted->id}/exceptional", ['notes' => 'ليس محجوباً'])->assertStatus(409);
        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$incomplete->id}/exceptional", ['notes' => 'نتيجة غير مكتملة'])->assertStatus(409);
    }

    public function test_a_discontinued_student_cannot_be_rolled_by_exceptional_decision(): void   // M-16
    {
        $dropout = $this->enrolled('PROMOTED');
        DB::table('student_enrollments')->where('id', $dropout->id)->update(['annual_status' => 'DISCONTINUED']);
        $this->release($this->branchA);
        $run = $this->plan();
        $item = $this->item($dropout);
        $this->assertSame('BLOCKED', $item->outcome);
        $this->assertSame('DROPOUT', $item->block_reason);

        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$item->id}/exceptional", ['notes' => 'محاولة ترحيل منقطع'])->assertStatus(409);

        $this->assertSame('BLOCKED', $this->item($dropout)->outcome);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $dropout->id)->count());
    }

    public function test_a_replan_never_overrides_a_recorded_exceptional_decision(): void
    {
        [$first] = $this->twiceFailed(1);
        $run = $this->plan();
        $item = $this->item($first);
        $this->actingAs($this->director())->postJson("/api/v1/rollover/items/{$item->id}/exceptional", ['notes' => 'سنة استثنائية بتوصية لجنة الدراسات'])->assertOk();

        app(\App\Services\Rollover\RolloverPlanner::class)->plan($run);

        $this->assertSame('EXCEPTIONAL', $this->item($first)->outcome);
    }

    public function test_an_approved_exceptional_year_request_is_the_other_way_through(): void
    {
        $e = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        $this->release($this->branchA);
        \App\Models\Results\EnrollmentChangeRequest::withoutGlobalScopes()->create([
            'request_number' => 'EC-2031-000009', 'branch_id' => $e->branch_id, 'student_id' => $e->student_id, 'enrollment_id' => $e->id,
            'type' => 'EXCEPTIONAL_YEAR', 'status' => 'APPROVED', 'origin' => 'MANUAL',
        ]);

        $this->finish($this->startRun($this->plan()));

        $this->assertTrue((bool) StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->firstOrFail()->is_exceptional_year);
    }
}
