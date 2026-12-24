<?php

namespace App\Services\Books;

use App\Models\AcademicYear;
use App\Models\Books\BookHandout;
use App\Models\Books\BookIssue;
use App\Models\Books\BookMovement;
use App\Models\Books\Textbook;
use App\Models\Branch;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Marks\SectionScope;
use App\Support\Database\BusyRetry;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The paper textbook store (feature 012). A store is the central one (branch null) or a branch's own; its balance is the sum of its
 * movements and never goes below zero. Copies on the way to a branch are in neither store until the branch confirms them.
 */
class BookStore
{
    public function __construct(private readonly AuditLedger $audit) {}

    // ------------------------------------------------------------------ reads

    /** Active books in the order of the curriculum. @return Collection<int, Textbook> */
    public function books(?int $levelId = null, bool $all = false): Collection
    {
        return Textbook::query()->with('subject.studyYear')->when(! $all, fn ($q) => $q->where('is_active', true))->get()
            ->when($levelId, fn ($books) => $books->filter(fn (Textbook $b) => (int) $b->subject->study_year_id === $levelId))
            ->sortBy(fn (Textbook $b) => [$b->subject->studyYear->level_order, $b->subject->official_code ?? PHP_INT_MAX, $b->id])->values();
    }

    /** @return array<int, array<int, int>> [book id][branch id, 0 = the central store] => copies */
    public function balances(): array
    {
        return $this->matrix(DB::table('textbook_movements')->selectRaw('textbook_id, coalesce(branch_id, 0) as branch, sum(quantity) as n')->groupBy('textbook_id', 'branch')->get());
    }

    /** Copies sent and not confirmed yet. @return array<int, array<int, int>> [book id][branch id] => copies */
    public function onTheWay(): array
    {
        return $this->matrix(DB::table('textbook_issue_items as i')->join('textbook_issues as s', 's.id', '=', 'i.textbook_issue_id')
            ->where('s.status', BookIssue::PENDING)->selectRaw('i.textbook_id, s.branch_id as branch, sum(i.quantity) as n')->groupBy('i.textbook_id', 's.branch_id')->get());
    }

    /** Enrolled students who hold the book this year, by the branch they are enrolled in now. @return array<int, array<int, int>> */
    public function held(int $yearId): array
    {
        return $this->matrix(DB::table('textbook_handouts as h')
            ->join('student_enrollments as e', fn ($j) => $j->on('e.student_id', '=', 'h.student_id')->on('e.academic_year_id', '=', 'h.academic_year_id'))
            ->join('textbooks as t', 't.id', '=', 'h.textbook_id')->join('subjects as s', fn ($j) => $j->on('s.id', '=', 't.subject_id')->on('s.study_year_id', '=', 'e.study_year_id'))
            ->where('h.academic_year_id', $yearId)->where('h.active_slot', 1)->where('e.annual_status', 'ENROLLED')->whereNull('e.voided_at')
            ->selectRaw('h.textbook_id, e.branch_id as branch, count(*) as n')->groupBy('h.textbook_id', 'e.branch_id')->get());
    }

    /** @return Collection<int, StudentEnrollment> the enrolled students of a study year of the branch, by name */
    public function students(User $user, int $branchId, int $yearId, int $levelId): Collection
    {
        $rows = StudentEnrollment::query()->active()->with('student')->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('study_year_id', $levelId)->get();

        return SectionScope::onlyMine($rows, $user)->filter(fn ($e) => $e->student !== null)->sortBy(fn ($e) => $e->student->full_name)->values();
    }

    /** @return array<int, array<int, BookHandout>> [student id][book id]; a copy received in another branch counts */
    public function holdings(Collection $enrollments, int $yearId): array
    {
        $out = [];
        foreach ($enrollments->pluck('student_id')->chunk(500) as $ids) {
            foreach (BookHandout::query()->where('academic_year_id', $yearId)->where('active_slot', 1)->whereIn('student_id', $ids)->get() as $row) {
                $out[$row->student_id][$row->textbook_id] = $row;
            }
        }

        return $out;
    }

