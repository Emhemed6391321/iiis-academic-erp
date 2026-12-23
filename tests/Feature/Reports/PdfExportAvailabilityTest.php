<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use App\Services\Reports\Exporters\PdfExporter;
use App\Services\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/** T040 (US8): PDF only through 006's PdfRenderer and only when available(); otherwise a printable page. */
class PdfExportAvailabilityTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeResult($this->branchA, ['name' => 'ليث']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
    }

    private function codes(): array
    {
        return collect($this->actingAs($this->hq())->getJson('/api/v1/reports/catalog')->json('data.reports'))->firstWhere('code', 'gender')['formats'];
    }

    private function export(string $format, string $path = 'gender')
    {
        return $this->actingAs($this->hq())->get('/api/v1/reports/' . $path . '/export?' . http_build_query(['academic_year_id' => $this->yearId, 'format' => $format]));
    }

    public function test_when_the_renderer_is_unavailable_pdf_is_not_offered_and_is_refused(): void
    {
        $this->assertSame(['screen', 'xlsx', 'print'], $this->codes());

        $this->export('pdf')->assertStatus(422)->assertJsonPath('code', 'PDF_UNAVAILABLE');
    }

    public function test_the_printable_page_works_without_any_pdf_library(): void
    {
        $r = $this->export('print')->assertOk();

        $this->assertStringContainsString('text/html', (string) $r->headers->get('Content-Type'));
        $html = $r->getContent();
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString(e(\App\Services\AdminSettingsService::letterhead()['department']), $html, 'the letterhead of the settings');
        $this->assertStringContainsString('نسب النجاح حسب الجنس', $html);
        $this->assertStringContainsString('<thead>', $html);
        $this->assertDoesNotMatchRegularExpression('#https?://#i', str_replace(url('/'), '', $html), 'no asset from another server');
        $this->assertStringNotContainsString('display:flex', $html);
    }

    public function test_when_available_the_pdf_starts_with_the_pdf_magic_and_is_offered(): void
    {
        if (! class_exists(\Mpdf\Mpdf::class)) {
            $this->markTestSkipped('mpdf/mpdf is not installed.');
        }
        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'mpdf']);
        config(['documents.mpdf_temp_dir' => sys_get_temp_dir() . '/mpdf-rep-' . uniqid('', true)]);

        $this->assertSame(['screen', 'xlsx', 'pdf'], $this->codes());
        $r = $this->export('pdf')->assertOk();

        $this->assertStringStartsWith('%PDF', $r->getContent());
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
    }

    public function test_orientation_is_landscape_above_eight_columns(): void
    {
        $cols = fn (int $n) => array_map(fn ($i) => ['key' => "c{$i}", 'label' => "ع{$i}"], range(1, $n));
        $exporter = app(PdfExporter::class);

        $this->assertSame('P', $exporter->orientation(new ReportResult('x', 'x', $cols(8), [])));
        $this->assertSame('L', $exporter->orientation(new ReportResult('x', 'x', $cols(9), [])));
    }

    public function test_008_does_not_own_the_pdf_library(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        $this->assertArrayHasKey('mpdf/mpdf', $composer['require'], 'declared once, by feature 006');
        $this->assertSame(1, substr_count((string) file_get_contents(base_path('composer.json')), 'mpdf/mpdf'));
    }
}
