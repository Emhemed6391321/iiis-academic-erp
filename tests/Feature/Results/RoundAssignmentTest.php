<?php

namespace Tests\Feature\Results;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RoundAssignment;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/**
 * T039: round assignments are proposed from computed FIRST results only, confirmed explicitly, and cancelled (never deleted)
 * when a recompute no longer sends the student to a round.
 */
class RoundAssignmentTest extends ResultsTestCase
{
    use BuildsRounds;

    public function test_nothing_is_proposed_before_the_first_round_is_computed_and_only_failures_are_proposed_after(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->assertSame(['created' => 0, 'updated' => 0, 'cancelled' => 0], $this->rounds()->propose($this->branchA->id, $this->yearId));
        $this->assertNull($this->assignment($e));

        $set = $this->firstRound($this->branchA, ['pass' => 'pass', 'fail' => 'fail1']);
        $report = $this->rounds()->propose($this->branchA->id, $this->yearId);

        $this->assertSame(1, $report['created']);
        $this->assertNull($this->assignment($set['pass']));
        $a = $this->assignment($set['fail']);
        $this->assertSame(['SECOND', 'FAILED', 'PROPOSED'], [$a->round, $a->reason, $a->status]);
        $this->assertSame([1101], $this->assignedCodes($a));
        $this->assertSame((int) EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $set['fail']->id)->where('round', 'FIRST')->value('id'), (int) $a->source_result_id);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ROUND_ASSIGNED')->count());

        $again = $this->rounds()->propose($this->branchA->id, $this->yearId); // idempotent
        $this->assertSame(['created' => 0, 'updated' => 0, 'cancelled' => 0], $again);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ROUND_ASSIGNED')->count());
    }

    public function test_the_absence_limit_of_the_year_and_of_the_enrollment_type_blocks_the_round(): void
    {
        $this->publishBothYears(); // A: REGULAR 4 / INTISAB 3; B: REGULAR 3 / INTISAB 3
        $a = $this->firstRound($this->branchA, ['r' => 'fail1']);
        $b = $this->firstRound($this->branchA, ['r' => 'fail1'], $this->yearBId);
        $i3 = $this->firstRound($this->branchB, ['i' => 'fail1'], null, 'INTISAB');
        $i4 = $this->firstRound($this->branchB, ['i' => 'fail1'], $this->yearBId, 'INTISAB');
        $this->absenceDays($a['r'], 4);
        $this->absenceDays($b['r'], 4);
        $this->absenceDays($i3['i'], 3);
        $this->absenceDays($i4['i'], 4);
        foreach ([[$this->branchA, $this->yearId], [$this->branchA, $this->yearBId], [$this->branchB, $this->yearId], [$this->branchB, $this->yearBId]] as [$branch, $year]) {
            app(ResultComputationService::class)->computeBranch($branch->id, $year, 'FIRST');
            $this->rounds()->propose($branch->id, $year);
        }

        $this->assertNotNull($this->assignment($a['r']), 'year A: four days do not exceed the limit of 4');
        $this->assertNull($this->assignment($b['r']), 'year B: four days exceed the limit of 3 -> repeat');
        $this->assertNotNull($this->assignment($i3['i']), 'Intisab: three days do not exceed 3');
        $this->assertNull($this->assignment($i4['i']), 'Intisab: four days exceed 3');
        $this->assertSame('REPEAT', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $b['r']->id)->where('round', 'FIRST')->value('outcome'));
    }

    public function test_excused_absence_goes_to_the_round_the_year_chooses(): void
    {
        $this->publishBothYears(); // A: SECOND_ROUND, B: SPECIAL_EXAM
        $a = $this->firstRound($this->branchA, ['x' => 'absent_excused']);
        $b = $this->firstRound($this->branchA, ['x' => 'absent_excused'], $this->yearBId);
        $this->rounds()->propose($this->branchA->id, $this->yearId);
        $this->rounds()->propose($this->branchA->id, $this->yearBId);

        $ra = $this->assignment($a['x'], 'SECOND');
        $rb = $this->assignment($b['x'], 'SPECIAL');
        $this->assertSame('EXCUSED_ABSENCE', $ra->reason);
        $this->assertSame('EXCUSED_ABSENCE', $rb->reason);
        $this->assertSame([1101], $this->assignedCodes($ra));
        $this->assertNull($this->assignment($b['x'], 'SECOND'));
        $this->assertNull($this->assignment($a['x'], 'SPECIAL'));
    }

    public function test_confirm_moves_proposed_to_confirmed_with_actor_and_audit(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['fail' => 'fail1']);
        $this->rounds()->propose($this->branchA->id, $this->yearId);
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId, 'round' => 'SECOND'])
            ->assertOk()->assertJsonPath('data.confirmed', 1);

        $a = $this->assignment($set['fail']);
        $this->assertSame('CONFIRMED', $a->status);
        $this->assertSame($officer->id, (int) $a->confirmed_by);
        $this->assertNotNull($a->confirmed_at);
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'ROUND_ASSIGNED')->count(), 'proposal and confirmation are both audited');
        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId])->assertOk()->assertJsonPath('data.confirmed', 0);
    }

    public function test_a_recompute_that_no_longer_needs_the_round_cancels_the_assignment_and_keeps_the_marks(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['fail' => 'fail1', 'pass' => 'pass']);
        $this->confirmAll($this->branchA);
        $e = $set['fail'];
        $this->roundMark($this->branchA, $e, 1101, 10.0);
        $marksBefore = Mark::withoutGlobalScopes()->where('enrollment_id', $e->id)->count();

        // the failed subject's first-round marks are corrected to what a passing classmate got, and the result recomputed
        $sheets = MarkSheet::withoutGlobalScopes()->where('subject_id', $this->subjectByCode(1101))->where('round', 'FIRST')->pluck('id');
        foreach ($sheets as $sheetId) {
            $good = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetId)->where('enrollment_id', $set['pass']->id)->value('raw_value');
            DB::table('marks')->where('mark_sheet_id', $sheetId)->where('enrollment_id', $e->id)->update(['raw_value' => $good]);
        }
        app(ResultComputationService::class)->computeBranch($this->branchA->id, $this->yearId, 'FIRST');
        $report = $this->rounds()->propose($this->branchA->id, $this->yearId);

        $a = $this->assignment($e);
        $this->assertSame(1, $report['cancelled']);
        $this->assertSame('CANCELLED', $a->status);
        $this->assertNotNull($a->cancelled_reason);
        $this->assertSame(1, RoundAssignment::withoutGlobalScopes()->count(), 'cancelled, never deleted');
        $this->assertSame($marksBefore, Mark::withoutGlobalScopes()->where('enrollment_id', $e->id)->count(), 'the round marks stay');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ROUND_ASSIGNMENT_CANCELLED')->count());
        $this->expectException(\LogicException::class);
        $a->delete();
    }

    public function test_a_cancelled_assignment_comes_back_as_a_proposal_when_the_student_needs_the_round_again(): void
    {
        $this->publishBothYears();
        $set = $this->firstRound($this->branchA, ['fail' => 'fail1']);
        $this->confirmAll($this->branchA);
        $a = $this->assignment($set['fail']);
        $a->forceFill(['status' => 'CANCELLED', 'cancelled_reason' => 'x'])->save();

        $report = $this->rounds()->propose($this->branchA->id, $this->yearId);

        $this->assertSame(1, $report['updated']);
        $this->assertSame('PROPOSED', $a->fresh()->status);
        $this->assertSame([1101], $this->assignedCodes($a));
    }
}
