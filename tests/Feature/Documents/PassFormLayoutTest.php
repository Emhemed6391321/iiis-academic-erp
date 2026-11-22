<?php

namespace Tests\Feature\Documents;

use App\Services\Pdf\PdfRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** T032: layout of the pass form. Tables only, RTL, nothing printed hidden. */
class PassFormLayoutTest extends PassFormTestCase
{
    public function test_the_html_snapshot_has_header_all_rows_signatures_and_no_hidden_containers(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');
        $html = Storage::disk('issued_documents')->get(DB::table('issued_documents')->where('id', $id)->value('file_path'));

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('وزارة الأوقاف والشؤون الإسلامية', $html);
        $this->assertSame(12, substr_count($html, 'data-row="subject"'));
        $this->assertStringContainsString('الإجمالي', $html);
        $this->assertStringContainsString('النسبة المئوية', $html);
        $this->assertStringContainsString('النتيجة العامة', $html);
        $this->assertSame(1, substr_count($html, 'data-signature'));
        // the logo travels inside the archived bytes, the font is IBM Plex, and numbers sit in left-to-right spans
        $this->assertStringContainsString('src="data:image/png;base64,', $html);
        $this->assertStringContainsString("'IBM Plex Sans Arabic'", $html);
        $this->assertMatchesRegularExpression('/<span class="num">[^<]+<\/span> هـ/u', $html);
        $this->assertDoesNotMatchRegularExpression('/display:\s*(flex|grid|none)|hidden/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\b(PROMOTED|FAILED|GRADUATED|REGULAR|INTISAB|PASS)\b/', strip_tags($html), 'no raw codes');
    }

    public function test_twelve_rows_fit_one_page_with_mpdf(): void
    {
        if (! app(PdfRenderer::class)->available()) {
            $this->markTestSkipped('mPDF is not usable here (no ext-gd); the production spike decides.');
        }
        $this->openModule();
        DB::table('administrative_settings')->where('key', 'documents.renderer')->update(['value' => 'mpdf']);
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');
        $pdf = Storage::disk('issued_documents')->get(DB::table('issued_documents')->where('id', $id)->value('file_path'));
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }
}
