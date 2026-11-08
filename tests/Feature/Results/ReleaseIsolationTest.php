<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\Route;

/**
 * T050: for every /releases* route (API and pages) own branch ok / foreign branch 404 / no permission 403 / module closed 423;
 * the central board is HQ only.
 */
class ReleaseIsolationTest extends ResultsTestCase
{
    private ResultRelease $own;

    private ResultRelease $foreign;

    private function world(string $state = 'CENTRAL_APPROVED'): void
    {
        $this->publishBothYears();
        foreach ([$this->branchA, $this->branchB] as $branch) {
            $e = $this->enrollIn($this->yearId, $branch);
            EnrollmentResult::factory()->create(['enrollment_id' => $e->id, 'branch_id' => $branch->id, 'academic_year_id' => $this->yearId]);
        }
        $this->own = ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => $state]);
        $this->foreign = ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => $state]);
    }

    public function test_every_release_route_sits_in_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^(api/v1/)?releases(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri() . ' needs a specific permission');
        }
        $this->assertGreaterThanOrEqual(9, $seen);
    }

    public function test_own_branch_is_served_and_a_foreign_release_is_404(): void
    {
        $this->world();
        $this->openResultsModule();
        $manager = $this->resultsUser('branch_manager', $this->branchA);

        $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST&branch={$this->branchA->id}")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST&branch={$this->branchB->id}")->assertNotFound();
        $this->actingAs($manager)->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST&branch={$this->branchB->id}")->assertNotFound();
        $this->actingAs($manager)->getJson("/api/v1/releases/success-sheets?year={$this->yearId}&round=FIRST&branch={$this->branchB->id}")->assertNotFound();
        $this->actingAs($manager)->postJson('/api/v1/releases/request', ['year' => $this->yearId, 'round' => 'SECOND', 'branch' => $this->branchB->id])->assertNotFound();
        $this->actingAs($manager)->postJson("/api/v1/releases/{$this->foreign->id}/announce")->assertNotFound();
        $this->actingAs($manager)->postJson("/api/v1/releases/{$this->own->id}/announce")->assertOk();

        $rows = $this->actingAs($manager)->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST")->assertOk()->json('data');
        $this->assertCount(1, array_merge($rows['passed'], $rows['failed'], $rows['other']), 'only the own branch rows');

        $page = $this->actingAs($manager)->get("/releases?year={$this->yearId}&round=FIRST")->assertOk()->getContent();
        $this->assertStringNotContainsString('data-release="' . $this->foreign->id . '"', $page);
        $this->actingAs($manager)->get("/releases?year={$this->yearId}&round=FIRST&branch={$this->branchB->id}")->assertNotFound();
    }

    public function test_hq_names_the_branch_it_works_on(): void
    {
        $this->world();
        $this->openResultsModule();
        $hq = $this->userWithPermissions(['results.view'], null, 'GLOBAL_SCOPE');
        $this->actingAs($hq)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST")->assertStatus(422);
        $this->actingAs($hq)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST&branch={$this->branchB->id}")->assertOk();
    }

    public function test_missing_permission_is_403_on_every_route(): void
    {
        $this->world();
        $this->openResultsModule();
        $blank = $this->userWithPermissions(['marks.view'], $this->branchA);
        $q = "year={$this->yearId}&round=FIRST";
        foreach (['general-sheet', 'lists', 'success-sheets'] as $path) {
            $this->actingAs($blank)->getJson("/api/v1/releases/{$path}?{$q}")->assertForbidden();
        }
        $this->actingAs($blank)->getJson('/api/v1/releases/central-board')->assertForbidden();
        $this->actingAs($blank)->postJson('/api/v1/releases/request', ['year' => $this->yearId, 'round' => 'FIRST'])->assertForbidden();
        $this->actingAs($blank)->postJson("/api/v1/releases/{$this->own->id}/approve-central", ['notes' => 'بلا صلاحية'])->assertForbidden();
        $this->actingAs($blank)->postJson("/api/v1/releases/{$this->own->id}/announce")->assertForbidden();
        $this->actingAs($blank)->get("/releases?{$q}")->assertForbidden();
        $this->actingAs($blank)->get('/releases/central-board')->assertForbidden();
    }

    public function test_the_closed_module_answers_423_on_every_route(): void
    {
        $this->world();
        $director = $this->hqExamsDirector();
        $manager = $this->resultsUser('branch_manager', $this->branchA);
        $q = "year={$this->yearId}&round=FIRST";
        foreach (['general-sheet', 'lists', 'success-sheets'] as $path) {
            $this->actingAs($manager)->getJson("/api/v1/releases/{$path}?{$q}")->assertStatus(423);
        }
        $this->actingAs($director)->getJson('/api/v1/releases/central-board')->assertStatus(423);
        $this->actingAs($manager)->postJson('/api/v1/releases/request', ['year' => $this->yearId, 'round' => 'FIRST'])->assertStatus(423);
        $this->actingAs($director)->postJson("/api/v1/releases/{$this->own->id}/approve-central", ['notes' => 'وحدة مغلقة'])->assertStatus(423);
        $this->actingAs($manager)->postJson("/api/v1/releases/{$this->own->id}/announce")->assertStatus(423);
        $this->actingAs($manager)->get("/releases?{$q}")->assertStatus(423);
        $this->actingAs($director)->get('/releases/central-board')->assertStatus(423);
    }

    public function test_the_central_board_is_hq_only_even_with_the_permission(): void
    {
        $this->world();
        $this->openResultsModule();
        $branchBound = $this->userWithPermissions(['results.approve_release'], $this->branchA);
        $this->actingAs($branchBound)->getJson('/api/v1/releases/central-board')->assertForbidden();
        $this->actingAs($branchBound)->get('/releases/central-board')->assertForbidden();

        $hq = $this->hqExamsDirector();
        $this->assertCount(2, $this->actingAs($hq)->getJson('/api/v1/releases/central-board')->assertOk()->json('data.rows'));
        $page = $this->actingAs($hq)->get('/releases/central-board')->assertOk()->getContent();
        $this->assertStringContainsString('لوحة الاعتماد المركزي', $page);
    }
}
