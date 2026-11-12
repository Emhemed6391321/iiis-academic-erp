<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\StudentEnrollment;
use App\Services\Results\AppealLabels;
use App\Services\Results\AppealPresenter;
use App\Services\Results\AppealService;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultSectionScope;
use App\Services\SecureFileVaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Appeals": POST /appeals (appeals.file + result.gate:APPEAL_FILING), PUT /appeals/{id}/review and
 * POST /appeals/{id}/submit-report (appeals.review), POST /appeals/{id}/decide (appeals.decide); plus the reads the screens need
 * (list, one appeal, the subjects an enrollment can appeal, the branch report). A foreign branch's appeal is a 404 (BranchScope);
 * no endpoint accepts a result or a mark value.
 */
class AppealController extends Controller
{
    public function __construct(
        private readonly AppealService $appeals,
        private readonly AppealPresenter $presenter,
        private readonly ReleaseScopeResolver $scope,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer'],
            'round' => ['required', 'string', Rule::in(AppealService::APPEALABLE_ROUNDS)],
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer', 'distinct', 'exists:subjects,id'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'subject_ids.required' => 'اختر مقرراً واحداً على الأقل.', 'subject_ids.min' => 'اختر مقرراً واحداً على الأقل.',
            'subject_ids.*.exists' => 'مقرر غير موجود.', 'round.in' => 'الطعن متاح لنتائج الدور الأول والدور الثاني فقط.',
            'reason.required' => 'أسباب الطعن مطلوبة.', 'reason.min' => 'أسباب الطعن 5 أحرف على الأقل.',
        ]);

        $enrollment = StudentEnrollment::findOrFail((int) $data['enrollment_id']); // BranchScope: a foreign enrollment is a 404
        ResultSectionScope::assertVisible($request->user(), (int) $enrollment->id);
        $appeal = $this->appeals->file($request->user(), $enrollment, $data['round'], $data['subject_ids'], $data['reason']);

        return $this->ok('قُدِّم الطعن برقم ' . $appeal->appeal_number . '.', $this->presenter->one($appeal), 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(Appeal::STATUSES)], 'round' => ['nullable', Rule::in(AppealService::APPEALABLE_ROUNDS)],
            'year' => ['nullable', 'integer'], 'branch' => ['nullable', 'integer'], 'enrollment_id' => ['nullable', 'integer'],
        ]);

        return $this->ok('', ['rows' => $this->presenter->many($this->listing($request, $data))]);
    }

    /** @param  array<string, mixed>  $data */
    public function listing(Request $request, array $data): \Illuminate\Support\Collection
    {
        $branchId = isset($data['branch']) ? $this->scope->branchFor($request->user(), $data['branch']) : null; // a foreign branch is a 404

        $query = Appeal::query()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(! empty($data['round']), fn ($q) => $q->where('round', $data['round']))
            ->when(! empty($data['enrollment_id']), fn ($q) => $q->where('enrollment_id', $data['enrollment_id']))
            ->when(! empty($data['year']), fn ($q) => $q->whereIn('enrollment_id', StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $data['year'])->select('id')))
            ->orderByDesc('id')->limit(500);
        ResultSectionScope::limit($query, $request->user(), 'enrollment_id');

        return $query->get();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $appeal = Appeal::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $appeal);

        return $this->ok('', $this->presenter->one($appeal));
    }

    public function eligible(Request $request): JsonResponse
    {
        $data = $request->validate(['enrollment_id' => ['required', 'integer'], 'round' => ['required', Rule::in(AppealService::APPEALABLE_ROUNDS)]]);
        $enrollment = StudentEnrollment::findOrFail((int) $data['enrollment_id']);
        ResultSectionScope::assertVisible($request->user(), (int) $enrollment->id);
        $info = $this->appeals->eligible($enrollment, $data['round']);
        $names = \App\Models\Subject::query()->whereIn('id', array_column($info['subjects'], 'id'))->get()->keyBy('id');
        $info['subjects'] = array_map(fn (array $s) => $s + [
            'name' => $names[$s['id']]?->nameIn((int) $enrollment->academic_year_id),
            'outcome_label' => \App\Services\Results\ResultLabels::subjectOutcome($s['outcome']),
        ], $info['subjects']);

        return $this->ok('', $info);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $appeal = Appeal::findOrFail($id); // a foreign appeal is a 404 before the input is looked at
        ResultSectionScope::assertModelVisible($request->user(), $appeal);
        $data = $request->validate([
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
            'subjects' => ['required', 'array', 'min:1'],
            'subjects.*.subject_id' => ['required', 'integer'],
            'subjects.*.inside_paper_value' => ['nullable', 'numeric', 'min:0'],
            'subjects.*.outside_paper_value' => ['nullable', 'numeric', 'min:0'],
            'subjects.*.teacher_sheet_value' => ['nullable', 'numeric', 'min:0'],
            'subjects.*.review_outcome' => ['required', Rule::in([AppealSubject::REVIEW_CONFIRMED, AppealSubject::REVIEW_CORRECTION])],
            'subjects.*.mark_id' => ['nullable', 'integer'],
            'subjects.*.corrected_value' => ['nullable', 'numeric', 'min:0'],
        ], [
            'notes.required' => 'ملاحظات المراجعة مطلوبة.', 'notes.min' => 'ملاحظات المراجعة 5 أحرف على الأقل.',
            'subjects.required' => 'أدخل نتيجة مراجعة مقرر واحد على الأقل.', 'subjects.min' => 'أدخل نتيجة مراجعة مقرر واحد على الأقل.',
            'subjects.*.review_outcome.required' => 'حدّد نتيجة مراجعة كل مقرر.', 'subjects.*.review_outcome.in' => 'نتيجة المراجعة تكون: الدرجة صحيحة أو تصحيح الدرجة.',
        ]);

        $appeal = $this->appeals->review($request->user(), $appeal, $data['subjects'], $data['notes']);

        return $this->ok('حُفظت مراجعة الطعن.', $this->presenter->one($appeal));
    }

    public function submitReport(Request $request, int $id): JsonResponse
    {
        $appeal = Appeal::findOrFail($id); // a foreign appeal is a 404 before the upload is looked at
        ResultSectionScope::assertModelVisible($request->user(), $appeal);
        $data = $request->validate([
            'report' => ['required', 'file', 'max:10240'],
            'branch_report' => ['required', 'string', 'min:5', 'max:5000'],
        ], [
            'report.required' => 'ملف التقرير المفصل مطلوب.', 'report.file' => 'ملف التقرير غير صالح.', 'report.max' => 'حجم الملف يتجاوز الحد الأقصى المسموح به (10 ميغابايت).',
            'branch_report.required' => 'نص تقرير الفرع مطلوب.', 'branch_report.min' => 'نص تقرير الفرع 5 أحرف على الأقل.',
        ]);

        $appeal = $this->appeals->submitReport($request->user(), $appeal, $request->file('report'), $data['branch_report']);

        return $this->ok('رُفع التقرير وأُحيل الطعن إلى الإدارة العامة.', $this->presenter->one($appeal));
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $appeal = Appeal::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $appeal);
        $data = $request->validate([
            'decision' => ['required', Rule::in([AppealSubject::REVIEW_CONFIRMED, AppealSubject::REVIEW_CORRECTION])],
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], ['decision.required' => 'حدّد القرار.', 'decision.in' => 'القرار يكون: تثبيت النتيجة أو تصحيح الدرجات.', 'notes.required' => 'مبررات القرار مطلوبة.', 'notes.min' => 'مبررات القرار 5 أحرف على الأقل.']);

        $appeal = $this->appeals->decide($request->user(), $appeal, $data['decision'], $data['notes']);

        return $this->ok($data['decision'] === AppealSubject::REVIEW_CORRECTION
            ? 'تم البت في الطعن وفُتحت طلبات تصحيح الدرجات؛ تُحتسب النتيجة عند اكتمال التصحيح.'
            : 'تم البت في الطعن وتثبيت النتيجة.', $this->presenter->one($appeal));
    }

    /** The branch report: decrypted from the private vault for staff only, never through a public URL. */
    public function report(Request $request, int $id): Response
    {
        $appeal = Appeal::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $appeal);
        $bytes = $appeal->report_file_path === null ? null : app(SecureFileVaultService::class)->retrieveDecrypted($appeal->report_file_path);
        abort_if($bytes === null, 404, 'لا يوجد تقرير مرفوع لهذا الطعن.');

        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$appeal->report_file_mime] ?? 'bin';

        return response($bytes, 200, [
            'Content-Type' => $appeal->report_file_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="appeal-' . $appeal->appeal_number . '.' . $ext . '"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return AppealLabels::statuses();
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
