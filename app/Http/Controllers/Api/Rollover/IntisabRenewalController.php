<?php

namespace App\Http\Controllers\Api\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Http\Controllers\Controller;
use App\Models\StudentEnrollment;
use App\Services\Rollover\IntisabRenewalService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Intisab renewal (N-2 / M-20): the pending list (a branch sees its own, HQ all) and the confirmation of a PROVISIONAL follow-up.
 * Confirming needs enrollment_changes.request (the branch's registration-side permission) or enrollment_changes.decide (HQ office
 * director, M-24; INTEGRATION 3.2: no new code). The service enforces ownership: a branch user naming another branch's enrollment gets
 * a 404, HQ with decide (or super_admin) may confirm any branch. The window is the year policy's, never a constant here.
 */
class IntisabRenewalController extends Controller
{
    public function __construct(private readonly IntisabRenewalService $renewals) {}

    public function pending(Request $request): JsonResponse
    {
        return $this->ok('', ResultSectionScope::filterRenewals($this->renewals->pending(), $request->user()));
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        ResultSectionScope::assertVisible($request->user(), $id);
        $e = $this->renewals->confirm($request->user(), StudentEnrollment::withoutGlobalScopes()->findOrFail($id));

        return $this->ok('أُكِّد تجديد قيد المنتسب.', ['enrollment_id' => (int) $e->id, 'annual_status' => $e->annual_status]);
    }

    /** Several at once: each is confirmed on its own, so one that cannot be (window over, foreign, already done) never blocks the rest. */
    public function confirmMany(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $confirmed = [];
        $failed = [];
        foreach (array_unique($data['ids']) as $id) {
            try {
                ResultSectionScope::assertVisible($request->user(), (int) $id);
                $this->renewals->confirm($request->user(), StudentEnrollment::withoutGlobalScopes()->findOrFail((int) $id));
                $confirmed[] = (int) $id;
            } catch (ResultsException $e) {
                $failed[] = ['enrollment_id' => (int) $id, 'message' => $e->getMessage()];
            } catch (ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                $failed[] = ['enrollment_id' => (int) $id, 'message' => 'القيد غير موجود.'];
            }
        }

        return $this->ok(count($confirmed) . ' قيداً أُكِّد تجديده.', ['confirmed' => $confirmed, 'failed' => $failed]);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
