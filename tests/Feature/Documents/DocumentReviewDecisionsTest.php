<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\OfficialDocumentSignatory;
use App\Services\SecureFileVaultService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 2.30.0: the owner's review of the printed documents. */
class DocumentReviewDecisionsTest extends PassFormTestCase
{
    private const CANCELLED = ['TRANSFER_PASS_FORM', 'TRANSFER_GENERAL_TRANSCRIPT', 'GRADE3_TRANSCRIPT', 'GRADE3_PASS_STATEMENT', 'DIPLOMA_GENERAL_TRANSCRIPT'];

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private function decide(): void
    {
        (require database_path('migrations/2027_04_04_000001_apply_document_review_decisions.php'))->up();
    }

    public function test_the_five_cancelled_documents_are_off_and_cannot_be_issued(): void
    {
        $this->openModule();
        $this->decide();

        $this->assertEqualsCanonicalizing(self::CANCELLED, DocumentType::where('is_active', false)->pluck('code')->all());
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJson(['gate' => 'NO_TEMPLATE']);
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_the_term_marks_sheet_gets_its_own_signature_slots_once(): void
    {
        $this->decide();
        $this->decide();

        $slots = OfficialDocumentSignatory::where('document_code', 'term_marks_sheet')->pluck('is_active', 'slot_key')->map(fn ($v) => (bool) $v)->all();
        $this->assertEquals(['prepared_by' => true, 'approved_by' => true, 'central_approved_by' => false, 'general_manager' => false], $slots);
    }

    public function test_the_diploma_form_prints_the_photo_the_totals_and_the_wording_of_the_student(): void
    {
        $this->openModule();
        $this->decide();
        Storage::fake('public');
        Storage::disk('public')->put('students/photos/a.png', base64_decode(self::PNG));
        $e = $this->approvedEnrollment();
        DB::table('students')->where('id', $e->student_id)->update(['profile_photo_path' => 'students/photos/a.png', 'gender' => 'FEMALE']);

        $id = $this->actingAs($this->userWithRole('hq_documents_unit_head'))->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_FORM'))->assertStatus(201)->json('data.id');
        $document = IssuedDocument::withoutGlobalScopes()->findOrFail($id);
        $html = Storage::disk('issued_documents')->get($document->file_path);

        $this->assertStringContainsString('استمارة نجاح بشهادة إتمام مرحلة الدبلوم', $html);
        $this->assertStringContainsString('الطالبة المذكورة أعلاه امتحنت في الدور الأول', $html);
        $this->assertStringContainsString('alt="صورة الطالب"', $html);
        $this->assertStringContainsString('الامتحان النهائي', $html);
        $this->assertStringNotContainsString('امتحان الدور الثاني', $html, 'a first-round form has no second-round column');
        $this->assertSame(12, substr_count($html, 'data-row="subject"'));
        $this->assertSame(2, substr_count($html, 'data-signature'));
        $this->assertGreaterThanOrEqual(2, substr_count($html, $document->serial_label));
        preg_match_all('/<tr data-row="subject">\s*<td>[^<]*<\/td>\s*<td class="num">[\d.]+<\/td>\s*<td class="num">([\d.]+)<\/td>/u', $html, $m);
        $this->assertCount(12, $m[1]);
        $this->assertMatchesRegularExpression('/المجموع العام<\/td>\s*<td class="num">[\d.]+<\/td>\s*<td class="num">' . preg_quote((string) (float) array_sum($m[1]), '/') . '<\/td>/u', $html);
        // the photo lives in the archived file, not a second time in the database
        $this->assertStringNotContainsString('data:image', (string) DB::table('issued_document_snapshots')->where('issued_document_id', $id)->value('payload'));
    }

    public function test_the_card_photo_is_embedded_and_a_missing_or_broken_file_is_left_out(): void
    {
        Storage::fake('public');
        $vault = app(SecureFileVaultService::class);
        Storage::disk('public')->put('students/photos/a.png', base64_decode(self::PNG));
        Storage::disk('public')->put('students/photos/b.jpg', 'not a picture');

        $this->assertStringStartsWith('data:image/', (string) $vault->thumbnail('/storage/students/photos/a.png'));
        $this->assertNull($vault->thumbnail('students/photos/b.jpg'));
        $this->assertNull($vault->thumbnail('students/photos/none.jpg'));
        $this->assertNull($vault->thumbnail(null));
    }
}
