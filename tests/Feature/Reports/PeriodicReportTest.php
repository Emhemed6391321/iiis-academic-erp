<?php

namespace Tests\Feature\Reports;

use App\Models\PeriodicBranchReport;
use App\Services\Reports\Queries\PeriodicReportQuery;
use Illuminate\Support\Facades\DB;

/** T037 (US7): the branch's own periodic report; the central office sees every branch in one table. */
class PeriodicReportTest extends ReportsTestCase
{
    private function payload(array $over = []): array
    {
        return $over + [
            'academic_year_id' => $this->yearId, 'actual_start_date' => '2031-09-20',
            'partial_exams' => ['partial_held' => true, 'semester_held' => false],
            'final_exam_entrants' => 120, 'classes_per_stage' => [(string) $this->level(1)->id => 4, (string) $this->level(2)->id => 3],
        ];
    }

    public function test_a_branch_submits_its_own_report_and_the_change_is_audited(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $this->actingAs($manager)->postJson('/api/v1/reports/periodic', $this->payload())->assertStatus(201);
        $this->actingAs($manager)->putJson('/api/v1/reports/periodic', $this->payload(['final_exam_entrants' => 130]))->assertOk();

        $row = PeriodicBranchReport::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->sole();
        $this->assertSame(130, $row->final_exam_entrants);
        $this->assertSame($manager->id, (int) $row->submitted_by);
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'PERIODIC_REPORT_SUBMITTED')->count());
    }

    public function test_only_the_own_branch_can_be_written(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $this->actingAs($manager)->postJson('/api/v1/reports/periodic', $this->payload(['branch_id' => $this->branchB->id]))->assertStatus(403);
        $this->actingAs($this->hq())->postJson('/api/v1/reports/periodic', $this->payload())->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson('/api/v1/reports/periodic', $this->payload())->assertStatus(403);
        $this->assertSame(0, PeriodicBranchReport::withoutGlobalScopes()->count());
        $this->closeModule();
        $this->actingAs($manager)->postJson('/api/v1/reports/periodic', $this->payload())->assertStatus(423);
    }

    public function test_unregistered_fields_read_not_registered_and_the_central_table_lists_every_branch(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $this->actingAs($manager)->postJson('/api/v1/reports/periodic', ['academic_year_id' => $this->yearId, 'final_exam_entrants' => 50])->assertStatus(201);

        $rows = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/periodic?academic_year_id=' . $this->yearId)->assertOk()->json('data.rows'));

        $this->assertGreaterThanOrEqual(2, $rows->count());
        $a = $rows->firstWhere('branch_id', $this->branchA->id);
        $this->assertSame(50, $a['final_exam_entrants']);
        $this->assertSame(PeriodicReportQuery::NOT_REGISTERED, $a['actual_start_date']);
        $b = $rows->firstWhere('branch_id', $this->branchB->id);
        $this->assertSame(PeriodicReportQuery::NOT_REGISTERED, $b['final_exam_entrants']);
    }

    public function test_overdue_branches_are_marked_by_the_due_days_setting(): void
    {
        $this->year($this->yearId)->forceFill(['start_date' => now()->subDays(100)->toDateString()])->saveQuietly();
        DB::table('report_settings')->where('key', 'periodic_due_days')->update(['value' => json_encode(30)]);

        $rows = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/periodic?academic_year_id=' . $this->yearId)->json('data.rows'));
        $this->assertSame('متأخر', $rows->firstWhere('branch_id', $this->branchA->id)['status']);

        DB::table('report_settings')->where('key', 'periodic_due_days')->update(['value' => json_encode(365)]);
        $rows = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/periodic?academic_year_id=' . $this->yearId)->json('data.rows'));
        $this->assertSame('لم يُسجَّل بعد', $rows->firstWhere('branch_id', $this->branchA->id)['status']);
    }

    public function test_a_branch_sees_only_its_own_row_and_a_foreign_branch_is_403(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $rows = $this->actingAs($manager)->getJson('/api/v1/reports/periodic?academic_year_id=' . $this->yearId)->assertOk()->json('data.rows');
        $this->assertSame([$this->branchA->id], array_column($rows, 'branch_id'));
        $this->actingAs($manager)->getJson('/api/v1/reports/periodic?academic_year_id=' . $this->yearId . '&branch_id=' . $this->branchB->id)->assertStatus(403);
    }
}
