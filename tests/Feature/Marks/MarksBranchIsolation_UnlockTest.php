<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\UnlockRequest;
use Illuminate\Support\Facades\DB;

/** T063: every /unlock-requests route and POST /sheets/{id}/reapprove respect the branch boundary and the permission matrix. */
class MarksBranchIsolation_UnlockTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    /** Branch A and branch B each hold a locked sheet and one pending request. */
    private function twoBranches(): array
    {
        $a = $this->lockedSheet('S1_EXAM');
        $b = $this->approvedSheet('S1_EXAM', 1, 1101, true);
        [$cellA] = $this->cells($a);
        [$cellB] = $this->cells($b);
        $idA = (int) $this->requestUnlock($cellA)->assertStatus(201)->json('data.id');
        $idB = (int) $this->requestUnlock($cellB, [], $this->otherBranchManager())->assertStatus(201)->json('data.id');

        return [$a, $b, $cellA, $cellB, $idA, $idB];
    }

    /**
     * @isolates GET api/v1/marks/unlock-requests
     */
    public function test_a_branch_lists_its_own_requests_only_and_the_director_lists_all(): void
    {
        [, , , , $idA, $idB] = $this->twoBranches();

        $ids = fn ($user) => array_column($this->actingAs($user)->getJson('/api/v1/marks/unlock-requests')->assertOk()->json('data'), 'id');
        $this->assertSame([$idA], $ids($this->asBranch()));
        $this->assertSame([$idB], $ids($this->otherBranchManager()));
        $this->assertEqualsCanonicalizing([$idA, $idB], $ids($this->director()));
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/marks/unlock-requests')->assertStatus(403);
    }

    /**
     * @isolates POST api/v1/marks/unlock-requests
     */
    public function test_requesting_for_a_foreign_branch_cell_is_a_404_and_without_permission_a_403(): void
    {
        $a = $this->lockedSheet('S1_EXAM');
        [$cellA] = $this->cells($a);
        $before = DB::table('system_audit_trails')->where('event_type', 'UNLOCK_REQUESTED')->count();

        $this->requestUnlock($cellA, [], $this->otherBranchManager())->assertStatus(404);
        $this->requestUnlock($cellA, [], $this->userWithRole('hq_it_office'))->assertStatus(403);
        $this->requestUnlock($cellA, [], $this->director())->assertStatus(403); // the director decides, the branch asks

        $this->assertSame(0, UnlockRequest::withoutGlobalScopes()->count());
        $this->assertSame($before, DB::table('system_audit_trails')->where('event_type', 'UNLOCK_REQUESTED')->count());
        $this->requestUnlock($cellA)->assertStatus(201); // own branch with permission
    }

    /**
     * @isolates POST api/v1/marks/unlock-requests/{id}/decide
     */
    public function test_decide_is_for_the_director_only_and_every_branch_role_gets_403_with_no_mutation(): void
    {
        [, , $cellA, $cellB, $idA, $idB] = $this->twoBranches();

        foreach ([$this->asBranch(), $this->otherBranchManager()] as $user) {
            foreach ([$idA, $idB] as $id) {
                $this->decideUnlock($id, 'APPROVED', null, $user)->assertStatus(403);
            }
        }
        $this->assertSame(2, UnlockRequest::withoutGlobalScopes()->where('status', 'PENDING')->count());
        $this->assertNull($this->markNow($cellA)->unlock_request_id);
        $this->assertNull($this->markNow($cellB)->unlock_request_id);

        $this->decideUnlock($idA)->assertOk();
        $this->decideUnlock($idB)->assertOk();
        $this->decideUnlock(999999)->assertStatus(404);
    }

    /**
     * @isolates POST api/v1/marks/unlock-requests/{id}/cancel
     */
    public function test_cancel_of_a_foreign_branch_request_is_a_404_and_without_permission_a_403(): void
    {
        [, , , , $idA, $idB] = $this->twoBranches();

        $this->actingAs($this->otherBranchManager())->postJson("/api/v1/marks/unlock-requests/{$idA}/cancel")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson("/api/v1/marks/unlock-requests/{$idA}/cancel")->assertStatus(403);
        $this->actingAs($this->director())->postJson("/api/v1/marks/unlock-requests/{$idA}/cancel")->assertStatus(403);
        $this->assertSame('PENDING', UnlockRequest::withoutGlobalScopes()->find($idA)->status);

        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/unlock-requests/{$idA}/cancel")->assertOk();
        $this->assertSame('PENDING', UnlockRequest::withoutGlobalScopes()->find($idB)->status);
    }

    /**
     * @isolates POST api/v1/marks/sheets/{id}/reapprove
     */
    public function test_reapprove_of_a_foreign_branch_sheet_is_a_404_and_without_permission_a_403(): void
    {
        [$a, , $cellA, , $idA] = $this->twoBranches();
        $this->decideUnlock($idA)->assertOk();
        $this->saveCell($a, $cellA, 25)->assertOk();
        $v = ['version' => $this->sheetNow($a)->version];

        $this->actingAs($this->otherBranchManager())->postJson("/api/v1/marks/sheets/{$a->id}/reapprove", $v)->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson("/api/v1/marks/sheets/{$a->id}/reapprove", $v)->assertStatus(403);
        $this->assertSame($idA, (int) $this->markNow($cellA)->unlock_request_id, 'no mutation');

        $this->reapprove($a)->assertOk();
    }

    /**
     * @isolates GET api/v1/marks/unlock-requests
     * @isolates POST api/v1/marks/unlock-requests
     * @isolates POST api/v1/marks/unlock-requests/{id}/decide
     * @isolates POST api/v1/marks/unlock-requests/{id}/cancel
     * @isolates POST api/v1/marks/sheets/{id}/reapprove
     */
    public function test_the_module_switch_blocks_every_unlock_route(): void
    {
        [$a, , $cellA, , $idA] = $this->twoBranches();
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق اختباري'])->assertOk();

        $this->actingAs($this->director())->getJson('/api/v1/marks/unlock-requests')->assertStatus(423);
        $this->requestUnlock($cellA)->assertStatus(423);
        $this->decideUnlock($idA)->assertStatus(423);
        $this->actingAs($this->asBranch())->postJson("/api/v1/marks/unlock-requests/{$idA}/cancel")->assertStatus(423);
        $this->reapprove($a)->assertStatus(423);
    }
}
