<?php

namespace App\Services\Documents\Renderers;

/** The result of rendering: the exact bytes to archive and how they were produced. */
final class RenderedDocument
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $mime,
        public readonly string $ext, // pdf | html
        public readonly string $renderer, // mpdf | html
        public readonly string $version,
    ) {}

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }
}
