<?php

namespace Tests\Feature\Results;

use App\Events\ResultsChanged;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\AppealSubject;
use App\Models\Results\EnrollmentResult;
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
        [$this->appealId] = $this->escalatedAppeal($this->student, 'CORRECTION', $this->mark->id, (string) ((float) $this->mark->raw_value + 1));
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
        $this->assertEquals((float) $this->mark->raw_value + 1, (float) $unlock->requested_value);
        $this->assertSame($before, Mark::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($m) => [$m->id, (string) $m->raw_value, $m->version])->all(), 'no mark was touched');
        $this->assertSame($resultBefore->inputs_hash, $this->enrollmentResult()->inputs_hash, 'no result moved yet');
        $this->assertTrue($r->json('data.correction_pending'));
    }

    public function test_a_refused_unlock_rolls_the_decision_back(): void
    {
        $this->world();
        // another open request already holds the cell
        $this->actingAs($this->filer())->postJson('/api/v1/marks/unlock-requests', ['mark_id' => $this->mark->id, 'requested_value' => (float) $this->mark->raw_value + 2, 'reason' => 'طلب سابق على الخانة نفسها'])->assertStatus(201);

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
        $this->runUnlockCycle($unlockId, (float) $this->mark->raw_value + 1);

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

    public function test_a_plain_unlock_cycle_without_an_appeal_recomputes_with_the_unlock_cause(): void
    {
        $this->world();
        // a different cell of the same student, unlocked by the branch (no appeal)
        $other = Mark::withoutGlobalScopes()->where('enrollment_id', $this->student->id)->where('id', '!=', $this->mark->id)
            ->whereIn('mark_sheet_id', MarkSheet::withoutGlobalScopes()->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
        $this->mark = $other;
        $id = (int) $this->actingAs($this->filer())->postJson('/api/v1/marks/unlock-requests', ['mark_id' => $other->id, 'requested_value' => (float) $other->raw_value - 1, 'reason' => 'تصحيح خطأ في النقل'])->assertStatus(201)->json('data.id');
        $before = $this->enrollmentResult();

        Event::fake([ResultsChanged::class]);
        $this->runUnlockCycle($id, (float) $other->raw_value - 1);

        Event::assertDispatched(ResultsChanged::class, fn (ResultsChanged $e) => $e->cause === 'UNLOCK' && $e->enrollmentIds === [$this->student->id]);
        $this->assertNotSame($before->inputs_hash, $this->enrollmentResult()->inputs_hash);
    }
}
