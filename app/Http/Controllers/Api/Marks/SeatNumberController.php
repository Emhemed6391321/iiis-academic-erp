<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Marks\SeatNumber;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Marks\SeatNumberGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * contracts/marks-api.md "seats": branch generation (own branch, marks.seats_branch), central diploma numbering and
 * distribution plus pattern maintenance (marks.seats_central, HQ only). The numbering itself is SeatNumberGenerator.
 */
class SeatNumberController extends Controller
{
    public function __construct(private readonly SeatNumberGenerator $generator) {}

    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'level' => ['required', 'integer', 'exists:study_years,id'],
            'branch_id' => ['nullable', 'integer'],
        ], $this->messages());

        $branchId = $this->resolveBranch($request, $data['branch_id'] ?? null);
        $result = $this->generator->generateForBranch($request->user(), $branchId, (int) $data['year'], (int) $data['level']);

        return $this->ok($result['issued'] > 0 ? "صدر {$result['issued']} رقم جلوس." : 'لا يوجد طلبة بلا رقم جلوس؛ لم يتغيّر شيء.', $result);
    }

    public function generateCentral(Request $request): JsonResponse
    {
        $this->assertHq($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'level' => ['nullable', 'integer', 'exists:study_years,id'],
        ], $this->messages());

        $result = $this->generator->generateCentral($request->user(), (int) $data['year'], isset($data['level']) ? (int) $data['level'] : null);

        return $this->ok($result['issued'] > 0 ? "صدر {$result['issued']} رقم جلوس مركزي للدبلوم." : 'لا يوجد طلبة دبلوم بلا رقم جلوس؛ لم يتغيّر شيء.', $result);
    }

    public function sendCentral(Request $request): JsonResponse
    {
        $this->assertHq($request);
        $data = $request->validate(['year' => ['required', 'integer', 'exists:academic_years,id']], $this->messages());
        $sent = $this->generator->sendCentral($request->user(), (int) $data['year']);

        return $this->ok($sent > 0 ? "أُرسل {$sent} رقم جلوس إلى الفروع." : 'كل الأرقام المركزية أُرسلت من قبل.', ['sent' => $sent]);
    }

    public function showPattern(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'scope' => ['required', Rule::in(SeatNumber::SCOPES)],
        ], $this->messages());
        $this->assertScopeAllowed($request, $data['scope']);

        return $this->ok('', $this->generator->patternView((int) $data['year'], $data['scope']));
    }

    public function savePattern(Request $request): JsonResponse
    {
        $this->assertHq($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'scope' => ['required', Rule::in(SeatNumber::SCOPES)],
            'pattern' => ['required', 'string', 'max:80'],
        ], $this->messages());

        $row = $this->generator->savePattern($request->user(), (int) $data['year'], $data['scope'], $data['pattern']);

        return $this->ok('حُفظ نمط أرقام الجلوس.', $this->generator->patternView($row->academic_year_id, $row->scope));
    }

    /** Per-level counts (numbered / not yet) for the seats screen: the caller's branch, or the central diploma numbering. */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'scope' => ['nullable', Rule::in(SeatNumber::SCOPES)],
            'branch_id' => ['nullable', 'integer'],
        ], $this->messages());
        $scope = $data['scope'] ?? SeatNumber::SCOPE_BRANCH;
        $this->assertScopeAllowed($request, $scope);

        $query = StudentEnrollment::withoutGlobalScopes()->importVisible()->active()->where('academic_year_id', $data['year']);
        if ($scope === SeatNumber::SCOPE_CENTRAL) {
            $query->whereIn('study_year_id', StudyYear::where('level_order', SeatNumberGenerator::DIPLOMA_LEVEL_ORDER)->pluck('id'));
        } else {
            $query->where('branch_id', $this->resolveBranch($request, $data['branch_id'] ?? null));
        }
        $totals = (clone $query)->selectRaw('study_year_id, count(*) as c')->groupBy('study_year_id')->pluck('c', 'study_year_id');
        $numbered = DB::table('seat_numbers')->whereIn('enrollment_id', (clone $query)->select('id'))->where('scope', $scope)
            ->selectRaw('study_level_id, count(*) as c')->groupBy('study_level_id')->pluck('c', 'study_level_id');
        $sent = $scope === SeatNumber::SCOPE_CENTRAL
            ? DB::table('seat_numbers')->where('academic_year_id', $data['year'])->where('scope', $scope)->whereNotNull('sent_to_branch_at')->count()
            : null;

        $levels = StudyYear::whereIn('id', $totals->keys())->orderBy('level_order')->get(['id', 'name'])
            ->map(fn ($l) => ['level_id' => $l->id, 'level_name' => $l->name, 'total' => (int) $totals[$l->id], 'numbered' => (int) ($numbered[$l->id] ?? 0)])->values();

        return $this->ok('', ['levels' => $levels, 'sent_to_branches' => $sent, 'pattern' => $this->generator->patternView((int) $data['year'], $scope)]);
    }

    /** Printable candidates list (students holding a seat number), same print page style as the seat-numbers list. */
    public function candidatesSheet(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'level' => ['required', 'integer', 'exists:study_years,id'],
            'branch_id' => ['nullable', 'integer'],
            'scope' => ['nullable', Rule::in(SeatNumber::SCOPES)],
        ], $this->messages());

        try {
            $payload = app(\App\Services\Documents\OperationalSheetService::class)->candidates($request->user(), (int) $data['year'], (int) $data['level'], isset($data['branch_id']) ? (int) $data['branch_id'] : null, $data['scope'] ?? SeatNumber::SCOPE_BRANCH);
        } catch (\App\Services\Documents\Exceptions\DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return response(view('documents.candidates_list', ['p' => $payload])->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertScopeAllowed(Request $request, string $scope): void
    {
        $user = $request->user();
        if ($scope === SeatNumber::SCOPE_CENTRAL) {
            abort_unless($user->hasPermission('marks.seats_central') && $user->hasGlobalAccessScope(), 403, 'أرقام الدبلوم المركزية للإدارة العامة فقط.');
        } else {
            abort_unless($user->hasPermission('marks.seats_branch') || $user->hasPermission('marks.seats_central'), 403, 'ليست لديك صلاحية أرقام الجلوس.');
        }
    }

    private function assertHq(Request $request): void
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'هذه العملية للإدارة العامة فقط.');
    }

    /** A branch user always works in their own branch (naming another one is a 404); HQ must name the branch. */
    private function resolveBranch(Request $request, mixed $requested): int
    {
        $user = $request->user();
        if (! $user->hasGlobalAccessScope()) {
            if ($requested !== null && (int) $requested !== (int) $user->branch_id) {
                abort(404);
            }

            return (int) $user->branch_id;
        }
        if ($requested === null || ! Branch::withoutGlobalScopes()->whereKey((int) $requested)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'حدّد الفرع.']);
        }

        return (int) $requested;
    }

    private function messages(): array
    {
        return [
            'year.required' => 'حدّد العام الدراسي.', 'year.exists' => 'العام الدراسي غير موجود.',
            'level.required' => 'حدّد المرحلة.', 'level.exists' => 'المرحلة غير موجودة.',
            'scope.required' => 'حدّد نوع الترقيم.', 'scope.in' => 'نوع الترقيم غير صالح.',
            'pattern.required' => 'اكتب نمط الرقم.',
        ];
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