    /**
     * What each book is short of. $nextYear counts every student of today as if none had received a copy: the estimate for a new year.
     * A branch's surplus does not cover another branch: the central store covers what the branches are short of, the rest is printed.
     *
     * @return Collection<int, array{book: Textbook, need: int, stock: int, short: int, central: int, print: int}>
     */
    public function shortage(int $yearId, ?int $branchId = null, bool $nextYear = false): Collection
    {
        $students = StudentEnrollment::withoutGlobalScopes()->active()->where('academic_year_id', $yearId)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('study_year_id, branch_id, count(*) as n')->groupBy('study_year_id', 'branch_id')->toBase()->get()->groupBy('study_year_id');
        $held = $nextYear ? [] : $this->held($yearId);
        $balances = $this->balances();
        $onTheWay = $this->onTheWay();

        return $this->books()->map(function (Textbook $book) use ($students, $held, $balances, $onTheWay) {
            $row = ['book' => $book, 'need' => 0, 'stock' => 0, 'short' => 0, 'central' => $balances[$book->id][0] ?? 0];
            foreach ($students[$book->subject->study_year_id] ?? [] as $group) {
                $need = $group->n - ($held[$book->id][$group->branch_id] ?? 0);
                $stock = ($balances[$book->id][$group->branch_id] ?? 0) + ($onTheWay[$book->id][$group->branch_id] ?? 0);
                $row['need'] += $need;
                $row['stock'] += $stock;
                $row['short'] += max(0, $need - $stock);
            }

            return $row + ['print' => max(0, $row['short'] - $row['central'])];
        });
    }

    // ------------------------------------------------------------------ writes

    /** @param array{title: string, subject_id: int, is_active: bool} $data */
    public function saveBook(array $data, User $user, ?Textbook $book = null): Textbook
    {
        return $this->write(function () use ($data, $user, $book) {
            $book ??= new Textbook;
            if ($book->exists && (int) $data['subject_id'] !== $book->subject_id && BookMovement::query()->where('textbook_id', $book->id)->exists()) {
                $this->refuse('للكتاب حركات في المخزن، فلا يتغير مقرره. أوقفه وأضف كتاباً جديداً.');
            }
            if (Textbook::query()->where('subject_id', $data['subject_id'])->where('title', $data['title'])->when($book->exists, fn ($q) => $q->whereKeyNot($book->id))->exists()) {
                $this->refuse('في القائمة كتاب بهذا العنوان للمقرر نفسه.');
            }
            $old = $book->exists ? $book->only(['title', 'subject_id', 'is_active']) : null;
            $book->fill($data)->save();
            $this->record('BOOK_SAVED', 'textbook', $book->id, $user, null, 'حفظ كتاب: ' . $book->title, $old, $book->only(['title', 'subject_id', 'is_active']));

            return $book;
        });
    }

    /** One book, named after its subject, for every subject of the curriculum that has none. Returns how many were added. */
    public function addCurriculumBooks(User $user): int
    {
        return $this->write(function () use ($user) {
            $subjects = Subject::query()->active()->where('kind', Subject::KIND_CURRENT)->whereNotIn('id', Textbook::query()->select('subject_id'))->get();
            foreach ($subjects as $subject) {
                Textbook::create(['title' => $subject->default_name, 'subject_id' => $subject->id]);
            }
            if ($subjects->isNotEmpty()) {
                $this->record('BOOK_SAVED', 'textbook', null, $user, null, "إضافة كتب المنهج: {$subjects->count()}", null, ['subjects' => $subjects->pluck('id')->all()]);
            }

            return $subjects->count();
        });
    }

