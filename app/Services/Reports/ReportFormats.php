<?php

namespace App\Services\Reports;

use App\Models\User;

/**
 * Output formats offered in the catalog. `screen` always; `xlsx` once the Excel exporter exists and the user may export; `pdf` only
 * when feature 006's PdfRenderer is present AND reports it can render (the option is hidden otherwise, never offered and broken).
 */
final class ReportFormats
{
    public const XLSX_EXPORTER = 'App\\Services\\Reports\\Exporters\\XlsxExporter';
    public const PDF_EXPORTER = 'App\\Services\\Reports\\Exporters\\PdfExporter';
    public const PDF_RENDERER = 'App\\Services\\Pdf\\PdfRenderer';

    /** @return list<string> */
    public static function available(?User $user = null): array
    {
        $formats = ['screen'];
        if ($user !== null && ! $user->hasPermission('reports.export')) {
            return $formats;
        }
        if (class_exists(self::XLSX_EXPORTER)) {
            $formats[] = 'xlsx';
        }

        return self::pdfAvailable() ? [...$formats, 'pdf'] : $formats;
    }

    public static function pdfAvailable(): bool
    {
        return class_exists(self::PDF_EXPORTER) && class_exists(self::PDF_RENDERER) && app(self::PDF_RENDERER)->available();
    }
}
