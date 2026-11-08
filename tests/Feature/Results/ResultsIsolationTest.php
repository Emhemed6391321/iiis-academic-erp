<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRecomputeRun;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\Route;

/**
 * T031 (isolation half): for /results/compute, /results, /results/enrollments/{id}, /recompute-runs* and the two pages:
 * own branch ok, foreign branch 404, missing permission 403, module closed 423. The recompute workflow is central: a user
 * bound to a branch is refused (403) even when their role holds the permission.
 */
class ResultsIsolationTest extends ResultsTestCase
{
    private StudentEnrollment $own;

    private StudentEnrollment $foreign;

    private ResultRecomputeRun $run;

    private function world(): void
    {
        $this->publishBothYears();
        $this->own = $this->enrollIn($this->yearId, $this->branchA);
        $this->foreign = $this->enrollIn($this->yearId, $this->branchB);
        foreach ([$this->own, $this->foreign] as $e) {
            EnrollmentResult::factory()->create(['enrollment_id' => $e->id, 'branch_id' => $e->branch_id, 'academic_year_id' => $this->yearId]);
        }
        $this->run = ResultRecomputeRun::create([
            'academic_year_id' => $this->yearId, 'trigger' => 'MANUAL', 'scope' => ['branch_ids' => null, 'rounds' => ['FIRST']],
            'to_version_id' => \App\Models\RuleSetVersion::query()->value('id'), 'status' => ResultRecomputeRun::STATUS_PREVIEWED,
            'preview_json' => ['examined' => 0, 'changed' => 0], 'affected_count' => 0, 'requested_by' => $this->superAdmin()->id,
        ]);
    }

    public function test_every_results_route_is_inside_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^(api/v1/(results|recompute-runs)|results)(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri() . ' needs a specific permission');
        }
        $this->assertGreaterThanOrEqual(9, $seen);
    }

    public function test_own_branch_is_served_and_a_foreign_branch_is_404(): void
    {
        $this->world();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $this->actingAs($officer)->getJson("/api/v1/results/enrollments/{$this->own->id}")->assertOk();
        $this->actingAs($officer)->getJson("/api/v1/results/enrollments/{$this->foreign->id}")->assertNotFound();
        $this->actingAs($officer)->get("/results/enrollments/{$this->own->id}")->assertOk();
        $this->actingAs($officer)->get("/results/enrollments/{$this->foreign->id}")->assertNotFound();

        $rows = $this->actingAs($officer)->getJson("/api/v1/results?year={$this->yearId}")->assertOk()->json('data.rows');
        $this->assertSame([$this->own->id], array_column($rows, 'enrollment_id'), 'the list never contains a foreign branch row');
        $this->actingAs($officer)->getJson("/api/v1/results?year={$this->yearId}&branch={$this->branchA->id}")->assertOk();
        $this->actingAs($officer)->getJson("/api/v1/results?year={$this->yearId}&branch={$this->branchB->id}")->assertNotFound();
        $this->assertStringNotContainsString((string) $this->foreign->student_id . '<', $this->actingAs($officer)->get("/results?year={$this->yearId}")->assertOk()->getContent());

        $this->actingAs($officer)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST', 'branch' => $this->branchA->id])->assertOk();
        $this->actingAs($officer)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST', 'branch' => $this->branchB->id])->assertNotFound();
    }

    public function test_compute_without_the_permission_is_403_while_viewing_stays_open(): void
    {
        $this->world();
        $this->openResultsModule();
        $manager = $this->resultsUser('branch_manager', $this->branchA); // results.view yes, results.compute no
        $viewerless = $this->userWithPermissions(['marks.view'], $this->branchA);

        $this->actingAs($manager)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST'])->assertForbidden();
        $this->actingAs($manager)->getJson("/api/v1/results?year={$this->yearId}")->assertOk();
        $this->actingAs($viewerless)->getJson("/api/v1/results?year={$this->yearId}")->assertForbidden();
        $this->actingAs($viewerless)->getJson("/api/v1/results/enrollments/{$this->own->id}")->assertForbidden();
        $this->actingAs($viewerless)->get('/results')->assertForbidden();
        $this->actingAs($viewerless)->get("/results/enrollments/{$this->own->id}")->assertForbidden();
    }

    public function test_the_closed_module_answers_423_on_every_route(): void
    {
        $this->world();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);
        $director = $this->director();

        $this->actingAs($officer)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST'])->assertStatus(423);
        $this->actingAs($officer)->getJson("/api/v1/results?year={$this->yearId}")->assertStatus(423);
        $this->actingAs($officer)->getJson("/api/v1/results/enrollments/{$this->own->id}")->assertStatus(423);
        $this->actingAs($officer)->get('/results')->assertStatus(423);
        $this->actingAs($officer)->get("/results/enrollments/{$this->own->id}")->assertStatus(423);
        $this->actingAs($director)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->assertStatus(423);
        $this->actingAs($director)->getJson("/api/v1/recompute-runs/{$this->run->id}")->assertStatus(423);
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$this->run->id}/approve", ['notes' => 'اختبار الإغلاق'])->assertStatus(423);
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$this->run->id}/apply")->assertStatus(423);
    }

    public function test_the_recompute_routes_need_their_permission_and_are_central_only(): void
    {
        $this->world();
        $this->openResultsModule();
        $id = $this->run->id;
        $branchHolder = $this->userWithPermissions(['results.recompute_request', 'results.recompute_approve'], $this->branchA); // permission alone is not enough
        $noPermission = $this->userWithPermissions(['results.view'], null, 'GLOBAL_SCOPE');
        $central = $this->director();

        foreach ([$branchHolder, $noPermission] as $user) {
            $this->actingAs($user)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->assertForbidden();
            $this->actingAs($user)->getJson("/api/v1/recompute-runs/{$id}")->assertForbidden();
            $this->actingAs($user)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'اختبار الصلاحية'])->assertForbidden();
            $this->actingAs($user)->postJson("/api/v1/recompute-runs/{$id}/apply")->assertForbidden();
        }
        $this->actingAs($central)->getJson("/api/v1/recompute-runs/{$id}")->assertOk();
        $this->actingAs($central)->getJson('/api/v1/recompute-runs/999999')->assertNotFound();
        $this->assertSame('PREVIEWED', $this->run->fresh()->status, 'refused callers changed nothing');
    }
}