    /** @param array<int, int> $quantities book id => copies that arrived from the printer */
    public function supply(array $quantities, string $note, User $user): void
    {
        $this->write(function () use ($quantities, $note, $user) {
            $this->knownBooks($quantities);
            foreach ($quantities as $bookId => $quantity) {
                $this->move($bookId, null, 'SUPPLY', $quantity, $user, $note);
            }
            $this->record('BOOKS_SUPPLIED', 'textbook', null, $user, null, 'توريد كتب إلى المخزن المركزي: ' . $note, null, ['quantities' => $quantities]);
        });
    }

    /** @param array<int, int> $quantities book id => copies to send */
    public function issue(int $branchId, array $quantities, ?string $notes, User $user): BookIssue
    {
        return $this->write(function () use ($branchId, $quantities, $notes, $user) {
            $books = $this->knownBooks($quantities);
            $this->assertAvailable($quantities, null, $books);
            $issue = BookIssue::create(['branch_id' => $branchId, 'status' => BookIssue::PENDING, 'notes' => $notes, 'created_by' => $user->id]);
            foreach ($quantities as $bookId => $quantity) {
                $issue->items()->create(['textbook_id' => $bookId, 'quantity' => $quantity]);
                $this->move($bookId, null, 'ISSUE', -$quantity, $user, $issue->number . ' - ' . $issue->branch->name, $issue);
            }
            $this->record('BOOKS_ISSUED', 'textbook_issue', $issue->id, $user, $branchId, "إذن صرف كتب {$issue->number}", null, ['quantities' => $quantities]);

            return $issue;
        });
    }

    /**
     * @param  array<int, int>  $received  book id => copies that arrived
     * @param  array<int, ?string>  $reasons  book id => why fewer arrived than were sent
     */
    public function receive(int $issueId, array $received, array $reasons, User $user): void
    {
        $this->write(function () use ($issueId, $received, $reasons, $user) {
            $issue = $this->pending($issueId);
            foreach ($issue->items as $item) {
                $arrived = $received[$item->textbook_id] ?? $this->refuse("اكتب عدد ما وصل من «{$item->book->title}».");
                $reason = trim((string) ($reasons[$item->textbook_id] ?? ''));
                if ($arrived > $item->quantity) {
                    $this->refuse("المصروف من «{$item->book->title}» هو {$item->quantity} نسخة. إن وصل أكثر فراجع المخزن المركزي ليصحح الإذن.");
                }
                if ($arrived < $item->quantity && mb_strlen($reason) < 3) {
                    $this->refuse("اكتب سبب نقص «{$item->book->title}».");
                }
                $item->update(['received_quantity' => $arrived, 'difference_reason' => $arrived < $item->quantity ? $reason : null]);
                if ($arrived > 0) {
                    $this->move($item->textbook_id, $issue->branch_id, 'RECEIVE', $arrived, $user, $issue->number, $issue);
                }
            }
            $issue->update(['status' => BookIssue::RECEIVED, 'received_by' => $user->id, 'received_at' => now()]);
            $this->record('BOOK_ISSUE_RECEIVED', 'textbook_issue', $issue->id, $user, $issue->branch_id, "تأكيد استلام الكتب بالإذن {$issue->number}",
                ['quantities' => $issue->items->pluck('quantity', 'textbook_id')->all()], ['received' => $received, 'reasons' => array_filter($reasons)]);
        });
    }

