<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use App\Models\User;
use App\Services\Marks\SheetStateMachine;
use Illuminate\Support\Str;

/** US4 helpers: fully entered, branch-approved sheets (waiting for the central queue) built through the real API and state machine. */
trait BuildsCentralSheets
{
    private bool $centralReady = false;

    private function centralWorld(): void
    {
        if ($this->centralReady) {
            return;
        }
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $this->centralReady = true;
    }

    /** A complete sheet, branch-approved. $branchB builds it for branch B. */
    private function approvedSheet(string $period = 'S2_EXAM', int $level = 1, int $subject = 1101, bool $branchB = false): MarkSheet
    {
        $sheet = $this->filledSheet($period, $level, $subject, $branchB);

        return app(SheetStateMachine::class)->approveBranch($sheet, $this->hqDirector(), $sheet->version);
    }

    /** A complete sheet that is still a draft. */
    private function filledSheet(string $period = 'S2_EXAM', int $level = 1, int $subject = 1101, bool $branchB = false): MarkSheet
    {
        $this->centralWorld();
        $user = $branchB ? $this->otherBranchManager() : $this->branchUser('branch_manager');
        $payload = $this->sheetPayload($period, $level, $subject);
        if ($period === 'DIPLOMA_FINAL') {
            $user = $this->hqExamsDirector();
            $payload['branch_id'] = $this->branchA->id;
        }
        $sheet = $this->sheetFor($user, $payload);
        $cells = array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 20, 'expected_version' => $m['version']], $this->markRows($sheet));
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();

        return MarkSheet::withoutGlobalScopes()->findOrFail($sheet->id);
    }

    private function sheetNow(MarkSheet $s): MarkSheet
    {
        return MarkSheet::withoutGlobalScopes()->findOrFail($s->id);
    }

    private function hq(): User
    {
        return $this->hqDirector();
    }
}
