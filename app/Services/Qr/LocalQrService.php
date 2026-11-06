<?php

namespace App\Services\Qr;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use RuntimeException;
use Throwable;

/**
 * Local QR generation (feature 001 US5). Shared service: INTEGRATION.md section 2.
 *
 * Pure PHP SVG output (no raster extension needed, no network). Nothing leaves the server.
 * Errors use RuntimeException with message = machine code and code = HTTP status:
 *   QR_UNAVAILABLE (503) when disabled or the library fails, QR_PAYLOAD_TOO_LONG (422).
 */
class LocalQrService
{
    public function svg(string $payload, int $size = 240, string $ecc = 'M'): string
    {
        if (! config('qr.enabled', true)) {
            throw new RuntimeException('QR_UNAVAILABLE', 503);
        }
        if (strlen($payload) > (int) config('qr.max_payload', 1000)) {
            throw new RuntimeException('QR_PAYLOAD_TOO_LONG', 422);
        }

        $level = match (strtoupper($ecc ?: (string) config('qr.ecc', 'M'))) {
            'L' => ErrorCorrectionLevel::L(),
            'Q' => ErrorCorrectionLevel::Q(),
            'H' => ErrorCorrectionLevel::H(),
            default => ErrorCorrectionLevel::M(),
        };

        try {
            $writer = new Writer(new ImageRenderer(new RendererStyle(max(32, $size), 2), new SvgImageBackEnd()));
            $svg = $writer->writeString($payload, 'UTF-8', $level);
        } catch (Throwable $e) {
            throw new RuntimeException('QR_UNAVAILABLE', 503, $e);
        }

        // Defensive: the library only emits geometry, but never let a script/foreign element through.
        if (preg_match('/<script|<foreignObject|href\s*=|javascript:/i', $svg)) {
            throw new RuntimeException('QR_UNAVAILABLE', 503);
        }

        return $svg;
    }

    public function dataUri(string $payload, int $size = 240, string $ecc = 'M'): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->svg($payload, $size, $ecc));
    }
}
