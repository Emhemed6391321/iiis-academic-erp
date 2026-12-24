<?php

namespace App\Http\Controllers\Books;

use App\Models\AcademicYear;
use App\Models\Books\BookHandout;
use App\Models\StudyYear;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Handing books to the students of a study year, and the sheet they sign. */
class StudentBooksController extends BooksController
{
    public function index(Request $request): View
    {
        return view('books.students', $this->register($request) + [
            'branches' => $this->branches($request),
            'levels' => StudyYear::query()->orderBy('level_order')->get(['id', 'name']),
            'years' => AcademicYear::query()->selectable()->orderByDesc('id')->get(['id', 'name']),
            'balances' => $this->store->balances(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        ['branch' => $branch, 'year' => $year, 'level' => $level] = $this->scope($request);
        // one field: a full register is more boxes than PHP accepts in one form (max_input_vars), and the rest would be dropped silently
        $picks = $request->validate(['picks' => ['required', 'string', 'max:200000']], ['picks.required' => 'لم تؤشر على أي كتاب.'])['picks'];
        $pairs = [];
        foreach (explode(',', $picks) as $pick) {
            if (! preg_match('/^(\d{1,12}):(\d{1,12})$/', $pick, $m)) {
                throw ValidationException::withMessages(['picks' => 'تعذرت قراءة التأشير. حدّث الصفحة وأعد المحاولة.']);
            }
            $pairs[] = [(int) $m[1], (int) $m[2]];
        }
        $count = $this->store->handOut($branch->id, $year, $level->id, $pairs, $request->user());

        return $this->back($branch->id, $year->id, $level->id, $count === 0 ? 'هذه الكتب مسلّمة من قبل.' : "سُجل التسليم، عدد النسخ: {$count}. اطبع كشف الاستلام للتوقيع.");
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $handout = BookHandout::query()->with('book.subject')->findOrFail($id);
        $user = $request->user();
        abort_unless($user->hasGlobalAccessScope() || $handout->branch_id === (int) $user->branch_id, 404);
        $reason = $request->validate(['cancel_reason' => ['required', 'string', 'min:5', 'max:200']], [], ['cancel_reason' => 'سبب الإلغاء'])['cancel_reason'];
        $this->store->cancelHandout($handout, $reason, $user);

        return $this->back($handout->branch_id, (int) $handout->academic_year_id, (int) $handout->book->subject->study_year_id, 'أُلغي التسليم وعادت النسخة إلى رصيد الفرع.');
    }

    public function print(Request $request): View
    {
        $data = $this->register($request);

        return view('books.print.students', $data + ['p' => $this->sheet($request, 'كشف استلام الكتب المدرسية', $data['branch']?->id, [], true)]);
    }

    private function back(int $branchId, int $yearId, int $levelId, string $notice): RedirectResponse|JsonResponse
    {
        return $this->done('books.students', ['branch_id' => $branchId, 'year_id' => $yearId, 'level_id' => $levelId], $notice);
    }

    private function register(Request $request): array
    {
        $scope = $this->scope($request);
        $students = $this->store->students($request->user(), $scope['branch']->id, $scope['year']->id, $scope['level']->id);

        return $scope + ['students' => $students, 'books' => $this->store->books($scope['level']->id), 'holdings' => $this->store->holdings($students, $scope['year']->id)];
    }

    /** @return array{branch: \App\Models\Branch, year: AcademicYear, level: StudyYear} */
    private function scope(Request $request): array
    {
        $data = $request->validate(['year_id' => ['nullable', 'integer', 'exists:academic_years,id'], 'level_id' => ['nullable', 'integer', 'exists:study_years,id']], [], ['year_id' => 'العام الدراسي', 'level_id' => 'السنة الدراسية']);

        return [
            'branch' => $this->branch($request) ?? abort(404),
            'year' => TeacherAccess::year($data['year_id'] ?? null),
            'level' => StudyYear::query()->when($data['level_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->orderBy('level_order')->firstOrFail(),
        ];
    }
}
