<?php

namespace Tests\Feature\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\AdministrativeDecision;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * T077: start needs the release gate, a verified backup of at most 24 hours (path, sha256, time stored on the run), an open target year,
 * no other RUNNING run of the branch, rollover.run and a recorded RESULTS_APPROVAL decision of kind ROLLOVER; cancel only before any
 * DONE item; advance is bounded.
 */
class RolloverStartPreconditionsTest extends RolloverTestCase
{
    private function start(RolloverRun $run, string $notes = 'قرار ترحيل الفرع إلى العام الجديد')
    {
        return $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/start", ['notes' => $notes]);
    }

    public function test_a_verified_recent_backup_is_recorded_on_the_run(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $backup = $this->backup();

        $this->start($run)->assertOk()->assertJsonPath('data.status', 'RUNNING')->assertJsonPath('data.backup.ref', $backup->id);

        $run = $run->fresh();
        $this->assertSame($backup->id, (int) $run->backup_ref);
        $this->assertSame($backup->sha256_checksum, $run->backup_sha256);
        $this->assertNotNull($run->backup_verified_at);
        $this->assertNotNull($run->started_at);
    }

    public function test_no_backup_blocks_the_start(): void
    {
        $this->cohortWorld();
        $run = $this->plan();

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'blocked');

        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->fresh()->status);
        $this->assertNull($run->fresh()->backup_ref);
    }

    public function test_a_backup_older_than_24_hours_blocks_the_start(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup(now()->subHours(25));

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->fresh()->status);
    }

    public function test_a_backup_whose_file_no_longer_matches_its_checksum_is_not_verified(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $backup = $this->backup();
        file_put_contents($backup->file_path, 'tampered');

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'blocked');
    }

    public function test_the_start_refuses_when_the_release_gate_is_no_longer_open(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        ResultRelease::withoutGlobalScopes()->update(['state' => 'BRANCH_READY']);

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->fresh()->status);
    }

    public function test_a_closed_target_year_blocks(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        app(AcademicYearLifecycleService::class)->close($this->yearB(), 'إغلاق تجريبي للعام الهدف');

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }

    public function test_another_running_run_of_the_branch_blocks(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        $third = app(AcademicYearLifecycleService::class)->create(['code' => '2033-2034', 'name' => 'عام 2033-2034', 'start_date' => '2033-09-01', 'end_date' => '2034-06-30']);
        RolloverRun::withoutGlobalScopes()->create(['branch_id' => $this->branchA->id, 'from_year_id' => $this->yearBId, 'to_year_id' => $third->id, 'status' => 'RUNNING']);

        $this->start($run)->assertStatus(422)->assertJsonPath('code', 'blocked');
    }

    public function test_the_start_records_a_numbered_rollover_decision_and_an_audit_entry(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();

        $this->start($run)->assertOk();

        $decision = AdministrativeDecision::query()->findOrFail($run->fresh()->administrative_decision_id);
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $decision->decision_number);
        $request = $decision->request ?? \App\Models\AdministrativeRequest::withoutGlobalScopes()->find($decision->request_id);
        $this->assertSame('RESULTS_APPROVAL', $request->request_type);
        $this->assertSame('ROLLOVER', $request->payload['kind']);
        $this->assertSame($run->id, $request->payload['rollover_run_id']);
        $audit = DB::table('system_audit_trails')->where('event_type', 'ROLLOVER_STARTED')->where('entity_id', $run->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame($decision->decision_number, $audit->request_no);
    }

    public function test_the_notes_of_the_decision_are_required(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/start", [])->assertStatus(422)->assertJsonValidationErrors('notes');
    }

    public function test_without_rollover_run_the_start_is_403(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        $planner = $this->userWithPermissions(['rollover.plan'], $this->branchA);

        $this->actingAs($planner)->postJson("/api/v1/rollover/runs/{$run->id}/start", ['notes' => 'محاولة بلا صلاحية'])->assertForbidden();
        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->fresh()->status);
    }

    public function test_a_run_cannot_start_twice(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        $this->start($run)->assertOk();

        $this->start($run)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
    }

    public function test_cancel_is_possible_only_before_any_item_is_done(): void
    {
        $this->cohortWorld();
        $planned = $this->plan();

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$planned->id}/cancel", ['reason' => 'تعديل الخطة'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count());

        $run = $this->plan();   // a cancelled plan is re-planned in the same run (one run per branch and years)
        $this->assertSame($planned->id, $run->id);
        $this->startRun($run);
        app(\App\Services\Rollover\RolloverExecutor::class)->advance($run, 0);

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/cancel", ['reason' => 'متأخر'])->assertStatus(409);
        $this->assertSame(3, RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->where('status', 'DONE')->count());
    }

    public function test_pause_and_advance_are_bounded_and_resume_continues(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->enrolled('PROMOTED');
        }
        $this->release($this->branchA);
        $run = $this->startRun($this->plan());

        config(['results.rollover.advance_max_millis' => 0]);   // the time budget of one call: it stops after the chunk that crossed it
        $step = $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/advance")->assertOk()->json('data');
        $this->assertSame('RUNNING', $step['status']);
        $this->assertSame(25, $step['done'], 'one chunk of 25');
        $this->assertSame(5, $step['pending']);

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/pause")->assertOk()->assertJsonPath('data.status', 'PAUSED');
        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/advance")->assertStatus(409);

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/start", ['notes' => 'استئناف بعد التوقف'])->assertOk()->assertJsonPath('data.status', 'RUNNING');
        $this->assertNull($run->fresh()->completed_at);
        $this->finish($run);
        $this->assertSame(30, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count());
    }

    public function test_the_hard_limit_reads_the_config_not_a_constant(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup(now()->subHours(30));
        config(['results.rollover.backup_max_age_hours' => 48]);

        $this->start($run)->assertOk();
    }
}
