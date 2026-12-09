<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\CreateSheetRequest;
use App\Models\Branch;
use App\Models\Marks\MarkSheet;
use App\Models\Subject;
use App\Services\Marks\BulkSheetService;
use App\Services\Marks\SheetFactory;
use App\Services\Marks\SheetViewBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * contracts/marks-api.md "sheets": list, open (idempotent) and read a mark sheet. Branch users are confined to their
 * branch by BranchScope (a foreign id is a 404); the diploma exam is hidden from anyone without marks.enter_diploma.
 */
class MarkSheetController extends Controller
{
    public function __construct(
        private readonly SheetFactory $factory,
        private readonly SheetViewBuilder $views,
        private readonly BulkSheetService $bulk,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = MarkSheet::query()->orderBy('period_key')->orderBy('subject_id')->orderBy('id');
        foreach (['year' => 'academic_year_id', 'level' => 'study_level_id', 'subject' => 'subject_id', 'period' => 'period_key', 'component' => 'component', 'round' => 'round', 'status' => 'status'] as $param => $column) {
            if ($request->filled($param)) {
                $query->where($column, $request->input($param));
            }
        }
        if ($request->filled('branch_id') && $user->hasGlobalAccessScope()) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }
        if (! $user->hasPermission('marks.enter_diploma')) {
            $query->where('component', '!=', MarkSheet::COMPONENT_DIPLOMA_EXAM);
        }

        // the list is cut at 500 rows; `total` lets the screen say how many more match the filters
        $total = (clone $query)->toBase()->getCountForPagination();
        $sheets = $query->limit(500)->get();
        $rows = BulkSheetService::withProgress($sheets, $this->bulk->progressFor($sheets->pluck('id')->all(), $user));
        // the subject's name in the sheet's year (each year has its own curriculum names), for the list and the sheet navigation
        $subjects = Subject::withoutGlobalScopes()->with('yearNames')->whereIn('id', $sheets->pluck('subject_id')->unique()->all())->get()->keyBy('id');
        $rows = array_map(function (array $r) use ($subjects): array {
            $subject = $subjects[$r['subject_id']] ?? null;
            $r['subject_name'] = $subject === null ? null
                : ($subject->yearNames->firstWhere('academic_year_id', $r['academic_year_id'])?->name ?? $subject->default_name);

            return $r;
        }, $rows);

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $rows, 'total' => $total]);
    }

    public function store(CreateSheetRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $data['round'] = $data['round'] ?? 'FIRST';

        $branchId = $this->resolveBranch($request, $data['branch_id'] ?? null);
        $component = SheetFactory::componentFor($data['period_key']);
        $permission = $component === MarkSheet::COMPONENT_DIPLOMA_EXAM ? 'marks.enter_diploma' : 'marks.enter';
        if (! $user->hasPermission($permission)) {
            return $this->fail('ليست لديك صلاحية رصد هذا النوع من الكشوف.', 403, 'forbidden');
        }

        [$sheet, $created] = $this->factory->open($user, $branchId, $data);

        return $this->ok($created ? 'فُتح الكشف.' : 'الكشف مفتوح مسبقاً.', SheetViewBuilder::sheetSummary($sheet), $created ? 201 : 200);
    }

    /** Opens every ruled subject of a level for one period; refusals are listed per subject, a closed period refuses the whole request. */
    public function storeBulk(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'study_level_id' => ['required', 'integer', 'exists:study_years,id'],
            'period_key' => ['required', 'string', 'max:30'],
            'round' => ['sometimes', 'string', \Illuminate\Validation\Rule::in(MarkSheet::ROUNDS)],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $branchId = $this->resolveBranch($request, $data['branch_id'] ?? null);
        $permission = SheetFactory::componentFor($data['period_key']) === MarkSheet::COMPONENT_DIPLOMA_EXAM ? 'marks.enter_diploma' : 'marks.enter';
        if (! $user->hasPermission($permission)) {
            return $this->fail('ليست لديك صلاحية رصد هذا النوع من الكشوف.', 403, 'forbidden');
        }

        $result = $this->bulk->openLevel($user, $branchId, (int) $data['academic_year_id'], (int) $data['study_level_id'], $data['period_key'], $data['round'] ?? 'FIRST');

        return response()->json(['success' => true, 'status' => 'success', 'message' => ''] + $result);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $sheet = MarkSheet::findOrFail($id);
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        // US2 group mode: ?group=<department id> returns only that section's slice of the roster
        $group = null;
        if ($request->filled('group')) {
            if (! ctype_digit((string) $request->input('group'))) {
                throw ValidationException::withMessages(['group' => 'المجموعة غير صالحة.']);
            }
            $group = (int) $request->input('group');
        }

        // US6: the seat number of each student; ?blind=1 (central committee only) swaps the identity for the confidential number
        $payload = app(\App\Services\Marks\SheetIdentityOverlay::class)->apply(
            $this->views->build($sheet, $request->user(), $group),
            $request->user(),
            $request->boolean('blind'),
        );
        $payload['can_blind'] = \App\Services\Marks\SheetIdentityOverlay::mayBlind($request->user()); // E8
        $this->auditView($request, $sheet, $group);

        return $this->ok('', $payload);
    }

    /** Opening a sheet is audited, once per user and sheet within VIEW_AUDIT_MINUTES so the reloads after each save add nothing. */
    public const VIEW_AUDIT_MINUTES = 30;

    private function auditView(Request $request, MarkSheet $sheet, ?int $group): void
    {
        $user = $request->user();
        $key = "marks.sheet_viewed.{$user->id}.{$sheet->id}";
        if (\Illuminate\Support\Facades\Cache::has($key)) {
            return;
        }
        // written first: if the audit fails the request fails (Constitution IV), and nothing is cached
        app(\App\Services\Audit\AuditLedger::class)->record(new \App\Services\Audit\AuditRecord(
            eventType: 'MARK_SHEET_VIEWED', entityType: 'mark_sheet', entityId: $sheet->id,
            new: ['group' => $group, 'blind' => $request->boolean('blind')],
            actorId: $user->id, branchId: (int) $sheet->branch_id, description: 'فتح كشف رصد',
        ));
        \Illuminate\Support\Facades\Cache::put($key, 1, now()->addMinutes(self::VIEW_AUDIT_MINUTES));
    }

    /** A branch user always works in their own branch (naming another one is a 404); HQ must name the branch. */
    private function resolveBranch(Request $request, mixed $requested): int
    {
        $user = $request->user();
        if (! $user->hasGlobalAccessScope()) {
            if ($requested !== null && (int) $requested !== (int) $user->branch_id) {
                abort(404);
            }

            return (int) $user->branch_id;
        }
        if ($requested === null || ! Branch::whereKey((int) $requested)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'حدّد الفرع.']);
        }

        return (int) $requested;
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function fail(string $message, int $status, string $code): JsonResponse
    {
        return response()->json(['success' => false, 'status' => 'error', 'code' => $code, 'message' => $message], $status);
    }
}
