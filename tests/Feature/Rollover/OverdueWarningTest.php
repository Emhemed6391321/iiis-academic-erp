<?php

namespace Tests\Feature\Rollover;

use App\Models\BranchNotice;
use App\Models\Results\RolloverRun;
use Illuminate\Support\Facades\DB;

/**
 * T080 (US7.6 / FR-035): rollover:warn-overdue creates one BranchNotice per overdue branch per day, none for a COMPLETED run; the
 * HQ board lists the overdue ones; one late branch does not touch another.
 */
class OverdueWarningTest extends RolloverTestCase
{
    private function makeRun(\App\Models\Branch $branch, string $status, ?string $deadline): RolloverRun
    {
        return RolloverRun::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'from_year_id' => $this->yearId, 'to_year_id' => $this->yearBId, 'status' => $status, 'deadline_at' => $deadline,
        ]);
    }

    public function test_one_notice_per_overdue_branch_per_day(): void
    {
        $late = $this->makeRun($this->branchA, 'RUNNING', now()->subDays(3)->toDateTimeString());
        $this->makeRun($this->branchB, 'COMPLETED', now()->subDays(3)->toDateTimeString());

        $this->artisan('rollover:warn-overdue')->assertSuccessful();
        $this->artisan('rollover:warn-overdue')->assertSuccessful();   // the same day again: nothing new

        $this->assertSame(1, BranchNotice::where('branch_id', $this->branchA->id)->count());
        $this->assertSame(0, BranchNotice::where('branch_id', $this->branchB->id)->count(), 'a completed rollover is never warned');
        $this->assertNotNull($late->fresh()->last_warned_at);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ROLLOVER_OVERDUE_WARNED')->where('entity_id', $late->id)->count());
    }

    public function test_the_next_day_warns_again(): void
    {
        $this->makeRun($this->branchA, 'PLANNED', now()->subDay()->toDateTimeString());
        $service = app(\App\Services\Rollover\RolloverRunService::class);

        $this->assertSame(1, $service->warnOverdue(now()));
        $this->assertSame(0, $service->warnOverdue(now()));
        $this->assertSame(1, $service->warnOverdue(now()->addDay()));
        $this->assertSame(2, BranchNotice::where('branch_id', $this->branchA->id)->count());
    }

    public function test_a_run_inside_its_deadline_or_without_one_is_not_warned(): void
    {
        $this->makeRun($this->branchA, 'RUNNING', now()->addDays(2)->toDateTimeString());
        $this->makeRun($this->branchB, 'PLANNED', null);

        $this->assertSame(0, app(\App\Services\Rollover\RolloverRunService::class)->warnOverdue());
        $this->assertSame(0, BranchNotice::count());
    }

    public function test_one_branch_late_does_not_affect_another(): void
    {
        $this->makeRun($this->branchA, 'RUNNING', now()->subDays(2)->toDateTimeString());
        $this->makeRun($this->branchB, 'RUNNING', now()->addDays(2)->toDateTimeString());

        app(\App\Services\Rollover\RolloverRunService::class)->warnOverdue();

        $this->assertSame(1, BranchNotice::where('branch_id', $this->branchA->id)->count());
        $this->assertSame(0, BranchNotice::where('branch_id', $this->branchB->id)->count());
    }

    public function test_the_hq_board_lists_the_overdue_runs_and_is_hq_only(): void
    {
        $this->makeRun($this->branchA, 'RUNNING', now()->subDays(4)->toDateTimeString());
        $this->makeRun($this->branchB, 'COMPLETED', now()->subDays(4)->toDateTimeString());

        $rows = $this->actingAs($this->director())->getJson('/api/v1/rollover/overdue')->assertOk()->json('data.rows');

        $this->assertCount(1, $rows);
        $this->assertSame($this->branchA->id, $rows[0]['branch_id']);
        $this->assertSame(4, $rows[0]['days_late']);
        $this->assertSame('قيد التنفيذ', $rows[0]['status_label']);
        $this->actingAs($this->userWithPermissions(['rollover.plan'], $this->branchA))->getJson('/api/v1/rollover/overdue')->assertForbidden();
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'rollover:warn-overdue'));

        $this->assertCount(1, $events);
        $this->assertSame('0 7 * * *', $events->first()->expression);
    }
}
