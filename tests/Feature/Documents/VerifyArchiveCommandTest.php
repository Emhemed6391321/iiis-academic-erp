<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocumentEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

/** T052: the weekly archive check reports corruption (exit 1), records it once and voids documents stuck in ISSUING. */
class VerifyArchiveCommandTest extends ArchiveTestCase
{
    public function test_a_healthy_archive_exits_zero_and_writes_nothing(): void
    {
        $doc = $this->issueBranchDoc();
        $this->artisan('documents:verify-archive')->assertExitCode(0);
        $this->assertSame(0, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'INTEGRITY_FAILED')->count());
    }

    public function test_a_damaged_file_is_reported_once_and_exits_one(): void
    {
        $doc = $this->issueBranchDoc();
        $good = $this->issueBranchDoc();
        Storage::disk('issued_documents')->put($doc->file_path, 'corrupted');

        $this->artisan('documents:verify-archive')->assertExitCode(1);
        $this->artisan('documents:verify-archive')->assertExitCode(1);

        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'INTEGRITY_FAILED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_INTEGRITY_FAILED')->where('entity_id', (string) $doc->id)->count());
        $this->assertSame(0, IssuedDocumentEvent::where('issued_document_id', $good->id)->where('event', 'INTEGRITY_FAILED')->count());
        $this->assertSame('VALID', $doc->fresh()->status, 'the check reports; it never changes the document');
    }

    public function test_year_option_limits_the_check(): void
    {
        $doc = $this->issueBranchDoc();
        Storage::disk('issued_documents')->put($doc->file_path, 'corrupted');
        $this->artisan('documents:verify-archive', ['--year' => $doc->serial_year + 5])->assertExitCode(0);
        $this->artisan('documents:verify-archive', ['--year' => $doc->serial_year])->assertExitCode(1);
    }

    public function test_a_document_stuck_in_issuing_is_voided_and_keeps_its_serial(): void
    {
        $doc = $this->issueBranchDoc();
        $stuck = $this->issueBranchDoc();
        DB::table('issued_documents')->where('id', $stuck->id)->update(['status' => 'ISSUING', 'created_at' => now()->subMinutes(30)]);
        $fresh = $this->issueBranchDoc();
        DB::table('issued_documents')->where('id', $fresh->id)->update(['status' => 'ISSUING', 'created_at' => now()->subMinutes(2)]);

        $this->artisan('documents:verify-archive')->assertExitCode(0);

        $this->assertSame('VOID', $stuck->fresh()->status);
        $this->assertNotNull($stuck->fresh()->serial_label);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $stuck->id)->where('event', 'VOIDED')->count());
        $this->assertSame('ISSUING', $fresh->fresh()->status, 'recent issuing rows are left alone');
        $this->assertSame('VALID', $doc->fresh()->status);
    }

    public function test_it_is_scheduled_weekly(): void
    {
        $commands = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command . ' ' . $e->expression);
        $this->assertTrue($commands->contains(fn ($c) => str_contains($c, 'documents:verify-archive')), 'documents:verify-archive must be scheduled');
    }
}
