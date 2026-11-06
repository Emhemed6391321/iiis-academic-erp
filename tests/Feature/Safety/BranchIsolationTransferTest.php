<?php

namespace Tests\Feature\Safety;

use App\Models\StudentTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

class BranchIsolationTransferTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_from_and_to_branch_users_see_the_transfer_but_a_third_branch_does_not(): void
    {
        $t = $this->makeTransfer($this->studentA, $this->branchA, $this->branchB);

        $this->assertNotNull($this->asUser($this->managerA, fn () => StudentTransfer::find($t->id)));
        $this->assertNotNull($this->asUser($this->managerB, fn () => StudentTransfer::find($t->id)));

        $third = $this->cloneManager('c', $this->branchC);
        $this->assertNull($this->asUser($third, fn () => StudentTransfer::find($t->id)));
        $this->assertSame(0, $this->asUser($third, fn () => StudentTransfer::count()));
        $this->assertSame(1, $this->asUser($this->central, fn () => StudentTransfer::count()));
    }

    public function test_step_endpoint_returns_404_for_a_foreign_transfer(): void
    {
        $t = $this->makeTransfer($this->studentB, $this->branchB, $this->branchC);
        $this->actingAs($this->managerA)->postJson("/api/v1/student-workflow/transfer-request/{$t->id}/step", [
            'step' => 'central_memo', 'status' => 'APPROVED', 'notes' => 'x',
        ])->assertStatus(404);
        $this->assertNull(StudentTransfer::withoutGlobalScopes()->find($t->id)->central_affairs_statement);
    }

    public function test_list_and_export_are_filtered_and_both_branches_see_their_transfer(): void
    {
        $mine = $this->makeTransfer($this->studentA, $this->branchA, $this->branchB);
        $foreign = $this->makeTransfer($this->studentB, $this->branchB, $this->branchC);

        $idsFor = fn ($user) => collect($this->actingAs($user)->getJson('/api/v1/student-workflow/requests?track=transfer&scope=pending')->assertOk()->json('data.items') ?? [])->pluck('id')->all();

        $a = $idsFor($this->managerA);
        $this->assertContains($mine->id, $a);
        $this->assertNotContains($foreign->id, $a);

        $b = $idsFor($this->managerB);
        $this->assertContains($mine->id, $b);
        $this->assertContains($foreign->id, $b);

        $all = $idsFor($this->central);
        $this->assertContains($mine->id, $all);
        $this->assertContains($foreign->id, $all);

        $csv = $this->actingAs($this->managerA)->get('/api/v1/student-workflow/transfers/export')->assertOk()->streamedContent();
        $this->assertStringContainsString($this->studentA->academic_number, $csv);
        $this->assertStringNotContainsString($this->studentB->academic_number, $csv);
    }

    public function test_comments_endpoint_404_for_foreign_and_ok_for_to_branch(): void
    {
        $t = $this->makeTransfer($this->studentA, $this->branchA, $this->branchB);
        $foreign = $this->makeTransfer($this->studentB, $this->branchB, $this->branchC);
        $this->actingAs($this->managerA)->getJson("/api/v1/student-workflow/requests/TRANSFER/{$foreign->id}/comments")->assertStatus(404);
        $this->actingAs($this->managerB)->getJson("/api/v1/student-workflow/requests/TRANSFER/{$t->id}/comments")->assertOk();
    }

    public function test_summary_counters_count_both_directions(): void
    {
        $this->makeTransfer($this->studentA, $this->branchA, $this->branchB);
        $this->makeTransfer($this->studentB, $this->branchB, $this->branchC);
        $this->assertSame(1, $this->actingAs($this->managerA)->getJson('/api/v1/student-workflow/summary')->json('data.transfer_pending_count'));
        $this->assertSame(2, $this->actingAs($this->managerB)->getJson('/api/v1/student-workflow/summary')->json('data.transfer_pending_count'));
        $this->assertSame(2, $this->actingAs($this->central)->getJson('/api/v1/student-workflow/summary')->json('data.transfer_pending_count'));
    }
}
