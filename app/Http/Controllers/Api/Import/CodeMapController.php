<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Import\ImportCodeMap;
use App\Models\Import\ImportIssue;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Services\Import\CodeMapService;
use App\Services\Import\ImportException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/routes.md "code-maps": list, add, edit, deactivate and bulk-link old subject names. There is NO delete route
 * (a code is deactivated, never removed); every change is audited with a mandatory reason (CodeMapService).
 */
class CodeMapController extends Controller
{
    public function __construct(private readonly CodeMapService $service) {}

    public function index(Request $request): JsonResponse
    {
        $query = ImportCodeMap::query()->orderBy('map_type')->orderBy('external_code')->orderBy('id');
        if ($request->filled('map_type')) {
            $query->where('map_type', (string) $request->query('map_type'));
        }
        if ($request->filled('active')) {
            $query->where('is_active', filter_var($request->query('active'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('q')) {
            $q = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('q')) . '%';
            $query->where(fn ($w) => $w->where('external_code', 'like', $q)->orWhere('historical_name', 'like', $q));
        }
        $page = $query->paginate(min(500, max(1, (int) $request->query('per_page', 100))));
        $names = $this->targetNames($page->items());

        return $this->ok('تم جلب جداول الرموز.', [
            'items' => array_map(fn (ImportCodeMap $m) => $this->present($m, $names), $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $map = $this->find($id);

        return $this->ok('تم جلب سطر الرمز.', $this->present($map, $this->targetNames([$map]), true));
    }

    public function store(Request $request): JsonResponse
    {
        $map = $this->service->create($request->all(), (string) $request->input('reason', ''));

        return $this->ok('تمت إضافة سطر الرمز.', $this->present($map, $this->targetNames([$map])), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $map = $this->service->update($this->find($id), $request->all(), (string) $request->input('reason', ''));

        return $this->ok('تم تعديل سطر الرمز.', $this->present($map, $this->targetNames([$map]), true));
    }

    public function deactivate(Request $request, int $id): JsonResponse
    {
        $map = $this->service->deactivate($this->find($id), (string) $request->input('reason', ''));

        return $this->ok('تم تعطيل سطر الرمز.', $this->present($map, $this->targetNames([$map]), true));
    }

    public function bulkLinkSubjects(Request $request): JsonResponse
    {
        $items = $request->input('items');
        if (! is_array($items)) {
            throw new ImportException('VALIDATION_ERROR', 'أرسل قائمة الأسماء المراد ربطها.', 422, ['items' => ['القائمة مطلوبة.']]);
        }
        $maps = $this->service->bulkLinkSubjects(array_values($items), (string) $request->input('reason', ''));

        return $this->ok('تم ربط أسماء المقررات بالكتالوج.', ['items' => array_map(fn (ImportCodeMap $m) => $this->present($m, $this->targetNames([$m])), $maps)]);
    }

    /** Old subject names a batch met and could not map (E_SUBJECT_UNMAPPED), distinct, for the bulk-link screen. */
    public function unmappedSubjects(Request $request): JsonResponse
    {
        $batchId = (int) $request->query('batch_id', 0);
        $names = ImportIssue::query()->where('code', 'E_SUBJECT_UNMAPPED')
            ->when($batchId > 0, fn ($q) => $q->where('import_batch_id', $batchId))
            ->whereNotNull('value')->distinct()->orderBy('value')->limit(500)->pluck('value')->all();
        $mapped = ImportCodeMap::query()->where('map_type', 'subject')->where('is_active', true)->whereIn('historical_name', $names)->pluck('historical_name')->all();

        return $this->ok('تم جلب الأسماء غير المربوطة.', ['items' => array_values(array_diff($names, $mapped))]);
    }

    /** Pick-lists for the code-table screen (target choices); read-only. */
    public function options(): JsonResponse
    {
        return $this->ok('تم جلب خيارات الربط.', [
            'branches' => Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name'])->all(),
            'subjects' => Subject::query()->orderBy('default_name')->get(['id', 'default_name as name', 'kind'])->all(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name'])->all(),
            'academic_years' => AcademicYear::query()->orderBy('code')->get(['id', 'name', 'code'])->all(),
            'study_years' => StudyYear::query()->orderBy('level_order')->get(['id', 'name', 'level_order'])->all(),
        ]);
    }

    private function find(int $id): ImportCodeMap
    {
        return ImportCodeMap::query()->find($id) ?? throw new ImportException('NOT_FOUND', 'سطر الرمز غير موجود.', 404);
    }

    /** @param  array<int, ImportCodeMap>  $maps */
    private function targetNames(array $maps): array
    {
        $ids = ['branch' => [], 'subject' => [], 'department' => [], 'academic_year' => []];
        foreach ($maps as $m) {
            if ($m->target_id !== null && isset($ids[$m->target_type])) {
                $ids[$m->target_type][] = $m->target_id;
            }
        }

        return [
            'branch' => $ids['branch'] ? Branch::withoutGlobalScopes()->whereIn('id', $ids['branch'])->pluck('name', 'id')->all() : [],
            'subject' => $ids['subject'] ? Subject::query()->whereIn('id', $ids['subject'])->pluck('default_name', 'id')->all() : [],
            'department' => $ids['department'] ? Department::query()->whereIn('id', $ids['department'])->pluck('name', 'id')->all() : [],
            'academic_year' => $ids['academic_year'] ? AcademicYear::query()->whereIn('id', $ids['academic_year'])->pluck('name', 'id')->all() : [],
        ];
    }

    /** @param  array<string, array<int, string>>  $names */
    private function present(ImportCodeMap $m, array $names, bool $withUsage = false): array
    {
        $row = $m->toArray() + [];
        $row['target_name'] = $m->target_id !== null ? ($names[$m->target_type][$m->target_id] ?? null) : null;
        if ($withUsage) {
            $row['in_use'] = $this->service->isInUse($m);
        }

        return $row;
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
