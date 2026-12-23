<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\Teacher;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** contracts/api.md section A. A file of another branch is a 404 (TeacherVisibilityScope) before the input is looked at. */
class TeacherController extends Controller
{
    public function __construct(private readonly TeacherFileService $files) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($request->query('mode') === 'pick') {
            $request->validate(['branch_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100']]);
            $branchId = TeacherAccess::requireBranch($user, $request->query('branch_id'));
            $items = Teacher::query()->workingIn($branchId)->search($request->query('q'))->orderBy('full_name')->get(['id', 'full_name', 'file_number', 'specialization']);

            return $this->ok('', ['items' => $items]);
        }

        $filters = $this->filters($request);
        $page = $this->files->list($user, $filters)->paginate((int) ($filters['per_page'] ?? 25));

        return $this->ok('', [
            'items' => $this->files->rows($user, $page->getCollection(), TeacherAccess::branchFilter($user, $filters['branch_id'] ?? null)),
            'total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ]);
    }

    public function export(Request $request): Response
    {
        return response($this->files->export($request->user(), $this->filters($request)), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="teachers.xlsx"',
        ]);
    }

    public function identityCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identity_number' => ['required', 'string', 'max:40'], 'nationality' => ['nullable', 'string', 'max:60'], 'except' => ['nullable', 'integer'],
        ], [], TeacherFileService::attributes());

        return $this->ok('', $this->files->identityCheck($data['nationality'] ?? '', $data['identity_number'], isset($data['except']) ? (int) $data['except'] : null));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['branch_id' => ['nullable', 'integer']]);
        $teacher = $this->files->create($request->user(), $data);

        return $this->ok('حُفظ ملف المعلم برقم ' . $teacher->file_number . '.', ['id' => $teacher->id, 'file_number' => $teacher->file_number], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->ok('', $this->files->file($request->user(), Teacher::query()->findOrFail($id)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $data = $this->validated($request, ['reason' => ['required', 'string', 'min:5', 'max:500'], 'updated_at' => ['required', 'string']]);
        ['reason' => $reason, 'updated_at' => $seen] = $data;
        unset($data['reason'], $data['updated_at']);
        $this->files->update($request->user(), $teacher, $data, $reason, $seen);

        return $this->ok('حُفظ التعديل.', ['id' => $teacher->id]);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        $this->files->verify($request->user(), Teacher::query()->findOrFail($id));

        return $this->ok('وُثّق الملف.', ['id' => $id]);
    }

    public function endService(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $data = $request->validate([
            'end_reason' => ['required', Rule::in(array_keys(config('teachers.end_reasons')))],
            'ended_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1950-01-01', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], ['ended_on.before_or_equal' => 'تاريخ انتهاء الخدمة لا يكون بعد اليوم.'], TeacherFileService::attributes());
        $this->files->endService($request->user(), $teacher, $data);

        return $this->ok('أُنهيت خدمة المعلم.', ['id' => $id]);
    }

    public function reinstate(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'job_title' => ['required', Rule::in(array_keys(config('teachers.job_titles')))],
            'contract_type' => ['required', Rule::in(array_keys(config('teachers.contract_types')))],
            'start_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . now()->addYear()->toDateString()],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], TeacherFileService::attributes());
        $this->files->reinstate($request->user(), $teacher, $data);

        return $this->ok('أُعيد المعلم إلى العمل.', ['id' => $id]);
    }

    public function log(Request $request, int $id): JsonResponse
    {
        return $this->ok('', ['items' => $this->files->log($request->user(), Teacher::query()->findOrFail($id))]);
    }

    private function filters(Request $request): array
    {
        $in = fn (string $list) => Rule::in(array_keys(config("teachers.{$list}")));

        return $request->validate([
            'branch_id' => ['nullable', 'integer'], 'status' => ['nullable', $in('statuses')], 'q' => ['nullable', 'string', 'max:100'],
            'job_title' => ['nullable', $in('job_titles')], 'contract_type' => ['nullable', $in('contract_types')], 'gender' => ['nullable', $in('genders')],
            'verified' => ['nullable', 'in:0,1'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100'],
        ], [], TeacherFileService::attributes());
    }

    private function validated(Request $request, array $extra): array
    {
        $request->merge(TeacherFileService::clean($request->all()));

        return $request->validate(TeacherFileService::rules() + $extra, TeacherFileService::messages(), TeacherFileService::attributes());
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
