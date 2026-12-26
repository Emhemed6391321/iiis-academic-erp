<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherVisit;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\SecureFileVaultService;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use App\Support\Database\BusyRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The reports of the technical and field supervision: list, record, read, print, cancel. */
class VisitController extends Controller
{
    public function __construct(private readonly SecureFileVaultService $vault, private readonly AuditLedger $audit) {}

    public function index(Request $request): View
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'teacher_id' => ['nullable', 'integer'], 'kind' => ['nullable', Rule::in(array_keys(config('teachers.visit_kinds')))]], [], ['branch_id' => 'الفرع', 'teacher_id' => 'المعلم', 'kind' => 'النوع']);
        $user = $request->user();

        return view('teachers.visits', [
            'visits' => TeacherVisit::query()->seenBy($user)->with(['branch:id,name', 'teacher:id,full_name'])
                ->when($data['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
                ->when($data['teacher_id'] ?? null, fn ($q, $v) => $q->where('teacher_id', $v))
                ->when($data['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
                ->orderByDesc('visit_date')->orderByDesc('id')->paginate(50)->withQueryString(),
            'branches' => $user->hasGlobalAccessScope() ? TeacherAccess::branches($user) : collect(),
            'teacher' => filled($data['teacher_id'] ?? null) ? Teacher::query()->findOrFail($data['teacher_id']) : null,
            'filters' => $data,
        ]);
    }

    /** The branch comes first: the list of teachers is that branch's. */
    public function form(Request $request): View
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'teacher_id' => ['nullable', 'integer']], [], ['branch_id' => 'الفرع', 'teacher_id' => 'المعلم']);
        $user = $request->user();
        $branchId = TeacherAccess::branchFilter($user, $data['branch_id'] ?? null);

        return view('teachers.visit_form', [
            'branches' => TeacherAccess::branches($user),
            'branchId' => $branchId,
            'teachers' => $branchId === null ? collect() : Teacher::query()->workingIn($branchId)->orderBy('full_name')->get(['id', 'full_name', 'file_number']),
            'teacherId' => (int) ($data['teacher_id'] ?? 0),
        ]);
    }

    public function save(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $branchId = TeacherAccess::requireBranch($user, $request->input('branch_id'));
        $technical = $request->input('kind') === TeacherVisit::TECHNICAL;
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(config('teachers.visit_kinds')))],
            'teacher_id' => [Rule::requiredIf($technical), 'nullable', 'integer'],
            'visit_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:today'],
            'supervisor_name' => ['required', 'string', 'max:150'],
            'topic' => ['nullable', 'string', 'max:200'],
            'rating' => [Rule::requiredIf($technical), 'nullable', Rule::in(array_keys(config('teachers.visit_ratings')))],
            'findings' => ['required', 'string', 'max:5000'],
            'recommendations' => ['nullable', 'string', 'max:5000'],
            'file' => ['nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ], [
            'teacher_id.required' => 'اختر المعلم.', 'rating.required' => 'اختر التقدير.', 'visit_date.before_or_equal' => 'تاريخ الزيارة لم يأتِ بعد.',
            'file.uploaded' => 'لم يصل الملف. الحد 10 ميغابايت.', 'file.max' => 'حجم الملف أكبر من 10 ميغابايت.', 'file.mimetypes' => 'الملف يكون PDF أو صورة.',
        ], ['kind' => 'النوع', 'teacher_id' => 'المعلم', 'visit_date' => 'تاريخ الزيارة', 'supervisor_name' => 'اسم الموجه', 'topic' => 'الموضوع', 'rating' => 'التقدير', 'findings' => 'الملاحظات', 'recommendations' => 'التوصيات', 'file' => 'الملف']);
        if (! $technical) {
            $data['teacher_id'] = $data['rating'] = null;
        } elseif (! Teacher::query()->workingIn($branchId)->whereKey($data['teacher_id'])->exists()) {
            throw ValidationException::withMessages(['teacher_id' => 'هذا المعلم لا يعمل في الفرع المختار.']);
        }
        $file = $request->file('file');
        unset($data['file']);
        if ($file !== null) {
            $stored = $this->vault->storeSecure($file, 'teachers/visits', $branchId);
            if (! $stored['success']) {
                throw ValidationException::withMessages(['file' => $stored['error']]);
            }
            $data += ['file_path' => $stored['path'], 'file_mime' => $stored['mime']];
        }
        try {
            $visit = BusyRetry::run(fn () => DB::transaction(function () use ($data, $branchId, $user) {
                $visit = TeacherVisit::create($data + ['branch_id' => $branchId, 'created_by' => $user->id]);
                $this->record('TEACHER_VISIT_RECORDED', $visit, $user, 'تسجيل تقرير ' . $visit->kindLabel(), new: ['kind' => $visit->kind, 'teacher_id' => $visit->teacher_id, 'visit_date' => $data['visit_date'], 'rating' => $visit->rating]);

                return $visit;
            }));
        } catch (\Throwable $e) {
            $this->vault->discard([$data['file_path'] ?? null]);
            throw $e;
        }

        return $this->done($request, "/teachers/visits/{$visit->id}", 'حُفظ التقرير.');
    }

    public function show(Request $request, int $id): View
    {
        return view('teachers.visit', ['visit' => $this->visit($request, $id)]);
    }

    public function print(Request $request, int $id): View
    {
        $visit = $this->visit($request, $id);

        $sheet = TeacherSheet::payload($request->user(), 'تقرير ' . $visit->kindLabel(), (int) $visit->branch_id, ['visit' => $visit]);
        array_unshift($sheet['signatories'], ['title' => 'الموجه', 'name' => $visit->supervisor_name]);

        return view('teachers.print.visit', ['p' => $sheet]);
    }

    public function file(Request $request, int $id): Response
    {
        $visit = $this->visit($request, $id);
        $content = $visit->file_path === null ? null : $this->vault->retrieveDecrypted($visit->file_path);
        abort_if($content === null, 404, 'الملف غير موجود.');
        $this->record('SECURE_FILE_ACCESSED', $visit, $request->user(), 'فتح ملف تقرير ' . $visit->kindLabel());

        return new Response($content, 200, ['Content-Type' => $visit->file_mime, 'Content-Disposition' => "inline; filename=\"visit-{$id}\"", 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function cancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $visit = $this->visit($request, $id);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [], ['reason' => 'السبب'])['reason'];
        $user = $request->user();
        BusyRetry::run(fn () => DB::transaction(function () use ($visit, $reason, $user) {
            $changed = TeacherVisit::query()->whereKey($visit->id)->whereNull('cancelled_at')->update(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            if ($changed === 0) {
                throw ValidationException::withMessages(['reason' => 'أُلغي هذا التقرير من قبل.']);
            }
            $this->record('TEACHER_VISIT_CANCELLED', $visit, $user, 'إلغاء تقرير ' . $visit->kindLabel(), reason: $reason);
        }));

        return $this->done($request, "/teachers/visits/{$id}", 'أُلغي التقرير.');
    }

    private function visit(Request $request, int $id): TeacherVisit
    {
        return TeacherVisit::query()->seenBy($request->user())->with(['branch', 'teacher', 'creator', 'canceller'])->findOrFail($id);
    }

    /** The pages send their forms with fetch (books/_messages). */
    private function done(Request $request, string $url, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }

    private function record(string $event, TeacherVisit $visit, User $user, string $description, ?array $new = null, ?string $reason = null): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: 'teacher_visit', entityId: $visit->id, new: $new, reason: $reason, actorId: (int) $user->id, branchId: (int) $visit->branch_id, description: $description));
    }
}
