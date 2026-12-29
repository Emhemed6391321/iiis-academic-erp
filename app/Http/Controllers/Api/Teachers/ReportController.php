<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Teachers\TeacherDepartment;
use App\Services\Teachers\TeacherReports;
use App\Support\InstituteClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Shuchkin\SimpleXLSXGen;

class ReportController extends Controller
{
    public function overview(Request $request, TeacherDepartment $department): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer', 'exists:branches,id']], [], ['branch_id' => 'الفرع']);

        return $this->ok($department->overview($request->user(), $data['branch_id'] ?? null));
    }

    public function show(Request $request, TeacherReports $reports, string $key): JsonResponse
    {
        return $this->ok($reports->build($key, $request->user(), $request->query()));
    }

    public function export(Request $request, TeacherReports $reports, AuditLedger $audit, string $key): Response
    {
        $user = $request->user();
        $report = $reports->build($key, $user, $request->query());

        // these two carry identity or phone numbers, like the audited export of the teachers list
        if (in_array($key, ['teachers', 'duplicates'], true)) {
            $audit->record(new AuditRecord(
                eventType: 'TEACHERS_LIST_EXPORTED', entityType: 'teacher_report', actorId: (int) $user->id,
                branchId: $user->hasGlobalAccessScope() ? $request->integer('branch_id') ?: null : (int) $user->branch_id,
                description: 'تصدير تقرير: ' . $report['title'], payload: ['report' => $key, 'rows' => count($report['rows'])],
            ));
        }

        // every text goes in as a raw string: typed values must not become formulas or markup
        $text = fn ($v) => is_string($v) ? SimpleXLSXGen::raw($v) : $v;
        $rows = [[$report['title']], ['طبع بواسطة: ' . $user->name . ' - ' . InstituteClock::show(now())], [], array_column($report['columns'], 'label')];
        foreach ($report['rows'] as $row) {
            $rows[] = array_map(fn ($column) => $row[$column['key']] ?? '', $report['columns']);
        }
        $rows[] = [];
        foreach ($report['summary'] as $line) {
            $rows[] = [$line['label'], $line['value']];
        }
        foreach ($report['notes'] as $note) {
            $rows[] = [$note];
        }
        $xlsx = SimpleXLSXGen::fromArray(array_map(fn ($r) => array_map($text, $r), $rows), mb_substr($report['title'], 0, 31));
        $xlsx->rightToLeft(true);

        return response((string) $xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="teachers-' . $key . '-' . now()->toDateString() . '.xlsx"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $data]);
    }
}
