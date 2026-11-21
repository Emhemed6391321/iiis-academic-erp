<?php

namespace Tests\Feature\Marks;

/** POST /central/sheets/approve-bulk: each sheet goes through the single approval path. */
class CentralBulkApproveTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;

    private const URL = '/api/v1/marks/central/sheets/approve-bulk';

    /** @isolates POST api/v1/marks/central/sheets/approve-bulk */
    public function test_bulk_approves_several_sheets(): void
    {
        $a = $this->approvedSheet('S2_EXAM', 1, 1101);
        $b = $this->approvedSheet('S2_EXAM', 1, 1102);

        $this->actingAs($this->hq())->postJson(self::URL, ['sheets' => [
            ['id' => $a->id, 'version' => $this->sheetNow($a)->version],
            ['id' => $b->id, 'version' => $this->sheetNow($b)->version],
        ]])->assertOk()->assertJson(['data' => ['approved' => [$a->id, $b->id], 'refused' => []]]);

        $this->assertSame('central_approved', $this->sheetNow($a)->status);
        $this->assertSame('central_approved', $this->sheetNow($b)->status);
    }

    public function test_a_stale_version_is_refused_for_that_sheet_only(): void
    {
        $a = $this->approvedSheet('S2_EXAM', 1, 1101);
        $b = $this->approvedSheet('S2_EXAM', 1, 1102);

        $res = $this->actingAs($this->hq())->postJson(self::URL, ['sheets' => [
            ['id' => $a->id, 'version' => $this->sheetNow($a)->version - 1],
            ['id' => $b->id, 'version' => $this->sheetNow($b)->version],
        ]])->assertOk();

        $res->assertJsonPath('data.approved', [$b->id]);
        $res->assertJsonPath('data.refused.0.id', $a->id);
        $res->assertJsonPath('data.refused.0.code', 'version_conflict');
        $this->assertSame('branch_approved', $this->sheetNow($a)->status);
        $this->assertSame('central_approved', $this->sheetNow($b)->status);
    }

    public function test_a_branch_user_is_refused(): void
    {
        $a = $this->approvedSheet('S2_EXAM');

        $this->actingAs($this->branchUser('branch_manager'))->postJson(self::URL, ['sheets' => [['id' => $a->id, 'version' => $this->sheetNow($a)->version]]])
            ->assertStatus(403);
        $this->assertSame('branch_approved', $this->sheetNow($a)->status);
    }

    public function test_a_sheet_not_requiring_central_approval_is_refused_per_sheet(): void
    {
        $s1 = $this->approvedSheet('S1_EXAM'); // central not required
        $b = $this->approvedSheet('S2_EXAM', 1, 1102);

        $res = $this->actingAs($this->hq())->postJson(self::URL, ['sheets' => [
            ['id' => $s1->id, 'version' => $this->sheetNow($s1)->version],
            ['id' => $b->id, 'version' => $this->sheetNow($b)->version],
        ]])->assertOk();

        $res->assertJsonPath('data.approved', [$b->id]);
        $res->assertJsonPath('data.refused.0.id', $s1->id);
        $res->assertJsonPath('data.refused.0.code', 'illegal_transition');
    }

    public function test_more_than_100_sheets_is_a_validation_error(): void
    {
        $this->approvedSheet(); // sets the module up
        $sheets = array_map(fn ($i) => ['id' => $i, 'version' => 1], range(1, 101));
        $this->actingAs($this->hq())->postJson(self::URL, ['sheets' => $sheets])->assertStatus(422);
    }
}
