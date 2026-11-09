<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\Route;

/**
 * T084: every /rollover/* route: own branch OK (a branch manager only ever plans and runs their own branch), foreign branch 404,
 * no permission 403 (IT role included), module closed 423. Closing a year and the exception decisions are HQ only.
 */
class RolloverIsolationTest extends RolloverTestCase
{
    private RolloverRun $own;

    private RolloverRun $foreign;

    private RolloverItem $foreignItem;

    private function world(): void
    {
        $this->cohortWorld();
        $this->enrolled('PROMOTED', 1, 'REGULAR', $this->branchB);
        $this->release($this->branchB);
        $this->own = $this->plan($this->branchA);
        $this->foreign = $this->plan($this->branchB);
        $this->foreignItem = RolloverItem::withoutGlobalScopes()->where('run_id', $this->foreign->id)->firstOrFail();
    }

    private function manager()
    {
        return $this->userWithPermissions(['rollover.plan', 'rollover.run'], $this->branchA);
    }

    public function test_every_rollover_route_sits_in_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^api/v1/rollover(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri() . ' needs a specific permission');
        }
        $this->assertSame(20, $seen);
    }

    public function test_own_branch_is_served(): void
    {
        $this->world();
        $bm = $this->manager();
        $q = "from_year={$this->yearId}&to_year={$this->yearBId}";

        $this->actingAs($bm)->getJson("/api/v1/rollover/preview?{$q}")->assertOk();
        $this->actingAs($bm)->getJson("/api/v1/rollover/preview?{$q}&branch={$this->branchA->id}")->assertOk();
        $this->actingAs($bm)->getJson("/api/v1/rollover/runs/{$this->own->id}")->assertOk()->assertJsonPath('data.branch_id', $this->branchA->id);
        $this->actingAs($bm)->getJson("/api/v1/rollover/runs/{$this->own->id}/items")->assertOk()->assertJsonPath('data.total', 3);
        $this->actingAs($bm)->getJson("/api/v1/rollover/runs/{$this->own->id}/reconciliation")->assertOk();
        $this->backup();
        $this->actingAs($bm)->postJson("/api/v1/rollover/runs/{$this->own->id}/start", ['notes' => 'قرار ترحيل الفرع'])->assertOk();
        $this->actingAs($bm)->postJson("/api/v1/rollover/runs/{$this->own->id}/advance")->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    }

    public function test_a_branch_manager_planning_for_the_own_branch_by_default_and_never_for_another(): void
    {
        $this->cohortWorld();
        $this->enrolled('PROMOTED', 1, 'REGULAR', $this->branchB);
        $this->release($this->branchB);
        $bm = $this->manager();

        $this->actingAs($bm)->postJson('/api/v1/rollover/runs', ['branch' => $this->branchB->id, 'from_year' => $this->yearId, 'to_year' => $this->yearBId])->assertNotFound();
        $this->actingAs($bm)->postJson('/api/v1/rollover/runs', ['from_year' => $this->yearId, 'to_year' => $this->yearBId])->assertCreated()->assertJsonPath('data.branch_id', $this->branchA->id);
        $this->assertSame(0, RolloverRun::withoutGlobalScopes()->where('branch_id', $this->branchB->id)->count());
    }

    public function test_a_foreign_branch_is_404_on_every_route_that_names_a_run_or_item(): void
    {
        $this->world();
        $bm = $this->manager();
        $this->backup();
        $q = "branch={$this->branchB->id}&from_year={$this->yearId}&to_year={$this->yearBId}";
        $id = $this->foreign->id;

        $this->actingAs($bm)->getJson("/api/v1/rollover/preview?{$q}")->assertNotFound();
        foreach (['', '/items', '/reconciliation'] as $suffix) {
            $this->actingAs($bm)->getJson("/api/v1/rollover/runs/{$id}{$suffix}")->assertNotFound();
        }
        foreach (['start' => ['notes' => 'قرار ترحيل الفرع'], 'advance' => [], 'pause' => [], 'cancel' => ['reason' => 'سبب كافٍ'], 'revert' => ['reason' => 'سبب كافٍ']] as $action => $body) {
            $this->actingAs($this->userWithPermissions(['rollover.plan', 'rollover.run', 'rollover.override'], $this->branchA))->postJson("/api/v1/rollover/runs/{$id}/{$action}", $body)->assertNotFound();
        }
        $this->actingAs($bm)->postJson("/api/v1/rollover/items/{$this->foreignItem->id}/retry")->assertNotFound();
        $this->assertSame('PLANNED', $this->foreign->fresh()->status, 'nothing happened to the foreign run');
    }

    public function test_hq_works_on_any_branch_but_must_name_it(): void
    {
        $this->world();
        $q = "from_year={$this->yearId}&to_year={$this->yearBId}";

        $this->actingAs($this->director())->getJson("/api/v1/rollover/preview?{$q}")->assertStatus(422);
        $this->actingAs($this->director())->getJson("/api/v1/rollover/preview?{$q}&branch={$this->branchB->id}")->assertOk();
        $this->actingAs($this->director())->getJson("/api/v1/rollover/runs/{$this->foreign->id}")->assertOk();
    }

    public function test_missing_permission_is_403_everywhere_and_the_it_role_has_none(): void
    {
        $this->world();
        $blank = $this->userWithPermissions(['marks.view'], $this->branchA);
        $it = $this->resultsUser('hq_it_office');
        $id = $this->own->id;

        foreach ([$blank, $it] as $user) {
            $this->actingAs($user)->getJson("/api/v1/rollover/preview?from_year={$this->yearId}&to_year={$this->yearBId}&branch={$this->branchA->id}")->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/rollover/overdue')->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/rollover/runs', ['from_year' => $this->yearId, 'to_year' => $this->yearBId])->assertForbidden();
            foreach (['', '/items', '/reconciliation'] as $suffix) {
                $this->actingAs($user)->getJson("/api/v1/rollover/runs/{$id}{$suffix}")->assertForbidden();
            }
            foreach (['start', 'advance', 'pause', 'cancel', 'revert'] as $action) {
                $this->actingAs($user)->postJson("/api/v1/rollover/runs/{$id}/{$action}", ['reason' => 'سبب كافٍ', 'notes' => 'ملاحظات كافية'])->assertForbidden();
            }
            $this->actingAs($user)->postJson("/api/v1/rollover/items/{$this->foreignItem->id}/retry")->assertForbidden();
            $this->actingAs($user)->postJson("/api/v1/rollover/items/{$this->foreignItem->id}/exceptional", ['notes' => 'ملاحظات كافية'])->assertForbidden();
            $this->actingAs($user)->postJson("/api/v1/rollover/students/1/movement-exception", ['reason' => 'سبب كافٍ'])->assertForbidden();
            foreach (['status' => 'getJson', 'close' => 'postJson', 'reopen' => 'postJson'] as $action => $method) {
                $this->actingAs($user)->{$method}("/api/v1/rollover/years/{$this->yearId}/{$action}", ['basis' => 'ALL_ROLLED', 'reason' => 'سبب كافٍ'])->assertForbidden();
            }
        }
    }

    public function test_a_branch_manager_cannot_revert_close_or_decide_exceptions(): void
    {
        $this->world();
        $bm = $this->manager();

        $this->actingAs($bm)->postJson("/api/v1/rollover/runs/{$this->own->id}/revert", ['reason' => 'سبب كافٍ'])->assertForbidden();
        $this->actingAs($bm)->postJson("/api/v1/rollover/years/{$this->yearId}/close", ['basis' => 'ALL_ROLLED', 'reason' => 'سبب كافٍ'])->assertForbidden();
        $this->actingAs($bm)->getJson('/api/v1/rollover/overdue')->assertForbidden();   // rollover.plan but not HQ
        $this->actingAs($this->userWithPermissions(['rollover.run'], $this->branchA))->postJson("/api/v1/rollover/items/" . RolloverItem::withoutGlobalScopes()->where('run_id', $this->own->id)->value('id') . '/exceptional', ['notes' => 'ملاحظات كافية'])->assertForbidden();
    }

    public function test_module_closed_is_423_on_every_route(): void
    {
        $this->world();
        FeatureSwitch::set('results_rollover', false);
        $bm = $this->manager();
        $id = $this->own->id;

        $this->actingAs($bm)->getJson("/api/v1/rollover/preview?from_year={$this->yearId}&to_year={$this->yearBId}")->assertStatus(423);
        $this->actingAs($bm)->getJson('/api/v1/rollover/overdue')->assertStatus(423);
        $this->actingAs($bm)->postJson('/api/v1/rollover/runs', [])->assertStatus(423);
        foreach (['', '/items', '/reconciliation'] as $suffix) {
            $this->actingAs($bm)->getJson("/api/v1/rollover/runs/{$id}{$suffix}")->assertStatus(423);
        }
        foreach (['start', 'advance', 'pause', 'cancel', 'revert'] as $action) {
            $this->actingAs($bm)->postJson("/api/v1/rollover/runs/{$id}/{$action}", [])->assertStatus(423);
        }
        $this->actingAs($this->director())->postJson("/api/v1/rollover/years/{$this->yearId}/close", [])->assertStatus(423);
        $this->actingAs($this->director())->get('/rollover')->assertStatus(423);
    }

    public function test_the_page_follows_the_same_rules(): void
    {
        $this->world();
        $bm = $this->manager();

        $page = $this->actingAs($bm)->get("/rollover?from_year={$this->yearId}&to_year={$this->yearBId}")->assertOk()->getContent();
        $this->assertStringContainsString('الترحيل السنوي', $page);
        $this->actingAs($bm)->get("/rollover?from_year={$this->yearId}&to_year={$this->yearBId}&branch={$this->branchB->id}")->assertNotFound();
        $this->actingAs($this->userWithPermissions(['marks.view'], $this->branchA))->get('/rollover')->assertForbidden();
    }
}
