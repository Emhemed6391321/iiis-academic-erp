<?php

namespace Tests\Feature\Rollover;

use App\Models\Marks\MarkSheet;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * T082: revert (rollover.override) only before the new year holds marks or results: target enrollments are voided (never deleted),
 * items REVERTED, source statuses and the legacy student mirror restored, audited with a reason; refused otherwise.
 */
class RolloverRevertTest extends RolloverTestCase
{
    /** The enrollment rows without the two status columns (they move on purpose and move back). */
    private function sources(): array
    {
        return DB::table('student_enrollments')->where('academic_year_id', $this->yearId)->orderBy('id')->get()
            ->map(fn ($r) => collect((array) $r)->except(['annual_status', 'status_changed_at'])->all())->all();
    }

    private function revert(RolloverRun $run, string $reason = 'تراجع قبل بدء العام الجديد')
    {
        return $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/revert", ['reason' => $reason]);
    }

    public function test_revert_restores_everything_without_deleting_a_row(): void
    {
        // The clock is frozen BEFORE any row is written, so every timestamp (created_at/updated_at included) is one fixed instant:
        // the whole-row comparison below stays strict (only the two status columns are excluded) and can no longer fail on a
        // second boundary crossed between the fixture, the run and the revert.
        $this->travelTo(now());
        $world = $this->cohortWorld();
        $beforeSources = $this->sources();
        $studentsBefore = DB::table('students')->orderBy('id')->get()->map(fn ($s) => (array) $s)->all();
        $statuses = collect($world)->map(fn ($e) => $e->fresh()->annual_status)->all();
        $enrollmentCountBefore = DB::table('student_enrollments')->count();
        $run = $this->finish($this->startRun($this->plan()));
        $this->assertNotSame($statuses, collect($world)->map(fn ($e) => $e->fresh()->annual_status)->all());

        $this->revert($run)->assertOk()->assertJsonPath('data.status', 'REVERTED');

        $this->assertSame($statuses, collect($world)->map(fn ($e) => $e->fresh()->annual_status)->all(), 'the source statuses are back');
        $this->assertSame($beforeSources, $this->sources(), 'every other source column is exactly as before');
        $targets = StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->get();
        $this->assertCount(2, $targets, 'the follow-up rows are still there (never deleted)');
        foreach ($targets as $t) {
            $this->assertNotNull($t->voided_at);
            $this->assertNotEmpty($t->void_reason);
            $this->assertNull($t->active_slot);
        }
        $this->assertSame($enrollmentCountBefore + 2, DB::table('student_enrollments')->count());
        $this->assertSame(['REVERTED'], RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->where('outcome', '!=', 'GRADUATE')->pluck('status')->unique()->all());
        // the legacy mirror columns of the students are back to what they were
        $this->assertSame($studentsBefore, DB::table('students')->orderBy('id')->get()->map(fn ($s) => (array) $s)->all());
    }

    public function test_a_reverted_rollover_leaves_the_whole_audit_trail(): void
    {
        $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));

        $this->revert($run, 'خطأ في الخطة اكتُشف قبل بدء العام')->assertOk();

        $entry = DB::table('system_audit_trails')->where('event_type', 'ROLLOVER_REVERTED')->where('entity_id', $run->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('خطأ في الخطة اكتُشف قبل بدء العام', $entry->reason);
        $this->assertSame($this->director()->id, (int) $entry->user_id);
        $this->assertGreaterThanOrEqual(2, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_VOIDED')->count());
        $this->assertGreaterThanOrEqual(3, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->count());
    }

    public function test_the_reason_is_required(): void
    {
        $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/revert", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->fresh()->status);
    }

    public function test_it_is_refused_once_the_new_year_has_a_mark_sheet(): void
    {
        $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        $this->approvedSheet($this->branchA, 1, 1101, 'S1_EXAM', 'FIRST', $this->yearBId);
        $before = Fingerprint::take(['student_enrollments', 'students']);

        $this->revert($run)->assertStatus(422)->assertJsonPath('code', 'blocked');

        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(['student_enrollments', 'students'])), 'a refused revert changes nothing');
        $this->assertSame(1, MarkSheet::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count());
    }

    public function test_it_is_refused_once_the_new_year_has_a_result(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        $target = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $promoted->id)->firstOrFail();
        $this->storeResult($target, 'PROMOTED');

        $this->revert($run)->assertStatus(422)->assertJsonPath('code', 'blocked');
    }

    public function test_it_needs_the_override_permission(): void
    {
        $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        $runner = $this->userWithPermissions(['rollover.plan', 'rollover.run'], $this->branchA);

        $this->actingAs($runner)->postJson("/api/v1/rollover/runs/{$run->id}/revert", ['reason' => 'محاولة بلا صلاحية التجاوز'])->assertForbidden();
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->fresh()->status);
    }

    public function test_a_running_run_must_be_paused_first_and_a_reverted_run_can_be_planned_again(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->enrolled('PROMOTED');
        }
        $this->release($this->branchA);
        $run = $this->startRun($this->plan());
        app(\App\Services\Rollover\RolloverExecutor::class)->advance($run, 0);

        $this->revert($run)->assertStatus(409);
        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/pause")->assertOk();
        $this->revert($run)->assertOk();

        $this->assertSame(25, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->whereNotNull('voided_at')->count());
        $again = $this->finish($this->startRun($this->plan()));   // the same run, planned and executed again: voided rows free the slot
        $this->assertSame($run->id, $again->id);
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $again->status);
        $this->assertSame(30, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->whereNull('voided_at')->count());
    }
}
