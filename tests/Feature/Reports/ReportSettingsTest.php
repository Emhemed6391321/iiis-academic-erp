<?php

namespace Tests\Feature\Reports;

use Illuminate\Support\Facades\DB;

/** T019/T046 (API part): GET/PUT /reports/settings with reports.settings.manage; changes are audited. */
class ReportSettingsTest extends ReportsTestCase
{
    public function test_the_manager_reads_and_changes_a_setting_with_an_audit_entry(): void
    {
        $hq = $this->hq();

        $get = $this->actingAs($hq)->getJson('/api/v1/reports/settings')->assertOk();
        $this->assertSame(30, $get->json('data.settings.outlier_threshold'));

        $this->actingAs($hq)->putJson('/api/v1/reports/settings', ['outlier_threshold' => 25, 'export_row_cap' => 5000, 'periodic_due_days' => 14])->assertOk();

        $this->assertSame(25, $this->actingAs($hq)->getJson('/api/v1/reports/settings')->json('data.settings.outlier_threshold'));
        $this->assertSame(3, DB::table('system_audit_trails')->where('event_type', 'REPORT_SETTING_CHANGED')->count());
    }

    public function test_an_unchanged_value_is_not_audited(): void
    {
        $this->actingAs($this->hq())->putJson('/api/v1/reports/settings', ['outlier_threshold' => 30])->assertOk();

        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'REPORT_SETTING_CHANGED')->count());
    }

    public function test_values_are_validated(): void
    {
        $this->actingAs($this->hq())->putJson('/api/v1/reports/settings', ['outlier_threshold' => 0])->assertStatus(422);
        $this->actingAs($this->hq())->putJson('/api/v1/reports/settings', ['export_row_cap' => 'x'])->assertStatus(422);
    }

    public function test_branch_users_cannot_manage_settings(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $this->actingAs($manager)->getJson('/api/v1/reports/settings')->assertStatus(403);
        $this->actingAs($manager)->putJson('/api/v1/reports/settings', ['outlier_threshold' => 10])->assertStatus(403);
        $this->closeModule();
        $this->actingAs($this->hq())->getJson('/api/v1/reports/settings')->assertStatus(423);
    }

    public function test_validation_messages_are_in_arabic(): void
    {
        foreach ([['outlier_threshold', 500], ['export_row_cap', 0], ['export_row_cap', 99999999], ['periodic_due_days', 0], ['periodic_due_days', 999]] as [$key, $value]) {
            $msg = $this->actingAs($this->hq())->putJson('/api/v1/reports/settings', [$key => $value])->assertStatus(422)->json("errors.$key.0");
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $msg, "$key=$value: $msg");
        }
    }
}
