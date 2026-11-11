<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Services\Marks\MarkHistoryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * US8 (FR-025, contracts/marks-api.md): GET /audit?enrollment=&subject=&sheet= shows who changed a cell, when, and who
 * approved it. marks.audit_view only; a branch user is confined to their own branch (a foreign sheet or enrollment is a 404,
 * through the models' BranchScope). The ledger is read through MarkHistoryQuery and never written here.
 */
class MarksAuditController extends Controller
{
    public function __construct(private readonly MarkHistoryQuery $history) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enrollment' => ['nullable', 'integer', 'min:1'],
            'subject' => ['nullable', 'integer', 'min:1'],
            'sheet' => ['nullable', 'integer', 'min:1'],
            'sheet_only' => ['nullable', 'boolean'],
        ], [
            'enrollment.integer' => 'رقم قيد الطالب غير صالح.',
            'subject.integer' => 'رقم المادة غير صالح.',
            'sheet.integer' => 'رقم الكشف غير صالح.',
        ]);
        if (empty($data['enrollment']) && empty($data['sheet'])) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'validation_failed', 'message' => 'حدّد الكشف أو قيد الطالب لعرض السجل.'], 422);
        }

        if (! empty($data['sheet'])) {
            $sheet = MarkSheet::findOrFail($data['sheet']); // BranchScope: another branch's sheet is a 404
            if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
                abort(404);
            }
        }
        if (! empty($data['enrollment'])) {
            $enrollment = StudentEnrollment::findOrFail($data['enrollment']); // BranchScope: another branch's enrollment is a 404
            abort_unless($request->user()->canSeeEnrollmentSection($enrollment->department_id !== null ? (int) $enrollment->department_id : null), 404); // outside the user's sections
        }

        $entries = $this->history->history([
            'enrollment' => $data['enrollment'] ?? null, 'subject' => $data['subject'] ?? null, 'sheet' => $data['sheet'] ?? null,
            'sheet_only' => $request->boolean('sheet_only'),
        ]);
        if ($request->user()->isSectionRestricted()) {
            // a sheet history lists every student's cell events: keep sheet-level events and the user's own students
            $mine = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_filter(array_column($entries, 'enrollment_id')))
                ->whereIn('department_id', $request->user()->sectionIds())->pluck('id')->all();
            $entries = array_values(array_filter($entries, fn ($e) => $e['enrollment_id'] === null || in_array($e['enrollment_id'], $mine, true)));
        }

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => ['entries' => $entries]]);
    }
}
