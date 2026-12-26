<?php

namespace App\Http\Controllers\DigitalBooks;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Videos\VideoController;
use App\Models\DigitalBook;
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

/** Digital books and approved notes: upload, approval, reading. Every save waits for approval again; there is no delete. */
class DigitalBookController extends Controller
{
    public function __construct(private readonly SecureFileVaultService $vault, private readonly AuditLedger $audit) {}

    public function index(Request $request): View
    {
        // class: y<study year id> | s<subject id>
        $data = $request->validate([
            'class' => ['nullable', 'regex:/^[ys]\d{1,9}$/'], 'kind' => ['nullable', Rule::in(array_keys(DigitalBook::KINDS))],
            'status' => ['nullable', Rule::in([DigitalBook::WAITING, DigitalBook::APPROVED, DigitalBook::STOPPED])], 'q' => ['nullable', 'string', 'max:100'],
        ], [], ['class' => 'المقرر', 'kind' => 'النوع', 'status' => 'الحالة', 'q' => 'البحث']);
        $filters = array_map(fn ($v) => trim((string) $v), $data) + ['class' => '', 'kind' => '', 'status' => '', 'q' => ''];
        $id = (int) substr($filters['class'], 1);
        $staff = self::seesAll($request->user());

        return view('digital_books.index', [
            'books' => DigitalBook::query()->with(['subject.studyYear', 'approver'])
                ->when(! $staff, fn ($w) => $w->where('status', DigitalBook::APPROVED))
                ->when($staff && $filters['status'] !== '', fn ($w) => $w->where('status', $filters['status']))
                ->when($filters['kind'] !== '', fn ($w) => $w->where('kind', $filters['kind']))
                ->when(str_starts_with($filters['class'], 'y'), fn ($w) => $w->whereHas('subject', fn ($s) => $s->where('study_year_id', $id)))
                ->when(str_starts_with($filters['class'], 's'), fn ($w) => $w->where('subject_id', $id))
                ->when($filters['q'] !== '', fn ($w) => $w->where(fn ($t) => $t->whereLike('title', "%{$filters['q']}%")->orWhereLike('author', "%{$filters['q']}%")))
                ->latest('id')->paginate(50)->withQueryString(),
            'years' => VideoController::years(),
            'filters' => $filters,
            'staff' => $staff,
        ]);
    }

    public function form(?int $id = null): View
    {
        return view('digital_books.form', ['book' => $id === null ? null : DigitalBook::query()->findOrFail($id), 'years' => VideoController::years()]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse|RedirectResponse
    {
        $book = $id === null ? new DigitalBook(['uploaded_by' => $request->user()->id, 'version' => 0]) : DigitalBook::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(DigitalBook::KINDS))],
            'title' => ['required', 'string', 'max:150'],
            'author' => ['nullable', 'string', 'max:150'],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where('kind', Subject::KIND_CURRENT)],
            'file' => [$id === null ? 'required' : 'nullable', 'file', 'mimetypes:application/pdf', 'max:' . StudentDocumentService::MAX_BYTES / 1024],
        ], [
            'required' => 'حقل :attribute مطلوب.', 'file.uploaded' => 'لم يصل الملف. الحد 10 ميغابايت.', 'file.max' => 'حجم الملف أكبر من 10 ميغابايت.', 'file.mimetypes' => 'الملف ليس PDF.',
        ], ['kind' => 'النوع', 'title' => 'العنوان', 'author' => 'المؤلف', 'subject_id' => 'المقرر', 'file' => 'الملف']);
        $file = $request->file('file');
        unset($data['file']);
        if ($file !== null) {
            $stored = $this->vault->storeSecure($file, 'digital_books');
            if (! $stored['success']) {
                throw ValidationException::withMessages(['file' => $stored['error']]);
            }
            $data += ['file_path' => $stored['path'], 'file_size' => $file->getSize()]; // the replaced file stays in the vault, its path in the audit record
        }
        $old = $id === null ? null : $book->only(['kind', 'title', 'author', 'subject_id', 'status', 'file_path']);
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

        return $this->done($request, '/digital-books', $approve ? 'اعتُمد، ويظهر الآن لجميع الموظفين.' : 'أُوقف، ولا يظهر للموظفين.');
    }

    public function file(Request $request, int $id): Response
    {
        $book = DigitalBook::query()->when(! self::seesAll($request->user()), fn ($q) => $q->where('status', DigitalBook::APPROVED))->findOrFail($id);
        $pdf = $this->vault->retrieveDecrypted($book->file_path);
        abort_if($pdf === null, 404, 'الملف غير موجود.');
        if ($book->status === DigitalBook::APPROVED) {
            BusyRetry::run(fn () => DB::table('digital_books')->where('id', $id)->increment('opens'));
        }

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => "inline; filename=\"book-{$id}.pdf\"; filename*=UTF-8''" . rawurlencode($book->title . '.pdf'),
        ]);
    }

    /** The page sends its forms with fetch (books/_messages). */
    private function done(Request $request, string $url, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }

    /** Those who upload or approve see what is waiting and what is stopped. */
    private static function seesAll(User $user): bool
    {
        return $user->hasPermission('digital_books.manage|digital_books.approve');
    }

    private function record(string $event, DigitalBook $book, User $user, string $description, ?array $old, ?array $new): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: 'digital_book', entityId: $book->id, old: $old, new: $new, actorId: (int) $user->id, description: $description));
    }
}
