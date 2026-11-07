<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\User;
use App\Services\Marks\SheetStateMachine;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** US5 helpers: approved sheets with two students, unlock requests raised and decided through the real API. */
trait BuildsUnlockRequests
{
    /** A fully entered sheet of branch A with two students (central approval required for S2_EXAM), locked at the requested stage. */
    private function lockedSheet(string $period = 'S2_EXAM', bool $central = true, int $subject = 1101): MarkSheet
    {
        $this->centralWorld();
        $this->enrollmentFor($this->branchA); // a second student in branch A / level 1
        $sheet = $this->approvedSheet($period, 1, $subject);
        if ($central && $sheet->requires_central) {
            $sheet = app(SheetStateMachine::class)->approveCentral($sheet, $this->director(), $sheet->version);
        }

        return $this->sheetNow($sheet);
    }

    /** @return array<int, Mark> the cells of the sheet, by id order */
    private function cells(MarkSheet $sheet): array
    {
        return Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->get()->all();
    }

    private function markNow(Mark|int $mark): Mark
    {
        return Mark::withoutGlobalScopes()->findOrFail($mark instanceof Mark ? $mark->id : $mark);
    }

    private ?User $unlockBranchManager = null;

    private ?User $unlockDirector = null;

    /** The same branch manager (branch A) for the whole test: the requester is the only one who may cancel. */
    private function asBranch(): User
    {
        return $this->unlockBranchManager ??= $this->branchUser('branch_manager');
    }

    /** The same studies-and-exams director for the whole test, so approver ids can be compared. */
    private function director(): User
    {
        return $this->unlockDirector ??= $this->hqDirector();
    }

    private function requestUnlock(Mark $mark, array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->asBranch())->postJson('/api/v1/marks/unlock-requests', $extra + [
            'mark_id' => $mark->id, 'requested_value' => 25, 'reason' => 'خطأ في نقل الدرجة من ورقة الإجابة',
        ]);
    }

    private function decideUnlock(int $id, string $outcome = 'APPROVED', ?string $notes = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->director())->postJson("/api/v1/marks/unlock-requests/{$id}/decide", array_filter(['outcome' => $outcome, 'notes' => $notes], fn ($v) => $v !== null));
    }

    /** Raises and approves a request for the cell; returns the request row. */
    private function openCell(Mark $mark): UnlockRequest
    {
        $id = (int) $this->requestUnlock($mark)->assertStatus(201)->json('data.id');
        $this->decideUnlock($id)->assertOk();

        return UnlockRequest::withoutGlobalScopes()->findOrFail($id);
    }

    private function saveCell(MarkSheet $sheet, Mark $mark, mixed $value, ?User $user = null): TestResponse
    {
        $fresh = $this->markNow($mark);

        return $this->actingAs($user ?? $this->asBranch())->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(),
            'cells' => [['mark_id' => $mark->id, 'value' => $value, 'expected_version' => $fresh->version]],
        ]);
    }

    private function reapprove(MarkSheet $sheet, array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->asBranch())->postJson("/api/v1/marks/sheets/{$sheet->id}/reapprove", $extra + ['version' => $this->sheetNow($sheet)->version]);
    }
}
