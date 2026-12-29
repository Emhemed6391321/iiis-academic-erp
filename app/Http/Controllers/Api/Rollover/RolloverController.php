<?php

namespace App\Http\Controllers\Api\Rollover;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultHistoryReader;
use App\Services\Rollover\ReconciliationReporter;
use App\Services\Rollover\RolloverExecutor;
use App\Services\Rollover\RolloverGate;
use App\Services\Rollover\RolloverLabels;
use App\Services\Rollover\RolloverPlanner;
use App\Services\Rollover\RolloverRunService;
use App\Services\Results\ResultSectionScope;
use App\Support\InstituteClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Rollover": the yearly rollover of ONE branch. A branch user always works on their own branch; naming
 * another branch (or opening a foreign run / item) is a 404 (BranchScope); HQ names the branch. No endpoint accepts a result
 * value: the plan is derived from the stored, centrally approved results. Permissions: rollover.plan (preview, read),
 * rollover.run (start / advance / pause / cancel / retry / exceptional), rollover.override (revert, movement exception).
 */
class RolloverController extends Controller implements \Illuminate\Routing\Controllers\HasMiddleware
{
    /** The rollover works on the whole branch, so a user limited to sections is refused every route here. */
    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            ResultSectionScope::refuseBranchWide($request->user());

