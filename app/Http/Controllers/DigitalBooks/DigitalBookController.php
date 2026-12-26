<?php

namespace App\Http\Controllers\DigitalBooks;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Videos\VideoController;
use App\Models\DigitalBook;
use App\Models\LibraryCategory;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\SecureFileVaultService;
use App\Services\StudentDocumentService;
use App\Support\Database\BusyRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The digital library: classification, upload, approval, search, reading and its record. Every save waits for approval again; there is no delete. */
class DigitalBookController extends Controller
{
    public function __construct(private readonly SecureFileVaultService $vault, private readonly AuditLedger $audit) {}

    public function index(Request $request): View
    {
        // class: y<study year id> | s<subject id>
        $data = $request->validate([
            'category' => ['nullable', 'integer'], 'class' => ['nullable', 'regex:/^[ys]\d{1,9}$/'], 'kind' => ['nullable', Rule::in(array_keys(DigitalBook::KINDS))],
            'status' => ['nullable', Rule::in([DigitalBook::WAITING, DigitalBook::APPROVED, DigitalBook::STOPPED])], 'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'sort' => ['nullable', Rule::in(['new', 'used', 'title'])],
        ], [], ['category' => 'التصنيف', 'class' => 'المقرر', 'kind' => 'النوع', 'status' => 'الحالة', 'q' => 'البحث', 'from' => 'من تاريخ', 'to' => 'إلى تاريخ', 'sort' => 'الترتيب']);
        $filters = array_map(fn ($v) => trim((string) $v), $data) + ['category' => '', 'class' => '', 'kind' => '', 'status' => '', 'q' => '', 'from' => '', 'to' => '', 'sort' => ''];
        $id = (int) substr($filters['class'], 1);
        $user = $request->user();
        $staff = DigitalBook::seesAll($user);
        $tree = LibraryCategory::tree();
        $counts = DigitalBook::query()->visibleTo($user)->whereNotNull('category_id')->groupBy('category_id')->selectRaw('category_id, count(*) as n')->pluck('n', 'category_id');
        $tree->each(fn ($c) => $c->books = $counts->only($c->under)->sum());

        return view('digital_books.index', [
            'books' => DigitalBook::query()->visibleTo($user)->with(['subject', 'studyYear', 'approver'])
                ->when($filters['category'] !== '', fn ($w) => $w->whereIn('category_id', $tree[(int) $filters['category']]->under ?? abort(404)))
                ->when($staff && $filters['status'] !== '', fn ($w) => $w->where('status', $filters['status']))
                ->when($filters['kind'] !== '', fn ($w) => $w->where('kind', $filters['kind']))
                ->when(str_starts_with($filters['class'], 'y'), fn ($w) => $w->where('study_year_id', $id))
                ->when(str_starts_with($filters['class'], 's'), fn ($w) => $w->where('subject_id', $id))
                ->when($filters['from'] !== '', fn ($w) => $w->whereDate('issued_on', '>=', $filters['from']))
                ->when($filters['to'] !== '', fn ($w) => $w->whereDate('issued_on', '<=', $filters['to']))
                ->when($filters['q'] !== '', function ($w) use ($filters) {
                    foreach (explode(' ', DigitalBook::fold($filters['q'])) as $word) {
                        $w->where('search_text', 'like', "%{$word}%");
                    }
                })
                ->when($filters['sort'] === 'used', fn ($w) => $w->orderByRaw('opens + downloads desc'))->when($filters['sort'] === 'title', fn ($w) => $w->orderBy('title'))
                ->latest('id')->paginate(50)->withQueryString(),
            'years' => VideoController::years(),
            'tree' => $tree->filter(fn ($c) => $c->is_active || $c->books > 0),
            'filters' => $filters,
            'staff' => $staff,
        ]);
    }

