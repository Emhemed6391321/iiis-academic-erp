<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PeriodicBranchReport;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Reports\ReportConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * POST / PUT /api/v1/reports/periodic (reports.stats.periodic.submit): a branch registers its own periodic report. Only the
 * user's own branch is ever written (the branch comes from the account, never from the request); every change is audited.
 */
class PeriodicReportController extends Controller
{
    public function __construct(private readonly AuditLedger $ledger) {}

    public function save(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user->hasGlobalAccessScope() || $user->branch_id === null, 403, 'تسجيل التقرير الدوري لمستخدم الفرع على فرعه فقط.');
        abort_if($request->has('branch_id') && (int) $request->input('branch_id') !== (int) $user->branch_id, 403, 'لا تملك صلاحية تسجيل تقرير فرع آخر.');

        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'actual_start_date' => ['nullable', 'date'],
            'partial_exams' => ['nullable', 'array'],
            'partial_exams.partial_held' => ['nullable', 'boolean'],
            'partial_exams.semester_held' => ['nullable', 'boolean'],
            'final_exam_entrants' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'classes_per_stage' => ['nullable', 'array'],
            'classes_per_stage.*' => ['integer', 'min:0', 'max:1000'],
        ], [
            'academic_year_id.required' => 'حدّد العام الدراسي.', 'academic_year_id.integer' => 'العام الدراسي غير صالح.', 'academic_year_id.exists' => 'العام الدراسي غير موجود.',
            'actual_start_date.date' => 'تاريخ البدء غير صالح.',
            'partial_exams.array' => 'بيانات الامتحانات الجزئية غير صالحة.', 'partial_exams.partial_held.boolean' => 'قيمة الامتحانات الجزئية غير صالحة.', 'partial_exams.semester_held.boolean' => 'قيمة الامتحانات الفصلية غير صالحة.',
            'final_exam_entrants.integer' => 'عدد المتقدمين رقم صحيح.', 'final_exam_entrants.min' => 'عدد المتقدمين لا يقل عن صفر.', 'final_exam_entrants.max' => 'عدد المتقدمين كبير جداً.',
            'classes_per_stage.array' => 'بيانات الفصول غير صالحة.', 'classes_per_stage.*.integer' => 'عدد الفصول رقم صحيح.', 'classes_per_stage.*.min' => 'عدد الفصول لا يقل عن صفر.', 'classes_per_stage.*.max' => 'عدد الفصول كبير جداً.',
        ]);
        $levelIds = DB::table('study_years')->pluck('id')->map(fn ($v) => (string) $v)->all();
        foreach (array_keys($data['classes_per_stage'] ?? []) as $levelId) {
            abort_unless(in_array((string) $levelId, $levelIds, true), 422, 'مرحلة دراسية غير معروفة.');
        }

        $payload = [
            'actual_start_date' => $data['actual_start_date'] ?? null,
            'partial_exams' => isset($data['partial_exams']) ? array_map(fn ($v) => (bool) $v, $data['partial_exams']) : null,
            'final_exam_entrants' => $data['final_exam_entrants'] ?? null,
            'classes_per_stage' => $data['classes_per_stage'] ?? null,
        ];

        $report = DB::transaction(function () use ($user, $data, $payload) {
            $report = PeriodicBranchReport::withoutGlobalScopes()->where('branch_id', $user->branch_id)->where('academic_year_id', $data['academic_year_id'])->first();
            $old = $report?->only(array_keys($payload));
            $report ??= new PeriodicBranchReport(['branch_id' => $user->branch_id, 'academic_year_id' => $data['academic_year_id']]);
            $report->forceFill($payload + ['submitted_by' => $user->id, 'submitted_at' => now()])->save();
            $this->ledger->record(new AuditRecord(
                eventType: 'PERIODIC_REPORT_SUBMITTED', entityType: 'periodic_branch_report', entityId: $report->id, old: $old === null ? null : json_decode(json_encode($old), true),
                new: json_decode(json_encode($payload), true), actorId: $user->id, branchId: (int) $user->branch_id, description: 'تسجيل التقرير الدوري للفرع',
            ));

            return $report;
        });

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'سُجّل التقرير الدوري.', 'data' => ['id' => $report->id]], $report->wasRecentlyCreated ? 201 : 200);
    }
}
