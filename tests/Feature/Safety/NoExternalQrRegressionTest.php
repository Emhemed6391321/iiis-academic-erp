<?php

namespace Tests\Feature\Safety;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Feature 001 US5.3 / SC-006: no third-party QR service anywhere. */
class NoExternalQrRegressionTest extends TestCase
{
    private const NEEDLES = ['qrserver', 'create-qr-code', 'chart.googleapis.com/chart', 'qrcode.tec-it', 'goqr.me'];

    public function test_no_source_file_references_a_third_party_qr_service(): void
    {
        $hits = [];
        foreach (['app', 'resources', 'public/js'] as $dir) {
            $root = base_path($dir);
            if (! is_dir($root)) {
                continue;
            }
            foreach (File::allFiles($root) as $file) {
                if (! preg_match('/\.(php|js|css|html|vue|json|txt)$/i', $file->getFilename())) {
                    continue;
                }
                $text = strtolower(file_get_contents($file->getPathname()));
                foreach (self::NEEDLES as $needle) {
                    if (str_contains($text, $needle)) {
                        $hits[] = $dir . '/' . $file->getRelativePathname() . " ({$needle})";
                    }
                }
            }
        }
        $this->assertSame([], $hits, "third-party QR references found:\n" . implode("\n", $hits));
    }

    public function test_csp_does_not_allow_the_qr_host(): void
    {
        $csp = $this->get('/login')->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp);
        $this->assertStringNotContainsString('qrserver', $csp);
    }
}
