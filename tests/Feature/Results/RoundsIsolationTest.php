<?php

namespace Tests\Feature\Results;

use App\Models\Results\RoundAssignment;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\Route;

/**
 * T042: for /rounds/assignments*, /rounds and the round values of /results/compute: own branch ok, foreign branch 404,
 * missing permission 403, module closed 423.
 */
class RoundsIsolationTest extends ResultsTestCase
{
    use BuildsRounds;

    /** @var array<string, StudentEnrollment> */
    private array $a;

    /** @var array<string, StudentEnrollment> */
    private array $b;

    private function world(): void
    {
        $this->publishBothYears();
        $this->a = $this->firstRound($this->branchA, ['fail' => 'fail1']);
        $this->b = $this->firstRound($this->branchB, ['fail' => 'fail1']);
        $this->rounds()->propose($this->branchA->id, $this->yearId);
        $this->rounds()->propose($this->branchB->id, $this->yearId);
    }

    public function test_every_rounds_route_is_inside_the_module_group_with_a_specific_permission(): void
    {
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! preg_match('#^(api/v1/)?rounds(/|$)#', $route->uri())) {
                continue;
            }
            $seen++;
            $middleware = $route->gatherMiddleware();
            $this->assertContains('module.closed:results_rollover', $middleware, $route->uri());
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri());
        }
        $this->assertGreaterThanOrEqual(4, $seen);
    }

    public function test_own_branch_is_served_and_the_listing_never_contains_a_foreign_row(): void
    {
        $this->world();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $rows = $this->actingAs($officer)->getJson("/api/v1/rounds/assignments?year={$this->yearId}")->assertOk()->json('data.rows');
        $this->assertSame([$this->a['fail']->id], array_column($rows, 'enrollment_id'));
        $this->assertSame('PROPOSED', $rows[0]['status']);
        $this->assertSame(['FAILED'], [$rows[0]['reason']]);
        $this->assertNotEmpty($rows[0]['subjects']);
        $this->actingAs($officer)->getJson("/api/v1/rounds/assignments?year={$this->yearId}&branch={$this->branchA->id}")->assertOk();
        $this->actingAs($officer)->getJson("/api/v1/rounds/assignments?year={$this->yearId}&branch={$this->branchB->id}")->assertNotFound();
        $this->actingAs($officer)->get("/rounds?year={$this->yearId}")->assertOk();
        $this->actingAs($officer)->get("/rounds?year={$this->yearId}&branch={$this->branchB->id}")->assertNotFound();
    }

    public function test_confirming_a_foreign_branch_assignment_is_404_and_changes_nothing(): void
    {
        $this->world();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);
        $foreign = RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $this->b['fail']->id)->firstOrFail();

        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId, 'ids' => [$foreign->id]])->assertNotFound();
        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId, 'branch' => $this->branchB->id])->assertNotFound();
        $this->assertSame('PROPOSED', $foreign->fresh()->status);

        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId])->assertOk();
        $this->assertSame('PROPOSED', $foreign->fresh()->status, 'a branch user confirms only the own branch');
        $this->assertSame('CONFIRMED', RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $this->a['fail']->id)->value('status'));
    }

    public function test_the_permission_matters(): void
    {
        $this->world();
        $this->openResultsModule();
        $manager = $this->resultsUser('branch_manager', $this->branchA); // results.view yes, results.compute no
        $nobody = $this->userWithPermissions(['marks.view'], $this->branchA);

        $this->actingAs($manager)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId])->assertForbidden();
        $this->actingAs($manager)->postJson('/api/v1/rounds/assignments/propose', ['year' => $this->yearId])->assertForbidden();
        $this->actingAs($manager)->getJson("/api/v1/rounds/assignments?year={$this->yearId}")->assertForbidden();
        $this->actingAs($nobody)->get('/rounds')->assertForbidden();
    }

    public function test_the_closed_module_answers_423(): void
    {
        $this->world();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $this->actingAs($officer)->getJson("/api/v1/rounds/assignments?year={$this->yearId}")->assertStatus(423);
        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId])->assertStatus(423);
        $this->actingAs($officer)->postJson('/api/v1/rounds/assignments/propose', ['year' => $this->yearId])->assertStatus(423);
        $this->actingAs($officer)->get('/rounds')->assertStatus(423);
    }

    public function test_the_compute_endpoint_now_takes_the_later_rounds_and_still_no_value(): void
    {
        $this->world();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);
        $this->rounds()->confirm($this->branchA->id, $this->yearId);
        $this->roundMark($this->branchA, $this->a['fail'], 1101, $this->examMax(1101, $this->yearId) * 0.8);

        $this->actingAs($officer)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'SECOND'])
            ->assertOk()->assertJsonPath('data.computed', 1)->assertJsonPath('data.outcomes.PROMOTED', 1);
        $this->actingAs($officer)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FINAL'])->assertStatus(422);
    }

    public function test_the_rounds_page_shows_arabic_labels_and_no_raw_codes(): void
    {
        $this->world();
        $this->openResultsModule();
        $officer = $this->resultsUser('branch_exams_officer', $this->branchA);

        $html = $this->actingAs($officer)->get("/rounds?year={$this->yearId}")->assertOk()->getContent();

        $this->assertStringContainsString('الدور الثاني', $html);
        $this->assertStringContainsString('بانتظار التأكيد', $html);
        $this->assertStringContainsString('رسوب', $html);
        foreach (['PROPOSED', 'CONFIRMED', 'FAILED', 'SECOND_ROUND', 'EXCUSED_ABSENCE'] as $raw) {
            $this->assertStringNotContainsString('>' . $raw . '<', $html);
        }
    }
}
