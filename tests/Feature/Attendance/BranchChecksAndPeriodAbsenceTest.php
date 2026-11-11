<?php

namespace Tests\Feature\Attendance;

use App\Models\AcademicYear;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\RegistrationTestCase;

/**
 * Leftovers of the attendance screen review: the period absence report respects its dates,
 * and the warning and guardian SMS routes refuse a student of another branch.
 */
class BranchChecksAndPeriodAbsenceTest extends RegistrationTestCase
{
    private function absent(int $studentId, int $branchId, string $date): void
    {
        DB::table('student_attendance')->insert([
            'student_id' => $studentId, 'branch_id' => $branchId,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
            'record_date' => $date, 'status' => 'ABSENT_UNEXCUSED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function periodRows(string $query)
    {
        return $this->actingAs($this->gm)
            ->getJson('/api/v1/attendance/reports?report_type=PERIOD_ABSENCE&min_absent_days=1' . $query);
    }

    public function test_period_report_keeps_boundary_days_and_drops_rows_outside(): void
    {
        $in = $this->studentA;
        $from = $this->makeStudentIn($this->branchA, '100000000011');
        $to = $this->makeStudentIn($this->branchA, '100000000012');
        $before = $this->makeStudentIn($this->branchA, '100000000013');
        $after = $this->makeStudentIn($this->branchA, '100000000014');
        $this->absent($in->id, $this->branchA->id, '2026-11-05');
        $this->absent($from->id, $this->branchA->id, '2026-11-02');
        $this->absent($to->id, $this->branchA->id, '2026-11-09');
        $this->absent($before->id, $this->branchA->id, '2026-11-01');
        $this->absent($after->id, $this->branchA->id, '2026-11-10');

        $res = $this->periodRows('&from_date=2026-11-02&to_date=2026-11-09')->assertOk();
        $ids = collect($res->json('report.rows'))->pluck('student_id')->all();
        sort($ids);
        $expected = [$in->id, $from->id, $to->id];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertSame('2026-11-02', $res->json('report.date_info.from_date'));
        $this->assertSame('2026-11-09', $res->json('report.date_info.to_date'));
    }

    public function test_period_report_without_dates_counts_everything(): void
    {
        $this->absent($this->studentA->id, $this->branchA->id, '2026-01-05');
        $this->absent($this->studentB->id, $this->branchB->id, '2026-11-10');

        $this->assertCount(2, $this->periodRows('')->assertOk()->json('report.rows'));
    }

    public function test_period_report_refuses_an_end_before_the_start(): void
    {
        $this->periodRows('&from_date=2026-11-09&to_date=2026-11-02')
            ->assertStatus(422)->assertJsonValidationErrors('to_date')
            ->assertJsonPath('errors.to_date.0', 'تاريخ النهاية يجب ألا يسبق تاريخ البداية.');
    }

    public function test_issue_warning_is_limited_to_the_own_branch(): void
    {
        $body = ['warning_level' => 'FIRST_WARNING', 'unexcused_days' => 5];

        $this->actingAs($this->managerA)->postJson("/api/v1/attendance/issue-warning/{$this->studentA->id}", $body)->assertSuccessful();
        $this->actingAs($this->managerA)->postJson("/api/v1/attendance/issue-warning/{$this->studentB->id}", $body)->assertNotFound();
        $this->actingAs($this->gm)->postJson("/api/v1/attendance/issue-warning/{$this->studentB->id}", $body)->assertSuccessful();
    }

    public function test_guardian_sms_checks_the_branch_before_answering_not_available(): void
    {
        $url = fn ($s) => "/api/v1/students/{$s->id}/file/send-guardian-sms";

        $this->actingAs($this->managerA)->postJson($url($this->studentA))->assertStatus(501);
        $this->actingAs($this->managerA)->postJson($url($this->studentB))->assertNotFound();
        $this->actingAs($this->gm)->postJson($url($this->studentB))->assertStatus(501);
    }
}
