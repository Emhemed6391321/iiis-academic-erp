<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Api\Results\RecomputeRunController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\ResultRecomputeRun;
use App\Models\StudentEnrollment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «إعادة الاحتساب»: the central office asks for a recompute after a rule-set change, reads the before / after preview, approves it
 * and applies it. The run is read from the JSON controller (same permissions, central only); the buttons call the same endpoints.
 */
class RecomputePageController extends Controller
{
    private const SHOWN = 200;

    public function __construct(private readonly RecomputeRunController $api) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasGlobalAccessScope(), 403, 'إعادة احتساب النتائج من اختصاص الإدارة العامة.');
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $yearId = (int) ($request->query('year') ?: ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id ?? 0));

        $run = null;
        $changes = [];
        $runId = (int) $request->query('run');
        if ($runId > 0) {
            $run = $this->api->show($request, $runId)->getData(true)['data'];
            $yearId = (int) $run['academic_year_id'];
            $enrollments = StudentEnrollment::withoutGlobalScopes()->with('student:id,full_name,academic_number')
                ->whereIn('id', collect($run['changes'])->take(self::SHOWN)->pluck('enrollment_id'))->get()->keyBy('id');
            $changes = collect($run['changes'])->take(self::SHOWN)->map(fn (array $c) => $c + [
                'student_name' => $enrollments[$c['enrollment_id']]->student?->full_name,
                'academic_number' => $enrollments[$c['enrollment_id']]->student?->academic_number,
            ])->all();
        }

        return view('results.recompute', [
            'years' => $years, 'yearId' => $yearId,
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'run' => $run, 'changes' => $changes, 'shown' => self::SHOWN,
            'statusLabels' => [
                ResultRecomputeRun::STATUS_PREVIEWED => 'معاينة بانتظار الاعتماد', ResultRecomputeRun::STATUS_APPROVED => 'معتمدة وغير مطبقة',
                ResultRecomputeRun::STATUS_APPLIED => 'مطبقة', ResultRecomputeRun::STATUS_CANCELLED => 'ملغاة',
            ],
            'canRequest' => $user->hasPermission('results.recompute_request'),
            'canApprove' => $user->hasPermission('results.recompute_approve'),
        ]);
    }
}
