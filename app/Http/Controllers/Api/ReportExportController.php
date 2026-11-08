<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Reports\ReportException;
use App\Http\Controllers\Controller;
use App\Models\ReportRun;
use App\Services\Reports\Exporters\PdfExporter;
use App\Services\Reports\Exporters\ReportTable;
use App\Services\Reports\Exporters\XlsxExporter;
use App\Services\Reports\NamedListAuditor;
use App\Services\Reports\ReportConfig;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /api/v1/reports/{code}/export?format=xlsx|pdf|print (+ the report's own filters). Permission: reports.export AND the report's
 * own permission. The file is built from the SAME ReportResult as the screen. Order of events for a named list: validate -> run ->
 * row-cap check -> AUDIT (report_runs + AuditLedger) -> only then the bytes are produced. An audit failure means no file at all.
 */
class ReportExportController extends Controller
{
    private const FORMATS = ['xlsx', 'pdf', 'print'];

    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly NamedListAuditor $auditor,
        private readonly XlsxExporter $xlsx,
        private readonly PdfExporter $pdf,
    ) {}

    public function export(Request $request, string $code): Response
    {
        $started = microtime(true);
        $user = $request->user();
        $definition = $this->registry->find($code);
        abort_unless($user->hasPermission($definition['permission']), 403, 'لا تملك صلاحية هذا التقرير.');

        $format = (string) $request->query('format', 'xlsx');
        if (! in_array($format, self::FORMATS, true)) {
            throw ReportException::validation('format', 'صيغة التصدير غير صالحة.');
        }
        if ($format === 'pdf' && ! $this->pdf->available()) {
            throw new ReportException('تصدير PDF غير متاح حالياً؛ استخدم الطباعة أو ملف Excel.', 'PDF_UNAVAILABLE');
        }

        $filters = ReportFilters::fromRequest($request, $user);
        $cap = ReportConfig::exportRowCap();
        $result = $this->registry->run($code, array_merge($filters, ['page' => 1, 'per_page' => $cap + 1]), $user);
        $count = count($result->rows);
        if ($count > $cap) {
            throw new ReportException("عدد الصفوف ({$count}) يتجاوز سقف التصدير ({$cap}). ضيّق المرشحات (فرع أو مستوى أو مقرر) ثم أعد المحاولة.", 'ROW_CAP_EXCEEDED');
        }

        $logged = array_filter($filters, fn ($v, $k) => $v !== null && $v !== false && ! in_array($k, ['page', 'per_page'], true), ARRAY_FILTER_USE_BOTH);
        if ($this->registry->isNamedList($code, $filters)) {
            $this->auditor->record($user, $code, $logged, $count, $format, (int) ((microtime(true) - $started) * 1000)); // before any byte exists
        } else {
            ReportRun::create(['user_id' => $user->id, 'report_code' => $code, 'filters' => $logged, 'format' => $format, 'row_count' => $count, 'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'is_named_list' => false]);
        }

        [$body, $mime, $ext] = match ($format) {
            'xlsx' => [$this->xlsx->build($result, $user), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
            'pdf' => [$this->pdf->pdf($result, $user), 'application/pdf', 'pdf'],
            default => [$this->pdf->html($result, $user), 'text/html; charset=UTF-8', 'html'],
        };
        $name = ReportTable::filename($result, $ext);
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];
        if ($format !== 'print') {
            $headers['Content-Disposition'] = "attachment; filename=\"report.{$ext}\"; filename*=UTF-8''" . rawurlencode($name);
        }

        return response($body, 200, $headers);
    }
}
