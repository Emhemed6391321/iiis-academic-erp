<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Results\ResultRecomputeRun;
use App\Services\Results\RecomputePreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/results-api.md (Q-003b): POST /recompute-runs (preview, results.recompute_request), POST /recompute-runs/{id}/approve
 * and /apply (results.recompute_approve), GET /recompute-runs/{id} (either permission). Central only: a recompute spans
 * branches, so a user who is not HQ is refused even when the permission was granted to them by mistake. The request and the
 * approval are separate permissions; the service refuses a run in the wrong state and a closed year.
 */
class RecomputeRunController extends Controller
{
    public function __construct(private readonly RecomputePreviewService $runs) {}

    public function store(Request $request): JsonResponse
    {
        $this->assertCentral($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'to_version_id' => ['nullable', 'integer', 'exists:rule_set_versions,id'],
            'branch_ids' => ['nullable', 'array', 'min:1'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
        ]);

        $run = $this->runs->preview($request->user(), (int) $data['year'], $data['to_version_id'] ?? null, isset($data['branch_ids']) ? array_map('intval', $data['branch_ids']) : null);

        return $this->ok('أُنشئت معاينة إعادة الاحتساب؛ لم يتغير أي حكم بعد.', $this->payload($run, true), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);
        abort_unless($request->user()->hasPermission('results.recompute_request|results.recompute_approve'), 403);

        return $this->ok('', $this->payload(ResultRecomputeRun::query()->findOrFail($id), true));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);
        $data = $request->validate(['notes' => ['required', 'string', 'min:5', 'max:1000']], ['notes.required' => 'ملاحظات الاعتماد مطلوبة.', 'notes.min' => 'ملاحظات الاعتماد 5 أحرف على الأقل.']);

        $run = $this->runs->approve(ResultRecomputeRun::query()->findOrFail($id), $request->user(), $data['notes']);

        return $this->ok('اعتُمدت إعادة الاحتساب بقرار مرقم؛ لم تُطبَّق بعد.', $this->payload($run, false));
    }

    public function apply(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);

        $run = $this->runs->apply(ResultRecomputeRun::query()->findOrFail($id));

        return $this->ok('طُبّقت إعادة الاحتساب على النتائج المعتمدة للتشغيل.', $this->payload($run, false));
    }

    private function assertCentral(Request $request): void
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'إعادة احتساب النتائج من اختصاص الإدارة العامة.');
    }

    /** @return array<string, mixed> */
    private function payload(ResultRecomputeRun $run, bool $withPreview): array
    {
        $preview = $run->preview_json ?? [];

        return [
            'id' => (int) $run->id, 'academic_year_id' => (int) $run->academic_year_id, 'trigger' => $run->trigger, 'status' => $run->status,
            'from_version_id' => $run->from_version_id, 'to_version_id' => $run->to_version_id, 'affected_count' => (int) $run->affected_count,
            'requested_by' => (int) $run->requested_by, 'approved_by' => $run->approved_by, 'administrative_decision_id' => $run->administrative_decision_id,
            'applied_at' => $run->applied_at?->toIso8601String(),
            'summary' => ['examined' => $preview['examined'] ?? 0, 'changed' => $preview['changed'] ?? 0, 'before' => $preview['before'] ?? [], 'after' => $preview['after'] ?? [], 'by_branch' => $preview['by_branch'] ?? []],
        ] + ($withPreview ? ['changes' => $preview['changes'] ?? [], 'incomplete' => $preview['incomplete'] ?? []] : []);
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
