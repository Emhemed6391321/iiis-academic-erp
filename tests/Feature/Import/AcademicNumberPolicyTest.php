<?php

namespace Tests\Feature\Import;

use App\Models\Student;
use App\Services\AcademicNumberGeneratorService;
use App\Services\Import\ImportExecutor;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T055: only students enrolled in the numbering year get a NEW academic number, at execution, through the existing generator (Q-007b, FR-023/024). */
class AcademicNumberPolicyTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
        config(['import.numbering_year_label' => '2026-2027']);
    }

    protected function tearDown(): void
    {
        ImportExecutor::$afterRowHook = null;
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year, int $level = 1): array
    {
        return ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => (string) $level, 'branch_code' => '201', 'enrollment_type_code' => '1'];
    }

    private function load(array $students, array $enrollments): int
    {
        $this->execute($this->stageApproved('students', $students))->assertExitCode(0);
        $id = $this->stageApproved('enrollments', $enrollments);
        $this->execute($id)->assertExitCode(0);

        return $id;
    }

    private function numberOf(int $i): ?string
    {
        return Student::withoutGlobalScopes()->where('national_id', $this->studentRow($i)['identity_national_id'])->value('academic_number');
    }

    public function test_a_student_enrolled_in_the_numbering_year_gets_a_gender_and_year_number_and_the_others_get_none(): void
    {
        $this->load(
            [$this->studentRow(1), $this->studentRow(2, ['gender_code' => '2']), $this->studentRow(3)],
            [$this->enrollRow(1, '2026-2027'), $this->enrollRow(2, '2026-2027'), $this->enrollRow(3, '2018-2019'), $this->enrollRow(3, '2019-2020', 2)],
        );
        $this->assertMatchesRegularExpression('/^126\d{4}$/', (string) $this->numberOf(1), 'male + year 26 + 4-digit sequence');
        $this->assertMatchesRegularExpression('/^226\d{4}$/', (string) $this->numberOf(2), 'female');
        $this->assertNotSame($this->numberOf(1), $this->numberOf(2));
        $this->assertNull($this->numberOf(3), 'a graduate of earlier years keeps only the legacy number (identity)');

        $this->assertSame(1, DB::table('import_issues')->where('code', 'W_NO_ACADEMIC_NUMBER')->count(), 'reported once for the student, not per row');
        $this->assertSame(1, DB::table('legacy_study_numbers')->where('student_id', DB::table('students')->where('national_id', $this->studentRow(3)['identity_national_id'])->value('id'))->count());
    }

    public function test_no_number_is_generated_during_upload_validation_or_the_students_phase(): void
    {
        $id = $this->stage('students', [$this->studentRow(1)]);
        $this->assertSame(0, DB::table('students')->whereNotNull('academic_number')->count());
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);
        $this->assertNull($this->numberOf(1), 'a student without an enrollment is not numbered by the students file');

        $e = $this->stage('enrollments', [$this->enrollRow(1, '2026-2027')]);
        $this->assertNull($this->numberOf(1), 'validating the enrollments file numbers nobody');
        $this->approveBatch($e)->assertOk();
        $this->assertNull($this->numberOf(1), 'approving numbers nobody');
        $this->execute($e)->assertExitCode(0);
        $this->assertNotNull($this->numberOf(1), 'execution does');
    }

    public function test_a_student_that_already_has_a_number_keeps_it_and_the_numbers_continue_the_existing_sequence(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001', 'gender' => 'MALE', 'academic_number' => '1260040']);
        $this->load([$this->studentRow(1)], [$this->enrollRow(1, '2026-2027')]);
        $this->assertSame('1260041', $this->numberOf(1), 'continues after the highest existing number of the prefix');
        $this->assertSame('1260040', Student::withoutGlobalScopes()->find($live->id)->academic_number);

        $this->execute((int) DB::table('import_batches')->where('template_type', 'enrollments')->value('id'))->assertExitCode(0);
        $this->assertSame('1260041', $this->numberOf(1), 'running again never issues a second number');
    }

    public function test_the_sequence_ceiling_fails_the_chunk_with_a_clear_message_and_keeps_the_earlier_chunks(): void
    {
        $this->execute($this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 8))))->assertExitCode(0);
        $live = $this->liveStudent(['national_id' => '219800000002', 'academic_number' => '1269994']);
        DB::table('students')->where('id', $live->id)->update(['academic_number' => '1269994']);

        $id = $this->stageApproved('enrollments', array_map(fn ($i) => $this->enrollRow($i, '2026-2027'), range(1, 8)));
        $this->execute($id)->assertExitCode(2);
        $batch = DB::table('import_batches')->find($id);
        $this->assertSame('failed', $batch->status);
        $this->assertSame('numbering', $batch->failed_phase);
        $this->assertStringContainsString('9999', (string) $batch->last_error);
        $numbers = Student::withoutGlobalScopes()->whereNotNull('import_row_id')->pluck('academic_number')->filter()->sort()->values()->all();
        $this->assertSame(['1269995', '1269996', '1269997', '1269998', '1269999'], $numbers, 'the first chunk stays; the failing chunk rolled back whole');
        $this->assertSame(8, DB::table('student_enrollments')->where('import_batch_id', $id)->count(), 'earlier phases are untouched');
    }

    public function test_a_unique_collision_is_retried_and_the_number_is_still_unique(): void
    {
        $this->app->instance(AcademicNumberGeneratorService::class, new class extends AcademicNumberGeneratorService
        {
            public int $stale = 0;

            protected function latestNumber(string $prefix): ?string
            {
                if ($this->stale++ < 2) {
                    return '1260009'; // a stale read, as if another registration had just taken 1260010
                }

                return parent::latestNumber($prefix);
            }
        });
        $this->app->forgetInstance(ImportExecutor::class);
        $live = $this->liveStudent(['national_id' => '219800000003']);
        DB::table('students')->where('id', $live->id)->update(['academic_number' => '1260010']);

        $this->load([$this->studentRow(1)], [$this->enrollRow(1, '2026-2027')]);
        $this->assertSame('1260011', $this->numberOf(1), 'the third attempt read the real maximum');
        $this->assertSame(0, DB::table('import_issues')->where('code', 'E_EXEC_CONFLICT')->count());
    }

    public function test_after_a_rollback_the_voided_students_number_stays_reserved(): void
    {
        $batch = $this->load([$this->studentRow(1)], [$this->enrollRow(1, '2026-2027')]);
        $number = $this->numberOf(1);
        $this->artisan('import:rollback', ['batch' => $batch, '--reason' => 'تراجع لاختبار حجز الرقم'])->assertExitCode(0);
        $this->artisan('import:rollback', ['batch' => 1, '--reason' => 'تراجع لاختبار حجز الرقم'])->assertExitCode(0);

        $row = DB::table('students')->where('national_id', $this->studentRow(1)['identity_national_id'])->first();
        $this->assertNotNull($row->import_voided_at);
        $this->assertSame($number, $row->academic_number, 'the number is not erased');
        $fresh = $this->liveStudent(['national_id' => '219800000004', 'gender' => 'MALE', 'enrolled_academic_year_id' => $this->yearId('2026-2027')]);
        $this->assertNotSame($number, app(AcademicNumberGeneratorService::class)->generate($fresh), 'the generator sees voided rows too, so the number is never reissued');
    }
}
