<?php

namespace App\Http\Controllers\Books;

use App\Models\Books\BookIssue;
use App\Models\Books\BookMovement;
use App\Models\Books\Textbook;
use App\Models\Subject;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Balances, the card of a book, the list of books, supply and stocktaking. */
class StoreController extends BooksController
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $year = TeacherAccess::year();

        return view('books.index', [
            'branch' => $user->hasGlobalAccessScope() ? null : $this->branch($request),
            'books' => $this->store->books(all: true),
            'balances' => $this->store->balances(),
            'onTheWay' => $this->store->onTheWay(),
            'held' => $this->store->held($year->id),
            'year' => $year,
            'waiting' => BookIssue::query()->where('status', BookIssue::PENDING)->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->where('branch_id', $user->branch_id ?? -1))->count(),
        ]);
    }

    public function movements(Request $request): View
    {
        $data = $request->validate(['book_id' => ['nullable', 'integer']], [], ['book_id' => 'الكتاب']);
        $books = $this->store->books(all: true);
        $book = filled($data['book_id'] ?? null) ? ($books->firstWhere('id', (int) $data['book_id']) ?? abort(404)) : $books->first();
        $branch = $this->branch($request, required: false);
        $balance = 0;
        $rows = $book === null ? collect() : BookMovement::query()->with('creator')->where('textbook_id', $book->id)->where('branch_id', $branch?->id)->orderBy('id')->get()
            ->map(function (BookMovement $m) use (&$balance) {
                return ['row' => $m, 'balance' => $balance += $m->quantity];
            })->reverse();

        return view('books.movements', ['books' => $books, 'book' => $book, 'branch' => $branch, 'branches' => $this->branches($request), 'rows' => $rows]);
    }

    public function titles(Request $request): View
    {
        $this->assertCentral($request);

        return view('books.titles', [
            'books' => $this->store->books(all: true),
            'subjects' => Subject::query()->active()->with('studyYear')->where('kind', Subject::KIND_CURRENT)->get()->sortBy(fn ($s) => [$s->studyYear->level_order, $s->official_code])->values(),
        ]);
    }

    public function saveTitle(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        $this->assertCentral($request);
        $book = $id === null ? null : Textbook::query()->findOrFail($id);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where('kind', Subject::KIND_CURRENT)],
        ], [], ['title' => 'عنوان الكتاب', 'subject_id' => 'المقرر']);
        $this->store->saveBook(['title' => trim($data['title']), 'subject_id' => (int) $data['subject_id'], 'is_active' => $id === null || $request->boolean('is_active')], $request->user(), $book);

        return $this->done('books.titles', [], $id === null ? 'أضيف الكتاب.' : 'حُفظ التعديل.');
    }

    public function addCurriculumBooks(Request $request): RedirectResponse|JsonResponse
    {
        $this->assertCentral($request);
        $added = $this->store->addCurriculumBooks($request->user());

        return $this->done('books.titles', [], $added === 0 ? 'لكل مقرر كتاب في القائمة.' : "أضيفت كتب المنهج: {$added}.");
    }

    public function supplyForm(Request $request): View
    {
        $this->assertCentral($request);

        return view('books.supply', ['books' => $this->store->books(), 'balances' => $this->store->balances()]);
    }

    public function supply(Request $request): RedirectResponse|JsonResponse
    {
        $this->assertCentral($request);
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:300']], [], ['note' => 'المورّد ورقم الإيصال'])['note'];
        $quantities = $this->quantities($request);
        $this->store->supply($quantities, $note, $request->user());

        return $this->done('books.home', [], 'سُجل التوريد، عدد النسخ: ' . array_sum($quantities) . '.');
    }

    public function countForm(Request $request): View
    {
        [$branch, $central] = $this->countedStore($request);

        return view('books.count', [
            'books' => $this->store->books(all: true), 'balances' => $this->store->balances(), 'branch' => $branch,
            'central' => $central, 'branches' => $request->user()->hasPermission('books.branch') ? $this->branches($request) : collect(),
        ]);
    }

    public function count(Request $request): RedirectResponse|JsonResponse
    {
        [$branch] = $this->countedStore($request);
        $data = $request->validate([
            'counted' => ['required', 'array'], 'counted.*' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'seen' => ['required', 'array'], 'seen.*' => ['required', 'integer'], 'reason' => ['nullable', 'array'], 'reason.*' => ['nullable', 'string', 'max:300'],
        ], ['counted.*.integer' => 'العدد يُكتب رقماً صحيحاً.', 'counted.*.min' => 'العدد لا يكون سالباً.', 'reason.*.max' => 'السبب طويل (الحد :max حرفاً).']);
        $rows = [];
        foreach (array_filter($data['counted'], fn ($n) => $n !== null) as $bookId => $counted) {
            $rows[(int) $bookId] = ['counted' => (int) $counted, 'seen' => (int) ($data['seen'][$bookId] ?? -1), 'reason' => $data['reason'][$bookId] ?? null];
        }
        $changed = $this->store->count($branch?->id, $rows, $request->user());

        return $this->done('books.count', array_filter(['branch_id' => $branch?->id]), 'حُفظ الجرد، عدد الكتب: ' . count($rows) . '. ' . ($changed === 0 ? 'كل الأعداد مطابقة.' : "الكتب التي عُدّل رصيدها: {$changed}."));
    }

    /** @return array{0: ?\App\Models\Branch, 1: bool} the store to count (null = central) and whether this user keeps the central store */
    private function countedStore(Request $request): array
    {
        $user = $request->user();
        $central = self::keepsCentral($user);
        $branch = $this->branch($request, required: ! $central);
        abort_unless($branch === null ? $central : $user->hasPermission('books.branch'), 403, 'ليس لديك صلاحية جرد هذا المخزن.');

        return [$branch, $central];
    }
}
