<?php

namespace App\Http\Controllers\Books;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Services\Books\BookStore;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** What the pages of the textbook store share: whose store a request works on, and the quantities of a form. */
abstract class BooksController extends Controller
{
    public function __construct(protected readonly BookStore $store) {}

    /** The central store belongs to the general administration: a branch account never opens it, whatever permission it was given. */
    protected static function keepsCentral(User $user): bool
    {
        return $user->hasGlobalAccessScope() && $user->hasPermission('books.central');
    }

    protected function assertCentral(Request $request): void
    {
        abort_unless(self::keepsCentral($request->user()), 403, 'المخزن المركزي من صلاحية الإدارة العامة.');
    }

    /** The branch a request works on: a branch account its own; a central account the one it chose, or the first when a page needs one. */
    protected function branch(Request $request, bool $required = true): ?Branch
    {
        $request->validate(['branch_id' => ['nullable', 'integer']], [], ['branch_id' => 'الفرع']);
        $branches = $this->branches($request);
        $id = TeacherAccess::branchFilter($request->user(), $request->input('branch_id'));
        if ($id === null) {
            return $required ? $branches->first() : null;
        }

        return $branches->firstWhere('id', $id) ?? abort(404);
    }

    protected function branches(Request $request): Collection
    {
        return TeacherAccess::branches($request->user());
    }

    /** @return array<int, int> book id => copies, the empty and zero boxes left out */
    protected function quantities(Request $request): array
    {
        $data = $request->validate(['qty' => ['required', 'array'], 'qty.*' => ['nullable', 'integer', 'min:0', 'max:100000']], [
            'qty.*.integer' => 'العدد يُكتب رقماً صحيحاً.', 'qty.*.min' => 'العدد لا يكون سالباً.', 'qty.*.max' => 'العدد كبير جداً (الحد :max).',
        ]);

        return array_filter(array_map('intval', $data['qty']));
    }

    /**
     * The end of a saved form. The pages send their forms with fetch (books/_messages), so a refusal keeps what was typed and the message
     * does not depend on a session flash, which any call of the surrounding dashboard can use up first.
     */
    protected function done(string $route, mixed $parameters, string $message): JsonResponse|RedirectResponse
    {
        $url = route($route, $parameters, false);

        return request()->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }

    /** @return array<string, mixed> the payload of a printed sheet of the store */
    protected function sheet(Request $request, string $title, ?int $branchId, array $data, bool $landscape = false): array
    {
        return TeacherSheet::payload($request->user(), $title, $branchId, $data, $landscape, directory: 'books_sheet');
    }
}
