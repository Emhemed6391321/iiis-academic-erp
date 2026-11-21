<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use Illuminate\Support\Str;

/** Branch approval is refused when the sheet roster no longer matches the current enrollment. */
class RosterDriftApprovalTest extends MarksTestCase
{
    use BuildsSheets;

    private function world(): array
    {
        $this->readyMarks();
        $first = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'علي']);
        $second = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'سالم']);
        $user = $this->branchUser('branch_manager');

        return [$this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1101)), $user, $first, $second];
    }

    private function fillEmpty(MarkSheet $sheet, $user): void
    {
        $cells = [];
        foreach (Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->where('entry_status', Mark::EMPTY)->get() as $m) {
            $cells[] = ['mark_id' => $m->id, 'expected_version' => $m->version, 'value' => 10];
        }
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();
    }

    private function approve(MarkSheet $sheet, $user)
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => MarkSheet::withoutGlobalScopes()->find($sheet->id)->version]);
    }

    public function test_unchanged_roster_approves(): void
    {
        [$sheet, $user] = $this->world();
        $this->fillEmpty($sheet, $user);
        $this->approve($sheet, $user)->assertOk();
    }

    public function test_a_late_student_blocks_approval_until_synced_and_filled(): void
    {
        [$sheet, $user] = $this->world();
        $this->fillEmpty($sheet, $user);
        $late = $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'متأخر']);

        $r = $this->approve($sheet, $user);
        $r->assertStatus(422)->assertJson(['code' => 'roster_changed', 'message' => 'تغيّرت قائمة الطلاب بعد فتح الكشف. حدّث القائمة ثم أعد الاعتماد.']);
        $this->assertSame([$late->id], array_column($r->json('errors.added'), 'enrollment_id'));
        $this->assertStringStartsWith('متأخر', $r->json('errors.added.0.name'));
        $this->assertSame([], $r->json('errors.left'));

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster")->assertOk();
        $this->approve($sheet, $user)->assertStatus(422)->assertJson(['code' => 'incomplete_sheet']);
        $this->fillEmpty($sheet, $user);
        $this->approve($sheet, $user)->assertOk();
    }

    public function test_a_voided_student_blocks_approval_until_synced(): void
    {
        [$sheet, $user, , $second] = $this->world();
        $this->fillEmpty($sheet, $user);
        $this->voidEnrollment($second);

        $r = $this->approve($sheet, $user);
        $r->assertStatus(422)->assertJson(['code' => 'roster_changed']);
        $this->assertSame([$second->id], array_column($r->json('errors.left'), 'enrollment_id'));

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster")->assertOk();
        $this->approve($sheet, $user)->assertOk();
        $this->assertSame(Mark::ROSTER_EXCLUDED, Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $second->id)->value('roster_state'));
    }
}
