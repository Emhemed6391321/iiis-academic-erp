<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportCodeMap;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T052: the institute of each historical year is kept as the file says; the student's current institute is the latest one (N-4); reading obeys BranchScope. */
class HistoricalBranchTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year, int $level, string $branch): array
    {
        return ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => (string) $level, 'branch_code' => $branch, 'enrollment_type_code' => '1'];
    }

    private function studentId(int $i): int
    {
        return (int) DB::table('students')->where('national_id', $this->studentRow($i)['identity_national_id'])->value('id');
    }

    public function test_a_student_who_moved_keeps_the_earlier_institute_per_year_and_the_latest_is_the_current_one(): void
    {
        $this->execute($this->stageApproved('students', [$this->studentRow(1)]))->assertExitCode(0);
        $this->execute($this->stageApproved('enrollments', [
            $this->enrollRow(1, '2018-2019', 1, '201'),
            $this->enrollRow(1, '2019-2020', 2, '202'),
        ]))->assertExitCode(0);

        $rows = DB::table('student_enrollments')->where('student_id', $this->studentId(1))->orderBy('academic_year_id')->pluck('branch_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([$this->branchA->id, $this->branchB->id], $rows, 'the earlier year stays at the first institute');
        $this->assertSame($this->branchB->id, (int) DB::table('students')->where('id', $this->studentId(1))->value('branch_id'), 'N-4: the latest enrollment decides');
    }

    public function test_a_closed_institute_is_kept_by_its_historical_code_and_only_warned(): void
    {
        $this->branchActive($this->branchB, false);
        $this->execute($this->stageApproved('students', [$this->studentRow(1)]))->assertExitCode(0);
        $id = $this->stage('enrollments', [$this->enrollRow(1, '2018-2019', 1, '202')]);
        $codes = $this->issueCodes($id);
        $this->assertSame(1, $codes['W_BRANCH_CLOSED'] ?? 0);
        $this->assertArrayNotHasKey('E_CODE_UNKNOWN', $codes);
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);
        $this->assertSame($this->branchB->id, (int) DB::table('student_enrollments')->where('import_batch_id', $id)->value('branch_id'), 'kept as the file says, not recoded to an open institute');
    }

    public function test_an_inactive_code_line_is_still_a_blocker_so_a_wrong_code_cannot_slip_in(): void
    {
        ImportCodeMap::where('map_type', 'branch')->where('external_code', '202')->update(['is_active' => false]);
        $this->execute($this->stageApproved('students', [$this->studentRow(1)]))->assertExitCode(0);
        $id = $this->stage('enrollments', [$this->enrollRow(1, '2018-2019', 1, '202')]);
        $this->assertArrayHasKey('E_CODE_UNKNOWN', $this->issueCodes($id));
        $this->approveBatch($id)->assertStatus(422);
    }

    public function test_reading_the_history_later_still_obeys_branch_scope(): void
    {
        $this->execute($this->stageApproved('students', [$this->studentRow(1), $this->studentRow(2)]))->assertExitCode(0);
        $this->execute($this->stageApproved('enrollments', [
            $this->enrollRow(1, '2018-2019', 1, '201'),
            $this->enrollRow(2, '2018-2019', 1, '202'),
        ]))->assertExitCode(0);

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $seen = StudentEnrollment::query()->where('source', 'IMPORT')->pluck('branch_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $this->assertSame([$this->branchA->id], $seen, 'a branch sees only the enrollments of its own institute id');

        $this->actingAs($this->superAdmin());
        $this->assertEqualsCanonicalizing([$this->branchA->id, $this->branchB->id], StudentEnrollment::query()->where('source', 'IMPORT')->pluck('branch_id')->map(fn ($v) => (int) $v)->unique()->all());
    }
}
