<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\StudentEnrollment;
use App\Services\Audit\AuditLedger;
use App\Exceptions\AuditWriteFailedException;
use App\Services\Documents\ArchiveStore;
use App\Services\Documents\DocumentIssuanceService;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssueRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Phase 2 checkpoint: a DocumentIssuanceService call with the stub template allocates, archives, signs and audits. */
class IssuanceFoundationTest extends DocumentsTestCase
{
    private function ready(): array
    {
        Storage::fake('issued_documents');
        foreach (DB::table('official_document_signatories')->where('document_code', 'conduct_cert')->get() as $row) {
            DB::table('official_document_signatories')->where('id', $row->id)->update([
                'custom_title_override' => $row->custom_title_override ?: 'مسمى', 'custom_name_override' => 'اسم ' . $row->slot_key,
            ]);
        }
        $enrollment = $this->enrollIn($this->branchA);

        return [$enrollment, $this->userWithRole('branch_exams_officer', $this->branchA)];
    }

    private function request(StudentEnrollment $e): IssueRequest
    {
        return new IssueRequest('CONDUCT_CERTIFICATE', $e->student_id, $e->id);
    }

    public function test_an_issued_document_is_archived_signed_and_audited(): void
    {
        [$enrollment, $officer] = $this->ready();

        $doc = app(DocumentIssuanceService::class)->issue($this->request($enrollment), $officer);

        $this->assertSame(IssuedDocument::STATUS_VALID, $doc->status);
        $this->assertSame('CCT-2026-00001', $doc->serial_label);
        $this->assertSame($this->branchA->id, $doc->branch_id);
        Storage::disk('issued_documents')->assertExists($doc->file_path);
        $this->assertSame(hash('sha256', Storage::disk('issued_documents')->get($doc->file_path)), $doc->file_sha256);
        $this->assertTrue(app(ArchiveStore::class)->verify($doc));

        $snapshot = DB::table('issued_document_snapshots')->where('issued_document_id', $doc->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('html', $snapshot->renderer);
        $this->assertNull($snapshot->rule_set_version_id, 'a document that prints no marks archives no rule version');
        $this->assertSame(hash('sha256', $snapshot->payload), $snapshot->payload_sha256);
        $this->assertStringContainsString($doc->serial_label, $snapshot->payload);

        $material = implode('|', [$doc->document_uuid, 'CONDUCT_CERTIFICATE', $doc->serial_label, $doc->file_sha256, $snapshot->payload_sha256]);
        $this->assertSame(hash_hmac('sha256', $material, config('app.document_signature_key')), $doc->hash_signature);

        $this->assertSame(['ISSUED'], DB::table('issued_document_events')->where('issued_document_id', $doc->id)->pluck('event')->all());
        $audit = DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_ISSUED')->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $doc->id, (string) $audit->entity_id);
    }

    public function test_the_html_archive_embeds_the_qr_and_the_server_signatories_and_computes_nothing(): void
    {
        [$enrollment, $officer] = $this->ready();
        $doc = app(DocumentIssuanceService::class)->issue($this->request($enrollment), $officer);
        $html = Storage::disk('issued_documents')->get($doc->file_path);

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('اسم approved_by', $html);
        $this->assertStringContainsString($doc->serial_label, $html);
        $template = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path('views/documents/generic.blade.php')));
        $this->assertSame(0, preg_match('/@php|\{\{[^}]*[-+*\/][^}]*\}\}/', $template), 'templates print values, they never compute');
    }

    public function test_a_gate_failure_consumes_no_serial_and_writes_nothing(): void
    {
        [$enrollment, $officer] = $this->ready();
        $other = $this->userWithRole('branch_exams_officer', $this->branchB);

        foreach ([
            ['WRONG_BRANCH', fn () => app(DocumentIssuanceService::class)->issue($this->request($enrollment), $other)],
            ['SCOPE_FORBIDDEN', fn () => app(DocumentIssuanceService::class)->issue(new IssueRequest('DIPLOMA_PASS_STATEMENT', $enrollment->student_id, $enrollment->id), $officer)],
        ] as [$code, $call]) {
            try {
                $call();
                $this->fail("{$code} expected");
            } catch (IssuanceBlocked $e) {
                $this->assertSame($code, $e->errorCode);
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
        $this->assertSame(0, DB::table('issued_document_events')->count());
    }

    public function test_a_student_without_an_active_enrollment_and_a_year_without_template_are_blocked(): void
    {
        [$enrollment, $officer] = $this->ready();
        $loose = $this->enrollStudent($this->branchA);
        try {
            app(DocumentIssuanceService::class)->issue(new IssueRequest('CONDUCT_CERTIFICATE', $loose->id, null), $officer);
            $this->fail('NOT_ENROLLED expected');
        } catch (IssuanceBlocked $e) {
            $this->assertSame('NOT_ENROLLED', $e->errorCode);
        }

        DB::table('document_templates')->update(['status' => 'RETIRED']);
        try {
            app(DocumentIssuanceService::class)->issue($this->request($enrollment), $officer);
            $this->fail('NO_TEMPLATE expected');
        } catch (IssuanceBlocked $e) {
            $this->assertSame('NO_TEMPLATE', $e->errorCode);
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_an_audit_failure_rolls_back_the_archive_record_and_voids_the_row(): void
    {
        [$enrollment, $officer] = $this->ready();
        $this->mock(AuditLedger::class)->shouldReceive('record')->andThrow(new AuditWriteFailedException('boom'));

        try {
            app(DocumentIssuanceService::class)->issue($this->request($enrollment), $officer);
            $this->fail('the issuance must fail when the audit fails (FR-027)');
        } catch (AuditWriteFailedException) {
        }

        $doc = IssuedDocument::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(IssuedDocument::STATUS_VOID, $doc->status);
        $this->assertSame(0, DB::table('issued_document_snapshots')->count());
        $this->assertSame(['VOIDED'], DB::table('issued_document_events')->pluck('event')->all());
        $this->assertSame([], Storage::disk('issued_documents')->allFiles(), 'the unreferenced partial file is removed');
        $this->assertSame('CCT-2026-00001', $doc->serial_label, 'the consumed number stays visible');
    }

    public function test_the_archive_store_never_overwrites_an_existing_path(): void
    {
        Storage::fake('issued_documents');
        $store = app(ArchiveStore::class);
        $path = $store->write(2026, 'CCT', 'CCT-2026-00001', 'html', '<p>a</p>');
        $this->expectException(\RuntimeException::class);
        try {
            $store->write(2026, 'CCT', 'CCT-2026-00001', 'html', '<p>b</p>');
        } finally {
            $this->assertSame('<p>a</p>', Storage::disk('issued_documents')->get($path));
        }
    }
}
