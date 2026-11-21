<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\ApproveSheetRequest;
use App\Http\Requests\Marks\ReturnSheetRequest;
use App\Models\Marks\MarkSheet;
use App\Services\Marks\CentralQueueBuilder;
use App\Services\Marks\SheetStateMachine;
use App\Services\Marks\SheetViewBuilder;
use App\Exceptions\Marks\MarksException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Http\Request;

/**
 * contracts/marks-api.md "central": queue, approve and return (all marks.approve_central, HQ only). The state moves
 * belong to SheetStateMachine; this only lifts the branch scope for HQ users and refuses everybody else.
 */
class CentralApprovalController extends Controller
{
    public function __construct(
        private readonly SheetStateMachine $machine,
        private readonly CentralQueueBuilder $queue,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $this->assertHq($request);

        return $this->ok('', $this->queue->build($request->user(), $request));
    }

    public function approve(ApproveSheetRequest $request, int $id): JsonResponse
    {
        $this->assertHq($request);
        $sheet = $this->sheet($request, $id);

        $approved = $this->machine->approveCentral($sheet, $request->user(), (int) $request->input('version'), $request->input('note'));

        return $this->ok('تم الاعتماد المركزي للكشف.', SheetViewBuilder::sheetSummary($approved));
    }

    public function approveBulk(Request $request): JsonResponse
    {
        $this->assertHq($request);
        $data = $request->validate([
            'sheets' => ['required', 'array', 'min:1', 'max:100'],
            'sheets.*.id' => ['required', 'integer', 'min:1'],
            'sheets.*.version' => ['required', 'integer', 'min:1'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $approved = [];
        $refused = [];
        foreach ($data['sheets'] as $item) {
            $id = (int) $item['id'];
            try {
                // approveCentral runs its own transaction and audit per sheet
                $this->machine->approveCentral($this->sheet($request, $id), $request->user(), (int) $item['version'], $data['note'] ?? null);
                $approved[] = $id;
            } catch (MarksException $e) {
                $refused[] = ['id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            } catch (ModelNotFoundException|NotFoundHttpException) {
                $refused[] = ['id' => $id, 'code' => 'not_found', 'message' => 'الكشف غير موجود.'];
            }
        }

        return $this->ok('', ['approved' => $approved, 'refused' => $refused]);
    }

    public function return(ReturnSheetRequest $request, int $id): JsonResponse
    {
        $this->assertHq($request);
        $sheet = $this->sheet($request, $id);

        $returned = $this->machine->returnToBranch($sheet, $request->user(), (int) $request->input('version'), (string) $request->input('reason'));

        return $this->ok('أُعيد الكشف إلى الفرع.', SheetViewBuilder::sheetSummary($returned));
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function assertHq(Request $request): void
    {
        abort_unless(CentralQueueBuilder::canSee($request->user()), 403, 'الاعتماد المركزي متاح للإدارة العامة فقط.');
    }

    private function sheet(Request $request, int $id): MarkSheet
    {
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($id); // HQ only (assertHq): every branch is visible
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        return $sheet;
    }
}
