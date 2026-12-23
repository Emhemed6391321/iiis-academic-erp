<?php

namespace App\Http\Controllers\Api\System;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Modules\FeatureSwitch;
use App\Support\Modules\ModuleCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Opens or closes one of the new modules (INTEGRATION 2). super_admin only; the reason is mandatory and the change is
 * recorded through the throwing AuditLedger in the same transaction, so a failed audit write leaves the module as it was.
 */
class FeatureSwitchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->isSuperAdmin()) {
            return $this->forbidden();
        }
        $state = FeatureSwitch::state();
        $data = [];
        foreach ((array) config('feature_modules.keys') as $key => $meta) {
            $data[] = ['key' => $key, 'label' => $meta['label'] ?? $key, 'open' => $state[$key] ?? false];
        }

        return response()->json(['success' => true, 'status' => 'ok', 'data' => $data]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $user = $request->user();
        if (! $user?->isSuperAdmin()) {
            return $this->forbidden();
        }
        if (! FeatureSwitch::isKnown($key)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'not_found', 'message' => 'مفتاح الوحدة غير معروف.'], 404);
        }

        $min = (int) config('audit.min_reason_length', 5);
        $validated = $request->validate([
            'open' => ['required', 'boolean'],
            'reason' => ['required', 'string', "min:{$min}", 'max:500'],
        ], [
            'reason.required' => 'سبب التغيير إلزامي.',
            'reason.min' => "سبب التغيير يجب ألا يقل عن {$min} أحرف.",
        ]);
        $open = (bool) $validated['open'];
        if ($open && ModuleCode::required($key) && ! ModuleCode::entered($key)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'code_required', 'message' => 'هذه الوحدة مغلقة برمز. ادخل القسم بالرمز أولاً ثم افتحه.'], 423);
        }

        DB::transaction(function () use ($key, $open, $user, $validated): void {
            $was = FeatureSwitch::state()[$key] ?? false;
            FeatureSwitch::set($key, $open, $user->id);
            app(AuditLedger::class)->record(new AuditRecord(
                eventType: 'FEATURE_SWITCH_CHANGED',
                entityType: 'feature_switch',
                entityId: $key,
                old: ['open' => $was],
                new: ['open' => $open],
                reason: $validated['reason'],
                actorId: $user->id,
                description: ($open ? 'فتح' : 'إغلاق') . " الوحدة {$key}",
            ));
        });

        return response()->json([
            'success' => true,
            'status' => 'ok',
            'message' => $open ? 'تم فتح الوحدة.' : 'تم إغلاق الوحدة.',
            'data' => ['key' => $key, 'open' => $open],
        ]);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['success' => false, 'status' => 'error', 'code' => 'forbidden', 'message' => 'تغيير حالة الوحدات محصور بالمدير العام.'], 403);
    }
}
