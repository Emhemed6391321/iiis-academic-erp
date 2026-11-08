<?php

namespace App\Services\Reports\Exporters;

use App\Exceptions\Reports\ReportException;
use App\Models\User;
use App\Services\Pdf\PdfRenderer;
use App\Services\Reports\ReportResult;
use RuntimeException;

/**
 * PDF and printable HTML of a report, from the same ReportTable as the Excel file. PDF goes through feature 006's PdfRenderer
 * (default renderer is `html`, so PDF is offered only when available()); the printable HTML page is the fallback and works with no
 * PDF library. Tables only (no flex / grid), A4, landscape above 8 columns, header repeated on every page, footer with the filters,
 * the generation line and page n of N.
 */
class PdfExporter
{
    public const LANDSCAPE_ABOVE = 8;

    public function __construct(private readonly PdfRenderer $renderer) {}

    public function available(): bool
    {
        return $this->renderer->available();
    }

    public function orientation(ReportResult $result): string
    {
        return count($result->columns) > self::LANDSCAPE_ABOVE ? 'L' : 'P';
    }

    /** @return string PDF bytes */
    public function pdf(ReportResult $result, User $user): string
    {
        if (! $this->available()) {
            throw new ReportException('تصدير PDF غير متاح حالياً؛ استخدم الطباعة أو ملف Excel.', 'PDF_UNAVAILABLE');
        }
        try {
            return $this->renderer->fromHtml($this->html($result, $user, true), ['format' => 'A4', 'orientation' => $this->orientation($result)]);
        } catch (RuntimeException $e) {
            throw new ReportException('تعذر إنشاء ملف PDF؛ استخدم الطباعة أو ملف Excel.', 'PDF_UNAVAILABLE');
        }
    }

    /** The printable page (also the PDF source). */
    public function html(ReportResult $result, User $user, bool $forPdf = false): string
    {
        return view('reports.print', [
            'title' => $result->title, 'meta' => ReportTable::metaLines($result, $user), 'header' => ReportTable::header($result),
            'rows' => ReportTable::rows($result, true), 'totals' => ReportTable::totals($result, true), 'notes' => ReportTable::notes($result),
            'landscape' => $this->orientation($result) === 'L', 'forPdf' => $forPdf,
            'footer' => ReportTable::filtersLine((array) ($result->meta['filters'] ?? [])) . ' - ' . now()->format('Y-m-d H:i') . ' - ' . $user->name,
        ])->render();
    }
}
