<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** T057: the /central routes are HQ only: branch roles get 403 with no mutation, HQ sees every branch. */
class MarksBranchIsolation_CentralTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    /**
     * @isolates GET api/v1/marks/central/queue
     * @isolates POST api/v1/marks/central/sheets/{id}/approve
     * @isolates POST api/v1/marks/central/sheets/{id}/return
     */
    public function test_hq_sees_and_acts_on_every_branch(): void
    {
        $a = $this->approvedSheet('S2_EXAM');
        $b = $this->approvedSheet('S2_EXAM', 1, 1101, true);
        $hq = $this->hq();

        $ids = array_column($this->actingAs($hq)->getJson('/api/v1/marks/central/queue')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);

        $this->actingAs($hq)->postJson("/api/v1/marks/central/sheets/{$a->id}/approve", ['version' => $this->sheetNow($a)->version])->assertOk();
        $this->actingAs($hq)->postJson("/api/v1/marks/central/sheets/{$b->id}/return", ['version' => $this->sheetNow($b)->version, 'reason' => 'سبب كافٍ للإعادة'])->assertOk();
    }

    /**
     * @isolates GET api/v1/marks/central/queue
     * @isolates POST api/v1/marks/central/sheets/{id}/approve
     * @isolates POST api/v1/marks/central/sheets/{id}/return
     */
    public function test_branch_roles_get_403_on_every_central_route_even_for_their_own_branch(): void
    {
        $a = $this->approvedSheet('S2_EXAM');
        $b = $this->approvedSheet('S2_EXAM', 1, 1101, true);
        $auditBefore = DB::table('system_audit_trails')->where('event_type', 'like', 'SHEET_%')->count();

        foreach ([$this->branchUser('branch_manager'), $this->otherBranchManager()] as $user) {
            $this->actingAs($user)->getJson('/api/v1/marks/central/queue')->assertStatus(403);
            foreach ([$a, $b] as $sheet) {
                $v = ['version' => $this->sheetNow($sheet)->version];
                $this->actingAs($user)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", $v)->assertStatus(403);
                $this->actingAs($user)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", $v + ['reason' => 'سبب كافٍ للإعادة'])->assertStatus(403);
            }
        }

        $this->assertSame('branch_approved', $this->sheetNow($a)->status);
        $this->assertSame('branch_approved', $this->sheetNow($b)->status);
        $this->assertSame($auditBefore, DB::table('system_audit_trails')->where('event_type', 'like', 'SHEET_%')->count(), 'no sheet audit entry is written by a refused request');
    }

    /**
     * @isolates GET api/v1/marks/central/queue
     * @isolates POST api/v1/marks/central/sheets/{id}/approve
     * @isolates POST api/v1/marks/central/sheets/{id}/return
     */
    public function test_module_closed_switch_blocks_every_central_route(): void
    {
        $a = $this->approvedSheet('S2_EXAM');
        $v = ['version' => $this->sheetNow($a)->version];
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق اختباري'])->assertOk();

        $this->actingAs($this->hq())->getJson('/api/v1/marks/central/queue')->assertStatus(423);
        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$a->id}/approve", $v)->assertStatus(423);
        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$a->id}/return", $v + ['reason' => 'سبب كافٍ للإعادة'])->assertStatus(423);
    }
}
