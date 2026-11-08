<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Services\Documents\DocumentSerialAssigner;
use Illuminate\Support\Facades\DB;

/** T047 / SC-002: two hundred allocations in one process never repeat a serial; the multi-process proof is tests/scripts/concurrent_issue.php. */
class ConcurrentIssuanceTest extends ArchiveTestCase
{
    public function test_two_hundred_allocations_give_unique_consecutive_serials(): void
    {
        $e = $this->approvedEnrollment();
        $issuer = $this->issuer();
        $type = $this->docType('TRANSFER_PASS_FORM');
        $assigner = app(DocumentSerialAssigner::class);

        for ($i = 0; $i < 200; $i++) {
            $assigner->allocate($type, 2026, $this->rowAttributes($e->student, $issuer));
        }

        $labels = DB::table('issued_documents')->pluck('serial_label')->all();
        $this->assertCount(200, $labels);
        $this->assertCount(200, array_unique($labels));
        $this->assertSame(range(1, 200), DB::table('issued_documents')->orderBy('serial_no')->pluck('serial_no')->map(fn ($n) => (int) $n)->all());
    }

    public function test_real_issues_in_a_row_stay_unique_and_a_void_number_is_not_reused(): void
    {
        $serials = [];
        for ($i = 0; $i < 12; $i++) {
            $serials[] = $this->issueBranchDoc()->serial_label;
        }
        $this->assertCount(12, array_unique($serials));
        $last = IssuedDocument::withoutGlobalScopes()->orderByDesc('serial_no')->first();
        DB::table('issued_documents')->where('id', $last->id)->update(['status' => 'VOID']);
        $next = $this->issueBranchDoc();
        $this->assertGreaterThan($last->serial_no, $next->serial_no);
    }
}
