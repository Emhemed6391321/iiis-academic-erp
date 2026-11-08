<?php

namespace App\Services\Documents\Renderers;

/** Fallback renderer: the rendered HTML itself is archived (with its SHA-256) and the browser prints it. */
class HtmlSnapshotRenderer implements DocumentRenderer
{
    public const VERSION = '1';

    public function render(string $view, array $payload, array $templateConfig): RenderedDocument
    {
        return new RenderedDocument($this->html($view, $payload, $templateConfig), 'text/html; charset=UTF-8', 'html', 'html', self::VERSION);
    }

    /** The HTML both renderers print from the same payload. */
    public function html(string $view, array $payload, array $templateConfig): string
    {
        return view($view, ['p' => $payload, 'config' => $templateConfig])->render();
    }
}
