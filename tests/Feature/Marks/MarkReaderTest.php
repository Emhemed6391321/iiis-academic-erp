<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use App\Services\Marks\MarkReader;
use App\Services\Marks\SheetStateMachine;
use Illuminate\Support\Str;

/** T054: 005 may compute only from approved sheets (MarkReader + MarkSheet::isApproved). */
class MarkReaderTest extends MarksTestCase
{
    use BuildsSheets;

    public function test_only_approved_sheets_are_readable_and_central_sheets_wait_for_central_approval(): void
    {
        $this->readyMarks();
        $enrollment = $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $machine = app(SheetStateMachine::class);

        $make = function (string $period) use ($user): MarkSheet {
            $sheet = $this->sheetFor($user, $this->sheetPayload($period));
            $row = $this->markRows($sheet)[0];
            $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
                'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $row['mark_id'], 'value' => 12.5, 'expected_version' => $row['version']]],
            ])->assertOk();

            return MarkSheet::withoutGlobalScopes()->findOrFail($sheet->id);
        };
        $reader = app(MarkReader::class);
        $s1 = $make('S1_EXAM');
        $s2 = $make('S2_EXAM');

        $this->assertSame([], $reader->approvedMarksFor($enrollment->id, null), 'drafts are invisible');

        $s1 = $machine->approveBranch($s1, $user, $s1->version);
        $this->assertTrue($s1->isApproved());
        $rows = $reader->approvedMarksFor($enrollment->id, 'FIRST');
        $this->assertCount(1, $rows);
        $this->assertSame(['S1_EXAM', 12.5, 'VALUE', 'FIRST'], [$rows[0]['period_key'], $rows[0]['value'], $rows[0]['status'], $rows[0]['round']]);
        $this->assertSame([], $reader->approvedMarksFor($enrollment->id, 'SECOND'), 'round filter');

        $s2 = $machine->approveBranch($s2, $user, $s2->version);
        $this->assertTrue((bool) $s2->requires_central);
        $this->assertFalse($s2->isApproved());
        $this->assertCount(1, $reader->approvedMarksFor($enrollment->id, null), 'awaiting central approval is not readable');

        $machine->approveCentral($s2, $this->hqDirector(), $s2->version);
        $this->assertCount(2, $reader->approvedMarksFor($enrollment->id, null));
    }
}
