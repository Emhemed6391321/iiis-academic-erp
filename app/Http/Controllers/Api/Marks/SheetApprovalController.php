<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\ApproveSheetRequest;
use App\Http\Requests\Marks\ReapproveSheetRequest;
use App\Models\Marks\MarkSheet;
use App\Services\Marks\SheetReviewPrintBuilder;
use App\Services\Marks\SheetStateMachine;
use App\Services\Marks\SheetViewBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/marks-api.md: POST /sheets/{id}/approve-branch (marks.approve_branch) and GET /sheets/{id}/review-print
 * (marks.view). BranchScope makes a foreign branch's sheet a 404; the diploma exam is invisible to anyone without
 * marks.enter_diploma. The state change itself belongs to SheetStateMachine.
 */
class SheetApprovalController extends Controller
{
    public function __construct(
        private readonly SheetStateMachine $machine,
        private readonly SheetReviewPrintBuilder $prints,
    ) {}

    public function approveBranch(ApproveSheetRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $sheet = $this->visibleSheet($request, $id);
        if (\App\Services\Marks\SectionScope::sheetHasForeign($sheet, $user)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => \App\Services\Marks\SectionScope::APPROVE_REFUSED], 403);
        }

        $approved = $this->machine->approveBranch($sheet, $user, (int) $request->input('version'), $request->input('note'));

        return response()->json([
            'success' => true, 'status' => 'success', 'message' => 'تم اعتماد الكشف من الفرع وقُفلت درجاته.',
            'data' => SheetViewBuilder::sheetSummary($approved),
        ]);
    }

    /** Branch approval of up to 100 sheets; each goes through the single-sheet approval and a refusal never rolls back the others. */
    public function approveBulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sheets' => ['required', 'array', 'min:1', 'max:100'],
            'sheets.*.id' => ['required', 'integer'],
            'sheets.*.version' => ['required', 'integer'],
        ]);

        return response()->json(['success' => true, 'status' => 'success', 'message' => ''] + app(\App\Services\Marks\BulkSheetService::class)->approveMany($request->user(), $data['sheets']));
    }

    /** US5: re-lock after an unlock cycle (marks.approve_branch). The sheet may re-enter the central queue. */
    public function reapprove(ReapproveSheetRequest $request, int $id): JsonResponse
    {
        $sheet = $this->visibleSheet($request, $id);
        if (\App\Services\Marks\SectionScope::sheetHasForeign($sheet, $request->user())) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => \App\Services\Marks\SectionScope::APPROVE_REFUSED], 403);
        }

        $locked = $this->machine->reapprove(
            $sheet, $request->user(), (int) $request->input('version'), $request->input('note'),
            array_map('intval', (array) $request->input('confirm_unchanged_marks', [])),
        );

        return response()->json([
            'success' => true, 'status' => 'success',
            'message' => $locked->requires_central && $locked->source === MarkSheet::SOURCE_ENTRY
                ? 'أُعيد قفل الخانة وعاد الكشف إلى قائمة الاعتماد المركزي.'
                : 'أُعيد قفل الخانة المفتوحة.',
            'data' => SheetViewBuilder::sheetSummary($locked),
        ]);
    }

    public function reviewPrint(Request $request, int $id): JsonResponse
    {
        $sheet = $this->visibleSheet($request, $id);

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $this->prints->build($sheet, $request->user())]);
    }

    private function visibleSheet(Request $request, int $id): MarkSheet
    {
        $sheet = MarkSheet::findOrFail($id); // BranchScope: a foreign branch id is a 404
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        return $sheet;
    }
}
