<?php

namespace App\Services\Documents\Renderers;

use App\Services\Pdf\PdfRenderer;

/** PDF renderer: the same HTML as the snapshot renderer, converted by the shared PdfRenderer. */
class MpdfRenderer extends HtmlSnapshotRenderer
{
    public function __construct(private readonly PdfRenderer $pdf) {}

    public function render(string $view, array $payload, array $templateConfig): RenderedDocument
    {
        $margins = (array) ($templateConfig['margins_mm'] ?? []);
        $bytes = $this->pdf->fromHtml($this->html($view, $payload, $templateConfig), array_filter([
            'margin_top' => $margins['top'] ?? null,
            'margin_bottom' => $margins['bottom'] ?? null,
            'margin_left' => $margins['side'] ?? null,
            'margin_right' => $margins['side'] ?? null,
        ], fn ($v) => $v !== null));

        return new RenderedDocument($bytes, 'application/pdf', 'pdf', 'mpdf', $this->pdf->version());
    }
}
