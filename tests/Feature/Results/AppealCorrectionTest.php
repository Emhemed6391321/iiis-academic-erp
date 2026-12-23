<?php

namespace Tests\Feature\Results;

use App\Events\ResultsChanged;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\AppealSubject;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RoundAssignment;
use App\Models\Results\SubjectResult;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * T057 / SC-004: an accepted appeal never edits a mark: it opens a 004 unlock request (origin APPEAL). When that cycle completes
 * (cell saved, sheet re-approved) the single enrollment is recomputed under the SAME rule-set version, audited, kept approved,
 * and ResultsChanged is dispatched.
 */
class AppealCorrectionTest extends ResultsTestCase
{
    use BuildsAppeals;

    private StudentEnrollment $student;

    private int $subjectId;

    private Mark $mark;

    private int $appealId;

    private function world(): void
    {
        Storage::fake('local');
        $s = $this->announcedWorld();
        $this->openMarksModule();
        $this->student = $s['fail1'];
        $this->subjectId = $this->failedSubjects($this->student)[0];
        $this->mark = Mark::withoutGlobalScopes()->where('enrollment_id', $this->student->id)
            ->whereIn('mark_sheet_id', MarkSheet::withoutGlobalScopes()->where('subject_id', $this->subjectId)->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
        [$this->appealId] = $this->escalatedAppeal($this->student, 'CORRECTION', $this->mark->id, (string) (floor((float) $this->mark->raw_value) + 1));
    }

    private function enrollmentResult(): EnrollmentResult
    {
        return EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('round', 'FIRST')->firstOrFail();
    }

    /** Approves the unlock request, edits the cell and re-approves the sheet through the real 004 API. */
    private function runUnlockCycle(int $unlockId, float $newValue): void
    {
        $this->actingAs($this->director())->postJson("/api/v1/marks/unlock-requests/{$unlockId}/decide", ['outcome' => 'APPROVED'])->assertOk();
        $manager = $this->filer();
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($this->mark->mark_sheet_id);
        $fresh = Mark::withoutGlobalScopes()->findOrFail($this->mark->id);
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $fresh->id, 'value' => $newValue, 'expected_version' => $fresh->version]],
        ])->assertOk();
        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$sheet->id}/reapprove", ['version' => MarkSheet::withoutGlobalScopes()->find($sheet->id)->version])->assertOk();
    }

    public function test_a_correction_decision_opens_an_unlock_request_and_never_writes_a_mark(): void
    {
        $this->world();
        $before = Mark::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($m) => [$m->id, (string) $m->raw_value, $m->version])->all();
        $resultBefore = $this->enrollmentResult();

        $r = $this->decide($this->appealId, 'CORRECTION')->assertOk();

        $this->assertSame('DECIDED', $r->json('data.status'));
        $subject = AppealSubject::where('appeal_id', $this->appealId)->firstOrFail();
        $unlock = UnlockRequest::withoutGlobalScopes()->findOrFail($subject->unlock_request_id);
        $this->assertSame('APPEAL', $unlock->origin_type);
        $this->assertSame($this->appealId, (int) $unlock->origin_id);
        $this->assertSame('PENDING', $unlock->status);
        $this->assertSame($this->mark->id, (int) $unlock->mark_id);
        $this->assertEquals(floor((float) $this->mark->raw_value) + 1, (float) $unlock->requested_value);
        $this->assertSame($before, Mark::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($m) => [$m->id, (string) $m->raw_value, $m->version])->all(), 'no mark was touched');
        $this->assertSame($resultBefore->inputs_hash, $this->enrollmentResult()->inputs_hash, 'no result moved yet');
        $this->assertTrue($r->json('data.correction_pending'));
    }

    public function test_a_refused_unlock_rolls_the_decision_back(): void
    {
        $this->world();
        // another open request already holds the cell
        $this->actingAs($this->filer())->postJson('/api/v1/marks/unlock-requests', ['mark_id' => $this->mark->id, 'requested_value' => floor((float) $this->mark->raw_value) + 2, 'reason' => 'طلب سابق على الخانة نفسها'])->assertStatus(201);

        $this->decide($this->appealId, 'CORRECTION')->assertStatus(422)->assertJsonPath('code', 'unlock_refused');

        $this->assertSame('ESCALATED', $this->appealRow($this->appealId)->status);
        $this->assertNotNull($this->appealRow($this->appealId)->open_key);
    }

    public function test_a_correction_decision_needs_at_least_one_corrected_subject(): void
    {
        Storage::fake('local');
        $s = $this->announcedWorld();
        [$id] = $this->escalatedAppeal($s['fail1'], 'CONFIRMED');

        $this->decide($id, 'CORRECTION')->assertStatus(422)->assertJsonPath('code', 'no_correction');
        $this->assertSame('ESCALATED', $this->appealRow($id)->status);
    }

    public function test_the_completed_unlock_cycle_recomputes_audits_and_announces_the_change(): void
    {
        $this->world();
        $this->decide($this->appealId, 'CORRECTION')->assertOk();
        $unlockId = (int) AppealSubject::where('appeal_id', $this->appealId)->value('unlock_request_id');
        $before = $this->enrollmentResult();
        $subjectBefore = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('subject_id', $this->subjectId)->where('round', 'FIRST')->firstOrFail();
        $this->assertSame(EnrollmentResult::STATE_APPROVED, $before->state);

        Event::fake([ResultsChanged::class]);
        $this->runUnlockCycle($unlockId, floor((float) $this->mark->raw_value) + 1);

        $after = $this->enrollmentResult();
        $this->assertNotSame($before->inputs_hash, $after->inputs_hash, 'the result follows the corrected mark');
        $this->assertSame((int) $before->rule_set_version_id, (int) $after->rule_set_version_id, 'same rule-set version');
        $this->assertSame(EnrollmentResult::STATE_APPROVED, $after->state, 'a corrected announced result stays approved');
        $subjectAfter = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('subject_id', $this->subjectId)->where('round', 'FIRST')->firstOrFail();
        $this->assertSame(SubjectResult::STATE_APPROVED, $subjectAfter->state);
        $this->assertNotSame($subjectBefore->inputs_hash, $subjectAfter->inputs_hash);
        $this->assertSame('CONSUMED', UnlockRequest::withoutGlobalScopes()->find($unlockId)->status);

        Event::assertDispatched(ResultsChanged::class, fn (ResultsChanged $e) => $e->cause === 'APPEAL' && $e->enrollmentIds === [$this->student->id]
            && $e->academicYearId === $this->yearId && $e->branchId === $this->branchA->id && $e->round === 'FIRST');
        Event::assertDispatchedTimes(ResultsChanged::class, 1);
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->where('entity_id', $after->id)->exists());
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'APPEAL_REVIEWED')->where('entity_id', $this->appealId)->where('description', 'like', '%إعادة احتساب%')->exists());
    }

    /** Final exams need central approval: re-approval leaves the sheet branch-approved, so the cycle ends only at central approval. */
    private function centralCorrection(): int
    {
        MarkSheet::withoutGlobalScopes()->whereKey($this->mark->mark_sheet_id)->update(['requires_central' => true, 'status' => MarkSheet::STATUS_CENTRAL_APPROVED]);
        $this->decide($this->appealId, 'CORRECTION')->assertOk();
        $unlockId = (int) AppealSubject::where('appeal_id', $this->appealId)->value('unlock_request_id');
        $this->runUnlockCycle($unlockId, floor((float) $this->mark->raw_value) + 1);

        return $unlockId;
    }

    public function test_a_correction_on_a_sheet_needing_central_approval_is_recomputed_and_approved_at_central_approval_even_with_the_module_closed(): void
    {
        $this->world();
        $before = $this->enrollmentResult();
        $this->centralCorrection();
        $this->assertSame(EnrollmentResult::STATE_STALE, $this->enrollmentResult()->state, 'the corrected cell is not final before central approval');

        // the automatic computation after central approval is off while the module is closed; the correction must still finish
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/results_rollover', ['open' => false, 'reason' => 'اختبار الوحدة مغلقة'])->assertOk();
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($this->mark->mark_sheet_id);
        $this->assertSame(MarkSheet::STATUS_BRANCH_APPROVED, $sheet->status);
        $this->actingAs($this->superAdmin())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $sheet->version])->assertOk();

        $after = $this->enrollmentResult();
        $this->assertSame(EnrollmentResult::STATE_APPROVED, $after->state, 'a corrected announced result is approved again');
        $this->assertNotSame($before->inputs_hash, $after->inputs_hash, 'the result follows the corrected mark');
        $this->assertSame(SubjectResult::STATE_APPROVED, SubjectResult::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('subject_id', $this->subjectId)->where('round', 'FIRST')->value('state'));
    }

    public function test_the_repair_command_finishes_corrections_left_stale_and_changes_nothing_twice(): void
    {
        $this->world();
        $this->centralCorrection();
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($this->mark->mark_sheet_id);
        // the state left before the fix: central approval happened but the result was not recomputed
        MarkSheet::withoutGlobalScopes()->whereKey($sheet->id)->update(['status' => MarkSheet::STATUS_CENTRAL_APPROVED]);
        $this->assertSame(EnrollmentResult::STATE_STALE, $this->enrollmentResult()->state);

        $this->artisan('results:recompute-corrections')->assertExitCode(1); // no --by: nothing written
        $this->assertSame(EnrollmentResult::STATE_STALE, $this->enrollmentResult()->state);
        $this->artisan('results:recompute-corrections', ['--by' => $this->superAdmin()->id])->assertExitCode(0);
        $this->assertSame(EnrollmentResult::STATE_APPROVED, $this->enrollmentResult()->state);
        $hash = $this->enrollmentResult()->inputs_hash;
        $this->artisan('results:recompute-corrections', ['--by' => $this->superAdmin()->id])->expectsOutputToContain('0 قيداً')->assertExitCode(0);
        $this->assertSame($hash, $this->enrollmentResult()->inputs_hash);
    }

    /**
     * fail1 sent to the second round, with a FINAL row from that round; the appeal correction lifts the failed subject to a pass.
     * The other cells of the subject are raised directly (they are not under appeal) so the corrected exam alone decides.
     */
    private function passingCorrectionAfterSecondRound(): int
    {
        Storage::fake('local');
        $s = $this->announcedWorld();
        $this->openMarksModule();
        $this->student = $s['fail1'];
        $this->subjectId = $this->failedSubjects($this->student)[0];
        $sheets = MarkSheet::withoutGlobalScopes()->where('subject_id', $this->subjectId)->where('round', 'FIRST')->pluck('id');
        $passValue = fn (int $sheetId) => ceil((float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetId)->where('enrollment_id', $s['pass']->id)->value('raw_value'));
        $this->mark = Mark::withoutGlobalScopes()->where('enrollment_id', $this->student->id)
            ->whereIn('mark_sheet_id', MarkSheet::withoutGlobalScopes()->where('subject_id', $this->subjectId)->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
        foreach (Mark::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->whereIn('mark_sheet_id', $sheets)->where('id', '!=', $this->mark->id)->get() as $m) {
            DB::table('marks')->where('id', $m->id)->update(['raw_value' => $passValue((int) $m->mark_sheet_id)]);
        }
        $rounds = app(\App\Services\Results\RoundAssignmentService::class);
        $rounds->propose($this->branchA->id, $this->yearId);
        $rounds->confirm($this->branchA->id, $this->yearId);
        EnrollmentResult::factory()->round('FINAL')->outcome('REPEAT')->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'enrollment_id' => $this->student->id, 'state' => EnrollmentResult::STATE_APPROVED,
        ]);
        $newValue = $passValue((int) $this->mark->mark_sheet_id);
        [$this->appealId] = $this->escalatedAppeal($this->student, 'CORRECTION', $this->mark->id, (string) $newValue);
        $this->decide($this->appealId, 'CORRECTION')->assertOk();
        $this->runUnlockCycle((int) AppealSubject::where('appeal_id', $this->appealId)->value('unlock_request_id'), $newValue);

        return (int) RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('round', 'SECOND')->value('id');
    }

    private function finalRow(): EnrollmentResult
    {
        return EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('round', 'FINAL')->firstOrFail();
    }

    public function test_a_correction_that_makes_the_first_round_pass_cancels_the_second_round_referral_and_the_final_row_follows_the_first_round(): void
    {
        $assignment = $this->passingCorrectionAfterSecondRound();

        $first = $this->enrollmentResult();
        $this->assertSame(EnrollmentResult::OUTCOME_PROMOTED, $first->outcome);
        $this->assertSame(RoundAssignment::STATUS_CANCELLED, RoundAssignment::withoutGlobalScopes()->find($assignment)->status, 'cancelled, never deleted');
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'ROUND_ASSIGNMENT_CANCELLED')->where('entity_id', $assignment)->exists());
        $final = $this->finalRow();
        $this->assertSame($first->outcome, $final->outcome, 'the rollover reads FINAL first: it now says what the first round says');
        $this->assertSame($first->inputs_hash, $final->inputs_hash);
        $this->assertSame(EnrollmentResult::STATE_APPROVED, $final->state);
    }

    public function test_the_repair_command_cancels_a_referral_left_standing_after_a_passing_correction_once(): void
    {
        $assignment = $this->passingCorrectionAfterSecondRound();
        // the state left before the fix: the referral still confirmed and FINAL still from the second round
        RoundAssignment::withoutGlobalScopes()->whereKey($assignment)->update(['status' => RoundAssignment::STATUS_CONFIRMED, 'cancelled_reason' => null]);
        EnrollmentResult::withoutGlobalScopes()->whereKey($this->finalRow()->id)->update(['outcome' => 'REPEAT', 'inputs_hash' => 'old']);

        $this->artisan('results:recompute-corrections', ['--dry-run' => true])->expectsOutputToContain('ما زالت إحالتهم قائمة: 1')->assertExitCode(0);
        $this->artisan('results:recompute-corrections', ['--by' => $this->superAdmin()->id])->expectsOutputToContain('أُلغيت إحالة 1 طالباً')->assertExitCode(0);
        $this->assertSame(RoundAssignment::STATUS_CANCELLED, RoundAssignment::withoutGlobalScopes()->find($assignment)->status);
        $this->assertSame(EnrollmentResult::OUTCOME_PROMOTED, $this->finalRow()->outcome);
        $this->artisan('results:recompute-corrections', ['--by' => $this->superAdmin()->id])->expectsOutputToContain('أُلغيت إحالة 0 طالباً')->assertExitCode(0);
    }

    public function test_a_plain_unlock_cycle_without_an_appeal_recomputes_with_the_unlock_cause(): void
    {
        $this->world();
        // a different cell of the same student, unlocked by the branch (no appeal)
        $other = Mark::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('id', '!=', $this->mark->id)
            ->whereIn('mark_sheet_id', MarkSheet::withoutGlobalScopes()->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
        $this->mark = $other;
        $id = (int) $this->actingAs($this->filer())->postJson('/api/v1/marks/unlock-requests', ['mark_id' => $other->id, 'requested_value' => floor((float) $other->raw_value) - 1, 'reason' => 'تصحيح خطأ في النقل'])->assertStatus(201)->json('data.id');
        $before = $this->enrollmentResult();

        Event::fake([ResultsChanged::class]);
        $this->runUnlockCycle($id, floor((float) $other->raw_value) - 1);

        Event::assertDispatched(ResultsChanged::class, fn (ResultsChanged $e) => $e->cause === 'UNLOCK' && $e->enrollmentIds === [$this->student->id]);
        $this->assertNotSame($before->inputs_hash, $this->enrollmentResult()->inputs_hash);
    }
}
