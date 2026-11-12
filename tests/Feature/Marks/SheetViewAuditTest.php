<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** Owner decision 2026-11-12: opening a mark sheet is written to the protected audit, once per user and sheet every 30 minutes. */
class SheetViewAuditTest extends MarksTestCase
{
    use BuildsSheets;

    private function views(): \Illuminate\Support\Collection
    {
        return DB::table('system_audit_trails')->where('event_type', 'MARK_SHEET_VIEWED')->get();
    }

    public function test_opening_a_sheet_is_audited_once_per_user_within_the_window(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $manager = $this->branchUser('branch_manager');
        $id = $this->createSheet($manager, $this->sheetPayload())->assertStatus(201)->json('data.id');

        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$id}")->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$id}")->assertOk();

        $rows = $this->views();
        $this->assertCount(1, $rows, 'a reload within the window adds nothing');
        $this->assertSame($manager->id, (int) $rows[0]->user_id);
        $this->assertSame((string) $id, (string) $rows[0]->entity_id);

        // another user opening the same sheet is a separate entry
        $other = $this->branchUser('branch_manager');
        $this->actingAs($other)->getJson("/api/v1/marks/sheets/{$id}")->assertOk();
        $this->assertCount(2, $this->views());

        // after the window the same user is audited again
        $this->travel(\App\Http\Controllers\Api\Marks\MarkSheetController::VIEW_AUDIT_MINUTES + 1)->minutes();
        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$id}")->assertOk();
        $this->assertCount(3, $this->views());
    }

    public function test_a_refused_open_writes_no_view_audit(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $id = $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload())->json('data.id');

        $foreign = $this->branchUser('branch_manager', $this->branchB);
        $this->actingAs($foreign)->getJson("/api/v1/marks/sheets/{$id}")->assertNotFound();
        $this->assertCount(0, $this->views());
    }
}
