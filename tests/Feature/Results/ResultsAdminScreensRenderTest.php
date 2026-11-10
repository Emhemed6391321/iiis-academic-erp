<?php

namespace Tests\Feature\Results;

use App\Models\Results\ResultRecomputeRun;
use App\Models\RuleSetVersion;

/** The central recompute screen, the compute button, the release outputs and the movement-exception form. */
class ResultsAdminScreensRenderTest extends ResultsTestCase
{
    private function makeRun(string $status = 'PREVIEWED'): ResultRecomputeRun
    {
        $this->publishBothYears();
        $enrollment = $this->enrollIn($this->yearId, $this->branchA);
        $versionId = RuleSetVersion::query()->value('id');

        return ResultRecomputeRun::create([
            'academic_year_id' => $this->yearId, 'trigger' => 'MANUAL', 'scope' => ['branch_ids' => null, 'rounds' => ['FIRST']],
            'from_version_id' => $versionId, 'to_version_id' => $versionId, 'status' => $status,
            'preview_json' => [
                'examined' => 3, 'changed' => 1, 'before' => ['SECOND_ROUND' => 1, 'PROMOTED' => 2], 'after' => ['REPEAT' => 1, 'PROMOTED' => 2],
                'by_branch' => [$this->branchA->id => ['examined' => 3, 'changed' => 1, 'before' => [], 'after' => []]],
                'changes' => [['enrollment_id' => $enrollment->id, 'branch_id' => $this->branchA->id, 'round' => 'FIRST', 'old_outcome' => 'SECOND_ROUND', 'new_outcome' => 'REPEAT', 'subjects' => []]],
                'incomplete' => [],
            ],
            'affected_count' => 1, 'requested_by' => $this->director()->id,
        ]);
    }

    public function test_the_recompute_screen_shows_the_preview_and_the_actions_by_permission(): void
    {
        $this->openResultsModule();
        $run = $this->makeRun();

        $page = $this->actingAs($this->director())->get('/results/recompute?run=' . $run->id)->assertOk()->getContent();
        foreach (['إعادة الاحتساب', 'طلب معاينة', 'ناجح - منقول للمستوى التالي', 'إعادة السنة', 'مؤهل للدور الثاني', 'id="btn-approve"', '/api/v1/recompute-runs'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
        $this->assertStringNotContainsString('id="btn-apply"', $page);
        $this->assertStringNotContainsString('PREVIEWED', strip_tags(preg_replace('#<script.*?</script>|<style.*?</style>#s', '', $page)));

        $run->forceFill(['status' => 'APPROVED'])->save();
        $page = $this->actingAs($this->director())->get('/results/recompute?run=' . $run->id)->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-apply"', $page);
        $this->assertStringNotContainsString('id="btn-approve"', $page);

        $requester = $this->userWithPermissions(['results.recompute_request'], null, 'GLOBAL_SCOPE');
        $page = $this->actingAs($requester)->get('/results/recompute?run=' . $run->id)->assertOk()->getContent();
        $this->assertStringContainsString('طلب معاينة', $page);
        $this->assertStringNotContainsString('id="btn-apply"', $page);
    }

    public function test_the_recompute_screen_is_refused_without_the_permission_or_outside_hq_or_when_closed(): void
    {
        $this->actingAs($this->director())->get('/results/recompute')->assertStatus(423);
        $this->openResultsModule();
        $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get('/results/recompute')->assertForbidden();
        $this->actingAs($this->userWithPermissions(['results.recompute_request'], $this->branchA))->get('/results/recompute')->assertForbidden();
        $this->actingAs($this->director())->get('/results/recompute')->assertOk()->assertSee('لا توجد معاينة معروضة');
    }

    public function test_the_results_page_shows_compute_and_recompute_only_to_those_the_routes_accept(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();

        $page = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/results?year={$this->yearId}")->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-compute"', $page);
        $this->assertStringContainsString('/api/v1/results/compute', $page);
        $this->assertStringNotContainsString('/results/recompute', $page);

        $page = $this->actingAs($this->director())->get("/results?year={$this->yearId}")->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-compute"', $page);
        $this->assertStringContainsString('href="/results/recompute?year=' . $this->yearId . '"', $page);

        $viewer = $this->userWithPermissions(['results.view'], $this->branchA);
        $page = $this->actingAs($viewer)->get("/results?year={$this->yearId}")->assertOk()->getContent();
        $this->assertStringNotContainsString('id="btn-compute"', $page);
    }

    public function test_the_release_page_has_the_three_output_buttons(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $page = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/releases?year={$this->yearId}")->assertOk()->getContent();
        foreach (['data-kind="general-sheet"', 'data-kind="lists"', 'data-kind="success-sheets"', 'الكشف العام', 'قوائم الناجحين والراسبين', 'كشوف النجاح', 'طباعة', '/api/v1/releases/'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
    }

    public function test_the_movement_exception_form_is_only_for_hq_with_the_override_permission(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();

        $page = $this->actingAs($this->director())->get('/rollover')->assertOk()->getContent();
        $this->assertStringContainsString('id="movement-exception"', $page);
        $this->assertStringContainsString('/movement-exception', $page);

        $planner = $this->userWithPermissions(['rollover.plan'], null, 'GLOBAL_SCOPE');
        $this->assertStringNotContainsString('id="movement-exception"', $this->actingAs($planner)->get('/rollover')->assertOk()->getContent());
        $manager = $this->resultsUser('branch_manager', $this->branchA);
        $this->assertStringNotContainsString('id="movement-exception"', $this->actingAs($manager)->get('/rollover')->assertOk()->getContent());
    }
}
