<?php

namespace App\Http\Controllers\Books;

use App\Models\Books\BookIssue;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Issues from the central store to a branch, and the branch's confirmation of what arrived. */
class IssueController extends BooksController
{
    public function index(Request $request): View
    {
        $data = $request->validate(['status' => ['nullable', 'in:' . implode(',', array_keys(BookIssue::STATUSES))]], [], ['status' => 'الحالة']);
        $branch = $this->branch($request, required: false);

        return view('books.issues', [
            'issues' => BookIssue::query()->with(['branch', 'items'])->when($branch, fn ($q) => $q->where('branch_id', $branch->id))
                ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))->orderByDesc('id')->paginate(50)->withQueryString(),
            'branch' => $branch, 'branches' => $this->branches($request), 'status' => $data['status'] ?? '', 'central' => self::keepsCentral($request->user()),
        ]);
    }

    public function create(Request $request): View
    {
        $this->assertCentral($request);

        return view('books.issue_form', ['books' => $this->store->books(), 'balances' => $this->store->balances(), 'branches' => $this->branches($request)]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->assertCentral($request);
        $data = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id'], 'notes' => ['nullable', 'string', 'max:300']], [], ['branch_id' => 'الفرع', 'notes' => 'الملاحظات']);
        $issue = $this->store->issue((int) $data['branch_id'], $this->quantities($request), $data['notes'] ?? null, $request->user());

        return $this->done('books.issues.show', $issue->id, "سُجل إذن الصرف {$issue->number}. اطبعه ليوقّعه المستلم.");
    }

    public function show(Request $request, int $id): View
    {
        $issue = $this->find($request, $id);
        $pending = $issue->status === BookIssue::PENDING;

        return view('books.issue', [
            'issue' => $issue,
            'canReceive' => $pending && $request->user()->hasPermission('books.branch'),
            'canCancel' => $pending && self::keepsCentral($request->user()),
        ]);
    }

    public function receive(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $issue = $this->find($request, $id);
        $data = $request->validate([
            'received' => ['required', 'array'], 'received.*' => ['required', 'integer', 'min:0'], 'reason' => ['nullable', 'array'], 'reason.*' => ['nullable', 'string', 'max:300'],
        ], ['received.*.required' => 'اكتب عدد ما وصل من كل كتاب.', 'received.*.integer' => 'العدد يُكتب رقماً صحيحاً.', 'received.*.min' => 'العدد لا يكون سالباً.', 'reason.*.max' => 'السبب طويل (الحد :max حرفاً).']);
        $this->store->receive($issue->id, array_map('intval', $data['received']), $data['reason'] ?? [], $request->user());

        return $this->done('books.issues.show', $issue->id, 'سُجل الاستلام ودخلت الكتب مخزن الفرع.');
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->assertCentral($request);
        $issue = $this->find($request, $id);
        $reason = $request->validate(['cancel_reason' => ['required', 'string', 'min:5', 'max:250']], [], ['cancel_reason' => 'سبب الإلغاء'])['cancel_reason'];
        $this->store->cancelIssue($issue->id, $reason, $request->user());

        return $this->done('books.issues.show', $issue->id, 'أُلغي الإذن وعادت الكتب إلى المخزن المركزي.');
    }

    public function print(Request $request, int $id): View
    {
        $issue = $this->find($request, $id);

        return view('books.print.issue', ['issue' => $issue, 'p' => TeacherSheet::payload($request->user(), 'إذن صرف كتب مدرسية', null, [],
            directory: 'books_issue', slotKeys: ['issued_by', 'approved_by', 'received_by'])]);
    }

    private function find(Request $request, int $id): BookIssue
    {
        $branch = $request->user()->hasGlobalAccessScope() ? null : $this->branch($request);

        return BookIssue::query()->with(['branch', 'creator', 'receiver', 'items.book.subject.studyYear'])->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->findOrFail($id);
    }
}
