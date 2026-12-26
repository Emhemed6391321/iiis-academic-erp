<?php

namespace Tests\Feature\Reports;

use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/** Contract item 2: students at risk of leaving, by fixed rules, with the reason of every row. */
class DropoutRiskReportTest extends ReportsTestCase
{
    /** @var array<int, int> */
    private array $sheets = [];

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/admin/dropout-risk?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    /** One mark in each of the first $n subjects. */
    private function marks(StudentEnrollment $e, int $n, string $status, ?float $raw = null): void
    {
        foreach ($this->subjectIds($n) as $subject) {
            $sheet = $this->sheets[$subject] ??= DB::table('mark_sheets')->insertGetId(['branch_id' => $e->branch_id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $subject,
                'period_key' => 'S1_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => 'draft', 'requires_central' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('marks')->insert(['mark_sheet_id' => $sheet, 'enrollment_id' => $e->id, 'branch_id' => $e->branch_id, 'raw_value' => $raw, 'entry_status' => $status, 'max_value' => 60,
                'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function days(StudentEnrollment $e, int $n, string $status): void
    {
        for ($i = 1; $i <= $n; $i++) {
            DB::table('student_attendance')->insert(['student_id' => $e->student_id, 'branch_id' => $e->branch_id, 'academic_year_id' => $this->yearId, 'record_date' => sprintf('2031-10-%02d', $i), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_each_rule_lists_the_student_with_its_reason_and_quiet_students_stay_out(): void
    {
        $make = fn (string $name) => $this->makeResult($this->branchA, ['name' => $name]);
        $this->marks($make('غائب'), 3, 'ABSENT_UNEXCUSED');
        $this->marks($make('ضعيف'), 3, 'VALUE', 29);
        $this->days($make('منقطع'), 9, 'ABSENT_UNEXCUSED');      // 9 of 60 days = 15%
        $this->days($make('إنذار'), 6, 'ABSENT_UNEXCUSED');      // 10%
        // none of these reaches two points
        $this->marks($make('نصف'), 3, 'VALUE', 30);              // exactly half is not under half
        $this->marks($make('معذور'), 3, 'ABSENT_EXCUSED');
        $this->marks($make('مادة'), 1, 'VALUE', 10);
        $this->days($make('بعذر'), 20, 'ABSENT_EXCUSED');
        $make('مجهول');
        $left = $make('محول');
        $this->marks($left, 3, 'ABSENT_UNEXCUSED');
        DB::table('student_enrollments')->where('id', $left->id)->update(['annual_status' => 'TRANSFERRED']);

        $r = $this->fetch(['branch_id' => $this->branchA->id])->assertOk();
        $rows = collect($r->json('data.rows'))->mapWithKeys(fn ($x) => [strtok($x['student_name'], ' ') => [$x['risk'], $x['reasons']]])->all();

        $this->assertSame([
            'غائب' => ['مرتفع', 'غاب بلا عذر في مقررات: 3'],
            'منقطع' => ['مرتفع', 'غياب يومي بلا عذر: 9 يوم'],
            'ضعيف' => ['متوسط', 'أقل من نصف الدرجة في مقررات: 3'],
            'إنذار' => ['متوسط', 'غياب يومي بلا عذر: 6 يوم'],
        ], $rows);
        $this->assertStringContainsString('المفحوصين 9، منهم 1 بلا', $r->json('data.meta.notes.0'));
    }

    public function test_a_repeated_level_counts_and_a_promotion_does_not(): void
    {
        foreach (['معيد' => 1, 'منقول' => 2] as $name => $level) {
            $now = $this->makeResult($this->branchA, ['name' => $name, 'level' => $level]);
            $before = DB::table('student_enrollments')->insertGetId(['student_id' => $now->student_id, 'academic_year_id' => $this->year2Id, 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
                'enrollment_type' => 'REGULAR', 'annual_status' => 'FAILED', 'source' => 'MANUAL', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('student_enrollments')->where('id', $now->id)->update(['previous_enrollment_id' => $before]);
        }
        $rows = $this->fetch(['branch_id' => $this->branchA->id])->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('يعيد السنة', $rows[0]['reasons']);
        $this->assertSame([], $this->fetch(['branch_id' => $this->branchA->id, 'study_level_id' => $this->level(2)->id])->json('data.rows'));
    }

    public function test_a_branch_sees_its_own_students_only(): void
    {
        $this->marks($this->makeResult($this->branchA, ['name' => 'غائب']), 3, 'ABSENT_UNEXCUSED');
        $this->fetch()->assertStatus(422); // the centre names a branch
        $other = $this->userWithRole('branch_manager', $this->branchB);
        $this->assertSame([], $this->fetch([], $other)->assertOk()->json('data.rows'));
        $this->fetch(['branch_id' => $this->branchA->id], $other)->assertForbidden();
        $this->assertCount(1, $this->fetch([], $this->userWithRole('branch_manager', $this->branchA))->json('data.rows'));
    }
}
