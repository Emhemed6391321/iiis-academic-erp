<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Results\ResultRelease;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/** T034 (US6): administrative reports over mark sheets and results. */
class AdminReportsTest extends ReportsTestCase
{
    private function fetch(string $path, array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/' . $path . '?' . http_build_query($q + ['academic_year_id' => $this->yearId]));
    }

    private function sheet(Branch $branch, int $subjectId, string $status = 'draft', string $period = 'S1_EXAM', string $component = 'EXAM'): int
    {
        return DB::table('mark_sheets')->insertGetId([
            'branch_id' => $branch->id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $subjectId,
            'period_key' => $period, 'round' => 'FIRST', 'component' => $component, 'status' => $status, 'requires_central' => false, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function mark(int $sheetId, StudentEnrollment $e, string $status, ?float $raw = null, float $max = 100): int
    {
        return DB::table('marks')->insertGetId([
            'mark_sheet_id' => $sheetId, 'enrollment_id' => $e->id, 'branch_id' => $e->branch_id, 'raw_value' => $raw, 'entry_status' => $status,
            'max_value' => $max, 'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_absence_by_subject_and_branch_and_names_only_on_the_drill_down(): void
    {
        [$s1, $s2] = $this->subjectIds(2);
        $a = $this->makeResult($this->branchA, ['name' => 'ليث']);
        $b = $this->makeResult($this->branchA, ['name' => 'مروان']);
        $c = $this->makeResult($this->branchB, ['name' => 'نبيل']);
        $sa = $this->sheet($this->branchA, $s1);
        $sb = $this->sheet($this->branchB, $s1);
        $this->mark($sa, $a, 'ABSENT_EXCUSED');
        $this->mark($sa, $b, 'VALUE', 80);
        $this->mark($sb, $c, 'ABSENT_UNEXCUSED');

        $r = $this->fetch('admin/absence')->assertOk();
        $rows = collect($r->json('data.rows'));
        $ra = $rows->firstWhere('branch_id', $this->branchA->id);
        $this->assertSame([2, 1, 0], [$ra['entered'], $ra['absent_excused'], $ra['absent_unexcused']]);
        $this->assertEqualsWithDelta(50.0, $ra['absent_pct'], 0.001);
        $this->assertStringNotContainsString('ليث', $r->getContent(), 'counts carry no names');

        $named = $this->fetch('admin/absence', ['with_names' => 1, 'branch_id' => $this->branchA->id])->assertOk();
        $names = collect($named->json('data.rows'))->pluck('student_name')->implode(' ');
        $this->assertStringContainsString('ليث', $names);
        $this->assertStringNotContainsString('نبيل', $names, 'foreign branch rows never appear');
        $this->assertStringNotContainsString('S1_EXAM', $named->getContent(), 'the period shows its Arabic name');
        $this->assertSame('غياب بعذر', $named->json('data.rows.0.kind'));
        $this->fetch('admin/absence', ['with_names' => 1])->assertStatus(422);
    }

    public function test_zero_marks_tell_a_recorded_zero_from_an_absence(): void
    {
        [$s1] = $this->subjectIds(1);
        $a = $this->makeResult($this->branchA, ['name' => 'سمير']);
        $b = $this->makeResult($this->branchA, ['name' => 'طارق']);
        $c = $this->makeResult($this->branchA, ['name' => 'عادل']);
        $sheet = $this->sheet($this->branchA, $s1);
        $this->mark($sheet, $a, 'VALUE', 0);
        $this->mark($sheet, $b, 'ABSENT_UNEXCUSED');
        $this->mark($sheet, $c, 'VALUE', 55);

        $rows = collect($this->fetch('admin/zeros', ['branch_id' => $this->branchA->id])->assertOk()->json('data.rows'));

        $this->assertCount(2, $rows);
        $this->assertSame('درجة صفرية مرصودة', $rows->first(fn ($r) => str_starts_with($r['student_name'], 'سمير'))['kind']);
        $this->assertSame('غياب بدون عذر', $rows->first(fn ($r) => str_starts_with($r['student_name'], 'طارق'))['kind']);
        $only = collect($this->fetch('admin/zeros', ['branch_id' => $this->branchA->id, 'kind' => 'zero'])->json('data.rows'));
        $this->assertCount(1, $only);
        $this->fetch('admin/zeros')->assertStatus(422);
    }

    public function test_completion_per_branch_period_and_subject(): void
    {
        [$s1, $s2, $s3] = $this->subjectIds(3);
        $this->sheet($this->branchA, $s1, 'central_approved');
        $this->sheet($this->branchA, $s2, 'branch_approved');
        $this->sheet($this->branchA, $s3, 'draft');
        $this->sheet($this->branchB, $s1, 'draft');

        $rows = collect($this->fetch('admin/completion')->assertOk()->json('data.rows'));
        $bySubject = $rows->where('branch', $this->branchA->name);

        $this->assertSame([1, 1, 1], [$bySubject->sum('central_approved'), $bySubject->sum('branch_approved'), $bySubject->sum('open')]);
        $this->assertEqualsWithDelta(66.67, $this->fetch('admin/completion', ['branch_id' => $this->branchA->id])->json('data.totals.completion_pct'), 0.01);
        $this->assertSame(0.0, (float) $rows->where('branch', $this->branchB->name)->first()['completion_pct']);
    }

    public function test_outliers_use_the_configured_threshold_and_need_a_branch_and_year(): void
    {
        [$s1, $s2, $s3] = $this->subjectIds(3);
        $e = $this->makeResult($this->branchA, ['name' => 'شاذ']);
        foreach ([$s1 => 90, $s2 => 90, $s3 => 20] as $subject => $value) {
            $this->mark($this->sheet($this->branchA, $subject), $e, 'VALUE', $value);
        }

        $r = $this->fetch('admin/outliers', ['branch_id' => $this->branchA->id])->assertOk();
        $rows = collect($r->json('data.rows'));
        $this->assertCount(3, $rows, 'the 20 against an average of 90 (diff 70) and each 90 against (90+20)/2 = 55 (diff 35) all exceed 30');
        $this->assertSame(30, $r->json('data.meta.threshold'));

        DB::table('report_settings')->where('key', 'outlier_threshold')->update(['value' => json_encode(60)]);
        $rows = collect($this->fetch('admin/outliers', ['branch_id' => $this->branchA->id])->json('data.rows'));
        $this->assertCount(1, $rows, 'threshold 60: only the 20 (diff 70)');
        $this->assertEqualsWithDelta(20.0, $rows[0]['mark_pct'], 0.001);

        $this->fetch('admin/outliers')->assertStatus(422);
        $this->actingAs($this->hq())->getJson('/api/v1/reports/admin/outliers?branch_id=' . $this->branchA->id)->assertStatus(422);
    }

    public function test_student_counts_by_level_and_gender(): void
    {
        $this->makeResult($this->branchA, ['gender' => 'MALE']);
        $this->makeResult($this->branchA, ['gender' => 'MALE']);
        $this->makeResult($this->branchA, ['gender' => 'FEMALE', 'level' => 2]);
        $this->makeResult($this->branchA, ['gender' => 'MALE', 'stat' => 'TRANSFERRED']);
        $this->makeResult($this->branchB, ['gender' => 'FEMALE']);

        $r = $this->fetch('admin/student-counts', ['branch_id' => $this->branchA->id])->assertOk();

        $this->assertSame(3, $r->json('data.totals.total'), 'the transferred student is not counted');
        $this->assertSame([2, 0], [$r->json('data.rows.0.males'), $r->json('data.rows.0.females')]);
        $this->assertSame(4, $this->fetch('admin/student-counts')->json('data.totals.total'));
    }

    public function test_struggling_counts_failed_subjects_behind_the_gate(): void
    {
        [$s1, $s2, $s3] = $this->subjectIds(3);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'name' => 'متعثر', 'subjects' => [$s1 => 'FAIL', $s2 => 'FAIL', $s3 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'name' => 'واحد', 'subjects' => [$s1 => 'FAIL', $s2 => 'PASS']]);
        $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);

        $this->fetch('admin/struggling', ['branch_id' => $this->branchA->id])->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');

        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $rows = collect($this->fetch('admin/struggling', ['branch_id' => $this->branchA->id])->assertOk()->json('data.rows'));
        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]['failed_subjects']);
        $this->assertCount(2, $this->fetch('admin/struggling', ['branch_id' => $this->branchA->id, 'min_failed' => 1])->json('data.rows'));
    }

    public function test_failed_subjects_list_names_the_subjects_and_finds_one_student(): void
    {
        [$s1, $s2, $s3] = $this->subjectIds(3);
        $one = $this->makeResult($this->branchA, ['stat' => 'FAILED', 'name' => 'راسب', 'subjects' => [$s1 => 'FAIL', $s2 => 'ABSENT', $s3 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'name' => 'آخر', 'subjects' => [$s1 => 'FAIL', $s2 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'name' => 'ناجح', 'subjects' => [$s1 => 'PASS']]);
        $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);
        $this->fetch('lists/failed-subjects', ['branch_id' => $this->branchA->id])->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');

        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $rows = collect($this->fetch('lists/failed-subjects', ['branch_id' => $this->branchA->id])->assertOk()->json('data.rows'));
        $this->assertCount(2, $rows, 'every student with one failed subject or more');
        $row = $rows->firstWhere('failed_subjects', 2);
        $name1 = \App\Models\Subject::find($s1)->nameIn($this->yearId);
        $name2 = \App\Models\Subject::find($s2)->nameIn($this->yearId);
        $this->assertStringContainsString($name1, $row['subjects']);
        $this->assertStringContainsString($name2 . ' (غياب)', $row['subjects']);

        $number = \App\Models\Student::find($one->student_id)->academic_number;
        $found = $this->fetch('lists/failed-subjects', ['branch_id' => $this->branchA->id, 'student' => $number])->assertOk()->json('data.rows');
        $this->assertCount(1, $found);
        $this->assertSame($number, $found[0]['academic_number']);

        $byName = $this->fetch('lists/failed-subjects', ['branch_id' => $this->branchA->id, 'student' => 'راسب'])->assertOk()->json('data.rows');
        $this->assertCount(1, $byName, 'a name search finds the student');
        $this->assertSame($number, $byName[0]['academic_number']);
    }

    public function test_reconciliation_compares_promoted_with_next_year_enrollments_and_is_central_only(): void
    {
        $promoted = $this->makeResult($this->branchA, ['stat' => 'PASSED']);
        $this->makeResult($this->branchA, ['stat' => 'PASSED']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        app(\App\Services\Academic\EnrollmentLedger::class)->create([
            'student_id' => $promoted->student_id, 'academic_year_id' => $this->year2Id, 'study_year_id' => $this->level(2)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'previous_enrollment_id' => $promoted->id,
        ]);

        $r = $this->fetch('reconciliation/post-promotion')->assertOk();
        $row = collect($r->json('data.rows'))->firstWhere('branch', $this->branchA->name);

        $this->assertSame([2, 1, 1], [$row['promoted'], $row['enrolled_next'], $row['difference']], 'the missing promotion is listed, not absorbed');
        $this->assertSame('يحتاج مراجعة', $row['status']);
        $this->fetch('reconciliation/post-promotion', [], $this->userWithRole('branch_manager', $this->branchA))->assertStatus(403);
        $this->actingAs($this->hq())->getJson('/api/v1/reports/reconciliation/post-promotion?academic_year_id=' . $this->year2Id)->assertStatus(422);
    }

    public function test_voided_marks_are_excluded_and_branch_isolation_holds(): void
    {
        [$s1] = $this->subjectIds(1);
        $a = $this->makeResult($this->branchA);
        $b = $this->makeResult($this->branchB);
        $voided = $this->mark($this->sheet($this->branchA, $s1), $a, 'ABSENT_UNEXCUSED');
        DB::table('marks')->where('id', $voided)->update(['import_voided_at' => now()]);
        $this->mark($this->sheet($this->branchB, $s1), $b, 'ABSENT_UNEXCUSED');

        $this->assertSame(0, $this->fetch('admin/absence', ['branch_id' => $this->branchA->id])->json('data.totals.absent'));
        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $this->assertSame(0, $this->fetch('admin/absence', [], $manager)->json('data.totals.absent'));
        foreach (['admin/absence', 'admin/zeros', 'admin/completion', 'admin/outliers', 'admin/student-counts', 'admin/struggling'] as $path) {
            $this->fetch($path, ['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        }
        $this->assertNotContains('early-warning', collect($this->actingAs($this->hq())->getJson('/api/v1/reports/catalog')->json('data.reports'))->pluck('code')->all());
    }

    public function test_a_student_absent_from_every_subject_is_on_the_failure_list_only(): void
    {
        [$s1, $s2] = $this->subjectIds(2);
        $e = $this->makeResult($this->branchA, ['stat' => 'ABSENT', 'subjects' => [$s1 => 'ABSENT', $s2 => 'ABSENT']]);
        DB::table('enrollment_results')->where('enrollment_id', $e->id)->update(['percentage' => null]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $q = ['branch_id' => $this->branchA->id];

        $this->assertCount(1, $this->fetch('lists/failed-subjects', $q)->assertOk()->json('data.rows'));
        $this->assertCount(0, $this->fetch('admin/struggling', $q + ['min_failed' => 1])->assertOk()->json('data.rows'), 'the struggling report is unchanged');
        $this->fetch('lists.failed-subjects/export', $q + ['format' => 'xlsx'], $this->superAdmin())->assertOk();
    }
}
