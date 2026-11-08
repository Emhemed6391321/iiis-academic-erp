<?php

namespace App\Services\Pdf;

use App\Support\Documents\DocumentSettings;
use RuntimeException;
use Throwable;

/**
 * HTML to PDF (mPDF), owned by feature 006 and consumed by 008 (INTEGRATION 2). Server-side, no external program.
 *
 * available() is false when the library or ext-mbstring is missing OR when documents.renderer is `html`, so callers fall back to the
 * HTML snapshot. The default renderer is `html` until the production spike (research R14) passes.
 */
class PdfRenderer
{
    public function available(): bool
    {
        return DocumentSettings::renderer() === 'mpdf' && $this->libraryPresent() && extension_loaded('mbstring');
    }

    /**
     * @param  array{format?:string, orientation?:string, margin_top?:int, margin_bottom?:int, margin_left?:int, margin_right?:int}  $options  margins in mm
     * @return string PDF bytes
     *
     * @throws RuntimeException PDF_UNAVAILABLE | PDF_RENDER_FAILED
     */
    public function fromHtml(string $html, array $options = []): string
    {
        if (! $this->available()) {
            throw new RuntimeException('PDF_UNAVAILABLE');
        }

        $this->guardResources();
        $tempDir = $this->tempDir();

        try {
            $mpdf = new \Mpdf\Mpdf($this->settings($options, $tempDir));
            if (! empty($options['watermark'])) {
                $mpdf->SetWatermarkText((string) $options['watermark'], 0.12);
                $mpdf->showWatermarkText = true;
            }
            $mpdf->WriteHTML($html);

            return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        } catch (Throwable $e) {
            throw new RuntimeException('PDF_RENDER_FAILED', 0, $e);
        }
    }

    public function version(): string
    {
        return defined('Mpdf\Mpdf::VERSION') ? (string) constant('Mpdf\Mpdf::VERSION') : 'unknown';
    }

    protected function libraryPresent(): bool
    {
        return class_exists(\Mpdf\Mpdf::class);
    }

    /** @return array<string, mixed> */
    private function settings(array $options, string $tempDir): array
    {
        $defaults = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $fonts = (new \Mpdf\Config\FontVariables())->getDefaults();

        $fontDirs = $defaults['fontDir'];
        $fontData = $fonts['fontdata'];
        $family = (string) config('documents.font_family', 'dejavusans');

        $path = (string) config('documents.fonts_path');
        foreach ((array) config('documents.custom_fonts', []) as $name => $files) {
            $present = $path !== '' && collect((array) $files)->every(fn ($file) => is_file($path . DIRECTORY_SEPARATOR . $file));
            if ($present) {
                $fontDirs[] = $path;
                $fontData[$name] = array_merge((array) $files, ['useOTL' => 0xFF, 'useKashida' => 75]);
            } elseif ($name === $family) {
                $family = 'dejavusans'; // a configured family whose files are missing never breaks issuing
            }
        }

        return [
            'mode' => 'utf-8',
            'format' => ($options['format'] ?? 'A4') . (($options['orientation'] ?? 'P') === 'L' ? '-L' : ''),
            'tempDir' => $tempDir,
            'fontDir' => $fontDirs,
            'fontdata' => $fontData,
            'default_font' => $family,
            'autoArabic' => true,
            'autoLangToFont' => false,
            'autoScriptToLang' => false,
            'directionality' => 'rtl',
            'margin_top' => $options['margin_top'] ?? 10,
            'margin_bottom' => $options['margin_bottom'] ?? 10,
            'margin_left' => $options['margin_left'] ?? 10,
            'margin_right' => $options['margin_right'] ?? 10,
        ];
    }

    /** Created lazily and writable, or a clear failure. */
    private function tempDir(): string
    {
        $dir = (string) config('documents.mpdf_temp_dir');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('PDF_TEMP_DIR_UNAVAILABLE');
        }
        if (! is_writable($dir)) {
            throw new RuntimeException('PDF_TEMP_DIR_UNAVAILABLE');
        }

        return $dir;
    }

    /** Memory / time guard: raise the limits for this request only, never lower them. */
    private function guardResources(): void
    {
        $wanted = $this->bytes((string) config('documents.mpdf_memory_limit', '256M'));
        $current = $this->bytes((string) ini_get('memory_limit'));
        if ($current !== -1 && $wanted > $current) {
            @ini_set('memory_limit', (string) config('documents.mpdf_memory_limit', '256M'));
        }
        // Only RAISE a finite limit. set_time_limit() restarts the clock for the rest of the process, so it must never be applied
        // to an unlimited one (CLI, queue workers, the test suite): that would kill the process 30 seconds later.
        $limit = (int) ini_get('max_execution_time');
        $wantedSeconds = (int) config('documents.mpdf_time_limit', 30);
        if ($limit !== 0 && $limit < $wantedSeconds) {
            @set_time_limit($wantedSeconds);
        }
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1' || $value === '') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
