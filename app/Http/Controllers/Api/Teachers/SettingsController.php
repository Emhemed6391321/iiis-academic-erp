<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\TeacherDepartment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function show(TeacherDepartment $department): JsonResponse
    {
        return $this->ok($department->settings());
    }

    public function update(Request $request, TeacherDepartment $department): JsonResponse
    {
        $data = $request->validate([
            'default_weekly_quota' => ['required', 'integer', 'between:1,40'],
            'transfer_window_open' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [], ['default_weekly_quota' => 'النصاب الأسبوعي', 'transfer_window_open' => 'استقبال طلبات النقل', 'reason' => 'السبب']);

        return $this->ok($department->saveSettings(
            $request->user(), (int) $data['default_weekly_quota'], (bool) $data['transfer_window_open'], $data['reason'] ?? null,
        ), 'حُفظت الإعدادات.');
    }

    private function ok(array $data, string $message = ''): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
