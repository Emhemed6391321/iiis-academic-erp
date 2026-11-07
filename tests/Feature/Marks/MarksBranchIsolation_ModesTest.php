<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use Illuminate\Support\Facades\DB;

/** T041: branch isolation, permission and module-closed matrix for the US2 routes. */
class MarksBranchIsolation_ModesTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    /** @return array{0: \App\Models\StudentEnrollment, 1: \App\Models\Marks\MarkSheet, 2: \App\Models\StudentEnrollment, 3: \App\Models\Marks\MarkSheet} */
    private function world(): array
    {
        $this->readyMarks();
        $a = $this->enrollmentFor($this->branchA);
        $b = $this->enrollmentFor($this->branchB);
        $sheetA = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());
        $sheetB = $this->sheetFor($this->otherBranchManager(), $this->sheetPayload());

        return [$a, $sheetA, $b, $sheetB];
    }

    /**
     * @isolates POST api/v1/marks/by-student
     * @isolates GET api/v1/marks/by-student/{enrollment}
     * @isolates POST api/v1/marks/sheets/{id}/sync-roster
     */
    public function test_own_branch_is_allowed_on_every_route(): void
    {
        [$a, $sheetA] = $this->world();
        $u = $this->branchUser('branch_manager');
        $this->enrollmentFor($this->branchA);

        $this->actingAs($u)->getJson("/api/v1/marks/by-student/{$a->id}")->assertOk();
        $this->saveByStudent($u, $a, [['mark_id' => $this->markOf($sheetA, $a)->id, 'value' => 5, 'expected_version' => 1]])->assertOk();
        $this->actingAs($u)->postJson("/api/v1/marks/sheets/{$sheetA->id}/sync-roster")->assertOk()->assertJson(['data' => ['added' => 1]]);
    }

    /**
     * @isolates POST api/v1/marks/by-student
     * @isolates GET api/v1/marks/by-student/{enrollment}
     * @isolates POST api/v1/marks/sheets/{id}/sync-roster
     */
    public function test_a_foreign_branch_user_gets_404_without_mutation_or_audit(): void
    {
        [$a, $sheetA] = $this->world();
        $userB = $this->otherBranchManager();
        $this->enrollmentFor($this->branchA);
        $markA = $this->markOf($sheetA, $a);
        $audit = $this->auditCount();
        $rows = Mark::withoutGlobalScopes()->count();

        $this->actingAs($userB)->getJson("/api/v1/marks/by-student/{$a->id}")->assertStatus(404);
        $this->saveByStudent($userB, $a, [['mark_id' => $markA->id, 'value' => 5, 'expected_version' => 1]])->assertStatus(404);
        $this->actingAs($userB)->postJson("/api/v1/marks/sheets/{$sheetA->id}/sync-roster")->assertStatus(404);

        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($markA->id)->entry_status);
        $this->assertSame($audit, $this->auditCount());
        $this->assertSame($rows, Mark::withoutGlobalScopes()->count(), 'the foreign sync added no row');
    }

    /**
     * @isolates POST api/v1/marks/by-student
     * @isolates GET api/v1/marks/by-student/{enrollment}
     * @isolates POST api/v1/marks/sheets/{id}/sync-roster
     */
    public function test_a_user_without_the_permission_gets_403(): void
    {
        [$a, $sheetA] = $this->world();
        $noPerm = $this->userWithRole('hq_it_office');
        $viewer = $this->hqExamsDirector(); // marks.view but not marks.enter
        $markA = $this->markOf($sheetA, $a);

        $this->actingAs($noPerm)->getJson("/api/v1/marks/by-student/{$a->id}")->assertStatus(403);
        $this->saveByStudent($noPerm, $a, [['mark_id' => $markA->id, 'value' => 5, 'expected_version' => 1]])->assertStatus(403);
        $this->saveByStudent($viewer, $a, [['mark_id' => $markA->id, 'value' => 5, 'expected_version' => 1]])->assertStatus(403);
        $this->actingAs($viewer)->postJson("/api/v1/marks/sheets/{$sheetA->id}/sync-roster")->assertStatus(403);
        $this->actingAs($noPerm)->postJson("/api/v1/marks/sheets/{$sheetA->id}/sync-roster")->assertStatus(403);

        $this->actingAs($viewer)->getJson("/api/v1/marks/by-student/{$a->id}")->assertOk();
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($markA->id)->entry_status);
    }

    public function test_a_closed_module_answers_423_on_every_route(): void
    {
        [$a, $sheetA] = $this->world();
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق للاختبار'])->assertOk();
        $u = $this->branchUser('branch_manager');

        $this->actingAs($u)->getJson("/api/v1/marks/by-student/{$a->id}")->assertStatus(423);
        $this->saveByStudent($u, $a, [])->assertStatus(423);
        $this->actingAs($u)->postJson("/api/v1/marks/sheets/{$sheetA->id}/sync-roster")->assertStatus(423);
    }

    public function test_a_by_student_batch_mixing_a_foreign_branch_cell_is_404_and_saves_nothing(): void
    {
        [$a, $sheetA, , $sheetB] = $this->world();
        $u = $this->branchUser('branch_manager');
        $foreign = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetB->id)->firstOrFail();

        $this->saveByStudent($u, $a, [
            ['mark_id' => $this->markOf($sheetA, $a)->id, 'value' => 5, 'expected_version' => 1],
            ['mark_id' => $foreign->id, 'value' => 5, 'expected_version' => 1],
        ])->assertStatus(404);

        $this->assertSame('EMPTY', $this->markOf($sheetA, $a)->entry_status);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
    }
}