            return $next($request);
        }];
    }

    public function __construct(
        private readonly RolloverPlanner $planner,
        private readonly RolloverRunService $runs,
        private readonly RolloverExecutor $executor,
        private readonly ReconciliationReporter $reporter,
        private readonly RolloverGate $gate,
        private readonly ReleaseScopeResolver $scope,
        private readonly ResultHistoryReader $history,
    ) {}

    // ------------------------------------------------------------------ plan / read

    /** Dry run: reads only, writes nothing at all. */
    public function preview(Request $request): JsonResponse
    {
        [$branchId, $from, $to] = $this->planInput($request);
        $plan = $this->planner->preview($branchId, $from, $to);

        return $this->ok('', ['summary' => $plan['summary'], 'rows' => $this->describe($plan['items'])]);
    }

    public function store(Request $request): JsonResponse
    {
        [$branchId, $from, $to] = $this->planInput($request);
        $data = $request->validate(['window_start' => ['nullable', 'date'], 'deadline' => ['nullable', 'date', 'after_or_equal:window_start']]);

        $run = $this->runs->create($request->user(), $branchId, $from, $to, $data['window_start'] ?? null, $data['deadline'] ?? null);

        return $this->ok('خُطِّط الترحيل؛ لم يُنشأ أي قيد بعد.', $this->runPayload($run), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->ok('', $this->runPayload(RolloverRun::findOrFail($id)));
    }

    public function items(Request $request, int $id): JsonResponse
    {
        $run = RolloverRun::findOrFail($id);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(RolloverItem::STATUSES)], 'outcome' => ['nullable', Rule::in(RolloverItem::OUTCOMES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = RolloverItem::query()->where('run_id', $run->id)
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->orderBy('id')->paginate(100);

        return $this->ok('', ['rows' => $this->itemRows($page->getCollection()), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    /**
     * Display rows (names, labels, the two-failed-years flag) of stored items; also used by the console page.
     *
     * @param  iterable<int, RolloverItem>  $items
     * @return array<int, array<string, mixed>>
     */
    public function itemRows(iterable $items): array
    {
        $rows = [];
        foreach ($items as $i) {
            $rows[] = [
                'item_id' => (int) $i->id, 'source_enrollment_id' => (int) $i->source_enrollment_id, 'outcome' => $i->outcome, 'block_reason' => $i->block_reason,
                'status' => $i->status, 'error' => $i->error, 'target_enrollment_id' => $i->target_enrollment_id,
            ];
        }

        return $this->describe($rows);
    }

    public function reconciliation(Request $request, int $id)
    {
        $run = RolloverRun::findOrFail($id);
        $report = $run->reconciliation ?? $this->reporter->build($run);
        if ($request->boolean('print')) {
            $branchName = Branch::withoutGlobalScopes()->whereKey($run->branch_id)->value('name');

            return response()->view('results.rollover-reconciliation', [
                'p' => [
                    'title' => 'تقرير مطابقة الترحيل السنوي', 'landscape' => false, 'signatories' => [],
                    'header' => \App\Services\AdminSettingsService::letterhead($branchName),
                    'printed_by' => $request->user()->name, 'printed_at' => InstituteClock::show(now()),
                ],
                'run' => $run, 'report' => $report, 'labels' => ReconciliationReporter::LABELS,
                'branchName' => $branchName,
                'fromName' => \App\Models\AcademicYear::withoutGlobalScopes()->whereKey($run->from_year_id)->value('name'),
                'toName' => \App\Models\AcademicYear::withoutGlobalScopes()->whereKey($run->to_year_id)->value('name'),
                'stored' => $run->reconciliation !== null,
            ]);
        }

        return $this->ok('', ['stored' => $run->reconciliation !== null, 'report' => $report, 'labels' => ReconciliationReporter::LABELS]);
    }

    public function overdue(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'لوحة تأخر الترحيل من اختصاص الإدارة العامة.');
        $rows = $this->runs->overdue()->map(fn (RolloverRun $r) => [
            'run_id' => (int) $r->id, 'branch_id' => (int) $r->branch_id, 'branch_name' => Branch::withoutGlobalScopes()->whereKey($r->branch_id)->value('name'),
            'status' => $r->status, 'status_label' => RolloverLabels::runStatus($r->status),
            'deadline_at' => $r->deadline_at?->toIso8601String(), 'days_late' => (int) $r->deadline_at->diffInDays(now()), 'last_warned_at' => $r->last_warned_at?->toIso8601String(),
        ])->values()->all();

        return $this->ok('', ['rows' => $rows]);
    }

    // ------------------------------------------------------------------ run control

    public function start(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['notes' => ['required', 'string', 'min:5', 'max:1000']], ['notes.required' => 'ملاحظات قرار الترحيل مطلوبة.', 'notes.min' => 'ملاحظات قرار الترحيل 5 أحرف على الأقل.']);
        $run = $this->runs->start($request->user(), RolloverRun::findOrFail($id), $data['notes']);

        return $this->ok('بدأ الترحيل بقرار مرقم ونسخة احتياطية موثقة.', $this->runPayload($run));
    }

    public function advance(Request $request, int $id): JsonResponse
    {
        $run = RolloverRun::findOrFail($id);
        $progress = $this->executor->advance($run, (int) config('results.rollover.advance_max_millis', 4000));

        return $this->ok('', $progress);
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->ok('أُوقف الترحيل مؤقتاً.', $this->runPayload($this->runs->pause($request->user(), RolloverRun::findOrFail($id))));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'سبب الإلغاء مطلوب.', 'reason.min' => 'سبب الإلغاء 5 أحرف على الأقل.']);

        return $this->ok('أُلغي الترحيل قبل أن يُنفَّذ منه شيء.', $this->runPayload($this->runs->cancel($request->user(), RolloverRun::findOrFail($id), $data['reason'])));
    }

    public function revert(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'سبب التراجع مطلوب.', 'reason.min' => 'سبب التراجع 5 أحرف على الأقل.']);

        return $this->ok('أُلغيت القيود الجديدة (دون حذف) وأُعيدت حالات المصدر.', $this->runPayload($this->runs->revert($request->user(), RolloverRun::findOrFail($id), $data['reason'])));
    }

    // ------------------------------------------------------------------ per item / student

    public function retry(Request $request, int $id): JsonResponse
    {
        $item = $this->executor->retry(RolloverItem::findOrFail($id));

        return $this->ok('أُعيدت معالجة الطالب.', $this->itemPayload($item));
    }

    public function exceptional(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'القرار الاستثنائي من اختصاص الإدارة العامة.');
        $data = $request->validate(['notes' => ['required', 'string', 'min:5', 'max:1000']], ['notes.required' => 'ملاحظات القرار الاستثنائي مطلوبة.', 'notes.min' => 'ملاحظات القرار 5 أحرف على الأقل.']);

        return $this->ok('سُجّل قرار السنة الاستثنائية بقرار مرقم.', $this->itemPayload($this->runs->exceptional($request->user(), RolloverItem::findOrFail($id), $data['notes'])));
    }

    /** A central, numbered exception that lets ONE not-yet-rolled student be moved (FR-036). */
    public function movementException(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'استثناء الحركة من اختصاص الإدارة العامة.');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'سبب الاستثناء مطلوب.', 'reason.min' => 'سبب الاستثناء 5 أحرف على الأقل.']);
        $decision = $this->gate->grantMovementException(Student::withoutGlobalScopes()->findOrFail($id), $request->user(), $data['reason']);

        return $this->ok('سُجّل استثناء الحركة بقرار مرقم.', ['decision_number' => $decision->decision_number], 201);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0: int, 1: int, 2: int} */
    private function planInput(Request $request): array
    {
        $data = $request->validate([
            'branch' => ['nullable', 'integer'],
            'from_year' => ['required', 'integer', 'exists:academic_years,id'],
            'to_year' => ['required', 'integer', 'exists:academic_years,id', 'different:from_year'],
        ], ['from_year.required' => 'عام المصدر مطلوب.', 'to_year.required' => 'عام الوجهة مطلوب.', 'to_year.different' => 'عام الوجهة يجب أن يختلف عن عام المصدر.']);

        return [$this->scope->branchFor($request->user(), $data['branch'] ?? null), (int) $data['from_year'], (int) $data['to_year']];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  entries with at least source_enrollment_id + outcome
     * @return array<int, array<string, mixed>>
     */
    private function describe(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_column($rows, 'source_enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get(['id', 'first_name', 'father_name', 'grandfather_name', 'family_name', 'academic_number'])->keyBy('id');
        $levels = StudyYear::query()->pluck('name', 'id');
        $targets = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_filter(array_column($rows, 'target_enrollment_id')))->pluck('study_year_id', 'id');
        $results = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $enrollments->keys())->get()->groupBy('enrollment_id');

        return array_map(function (array $row) use ($enrollments, $students, $levels, $results, $targets): array {
            $e = $enrollments[$row['source_enrollment_id']] ?? null;
            $s = $e === null ? null : ($students[$e->student_id] ?? null);
            $fails = $row['consecutive_fails'] ?? $this->failsOf($e, $results[$row['source_enrollment_id']] ?? collect());

            return [
                'item_id' => $row['item_id'] ?? null,
                'source_enrollment_id' => (int) $row['source_enrollment_id'],
                'student_name' => $s?->full_name ?? '-', 'academic_number' => $s?->academic_number,
                'level_name' => $e === null ? '-' : ($levels[$e->study_year_id] ?? '-'),
                'enrollment_type_label' => RolloverLabels::enrollmentType($e?->enrollment_type),
                'outcome' => $row['outcome'], 'outcome_label' => RolloverLabels::outcome($row['outcome']),
                'block_reason' => $row['block_reason'] ?? null, 'block_reason_label' => RolloverLabels::block($row['block_reason'] ?? null),
                'status' => $row['status'] ?? null, 'status_label' => isset($row['status']) ? RolloverLabels::itemStatus($row['status']) : null,
                'error' => $row['error'] ?? null,
                'target_enrollment_id' => isset($row['target_enrollment_id']) ? (int) $row['target_enrollment_id'] : null,
                'target_level_name' => isset($row['target_enrollment_id'], $targets[$row['target_enrollment_id']]) ? ($levels[$targets[$row['target_enrollment_id']]] ?? null) : null,
                'consecutive_fails' => (int) $fails, 'consecutive_fails_flag' => $fails >= 2,
                'history_unknown' => (bool) ($row['history_unknown'] ?? false),
            ];
        }, array_values($rows));
    }

    /** @param \Illuminate\Support\Collection<int, EnrollmentResult> $results */
    private function failsOf(?StudentEnrollment $e, $results): int
    {
        if ($e === null) {
            return 0;
        }
        $best = $results->sortBy(fn ($r) => array_search($r->round, ['FINAL', 'SUPPLEMENTARY', 'SPECIAL', 'SECOND', 'FIRST'], true))->first();

        return $best === null ? 0 : $this->history->consecutiveFails($e, $best->outcome);
    }

    /** @return array<string, mixed> */
    private function runPayload(RolloverRun $run): array
    {
        $run = $run->fresh();

        return [
            'id' => (int) $run->id, 'branch_id' => (int) $run->branch_id,
            'branch_name' => Branch::withoutGlobalScopes()->whereKey($run->branch_id)->value('name'),
            'from_year_id' => (int) $run->from_year_id, 'to_year_id' => (int) $run->to_year_id,
            'status' => $run->status, 'status_label' => RolloverLabels::runStatus($run->status),
            'window_start_at' => $run->window_start_at?->toIso8601String(), 'deadline_at' => $run->deadline_at?->toIso8601String(),
            'administrative_decision_id' => $run->administrative_decision_id, 'decided_by' => $run->decided_by,
            'backup' => $run->backup_ref === null ? null : ['ref' => (int) $run->backup_ref, 'sha256' => $run->backup_sha256, 'verified_at' => $run->backup_verified_at?->toIso8601String()],
            'plan_summary' => $run->plan_summary, 'reconciliation' => $run->reconciliation,
            'progress' => $this->executor->progress($run),
            'started_at' => $run->started_at?->toIso8601String(), 'completed_at' => $run->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function itemPayload(RolloverItem $item): array
    {
        return [
            'id' => (int) $item->id, 'run_id' => (int) $item->run_id, 'outcome' => $item->outcome, 'outcome_label' => RolloverLabels::outcome($item->outcome),
            'status' => $item->status, 'status_label' => RolloverLabels::itemStatus($item->status), 'block_reason' => $item->block_reason,
            'target_enrollment_id' => $item->target_enrollment_id, 'error' => $item->error,
        ];
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
