<?php

namespace App\Services\Documents\Renderers;

use App\Services\Pdf\PdfRenderer;
use App\Support\Documents\DocumentSettings;

/** Picks the renderer from the `documents.renderer` setting; mpdf only when it is configured AND usable, otherwise the HTML snapshot. */
class DocumentRendererResolver
{
    public function __construct(private readonly PdfRenderer $pdf) {}

    public function resolve(): DocumentRenderer
    {
        if (DocumentSettings::renderer() === 'mpdf' && $this->pdf->available()) {
            return new MpdfRenderer($this->pdf);
        }

        return new HtmlSnapshotRenderer();
    }
}
