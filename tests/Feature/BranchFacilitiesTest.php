<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SystemAuditTrail;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

class BranchFacilitiesTest extends AcademicTestCase
{
    private function save(array $items, ?Branch $branch = null)
    {
        return $this->putJson('/api/v1/branches/' . ($branch ?? $this->branchA)->id . '/facilities', ['items' => $items]);
    }

    public function test_the_list_is_saved_as_a_whole_and_read_in_the_branch_file(): void
    {
        $this->actingAs($this->superAdmin());
        $hall = ['facility_type' => 'قاعات دراسية', 'count' => 4, 'condition_status' => 'جيد', 'notes' => null];
        $this->save([$hall, ['facility_type' => 'مصلى', 'count' => 1, 'condition_status' => 'ممتاز']])->assertOk()->assertJsonCount(2, 'data');
        $id = DB::table('branch_facilities')->where('facility_type', 'قاعات دراسية')->value('id');
        $this->save([['count' => 5] + $hall])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id); // the same row, and the prayer room is taken away
        $this->getJson("/api/v1/branches/{$this->branchA->id}/details")->assertOk()->assertJsonPath('data.branch.facilities.0.count', 5);

        $trail = SystemAuditTrail::where('event_type', 'BRANCH_FACILITIES_SAVED')->latest('id')->firstOrFail();
        $this->assertStringContainsString('مصلى', json_encode($trail->old_values, JSON_UNESCAPED_UNICODE)); // what was taken away is still known

        foreach ([['count' => 0], ['condition_status' => 'x'], ['facility_type' => '']] as $wrong) {
            $this->save([$wrong + $hall])->assertStatus(422);
        }
        $this->save([$hall, $hall])->assertStatus(422);
        $this->assertSame(1, DB::table('branch_facilities')->count());

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->save([])->assertForbidden();
    }

    public function test_a_branch_nobody_assessed_carries_no_score(): void
    {
        DB::table('branches')->update(['latest_score' => 85, 'latest_rating' => 'A']); // what the column defaults left on every branch
        DB::table('branch_assessments')->delete();
        $this->actingAs($this->superAdmin());
        $this->postJson("/api/v1/branches/{$this->branchB->id}/assessments", [
            'structure_safety_score' => 20, 'classrooms_capacity_score' => 20, 'it_connectivity_score' => 20, 'admin_compliance_score' => 20, 'facilities_hygiene_score' => 11,
            'assessment_date' => '2026-12-01', 'inspector_name' => 'مفتش',
        ])->assertSuccessful();

        (require database_path('migrations/2027_04_22_000001_clear_unassessed_branch_scores.php'))->up();
        $this->assertSame(0, $this->branchA->refresh()->latest_score);
        $score = $this->branchB->refresh()->latest_score;
        $this->assertGreaterThan(0, $score);
        $this->assertEquals($score, $this->getJson('/api/v1/branches/overview')->assertOk()->json('data.summary.avg_score')); // the others do not pull it down
        $this->assertSame(0, Branch::create(['code' => 'NEW-1', 'name' => 'جديد', 'city' => 'سبها'])->refresh()->latest_score);
    }
}