    public function form(?int $id = null): View
    {
        $book = $id === null ? null : DigitalBook::query()->findOrFail($id);

        return view('digital_books.form', ['book' => $book, 'years' => VideoController::years(), 'tree' => LibraryCategory::tree()->filter(fn ($c) => $c->is_active || $c->id === $book?->category_id)]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse|RedirectResponse
    {
        $book = $id === null ? new DigitalBook(['uploaded_by' => $request->user()->id, 'version' => 0]) : DigitalBook::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(DigitalBook::KINDS))],
            'title' => ['required', 'string', 'max:150'],
            'author' => ['nullable', 'string', 'max:150'],
            'category_id' => ['required', 'integer', Rule::exists('library_categories', 'id')->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $id === null ? 0 : DigitalBook::query()->whereKey($id)->value('category_id')))], // a stopped one only stays
            'subject_id' => ['nullable', Rule::requiredIf(in_array($request->input('kind'), DigitalBook::OF_SUBJECT, true)), 'integer', Rule::exists('subjects', 'id')->where('kind', Subject::KIND_CURRENT)],
            'study_year_id' => ['nullable', 'integer', Rule::exists('study_years', 'id')],
            'reference_no' => ['nullable', 'string', 'max:60'],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:1000'],
            'file' => [$id === null ? 'required' : 'nullable', 'file', 'mimetypes:application/pdf', 'max:' . StudentDocumentService::MAX_BYTES / 1024],
        ], [
            'required' => 'حقل :attribute مطلوب.', 'file.uploaded' => 'لم يصل الملف. الحد 10 ميغابايت.', 'file.max' => 'حجم الملف أكبر من 10 ميغابايت.', 'file.mimetypes' => 'الملف ليس PDF.',
        ], ['kind' => 'النوع', 'title' => 'العنوان', 'author' => 'المؤلف أو الجهة', 'category_id' => 'التصنيف', 'subject_id' => 'المقرر', 'study_year_id' => 'السنة الدراسية', 'reference_no' => 'رقم الوثيقة', 'issued_on' => 'تاريخ الإصدار', 'description' => 'الوصف', 'file' => 'الملف']);
        $data = ['subject_id' => $data['subject_id'] ?? null, 'hq_only' => $request->boolean('hq_only')] + $data;
        $data['study_year_id'] = $data['subject_id'] ? Subject::query()->whereKey($data['subject_id'])->value('study_year_id') : ($data['study_year_id'] ?? null);
        $file = $request->file('file');
        unset($data['file']);
        if ($file !== null) {
            $stored = $this->vault->storeSecure($file, 'digital_books');
            if (! $stored['success']) {
                throw ValidationException::withMessages(['file' => $stored['error']]);
            }
            $data += ['file_path' => $stored['path'], 'file_size' => $file->getSize()]; // the replaced file stays in the vault, its path in the audit record
        }
        $old = $id === null ? null : $book->only(['kind', 'title', 'author', 'category_id', 'subject_id', 'study_year_id', 'reference_no', 'issued_on', 'description', 'hq_only', 'status', 'file_path']);
        BusyRetry::run(fn () => DB::transaction(function () use ($book, $data, $old, $request) {
            $book = clone $book; // a replay starts from the unsaved row
            $book->fill($data + ['status' => DigitalBook::WAITING, 'approved_by' => null, 'approved_at' => null, 'version' => (int) $book->getOriginal('version') + 1])->save();
            $this->record('DIGITAL_BOOK_SAVED', $book, $request->user(), ($old === null ? 'إضافة ' : 'تعديل ') . DigitalBook::KINDS[$book->kind] . ': ' . $book->title, $old, $data);
        }));

        return $this->done($request, '/digital-books?status=waiting', 'حُفظ، وينتظر الاعتماد.');
    }

    public function status(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in([DigitalBook::APPROVED, DigitalBook::STOPPED])], 'version' => ['required', 'integer']]);
        $approve = $data['status'] === DigitalBook::APPROVED;
        $book = DigitalBook::query()->findOrFail($id);
        BusyRetry::run(fn () => DB::transaction(function () use ($book, $data, $approve, $request) {
            // the version in the condition: a file replaced after the page was opened is not approved unseen
            $changed = DigitalBook::query()->whereKey($book->id)->where('version', $data['version'])->where('status', '!=', $data['status'])->update(
                ['status' => $data['status']] + ($approve ? ['approved_by' => $request->user()->id, 'approved_at' => now()] : []));
            if ($changed === 0) {
                throw ValidationException::withMessages(['status' => 'تغيّر هذا السجل بعد فتح الصفحة. راجعه ثم أعد المحاولة.']);
            }
            $this->record($approve ? 'DIGITAL_BOOK_APPROVED' : 'DIGITAL_BOOK_STOPPED', $book, $request->user(), ($approve ? 'اعتماد ' : 'إيقاف ') . DigitalBook::KINDS[$book->kind] . ': ' . $book->title, ['status' => $book->status], ['status' => $data['status'], 'version' => (int) $data['version']]);
        }));

        return $this->done($request, '/digital-books', $approve ? ($book->hq_only ? 'اعتُمد، ويظهر الآن لموظفي الإدارة العامة.' : 'اعتُمد، ويظهر الآن لجميع الموظفين.') : 'أُوقف، ولا يظهر للموظفين.');
    }

    /** ?dl=1 saves the file, otherwise it is read in the browser. Every access is kept with its account; those before the approval are not counted as use. */
    public function file(Request $request, int $id): Response
    {
        $book = DigitalBook::query()->visibleTo($request->user())->findOrFail($id);
        $pdf = $this->vault->retrieveDecrypted($book->file_path);
        abort_if($pdf === null, 404, 'الملف غير موجود.');
        $download = $request->boolean('dl');
        $action = $book->status !== DigitalBook::APPROVED ? 'review' : ($download ? 'download' : 'open');
        BusyRetry::run(fn () => DB::transaction(function () use ($id, $action, $request) {
            DB::table('digital_book_accesses')->insert(['digital_book_id' => $id, 'user_id' => $request->user()->id, 'action' => $action, 'created_at' => now()]);
            if ($action !== 'review') {
                DB::table('digital_books')->where('id', $id)->increment($action === 'open' ? 'opens' : 'downloads');
            }
        }));

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($download ? 'attachment' : 'inline') . "; filename=\"book-{$id}.pdf\"; filename*=UTF-8''" . rawurlencode($book->title . '.pdf'),
        ]);
    }

    /** How much the library is used in a period, and who read a document. */
    public function usage(Request $request): View
    {
        abort_unless(DigitalBook::seesAll($request->user()), 403);
        $data = $request->validate(['days' => ['nullable', Rule::in([30, 90, 365])], 'book' => ['nullable', 'integer']]);
        $days = (int) ($data['days'] ?? 30);
        $since = now()->subDays($days);
        $book = isset($data['book']) ? DigitalBook::query()->findOrFail($data['book']) : null;
        $used = fn () => DB::table('digital_book_accesses as a')->where('a.created_at', '>=', $since)->where('a.action', '!=', 'review');
        $sums = "sum(a.action = 'open') as opens, sum(a.action = 'download') as downloads, count(distinct a.user_id) as readers";

        return view('digital_books.usage', [
            'days' => $days, 'book' => $book,
            'total' => $used()->selectRaw($sums)->first(),
            'months' => $used()->selectRaw("strftime('%Y-%m', a.created_at) as month, {$sums}")->groupBy('month')->orderByDesc('month')->get(),
            'top' => $used()->join('digital_books as b', 'b.id', '=', 'a.digital_book_id')->selectRaw("b.id, b.title, {$sums}")->groupBy('b.id', 'b.title')->orderByRaw('downloads desc, opens desc')->limit(50)->get(),
            'accesses' => $book === null ? null : DB::table('digital_book_accesses as a')->join('users as u', 'u.id', '=', 'a.user_id')->leftJoin('branches as r', 'r.id', '=', 'u.branch_id')
                ->where('a.digital_book_id', $book->id)->orderByDesc('a.id')->select(['a.action', 'a.created_at', 'u.name', 'r.name as branch'])->paginate(50)->withQueryString(),
        ]);
    }

    public function categories(): View
    {
        return view('digital_books.categories', ['tree' => LibraryCategory::tree()]);
    }

    public function saveCategory(Request $request, ?int $id = null): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'parent_id' => ['nullable', 'integer', Rule::exists('library_categories', 'id')->where(fn ($q) => $q->where('is_active', true)->where('level', '<', LibraryCategory::MAX_LEVEL))]],
            ['parent_id.exists' => 'التصنيف ثلاثة مستويات فقط، ولا يُضاف تحت تصنيف موقوف.'], ['name' => 'اسم التصنيف', 'parent_id' => 'التصنيف الأعلى']);
        BusyRetry::run(fn () => DB::transaction(function () use ($id, $data, $request) {
            $category = $id === null ? new LibraryCategory(['parent_id' => $data['parent_id'] ?? null, 'level' => 1 + (int) LibraryCategory::query()->whereKey($data['parent_id'] ?? 0)->value('level')]) : LibraryCategory::query()->findOrFail($id);
            $old = $id === null ? null : $category->only(['name', 'is_active']);
            if (LibraryCategory::query()->where('parent_id', $category->parent_id)->where('name', trim($data['name']))->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['name' => 'يوجد تصنيف بهذا الاسم في المكان نفسه.']);
            }
            $category->fill(['name' => trim($data['name']), 'is_active' => $id === null || $request->boolean('is_active')])->save();
            $this->audit->record(new AuditRecord(eventType: 'LIBRARY_CATEGORY_SAVED', entityType: 'library_category', entityId: $category->id, old: $old, new: $category->only(['name', 'is_active', 'parent_id']), actorId: (int) $request->user()->id, description: 'حفظ تصنيف في المكتبة: ' . $category->name));
        }));

        return $this->done($request, '/digital-books/categories', 'حُفظ التصنيف.');
    }

    /** The page sends its forms with fetch (books/_messages). */
    private function done(Request $request, string $url, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }

    private function record(string $event, DigitalBook $book, User $user, string $description, ?array $old, ?array $new): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: 'digital_book', entityId: $book->id, old: $old, new: $new, actorId: (int) $user->id, description: $description));
    }
}
