<?php

namespace Tests\Feature\Results;

use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use Illuminate\Support\Facades\Route;

/**
 * T058: for every /appeals* route (API and page): own branch ok / foreign branch 404 / no permission 403 / module closed 423;
 * HQ staff with the permission reach every branch.
 */
class AppealsIsolationTest extends ResultsTestCase
{
    use BuildsAppeals;

    private int $own;

    private int $foreign;

    private function world(): void
    {
        $s = $this->announcedWorld();
        $this->own = (int) $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0]])->assertStatus(201)->json('data.id');

        // branch B: a filed appeal built straight in the tables
        $e = $this->enrollIn($this->yearId, $this->branchB);
        $release = ResultRelease::withoutGlobalScopes()->create([
            'branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => 'ANNOUNCED',
            'announced_at' => now(), 'appeal_deadline_at' => now()->addDays(3), 'appeal_max_subjects_snapshot' => 3, 'appeal_days_snapshot' => 3,
        ]);
        EnrollmentResult::factory()->create(['enrollment_id' => $e->id, 'branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'outcome' => 'FAILED']);
        $subjectId = $this->failedSubjects($s['fail1'])[0];
        SubjectResult::withoutGlobalScopes()->create(['branch_id' => $this->branchB->id, 'enrollment_id' => $e->id, 'subject_id' => $subjectId, 'round' => 'FIRST', 'state' => 'APPROVED', 'outcome' => 'FAIL', 'source' => 'COMPUTED', 'computed_at' => now()]);
        $appeal = Appeal::withoutGlobalScopes()->create([
            'appeal_number' => 'AP-2099-000001', 'branch_id' => $this->branchB->id, 'enrollment_id' => $e->id, 'release_id' => $release->id, 'round' => 'FIRST',
            'filed_by' => $this->filer($this->branchB)->id, 'filed_at' => now(), 'deadline_at' => now()->addDays(3), 'status' => 'ESCALATED', 'open_key' => $e->id * 10 + 1,
        ]);
        AppealSubject::create(['appeal_id' => $appeal->id, 'subject_id' => $subjectId, 'review_outcome' => 'CONFIRMED']);
        $this->foreign = (int) $appeal->id;
        $this->foreignEnrollment = $e;
    }

    private \App\Models\StudentEnrollment $foreignEnrollment;

    public function test_every_appeal_route_sits_in_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^(api/v1/)?appeals(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri() . ' needs a specific permission');
            if ($route->uri() === 'api/v1/appeals' && in_array('POST', $route->methods(), true)) {
                $this->assertContains('result.gate:APPEAL_FILING', $middleware);
                $this->assertContains('permission:appeals.file', $middleware);
            }
        }
        $this->assertGreaterThanOrEqual(8, $seen);
    }

    public function test_own_branch_is_served_and_a_foreign_appeal_is_404(): void
    {
        $this->world();
        $manager = $this->filer();
        $reviewer = $this->reviewer();

        $rows = $this->actingAs($manager)->getJson('/api/v1/appeals')->assertOk()->json('data.rows');
        $this->assertSame([$this->own], array_column($rows, 'id'));
        $this->actingAs($manager)->getJson("/api/v1/appeals/{$this->own}")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/appeals/{$this->foreign}")->assertNotFound();
        $this->actingAs($reviewer)->putJson("/api/v1/appeals/{$this->foreign}/review", ['subjects' => [], 'notes' => 'محاولة فرع آخر'])->assertNotFound();
        $this->actingAs($reviewer)->post("/api/v1/appeals/{$this->foreign}/submit-report", [], ['Accept' => 'application/json'])->assertNotFound();
        $this->actingAs($reviewer)->get("/api/v1/appeals/{$this->foreign}/report", ['Accept' => 'application/json'])->assertNotFound();
        $this->file($this->foreignEnrollment, [1])->assertNotFound();

        $page = $this->actingAs($manager)->get('/appeals')->assertOk()->getContent();
        $this->assertStringNotContainsString('AP-2099-000001', $page);
        $this->assertStringContainsString('data-appeal="' . $this->own . '"', $page);
    }

    public function test_a_branch_user_cannot_decide_a_foreign_appeal_even_with_the_permission(): void
    {
        $this->world();
        $branchDecider = $this->userWithPermissions(['appeals.decide'], $this->branchA);
        $this->decide($this->foreign, 'CONFIRMED', $branchDecider)->assertNotFound();
        $this->assertSame('ESCALATED', $this->appealRow($this->foreign)->status);
    }

    public function test_hq_reaches_every_branch(): void
    {
        $this->world();
        $rows = $this->actingAs($this->director())->getJson('/api/v1/appeals')->assertOk()->json('data.rows');
        $this->assertEqualsCanonicalizing([$this->own, $this->foreign], array_column($rows, 'id'));
        $only = $this->actingAs($this->director())->getJson("/api/v1/appeals?branch={$this->branchB->id}")->assertOk()->json('data.rows');
        $this->assertSame([$this->foreign], array_column($only, 'id'));
        $this->decide($this->foreign, 'CONFIRMED')->assertOk();
    }

    public function test_missing_permission_is_403_on_every_route(): void
    {
        $this->world();
        $blank = $this->userWithPermissions(['marks.view'], $this->branchA);
        $e = $this->enrollIn($this->yearId, $this->branchA);

        $this->actingAs($blank)->getJson('/api/v1/appeals')->assertForbidden();
        $this->actingAs($blank)->getJson("/api/v1/appeals/{$this->own}")->assertForbidden();
        $this->actingAs($blank)->getJson("/api/v1/appeals/{$this->own}/report")->assertForbidden();
        $this->file($e, [1], 'FIRST', $blank)->assertForbidden();
        $this->review($this->own, [], $blank)->assertForbidden();
        $this->submitReport($this->own, $blank)->assertForbidden();
        $this->decide($this->own, 'CONFIRMED', $blank)->assertForbidden();
        $this->actingAs($blank)->get('/appeals')->assertForbidden();
    }

    public function test_the_closed_module_answers_423_on_every_route(): void
    {
        $this->world();
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/results_rollover', ['open' => false, 'reason' => 'إغلاق لاختبار العزل'])->assertOk();
        $manager = $this->filer();

        $this->actingAs($manager)->getJson('/api/v1/appeals')->assertStatus(423);
        $this->actingAs($manager)->getJson("/api/v1/appeals/{$this->own}")->assertStatus(423);
        $this->actingAs($manager)->getJson("/api/v1/appeals/{$this->own}/report")->assertStatus(423);
        $this->file($this->foreignEnrollment, [1])->assertStatus(423);
        $this->review($this->own, [])->assertStatus(423);
        $this->submitReport($this->own)->assertStatus(423);
        $this->decide($this->own)->assertStatus(423);
        $this->actingAs($manager)->get('/appeals')->assertStatus(423);
    }
}
