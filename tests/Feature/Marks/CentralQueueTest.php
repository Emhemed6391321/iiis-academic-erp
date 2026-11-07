<?php

namespace Tests\Feature\Marks;

use App\Services\Marks\SheetStateMachine;
use Illuminate\Support\Facades\DB;

/** T055: GET /api/v1/marks/central/queue (US4.1, US4.5, D5, INTEGRATION 4.7). */
class CentralQueueTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    private function ids(array $rows): array
    {
        return array_column($rows, 'id');
    }

    public function test_an_s2_sheet_appears_with_branch_course_and_approval_date(): void
    {
        $s2 = $this->approvedSheet('S2_EXAM');

        $r = $this->actingAs($this->hq())->getJson('/api/v1/marks/central/queue')->assertOk()->assertJson(['success' => true]);

        $row = collect($r->json('data'))->firstWhere('id', $s2->id);
        $this->assertNotNull($row);
        $this->assertSame($this->branchA->id, $row['branch_id']);
        $this->assertNotEmpty($row['branch_name']);
        $this->assertNotEmpty($row['subject_name']);
        $this->assertSame('S2_EXAM', $row['period_key']);
        $this->assertNotEmpty($row['branch_approved_at']);
        $this->assertSame($this->sheetNow($s2)->version, $row['version']);
    }

    public function test_an_s1_sheet_that_needs_no_central_approval_is_absent(): void
    {
        $s1 = $this->approvedSheet('S1_EXAM');
        $s2 = $this->approvedSheet('S2_EXAM');

        $ids = $this->ids($this->actingAs($this->hq())->getJson('/api/v1/marks/central/queue')->json('data'));

        $this->assertContains($s2->id, $ids);
        $this->assertNotContains($s1->id, $ids);
    }

    public function test_a_diploma_sheet_is_always_present(): void
    {
        $diploma = $this->approvedSheet('DIPLOMA_FINAL', 3, 3101);

        $ids = $this->ids($this->actingAs($this->hq())->getJson('/api/v1/marks/central/queue')->json('data'));

        $this->assertContains($diploma->id, $ids);
    }

    public function test_draft_central_approved_and_imported_sheets_never_appear(): void
    {
        $draft = $this->filledSheet('S2_EXAM', 1, 1102);
        $imported = $this->approvedSheet('S2_EXAM', 1, 1103);
        DB::table('mark_sheets')->where('id', $imported->id)->update(['source' => 'IMPORT']);
        $done = $this->approvedSheet('S2_EXAM', 1, 1104);
        app(SheetStateMachine::class)->approveCentral($done, $this->hq(), $done->version);
        $kept = $this->approvedSheet('S2_EXAM', 1, 1105);

        $ids = $this->ids($this->actingAs($this->hq())->getJson('/api/v1/marks/central/queue')->json('data'));

        $this->assertSame([$kept->id], $ids);
        $this->assertNotContains($draft->id, $ids);
    }

    public function test_queue_filters_by_branch_level_and_period(): void
    {
        $a = $this->approvedSheet('S2_EXAM');
        $b = $this->approvedSheet('S2_EXAM', 1, 1101, true);
        $dip = $this->approvedSheet('DIPLOMA_FINAL', 3, 3101);
        $hq = $this->hq();

        $q = fn (string $qs) => $this->ids($this->actingAs($hq)->getJson('/api/v1/marks/central/queue' . $qs)->json('data'));

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $dip->id], $q(''));
        $this->assertSame([$b->id], $q('?branch_id=' . $this->branchB->id));
        $this->assertEqualsCanonicalizing([$a->id, $dip->id], $q('?branch_id=' . $this->branchA->id));
        $this->assertSame([$dip->id], $q('?level=' . $this->level(3)->id));
        $this->assertSame([$dip->id], $q('?period=DIPLOMA_FINAL'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $q('?period=S2_EXAM'));
    }

    public function test_branch_users_and_it_get_403(): void
    {
        $this->approvedSheet('S2_EXAM');

        $this->actingAs($this->branchUser('branch_manager'))->getJson('/api/v1/marks/central/queue')->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/marks/central/queue')->assertStatus(403);
    }
}
