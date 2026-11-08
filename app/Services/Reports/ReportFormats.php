<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Pdf\PdfRenderer;

/**
 * Output formats offered in the catalog. `screen` always; with `reports.export`: `xlsx`, and either `pdf` (only when feature 006's
 * PdfRenderer reports available()) or, when it does not, `print` (a printable HTML page). PDF is never offered and broken.
 */
final class ReportFormats
{
    /** @return list<string> */
    public static function available(?User $user = null): array
    {
        $formats = ['screen'];
        if ($user !== null && ! $user->hasPermission('reports.export')) {
            return $formats;
        }

        return [...$formats, 'xlsx', self::pdfAvailable() ? 'pdf' : 'print'];
    }

    public static function pdfAvailable(): bool
    {
        return app(PdfRenderer::class)->available();
    }
}
