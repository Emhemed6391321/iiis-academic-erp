<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverItem;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Results\EnrollmentChangeTestCase;

/**
 * Revert safety (M-12/M-20 follow-up): a next-year enrollment created by an APPLIED type change (US6) may be adopted by the
 * rollover as an item's target, but it was not created by the run, so a revert must NOT void it. Only rows the run itself created
 * (rollover_items.target_created_by_run) are voided.
 */
class RolloverRevertAdoptedRowTest extends EnrollmentChangeTestCase
{
    /** @return array<int, array<string, mixed>> */
    private function sources(): array
    {
        return DB::table('student_enrollments')->where('academic_year_id', $this->yearId)->orderBy('id')->get()
            ->map(fn ($r) => collect((array) $r)->except(['annual_status', 'status_changed_at'])->all())->all();
    }

    public function test_revert_leaves_a_row_made_by_an_applied_type_change_and_restores_the_rest(): void
    {
        $this->travelTo(now());
        $changed = $this->enrolled('PROMOTED', 1);
        $plain = $this->enrolled('PROMOTED', 1);
        $this->release($this->branchA);

        $id = (int) $this->submit('TYPE_CHANGE', $changed, ['target_type' => 'INTISAB', 'target_year_id' => $this->yearBId, 'age_exception_note' => 'استثناء بعد دراسة الحالة'])->assertStatus(201)->json('data.id');
        $this->decideChange($id)->assertOk();
        $this->applyChange($id)->assertOk();
        $adoptedId = (int) $this->change($id)->resulting_enrollment_id;
        $this->assertGreaterThan(0, $adoptedId);
        $adoptedBefore = (array) DB::table('student_enrollments')->where('id', $adoptedId)->first();

        $sourcesBefore = $this->sources();
        $studentsBefore = DB::table('students')->orderBy('id')->get()->map(fn ($s) => (array) $s)->all();
        $statuses = [$changed->fresh()->annual_status, $plain->fresh()->annual_status];
        $countBefore = DB::table('student_enrollments')->count();

        $run = $this->finish($this->startRun($this->plan()));

        $adoptingItem = $this->item($changed);
        $this->assertSame($adoptedId, (int) $adoptingItem->target_enrollment_id, 'the rollover adopted the row of the type change');
        $this->assertFalse((bool) $adoptingItem->target_created_by_run);
        $ownItem = $this->item($plain);
        $this->assertTrue((bool) $ownItem->target_created_by_run);
        $this->assertSame($countBefore + 1, DB::table('student_enrollments')->count(), 'only one new row: the other one was adopted');

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/revert", ['reason' => 'تراجع قبل بدء العام الجديد'])
            ->assertOk()->assertJsonPath('data.status', 'REVERTED');

        $this->assertSame($adoptedBefore, (array) DB::table('student_enrollments')->where('id', $adoptedId)->first(), 'the type-change row is exactly as it was: not voided, not touched');
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->find($adoptedId)->voided_at);
        $own = StudentEnrollment::withoutGlobalScopes()->findOrFail($ownItem->target_enrollment_id);
        $this->assertNotNull($own->voided_at, 'the row the run created is voided (never deleted)');
        $this->assertSame($countBefore + 1, DB::table('student_enrollments')->count());
        $this->assertSame($statuses, [$changed->fresh()->annual_status, $plain->fresh()->annual_status], 'both source statuses are back');
        $this->assertSame($sourcesBefore, $this->sources());
        $this->assertSame($studentsBefore, DB::table('students')->orderBy('id')->get()->map(fn ($s) => (array) $s)->all());
        $this->assertSame(['REVERTED'], RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->pluck('status')->unique()->all());
    }
}
