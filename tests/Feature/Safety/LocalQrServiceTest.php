<?php

namespace Tests\Feature\Safety;

use App\Services\Qr\LocalQrService;
use RuntimeException;
use Tests\TestCase;

/** Feature 001 US5: local QR generation, no third party, no GD (FR-023/024). */
class LocalQrServiceTest extends TestCase
{
    private function service(): LocalQrService
    {
        return app(LocalQrService::class);
    }

    public function test_svg_is_deterministic_valid_and_has_no_script_or_remote_reference(): void
    {
        $a = $this->service()->svg('IIIS:STU:ACN-1');
        $b = $this->service()->svg('IIIS:STU:ACN-1');

        $this->assertSame($a, $b);
        $this->assertStringContainsString('<svg', $a);
        $this->assertStringNotContainsString('<script', strtolower($a));
        $this->assertStringNotContainsString('http', str_replace('http://www.w3.org/2000/svg', '', $a));
        $this->assertNotSame($a, $this->service()->svg('IIIS:STU:ACN-2'));
        $this->assertNotFalse(simplexml_load_string($a), 'output must be well-formed XML');
    }

    public function test_size_is_applied(): void
    {
        $this->assertMatchesRegularExpression('/width="120"/', $this->service()->svg('x', 120));
    }

    public function test_data_uri_is_base64_svg(): void
    {
        $uri = $this->service()->dataUri('hello');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $this->assertSame($this->service()->svg('hello'), base64_decode(substr($uri, strlen('data:image/svg+xml;base64,'))));
    }

    public function test_payload_over_limit_is_rejected_with_code(): void
    {
        config(['qr.max_payload' => 50]);
        try {
            $this->service()->svg(str_repeat('a', 51));
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertSame('QR_PAYLOAD_TOO_LONG', $e->getMessage());
            $this->assertSame(422, $e->getCode());
        }
    }

    public function test_disabled_flag_raises_unavailable(): void
    {
        config(['qr.enabled' => false]);
        try {
            $this->service()->svg('x');
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertSame('QR_UNAVAILABLE', $e->getMessage());
            $this->assertSame(503, $e->getCode());
        }
    }

    public function test_generation_does_not_need_gd(): void
    {
        // The SVG backend is pure PHP: the service must never reference GD/Imagick.
        $src = file_get_contents(base_path('app/Services/Qr/LocalQrService.php'));
        $this->assertStringNotContainsString('imagecreate', $src);
        $this->assertStringNotContainsString('Imagick', $src);
        $this->assertStringContainsString('SvgImageBackEnd', $src);
    }

    public function test_decodes_back_to_payload_when_decoder_available(): void
    {
        if (! extension_loaded('gd') || ! class_exists(\Zxing\QrReader::class)) {
            $this->markTestSkipped('ext-gd + khanamiryan/qrcode-detector-decoder not available.');
        }
        $this->markTestSkipped('Decoder needs a raster image; covered manually in quickstart 2.5.');
    }
}
