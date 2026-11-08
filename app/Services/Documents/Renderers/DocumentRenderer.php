<?php

namespace App\Services\Documents\Renderers;

/** Turns a payload into the bytes that are archived (contracts/services.md). Templates print values; they never compute. */
interface DocumentRenderer
{
    /**
     * @param  array<string, mixed>  $payload  fixed keys of contracts/services.md
     * @param  array<string, mixed>  $templateConfig
     */
    public function render(string $view, array $payload, array $templateConfig): RenderedDocument;
}
