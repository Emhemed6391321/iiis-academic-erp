<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\SaveMarksRequest;
use App\Models\Marks\MarkSheet;
use App\Services\Marks\MarkWriter;
use App\Services\Marks\SheetViewBuilder;
use Illuminate\Http\JsonResponse;

/** POST /sheets/{id}/marks: save a batch of cells (by-subject and group modes share this one writer). */
class MarkEntryController extends Controller
{
    public function __construct(private readonly MarkWriter $writer) {}

    public function save(SaveMarksRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $sheet = MarkSheet::findOrFail($id); // BranchScope: a foreign branch id is a 404
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $user->hasPermission('marks.enter_diploma')) {
            abort(404); // the branch never sees the diploma exam
        }
        if (! SheetViewBuilder::canEnter($user, $sheet)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'ليست لديك صلاحية رصد الدرجات في هذا الكشف.'], 403);
        }

        $result = $this->writer->save($sheet, $user, $request->input('cells', []), $request->input('batch_uuid'), $request->input('reason'));

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم حفظ الدرجات.', 'data' => $result]);
    }
}
