<?php

namespace Tests\Feature\Results;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * T065: for every /enrollment-changes* route (API and page): own branch ok / foreign branch 404 / no permission 403 / module closed 423;
 * HQ staff with the permission reach every branch.
 */
class EnrollmentChangesIsolationTest extends EnrollmentChangeTestCase
{
    private int $own;

    private int $foreign;

    private function world(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $this->own = (int) $this->submit('WITHDRAWAL', $this->fresh())->assertStatus(201)->json('data.id');
        $other = $this->enrollIn($this->yearId, $this->branchB);
        $this->foreign = (int) $this->submit('WITHDRAWAL', $other, [], $this->manager($this->branchB))->assertStatus(201)->json('data.id');
        $this->foreignEnrollment = $other;
    }

    private \App\Models\StudentEnrollment $foreignEnrollment;

    public function test_every_enrollment_change_route_sits_in_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^(api/v1/)?enrollment-changes(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri() . ' needs a specific permission');
        }
        $this->assertGreaterThanOrEqual(8, $seen);
    }

    public function test_own_branch_is_served_and_a_foreign_request_is_404(): void
    {
        $this->world();
        $manager = $this->manager();

        $rows = $this->actingAs($manager)->getJson('/api/v1/enrollment-changes')->assertOk()->json('data.rows');
        $this->assertSame([$this->own], array_column($rows, 'id'));
        $this->actingAs($manager)->getJson("/api/v1/enrollment-changes/{$this->own}")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/enrollment-changes/{$this->foreign}")->assertNotFound();
        $this->actingAs($manager)->postJson("/api/v1/enrollment-changes/{$this->foreign}/cancel", ['reason' => 'محاولة من فرع آخر'])->assertNotFound();
        $this->actingAs($this->officer())->postJson("/api/v1/enrollment-changes/{$this->foreign}/apply")->assertNotFound();
        $this->submit('WITHDRAWAL', $this->foreignEnrollment)->assertNotFound();
        $this->actingAs($manager)->getJson("/api/v1/enrollment-changes?branch={$this->branchB->id}")->assertNotFound();

        $page = $this->actingAs($manager)->get('/enrollment-changes')->assertOk()->getContent();
        $this->assertStringContainsString('data-change="' . $this->own . '"', $page);
        $this->assertStringNotContainsString('data-change="' . $this->foreign . '"', $page);
    }

    public function test_a_branch_user_cannot_decide_a_foreign_request_even_with_the_permission(): void
    {
        $this->world();
        $branchDecider = $this->userWithPermissions(['enrollment_changes.decide'], $this->branchA);

        $this->decideChange($this->foreign, 'APPROVED', $branchDecider)->assertNotFound();
        $this->assertSame('PENDING_HQ', $this->change($this->foreign)->status);
    }

    public function test_hq_reaches_every_branch(): void
    {
        $this->world();
        $rows = $this->actingAs($this->director())->getJson('/api/v1/enrollment-changes')->assertOk()->json('data.rows');
        $this->assertEqualsCanonicalizing([$this->own, $this->foreign], array_column($rows, 'id'));
        $only = $this->actingAs($this->director())->getJson("/api/v1/enrollment-changes?branch={$this->branchB->id}")->assertOk()->json('data.rows');
        $this->assertSame([$this->foreign], array_column($only, 'id'));
        $this->decideChange($this->foreign, 'APPROVED', $this->director())->assertOk();
    }

    public function test_missing_permission_is_403_on_every_route(): void
    {
        $this->world();
        $blank = $this->userWithPermissions(['marks.view'], $this->branchA);

        $this->actingAs($blank)->getJson('/api/v1/enrollment-changes')->assertForbidden();
        $this->actingAs($blank)->getJson('/api/v1/enrollment-changes/suggested')->assertForbidden();
        $this->actingAs($blank)->getJson("/api/v1/enrollment-changes/{$this->own}")->assertForbidden();
        $this->submit('WITHDRAWAL', $this->fresh(), [], $blank)->assertForbidden();
        $this->decideChange($this->own, 'APPROVED', $blank)->assertForbidden();
        $this->applyChange($this->own, $blank)->assertForbidden();
        $this->actingAs($blank)->postJson("/api/v1/enrollment-changes/{$this->own}/cancel", ['reason' => 'بلا صلاحية'])->assertForbidden();
        $this->actingAs($blank)->get('/enrollment-changes')->assertForbidden();
        $this->assertSame('PENDING_HQ', $this->change($this->own)->status);
    }

    public function test_the_decision_screens_permission_alone_does_not_open_the_request_route(): void
    {
        $this->world();
        $decider = $this->userWithPermissions(['enrollment_changes.decide'], $this->branchA);
        $this->submit('WITHDRAWAL', $this->fresh(), [], $decider)->assertForbidden();
    }

    public function test_the_closed_module_answers_423_on_every_route(): void
    {
        $this->world();
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/results_rollover', ['open' => false, 'reason' => 'إغلاق لاختبار العزل'])->assertOk();
        $manager = $this->manager();

        $this->actingAs($manager)->getJson('/api/v1/enrollment-changes')->assertStatus(423);
        $this->actingAs($manager)->getJson('/api/v1/enrollment-changes/suggested')->assertStatus(423);
        $this->actingAs($manager)->getJson("/api/v1/enrollment-changes/{$this->own}")->assertStatus(423);
        $this->submit('WITHDRAWAL', $this->fresh())->assertStatus(423);
        $this->decideChange($this->own, 'APPROVED', $this->userWithRole('hq_studies_exams_office_director'))->assertStatus(423);
        $this->applyChange($this->own)->assertStatus(423);
        $this->actingAs($manager)->postJson("/api/v1/enrollment-changes/{$this->own}/cancel", ['reason' => 'الوحدة مغلقة'])->assertStatus(423);
        $this->actingAs($manager)->get('/enrollment-changes')->assertStatus(423);

        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertNotSame(423, $this->actingAs($this->superAdmin())->getJson('/api/v1/enrollment-changes')->getStatusCode());
    }
}