    public function cancelIssue(int $issueId, string $reason, User $user): void
    {
        $this->write(function () use ($issueId, $reason, $user) {
            $issue = $this->pending($issueId);
            foreach ($issue->items as $item) {
                $this->move($item->textbook_id, null, 'ISSUE_CANCEL', $item->quantity, $user, "{$issue->number}: {$reason}", $issue);
            }
            $issue->update(['status' => BookIssue::CANCELLED, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $this->record('BOOK_ISSUE_CANCELLED', 'textbook_issue', $issue->id, $user, $issue->branch_id, "إلغاء إذن صرف الكتب {$issue->number}", reason: $reason);
        });
    }

    /**
     * Hand copies of the branch's store to its students. What a student already holds is left as it is, so sending a form twice is safe.
     *
     * @param  list<array{0: int, 1: int}>  $picks  [enrollment id, book id]
     * @return int copies handed out
     */
    public function handOut(int $branchId, AcademicYear $year, int $levelId, array $picks, User $user): int
    {
        return $this->write(function () use ($branchId, $year, $levelId, $picks, $user) {
            $this->assertOpenYear($year);
            $enrollments = $this->students($user, $branchId, $year->id, $levelId)->keyBy('id');
            $books = $this->books($levelId)->keyBy('id');
            $holdings = $this->holdings($enrollments, $year->id);
            $new = [];
            foreach ($picks as [$enrollmentId, $bookId]) {
                if (! isset($enrollments[$enrollmentId], $books[$bookId])) {
                    $this->refuse('تغيرت قائمة الطلبة أو الكتب. حدّث الصفحة وأعد التأشير.');
                }
                $studentId = (int) $enrollments[$enrollmentId]->student_id;
                if (! isset($holdings[$studentId][$bookId])) {
                    $new[$bookId][$studentId] = $studentId;
                }
            }
            $quantities = array_map('count', $new);
            $this->assertAvailable($quantities, $branchId, $books);
            $now = now();
            foreach ($new as $bookId => $studentIds) {
                $rows = array_map(fn ($id) => [
                    'textbook_id' => $bookId, 'student_id' => $id, 'academic_year_id' => $year->id, 'branch_id' => $branchId,
                    'created_by' => $user->id, 'active_slot' => 1, 'created_at' => $now, 'updated_at' => $now,
                ], array_values($studentIds));
                foreach (array_chunk($rows, 100) as $chunk) {
                    BookHandout::query()->insert($chunk);
                }
                $this->move($bookId, $branchId, 'HANDOUT', -count($rows), $user, $books[$bookId]->subject->studyYear->name . ' - ' . $year->name);
            }
            if ($new !== []) {
                $this->record('BOOKS_HANDED_OUT', 'textbook_handout', null, $user, $branchId, 'تسليم كتب للطلبة', null,
                    ['academic_year_id' => $year->id, 'students' => array_map('array_values', $new)]);
            }

            return array_sum($quantities);
        });
    }

    public function cancelHandout(BookHandout $handout, string $reason, User $user): void
    {
        $this->write(function () use ($handout, $reason, $user) {
            $handout->refresh();
            if ($handout->active_slot === null) {
                $this->refuse('أُلغي هذا التسليم من قبل.');
            }
            $this->assertOpenYear(AcademicYear::query()->findOrFail($handout->academic_year_id));
            $handout->update(['active_slot' => null, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $name = (string) $handout->student?->full_name;
            $this->move($handout->textbook_id, $handout->branch_id, 'HANDOUT_CANCEL', 1, $user, mb_substr("{$name}: {$reason}", 0, 300));
            $this->record('BOOK_HANDOUT_CANCELLED', 'textbook_handout', $handout->id, $user, $handout->branch_id, "إلغاء تسليم «{$handout->book->title}» للطالب {$name}", reason: $reason);
        });
    }

    /**
     * Stocktaking: the difference between what was counted and the balance becomes a movement; an equal count is written with a zero.
     *
     * @param  array<int, array{counted: int, seen: int, reason: ?string}>  $rows  by book id; seen = the balance shown on the page
     * @return int books whose count differed
     */
    public function count(?int $branchId, array $rows, User $user): int
    {
        return $this->write(function () use ($branchId, $rows, $user) {
            $books = $this->knownBooks($rows, false);
            $balances = $this->balances();
            $changed = [];
            foreach ($rows as $bookId => $row) {
                $balance = $balances[$bookId][$branchId ?? 0] ?? 0;
                $title = $books[$bookId]->title;
                if ($balance !== $row['seen']) {
                    $this->refuse("تغير رصيد «{$title}» أثناء الجرد من {$row['seen']} إلى {$balance}. أعد عدّه.");
                }
                $difference = $row['counted'] - $balance;
                $reason = trim((string) $row['reason']);
                if ($difference !== 0) {
                    mb_strlen($reason) >= 3 ?: $this->refuse("اكتب سبب الفرق في «{$title}».");
                    $changed[$bookId] = ['balance' => $balance, 'counted' => $row['counted'], 'reason' => $reason];
                }
                $this->move($bookId, $branchId, 'COUNT', $difference, $user, $difference === 0 ? 'مطابق' : $reason);
            }
            $this->record('BOOKS_COUNTED', 'textbook', null, $user, $branchId, 'جرد ' . ($branchId ? 'مخزن كتب الفرع' : 'المخزن المركزي للكتب'), null, ['books' => array_keys($rows), 'differences' => $changed]);

            return count($changed);
        });
    }

    // ------------------------------------------------------------------ helpers

    /** The connection opens immediate transactions, so a balance read inside one cannot change before the write. */
    private function write(Closure $work): mixed
    {
        return BusyRetry::run(fn () => DB::transaction($work));
    }

    private function move(int $bookId, ?int $branchId, string $type, int $quantity, User $user, ?string $note, ?BookIssue $issue = null): void
    {
        BookMovement::create(['textbook_id' => $bookId, 'branch_id' => $branchId, 'type' => $type, 'quantity' => $quantity, 'textbook_issue_id' => $issue?->id, 'note' => $note, 'created_by' => $user->id]);
    }

    /** @param array<int, mixed> $byBook */
    private function knownBooks(array $byBook, bool $activeOnly = true): Collection
    {
        $books = Textbook::query()->whereIn('id', array_keys($byBook))->when($activeOnly, fn ($q) => $q->where('is_active', true))->get()->keyBy('id');
        if ($byBook === [] || $books->count() !== count($byBook)) {
            $this->refuse($byBook === [] ? 'لم تكتب أي عدد.' : 'أحد الكتب غير موجود أو موقوف. حدّث الصفحة.');
        }

        return $books;
    }

    /** @param array<int, int> $quantities */
    private function assertAvailable(array $quantities, ?int $branchId, Collection $books): void
    {
        $balances = $this->balances();
        $short = [];
        foreach ($quantities as $bookId => $quantity) {
            $balance = $balances[$bookId][$branchId ?? 0] ?? 0;
            if ($quantity > $balance) {
                $short[] = "«{$books[$bookId]->title}»: المطلوب {$quantity} والرصيد {$balance}";
            }
        }
        if ($short !== []) {
            $this->refuse('الرصيد لا يكفي. ' . implode('، ', $short) . '.');
        }
    }

    private function pending(int $issueId): BookIssue
    {
        $issue = BookIssue::query()->with('items.book')->findOrFail($issueId);
        if ($issue->status !== BookIssue::PENDING) {
            $this->refuse('هذا الإذن ' . BookIssue::STATUSES[$issue->status] . ' من قبل.');
        }

        return $issue;
    }

    private function assertOpenYear(AcademicYear $year): void
    {
        if ($year->is_locked) {
            $this->refuse('العام الدراسي مغلق ولا يقبل التعديل.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['books' => $message]);
    }

    private function record(string $event, string $entity, ?int $id, User $user, ?int $branchId, string $description, ?array $old = null, ?array $new = null, ?string $reason = null): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: $entity, entityId: $id, old: $old, new: $new, reason: $reason, actorId: (int) $user->id, branchId: $branchId, description: $description));
    }

    private function matrix(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row->textbook_id][(int) $row->branch] = (int) $row->n;
        }

        return $out;
    }
}
