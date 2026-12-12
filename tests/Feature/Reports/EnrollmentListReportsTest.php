<?php

namespace Tests\Feature\Reports;

use App\Models\AdministrativeRequest;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;

/** Phase-3 items 21 and 23: the suspended-students list with the reason, and the exceptional-year list with the decision number. */
class EnrollmentListReportsTest extends ReportsTestCase
{
    private function fetch(string $path, array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/' . $path . '?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    public function test_suspended_list_reads_both_suspension_paths_with_the_reason(): void
    {
        $byLedger = $this->makeResult($this->branchA, ['name' => 'ليث']);
        app(EnrollmentLedger::class)->changeStatus($byLedger, 'SUSPENDED', 'إيقاف قيد بالقرار AD-1: ظروف صحية');

        $byOldFlow = $this->makeResult($this->branchA, ['name' => 'مروان']);
        DB::table('students')->where('id', $byOldFlow->student_id)->update(['academic_status' => 'SUSPENDED']);
        DB::table('student_status_history')->insert([
            'student_id' => $byOldFlow->student_id, 'old_status' => 'ENROLLED_ACTIVE', 'new_status' => 'SUSPENDED', 'event_type' => 'PAUSE',
            'reason' => 'سفر - موافقة', 'event_date' => '2026-12-01 09:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->makeResult($this->branchA, ['name' => 'سمير']); // enrolled, not suspended
        $other = $this->makeResult($this->branchB, ['name' => 'نبيل']);
        app(EnrollmentLedger::class)->changeStatus($other, 'SUSPENDED', 'سبب في فرع آخر');

        $r = $this->fetch('lists/suspended', ['branch_id' => $this->branchA->id])->assertOk();
        $rows = collect($r->json('data.rows'))->keyBy(fn ($row) => explode(' ', (string) $row['student_name'])[0]);
        $this->assertSame(['ليث', 'مروان'], $rows->keys()->sort()->values()->all());
        $this->assertSame('إيقاف قيد بالقرار AD-1: ظروف صحية', $rows['ليث']['reason']);
        $this->assertSame('سفر - موافقة', $rows['مروان']['reason']);
        $this->assertSame('2026-12-01', $rows['مروان']['since']);
        $this->assertSame(2, $r->json('data.totals.count'));

        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $this->fetch('lists/suspended', ['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        $this->fetch('lists/suspended')->assertStatus(422); // central user must name the branch
    }

    public function test_exceptional_year_list_shows_the_decision_number(): void
    {
        $req = AdministrativeRequest::forceCreate([
            'request_type' => 'EXCEPTIONAL_YEAR', 'status' => 'APPROVED', 'branch_id' => $this->branchA->id,
            'subject_name' => 'سنة استثنائية', 'justification' => 'سبب', 'national_id' => '8880000002',
        ]);
        $decision = DB::table('administrative_decisions')->insertGetId([
            'decision_number' => 'AD-2026-000123', 'request_id' => $req->id, 'outcome' => 'APPROVED', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $given = $this->makeResult($this->branchA, ['name' => 'عادل']);
        DB::table('student_enrollments')->where('id', $given->id)->update(['is_exceptional_year' => true, 'created_by_decision_id' => $decision]);
        $this->makeResult($this->branchA, ['name' => 'طارق']);

        $rows = $this->fetch('lists/exceptional-year', ['branch_id' => $this->branchA->id])->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('عادل', $rows[0]['student_name']);
        $this->assertSame('AD-2026-000123', $rows[0]['decision']);
        $this->assertSame('مقيد', $rows[0]['status']);

        $codes = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/catalog')->json('data.reports'))->pluck('code')->all();
        $this->assertContains('lists.suspended', $codes);
        $this->assertContains('lists.exceptional-year', $codes);
    }
}
