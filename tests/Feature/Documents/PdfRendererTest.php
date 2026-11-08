<?php

namespace Tests\Feature\Documents;

use App\Services\Pdf\PdfRenderer;
use App\Support\Documents\DocumentSettings;
use Illuminate\Support\Facades\DB;

/**
 * T020. LOCAL DEVELOPMENT CHECK ONLY (PHP 8.2, bundled DejaVu font): this is NOT the production spike gate (T001/T002), which must run
 * on the production FrankenPHP binary. The default renderer stays `html` until that spike passes.
 */
class PdfRendererTest extends DocumentsTestCase
{
    private function useMpdf(): void
    {
        if (! class_exists(\Mpdf\Mpdf::class)) {
            $this->markTestSkipped('mpdf/mpdf is not installed.');
        }
        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'mpdf']);
        config(['documents.mpdf_temp_dir' => sys_get_temp_dir() . '/mpdf-test-' . uniqid('', true)]);
    }

    public function test_it_is_unavailable_while_the_renderer_is_html_which_is_the_default(): void
    {
        $this->assertSame('html', config('documents.renderer'));
        $this->assertFalse(app(PdfRenderer::class)->available());
        $this->expectException(\RuntimeException::class);
        app(PdfRenderer::class)->fromHtml('<p>x</p>');
    }

    public function test_it_renders_an_arabic_page_to_pdf_bytes_when_the_renderer_is_mpdf(): void
    {
        $this->useMpdf();
        $this->assertSame('mpdf', DocumentSettings::renderer());
        $this->assertTrue(app(PdfRenderer::class)->available());

        $bytes = app(PdfRenderer::class)->fromHtml('<div dir="rtl"><h1>المعهد التخصصي للعلوم الشرعية</h1><p>استمارة نجاح رقم 12345</p><table border="1"><tr><td>القرآن</td><td>80</td></tr></table></div>');
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertGreaterThan(1000, strlen($bytes));
    }

    public function test_the_temp_directory_is_created_lazily(): void
    {
        $this->useMpdf();
        $dir = config('documents.mpdf_temp_dir');
        $this->assertDirectoryDoesNotExist($dir);
        app(PdfRenderer::class)->fromHtml('<p>x</p>');
        $this->assertDirectoryExists($dir);
    }

    public function test_it_never_imposes_a_time_limit_on_an_unlimited_process(): void
    {
        $this->useMpdf();
        $before = ini_get('max_execution_time');
        app(PdfRenderer::class)->fromHtml('<p>x</p>');
        $this->assertSame($before, ini_get('max_execution_time'), 'a render must not start a 30 second clock for the whole CLI / worker process');
    }

    public function test_it_is_unavailable_when_the_library_is_missing(): void
    {
        $this->useMpdf();
        $renderer = new class extends PdfRenderer {
            protected function libraryPresent(): bool
            {
                return false;
            }
        };
        $this->assertFalse($renderer->available());
    }
}
