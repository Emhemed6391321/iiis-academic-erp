<?php

namespace Tests\Feature\Rollover;

use App\Models\RuleSetVersion;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;

class RolloverItemsAndTargetRulesTest extends RolloverTestCase
{
    public function test_items_api_returns_the_new_enrollment_after_a_completed_run(): void
    {
        $w = $this->cohortWorld();
        $run = $this->startRun($this->plan());
        $this->finish($run);

        $row = collect($this->actingAs($this->director())->getJson("/api/v1/rollover/runs/{$run->id}/items")->assertOk()->json('data.rows'))
            ->firstWhere('source_enrollment_id', $w['promoted']->id);

        $this->assertNotNull($row['target_enrollment_id']);
        $this->assertArrayHasKey('target_level_name', $row);
        $this->assertNotNull($row['target_level_name']);
    }

    private function yearWithoutRules(): int
    {
        return app(AcademicYearLifecycleService::class)->create(['code' => '2035-2036', 'name' => 'عام 2035-2036', 'start_date' => '2035-09-01', 'end_date' => '2036-06-30'])->id;
    }

    public function test_planning_is_refused_when_the_target_year_has_no_published_rules(): void
    {
        $this->cohortWorld();
        $to = $this->yearWithoutRules();

        $this->actingAs($this->director())->postJson('/api/v1/rollover/runs', ['branch' => $this->branchA->id, 'from_year' => $this->yearId, 'to_year' => $to])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');
    }

    public function test_start_is_refused_when_the_target_rules_are_gone(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $this->backup();
        DB::table('rule_set_versions')->whereIn('rule_set_id', DB::table('rule_sets')->where('academic_year_id', $this->yearBId)->pluck('id'))->update(['status' => RuleSetVersion::DRAFT]);

        $this->actingAs($this->director())->postJson("/api/v1/rollover/runs/{$run->id}/start", ['notes' => 'قرار ترحيل الفرع إلى العام الجديد'])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');
    }
}
