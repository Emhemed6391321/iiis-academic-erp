<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Api\Marks\Concerns\ResolvesBranch;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Marks\ExamControlService;
use App\Services\Marks\ExamControlSheets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Feature 011: exam halls, distribution, committees and their prints. Every call names a year and a season and works in one branch. */
class ExamControlController extends Controller
{
    use ResolvesBranch;

    public function __construct(private readonly ExamControlService $control) {}

    public function index(Request $request): JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request);

        return $this->ok('', $this->control->overview($request->user(), $branchId, $yearId, $season));
    }

    public function saveHall(Request $request, ?int $id = null): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:60'],
            'capacity' => ['required', 'integer', 'between:1,500'], 'is_active' => ['boolean'],
        ], [], $this->names());
        $branchId = $this->resolveBranch($request, $data['branch_id'] ?? null);
        unset($data['branch_id']);
        $hall = $this->control->saveHall($request->user(), $branchId, $data, $id);

        return $this->ok('حُفظت القاعة.', ['id' => $hall->id]);
    }

    public function distribute(Request $request): JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request, true);
        $data = $request->validate([
            'halls' => ['required', 'array'], 'halls.*' => ['integer'], 'level' => ['nullable', 'integer'], 'gender' => ['nullable', Rule::in(['MALE', 'FEMALE'])],
        ], ['halls.required' => 'اختر قاعة واحدة على الأقل.'], $this->names());
        $r = $this->control->distribute($request->user(), $branchId, $yearId, $season, $data['halls'], $data['level'] ?? null, $data['gender'] ?? null);

        $message = ($r['seated'] > 0 ? "عدد من وُزّعوا الآن: {$r['seated']}." : 'لم يُوزّع أحد.')
            . ($r['left'] > 0 ? " بقي بلا مكان: {$r['left']}. أضف قاعة أو اختر قاعات أخرى." : '')
            . ($r['without_number'] > 0 ? " بلا رقم جلوس: {$r['without_number']}. ولّد أرقامهم من شاشة أرقام الجلوس." : '');

        return $this->ok($message, $r);
    }

    public function clear(Request $request): JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request, true);
        $data = $request->validate(['level' => ['nullable', 'integer']], [], $this->names());
        $freed = $this->control->clear($request->user(), $branchId, $yearId, $season, $data['level'] ?? null);

        return $this->ok($freed > 0 ? "أُلغي توزيع {$freed} من الطلبة." : 'لا يوجد توزيع لإلغائه.', ['freed' => $freed]);
    }

    public function move(Request $request): JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request, true);
        $data = $request->validate(['enrollment_id' => ['required', 'integer'], 'hall_id' => ['nullable', 'integer']], [], $this->names());
        $this->control->move($request->user(), $branchId, $yearId, $season, (int) $data['enrollment_id'], isset($data['hall_id']) ? (int) $data['hall_id'] : null);

        return $this->ok('حُفظ مكان الطالب.');
    }

    public function saveCommittee(Request $request, ?int $id = null): JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request, true);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(ExamControlService::KINDS))], 'name' => ['required', 'string', 'max:80'],
            'subject_id' => ['nullable', 'integer'], 'is_active' => ['boolean'],
            'members' => ['required', 'array', 'max:60'], 'members.*.name' => ['required', 'string', 'max:150'],
            'members.*.role' => ['required', 'string'], 'members.*.hall_id' => ['nullable', 'integer'],
        ], ['members.required' => 'أضف أعضاء اللجنة.', 'members.*.name.required' => 'اكتب اسم كل عضو أو احذف السطر الفارغ.'], $this->names());

        $invigilation = $data['kind'] === ExamControlService::INVIGILATION;
        $committee = $this->control->saveCommittee($request->user(), $branchId, $yearId, $season, [
            'kind' => $data['kind'], 'name' => $data['name'], 'is_active' => $data['is_active'] ?? true,
            'subject_id' => ! $invigilation && isset($data['subject_id']) ? (int) $data['subject_id'] : null,
            'members' => array_map(fn ($m) => [
                'name' => trim($m['name']), 'role' => $m['role'], 'hall_id' => $invigilation && isset($m['hall_id']) ? (int) $m['hall_id'] : null,
            ], array_values($data['members'])),
        ], $id);

        return $this->ok('حُفظت اللجنة.', ['id' => $committee->id]);
    }

    public function print(Request $request, ExamControlSheets $sheets): Response|JsonResponse
    {
        [$branchId, $yearId, $season] = $this->context($request);
        $data = $request->validate([
            'doc' => ['required', Rule::in(array_keys(ExamControlSheets::DOCS))], 'hall_id' => ['nullable', 'integer'], 'level_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d'], 'time' => ['nullable', 'date_format:H:i'],
        ], [], $this->names());
        // The QR codes of a whole branch take several seconds. Only raise a finite limit: on an unlimited one (CLI, tests) it would start a clock.
        $limit = (int) ini_get('max_execution_time');
        if ($limit !== 0 && $limit < 120) {
            set_time_limit(120);
        }
        try {
            $payload = $sheets->build($request->user(), $branchId, $yearId, $season, $data['doc'], $data);
        } catch (DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return response(view('documents.exam_control', ['p' => $payload])->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{0:int, 1:int, 2:string} branch, year, season */
    private function context(Request $request, bool $write = false): array
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'], 'season' => ['required', Rule::in(array_keys(ExamControlService::SEASONS))],
            'branch_id' => ['nullable', 'integer'],
        ], [], $this->names());
        $branchId = $this->resolveBranch($request, $data['branch_id'] ?? null);
        if ($write && AcademicYear::whereKey($data['year'])->value('is_locked')) {
            throw ValidationException::withMessages(['year' => 'العام الدراسي مغلق.']);
        }

        return [$branchId, (int) $data['year'], $data['season']];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return [
            'year' => 'العام الدراسي', 'season' => 'الامتحان', 'branch_id' => 'الفرع', 'name' => 'الاسم', 'capacity' => 'السعة', 'halls' => 'القاعات', 'level' => 'المرحلة',
            'gender' => 'الجنس', 'enrollment_id' => 'الطالب', 'hall_id' => 'القاعة', 'kind' => 'نوع اللجنة', 'subject_id' => 'المقرر', 'members' => 'الأعضاء',
            'members.*.name' => 'اسم العضو', 'members.*.role' => 'الصفة', 'doc' => 'المطبوع', 'date' => 'التاريخ', 'time' => 'الوقت',
        ];
    }

    private function ok(string $message, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
