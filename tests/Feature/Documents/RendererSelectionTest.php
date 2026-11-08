<?php

namespace Tests\Feature\Documents;

use App\Services\Documents\Renderers\DocumentRendererResolver;
use App\Services\Documents\Renderers\HtmlSnapshotRenderer;
use App\Services\Documents\Renderers\MpdfRenderer;
use Illuminate\Support\Facades\DB;

/** T021: the renderer follows `documents.renderer` (default html) and both renderers print the same payload-derived HTML. */
class RendererSelectionTest extends DocumentsTestCase
{
    private function payload(): array
    {
        return [
            'header' => ['gov' => 'دولة ليبيا', 'ministry' => 'وزارة', 'department' => 'إدارة', 'institute' => 'المعهد', 'city' => 'طرابلس', 'logos' => []],
            'doc' => ['title' => 'شهادة', 'serial' => 'CCT-2026-00001', 'qr_svg' => '<svg></svg>', 'issued_hijri' => '1448/05/21', 'issued_gregorian' => '2026-11-01', 'gender_forms' => []],
            'student' => ['full_name' => 'طالب تجريبي', 'mother_name' => 'أم', 'gender' => 'MALE', 'nationality' => 'ليبي', 'birth_date' => '2005-01-01', 'national_or_passport' => '1234567890', 'seat_no' => null],
            'enrollment' => ['type' => 'REGULAR', 'level' => 'السنة الأولى', 'section' => '', 'year_hijri' => '1448', 'year_gregorian' => '2026', 'branch' => 'فرع'],
            'rows' => [], 'totals' => [], 'signatories' => [['slot_key' => 'approved_by', 'title' => 'المدير', 'name' => 'فلان', 'show_name' => true, 'show_title' => true]],
            'footer' => ['text' => 'تذييل'],
        ];
    }

    private function config(): array
    {
        return ['header' => [], 'title' => 'شهادة', 'signature_slots' => [['slot_key' => 'approved_by']]];
    }

    public function test_the_default_resolution_is_the_html_snapshot_renderer(): void
    {
        $renderer = app(DocumentRendererResolver::class)->resolve();
        $this->assertInstanceOf(HtmlSnapshotRenderer::class, $renderer);
        $this->assertNotInstanceOf(MpdfRenderer::class, $renderer);
    }

    public function test_mpdf_is_chosen_only_when_configured_and_available(): void
    {
        if (! class_exists(\Mpdf\Mpdf::class)) {
            $this->markTestSkipped('mpdf/mpdf is not installed.');
        }
        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'mpdf']);
        $this->assertInstanceOf(MpdfRenderer::class, app(DocumentRendererResolver::class)->resolve());

        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'html']);
        $this->assertNotInstanceOf(MpdfRenderer::class, app(DocumentRendererResolver::class)->resolve());
    }

    public function test_the_html_renderer_stores_the_rendered_html_with_a_sha256(): void
    {
        $out = app(HtmlSnapshotRenderer::class)->render('documents.generic', $this->payload(), $this->config());

        $this->assertSame('html', $out->ext);
        $this->assertSame('text/html; charset=UTF-8', $out->mime);
        $this->assertSame('html', $out->renderer);
        $this->assertStringContainsString('CCT-2026-00001', $out->bytes);
        $this->assertStringContainsString('dir="rtl"', $out->bytes);
        $this->assertSame(hash('sha256', $out->bytes), $out->sha256());
    }

    public function test_both_renderers_print_identical_payload_derived_html(): void
    {
        if (! class_exists(\Mpdf\Mpdf::class)) {
            $this->markTestSkipped('mpdf/mpdf is not installed.');
        }
        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'mpdf']);
        config(['documents.mpdf_temp_dir' => sys_get_temp_dir() . '/mpdf-test-' . uniqid('', true)]);

        $html = app(HtmlSnapshotRenderer::class)->render('documents.generic', $this->payload(), $this->config())->bytes;
        $this->assertSame($html, app(MpdfRenderer::class)->html('documents.generic', $this->payload(), $this->config()));
        $pdf = app(MpdfRenderer::class)->render('documents.generic', $this->payload(), $this->config());
        $this->assertSame('pdf', $pdf->ext);
        $this->assertSame('application/pdf', $pdf->mime);
        $this->assertStringStartsWith('%PDF', $pdf->bytes);
    }
}
