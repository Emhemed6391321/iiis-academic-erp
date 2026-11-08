<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Marks\BuildsSeats;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Feature\Marks\MarksTestCase;

/** K-1: the seat-numbers list and the printed mark sheet are PRINT ONLY: no archive row, no serial, one audit entry per print, branch isolated. */
class OperationalSheetsTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    private function ready(): void
    {
        $this->seatWorld();
        $this->publishRules();
        $this->openPeriod('S1_EXAM');
        FeatureSwitch::set('official_documents', true);
    }

    private function seatUrl(array $q = []): string
    {
        return '/api/v1/documents/sheets/seat-numbers?' . http_build_query($q + ['year' => $this->yearId, 'level' => $this->level(1)->id]);
    }

    private function printAudit(): int
    {
        return DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_SHEET_PRINTED')->count();
    }

    public function test_the_seat_list_prints_the_stored_numbers_without_archive_row_or_serial_and_audits_each_print(): void
    {
        $this->ready();
        $a = $this->named($this->branchA, 'أحمد');
        $b = $this->named($this->branchA, 'بكر');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $seatA = $this->seatOf($a);

        $manager = $this->branchUser('branch_manager');
        $html = $this->actingAs($manager)->get($this->seatUrl())->assertOk()->getContent();
        $this->assertStringContainsString($seatA, $html);
        $this->assertStringContainsString($this->seatOf($b), $html);
        $this->assertStringContainsString('أحمد', $html);
        $this->assertStringContainsString('قائمة أرقام الجلوس', $html);
        $this->assertStringNotContainsString('data-qr', $html);
        $this->assertStringNotContainsString('SNL-', $html);

        $this->assertSame(1, $this->printAudit());
        $this->actingAs($manager)->get($this->seatUrl())->assertOk();
        $this->assertSame(2, $this->printAudit(), 'one audit entry per print');
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('issued_document_events')->count());
        $entry = DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_SHEET_PRINTED')->first();
        $this->assertSame($manager->id, (int) $entry->user_id);
        $this->assertSame((int) $this->branchA->id, (int) $entry->branch_id);
    }

    public function test_the_seat_list_is_branch_isolated(): void
    {
        $this->ready();
        $this->named($this->branchA, 'أحمد');
        $other = $this->named($this->branchB, 'ياسر');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->generateSeats($this->branchUser('branch_manager', $this->branchB))->assertOk();

        $html = $this->actingAs($this->branchUser('branch_manager'))->get($this->seatUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('ياسر', $html);
        $this->assertStringNotContainsString($this->seatOf($other), $html);
        $this->actingAs($this->branchUser('branch_manager'))->getJson($this->seatUrl(['branch_id' => $this->branchB->id]))->assertStatus(403);
        $this->assertSame(1, $this->printAudit(), 'a refused print is not recorded as printed');
    }

    public function test_a_voided_enrollment_does_not_appear_on_the_seat_list(): void
    {
        $this->ready();
        $keep = $this->named($this->branchA, 'سالم');
        $gone = $this->named($this->branchA, 'منصور');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        DB::table('student_enrollments')->where('id', $gone->id)->update(['import_voided_at' => now()]);

        $html = $this->actingAs($this->branchUser('branch_manager'))->get($this->seatUrl())->assertOk()->getContent();
        $this->assertStringContainsString('سالم', $html);
        $this->assertStringNotContainsString('منصور', $html);
    }

    public function test_the_mark_sheet_prints_the_real_roster_for_any_status_and_carries_no_final_result(): void
    {
        $this->ready();
        $this->named($this->branchA, 'خالد');
        $manager = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM'));

        $html = $this->actingAs($manager)->get('/api/v1/documents/sheets/mark-sheet/' . $sheet->id)->assertOk()->getContent();
        $this->assertStringContainsString('كشف رصد الدرجات', $html);
        $this->assertStringContainsString('خالد', $html);
        $this->assertStringNotContainsString('النتيجة العامة', $html);
        $this->assertStringNotContainsString('data-qr', $html);
        $this->assertSame(1, $this->printAudit());
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_a_foreign_branch_sheet_is_404_and_a_voided_roster_row_is_not_printed(): void
    {
        $this->ready();
        $e = $this->named($this->branchA, 'خالد');
        $manager = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM'));

        $this->actingAs($this->branchUser('branch_manager', $this->branchB))->getJson('/api/v1/documents/sheets/mark-sheet/' . $sheet->id)->assertStatus(404);
        $this->assertSame(0, $this->printAudit());

        DB::table('marks')->where('mark_sheet_id', $sheet->id)->update(['import_voided_at' => now()]);
        $html = $this->actingAs($manager)->get('/api/v1/documents/sheets/mark-sheet/' . $sheet->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('خالد', $html);
    }

    public function test_permission_and_module_switch_apply(): void
    {
        $this->ready();
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson($this->seatUrl())->assertStatus(403);
        FeatureSwitch::set('official_documents', false);
        $this->actingAs($this->branchUser('branch_manager'))->getJson($this->seatUrl())->assertStatus(423);
    }

    public function test_the_documents_screen_offers_both_sheets(): void
    {
        $this->ready();
        $html = $this->actingAs($this->branchUser('branch_manager'))->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-od-sheets', $html);
    }
}
