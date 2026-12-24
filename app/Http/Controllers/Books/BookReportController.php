<?php

namespace App\Http\Controllers\Books;

use App\Models\StudyYear;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Three reports, each a plain table shown on the page and printed as it is. */
class BookReportController extends BooksController
{
    private const REPORTS = ['branches' => 'أرصدة الفروع', 'missing' => 'طلبة لم يستلموا', 'shortage' => 'النقص'];

    public function index(Request $request): View
    {
        return view('books.reports', $this->report($request) + ['branches' => $this->branches($request), 'levels' => StudyYear::query()->orderBy('level_order')->get(['id', 'name'])]);
    }

    public function print(Request $request): View
    {
        $report = $this->report($request);

        return view('books.print.report', $report + ['p' => $this->sheet($request, $report['title'], $report['branch']?->id, [], $report['key'] === 'branches')]);
    }

    private function report(Request $request): array
    {
        $tabs = $request->user()->hasGlobalAccessScope() ? self::REPORTS : array_diff_key(self::REPORTS, ['branches' => 1]);
        $data = $request->validate([
            'report' => ['nullable', 'in:' . implode(',', array_keys($tabs))], 'level_id' => ['nullable', 'integer', 'exists:study_years,id'], 'next' => ['nullable', 'boolean'],
        ], [], ['report' => 'التقرير', 'level_id' => 'السنة الدراسية']);
        $key = $data['report'] ?? array_key_first($tabs);
        $year = TeacherAccess::year();
        $level = StudyYear::query()->when($data['level_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->orderBy('level_order')->firstOrFail();
        $next = (bool) ($data['next'] ?? false);
        $branch = $key === 'branches' ? null : $this->branch($request, required: $key === 'missing');

        [$title, $columns, $rows] = match ($key) {
            'branches' => $this->branchBalances($request, $level),
            'missing' => $this->missing($request, $branch?->id ?? abort(404), $year->id, $level),
            'shortage' => $this->shortageTable($year->id, $branch?->id, $next),
        };

        return compact('tabs', 'key', 'year', 'level', 'next', 'branch', 'title', 'columns', 'rows');
    }

    /** @return array{0: string, 1: list<string>, 2: list<list<string|int>>} */
    private function branchBalances(Request $request, StudyYear $level): array
    {
        $books = $this->store->books($level->id);
        $balances = $this->store->balances();
        $row = fn (string $name, int $store) => [$name, ...$books->map(fn ($b) => $balances[$b->id][$store] ?? 0)->all()];
        $rows = $this->branches($request)->map(fn ($b) => $row($b->name, $b->id))->prepend($row('المخزن المركزي', 0))->all();

        return ['أرصدة الكتب في الفروع - ' . $level->name, ['المخزن', ...$books->pluck('title')->all()], $rows];
    }

    private function missing(Request $request, int $branchId, int $yearId, StudyYear $level): array
    {
        $books = $this->store->books($level->id);
        $students = $this->store->students($request->user(), $branchId, $yearId, $level->id);
        $holdings = $this->store->holdings($students, $yearId);
        $rows = [];
        foreach ($students as $enrollment) {
            $missing = $books->reject(fn ($b) => isset($holdings[$enrollment->student_id][$b->id]));
            if ($missing->isNotEmpty()) {
                $rows[] = [$enrollment->student->full_name, (string) $enrollment->student->academic_number, $missing->count(), $missing->count() === $books->count() ? 'كل الكتب' : $missing->pluck('title')->implode('، ')];
            }
        }

        return ['طلبة لم يستلموا كتبهم - ' . $level->name, ['الطالب', 'رقم القيد', 'العدد', 'الكتب الناقصة'], $rows];
    }

    private function shortageTable(int $yearId, ?int $branchId, bool $next): array
    {
        $all = $branchId === null;
        $rows = $this->store->shortage($yearId, $branchId, $next)->map(fn ($r) => [
            $r['book']->title, $r['book']->subject->studyYear->name, $r['need'], $r['stock'], $r['short'], ...($all ? [$r['central'], $r['print']] : []),
        ])->all();

        return [
            $next ? 'نقص الكتب لعام دراسي جديد' : 'نقص الكتب للعام الحالي',
            ['الكتاب', 'السنة', 'طلبة يحتاجونه', $all ? 'لدى الفروع' : 'لدى الفرع', $all ? 'نقص الفروع' : 'النقص', ...($all ? ['المخزن المركزي', 'المطلوب طباعته'] : [])],
            $rows,
        ];
    }
}
