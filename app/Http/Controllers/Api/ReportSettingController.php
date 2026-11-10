<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ReportSetting;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** GET/PUT /api/v1/reports/settings (reports.settings.manage): outlier threshold, export row cap, periodic due days. Every change is audited. */
class ReportSettingController extends Controller
{
    public function __construct(private readonly AuditLedger $ledger) {}

    public function show(): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => ['settings' => $this->current()]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'outlier_threshold' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'export_row_cap' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'periodic_due_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
        ], [
            'outlier_threshold.integer' => 'حد الشذوذ رقم صحيح.', 'outlier_threshold.min' => 'حد الشذوذ لا يقل عن 1.',
            'outlier_threshold.max' => 'حد الشذوذ لا يزيد على 100.',
            'export_row_cap.integer' => 'سقف التصدير رقم صحيح.', 'export_row_cap.min' => 'سقف التصدير لا يقل عن 1.', 'export_row_cap.max' => 'سقف التصدير لا يزيد على 1000000.',
            'periodic_due_days.integer' => 'مهلة التقرير الدوري رقم صحيح.', 'periodic_due_days.min' => 'مهلة التقرير الدوري لا تقل عن يوم.', 'periodic_due_days.max' => 'مهلة التقرير الدوري لا تزيد على 365 يوماً.',
        ]);

        DB::transaction(function () use ($data, $request): void {
            $current = $this->current();
            foreach ($data as $key => $value) {
                if ($current[$key] === (int) $value) {
                    continue; // nothing changed: nothing written, nothing audited
                }
                $row = ReportSetting::query()->where('key', $key)->whereNull('academic_year_id')->first();
                $row === null
                    ? ReportSetting::create(['key' => $key, 'academic_year_id' => null, 'value' => (int) $value, 'updated_by' => $request->user()->id])
                    : $row->forceFill(['value' => (int) $value, 'updated_by' => $request->user()->id])->save();
                $this->ledger->record(new AuditRecord(
                    eventType: 'REPORT_SETTING_CHANGED', entityType: 'report_setting', entityId: $key,
                    old: [$key => $current[$key]], new: [$key => (int) $value], actorId: $request->user()->id,
                    description: 'تغيير إعداد التقارير',
                ));
            }
        });

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'حُفظت إعدادات التقارير.', 'data' => ['settings' => $this->current()]]);
    }

    /** @return array<string, int> */
    private function current(): array
    {
        $stored = ReportSetting::query()->whereNull('academic_year_id')->pluck('value', 'key')->all();
        $out = [];
        foreach (ReportSetting::KEYS as $key) {
            $out[$key] = (int) ($stored[$key] ?? config('reports.' . $key));
        }

        return $out;
    }
}
