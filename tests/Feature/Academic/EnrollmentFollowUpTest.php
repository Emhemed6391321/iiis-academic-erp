<?php

namespace Tests\Feature\Academic;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T103 / SC-007: the legacy yearly progression leaves a two-row history when the flag is on, and nothing when it is off. */
class EnrollmentFollowUpTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearStudents();
        // feature 005 US7: the migration seeds rollover_v2 ON (legacy answers 410). These tests exercise the legacy ledger hook itself,
        // which stays reachable (documented as unsupported, K-10) once the setting is off.
        $this->setCentralSetting('rollover_v2', '0');
    }

    private const FLAG = 'academic.enrollment_ledger_on_promotion';

    private function progress(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/progression/execute', [
            'from_academic_year_id' => $this->currentYear()->id,
            'to_academic_year_id' => $this->otherYear()->id,
            'confirm_rollover' => true,
            'copy_courses' => false,
        ]);
    }

    public function test_signature_matches_integration_4_1(): void
    {
        $m = new ReflectionMethod(EnrollmentLedger::class, 'createFollowUp');
        $this->assertSame(['source', 'studyYearId', 'enrollmentType', 'toAcademicYearId', 'opts'], array_map(fn ($p) => $p->getName(), $m->getParameters()));
        $this->assertSame(StudentEnrollment::class, (string) $m->getParameters()[0]->getType());
        $this->assertSame(StudentEnrollment::class, (string) $m->getReturnType());
        $this->assertTrue($m->getParameters()[4]->isDefaultValueAvailable());
    }

    public function test_progression_with_the_flag_on_leaves_two_rows_per_student(): void
    {
        $this->setCentralSetting(self::FLAG, '1');
        $s = $this->enrollStudent($this->branchA);
        $old = app(EnrollmentLedger::class)->create([
            'student_id' => $s->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'BACKFILL',
        ]);

        $this->progress()->assertOk();

        $rows = StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($old->id, $rows[0]->id);
        $this->assertSame('BACKFILL', $rows[0]->source, 'the old row is kept unchanged');
        $this->assertSame($this->currentYear()->id, (int) $rows[0]->academic_year_id);
        $this->assertSame('PROMOTION', $rows[1]->source);
        $this->assertSame($old->id, (int) $rows[1]->previous_enrollment_id);
        $this->assertSame($this->level(2)->id, (int) $rows[1]->study_year_id);
        $this->assertSame($this->otherYear()->id, (int) $rows[1]->academic_year_id);
        $this->assertSame('ENROLLED', $rows[1]->annual_status);
        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame($this->level(2)->id, (int) $fresh->current_study_year_id);
        $this->assertSame($this->otherYear()->id, (int) $fresh->enrolled_academic_year_id);
    }

    public function test_a_student_without_a_ledger_row_gets_a_source_row_first(): void
    {
        $this->setCentralSetting(self::FLAG, '1');
        $s = $this->enrollStudent($this->branchA);

        $this->progress()->assertOk();

        $rows = StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('BACKFILL', $rows[0]->source);
        $this->assertSame($this->level(1)->id, (int) $rows[0]->study_year_id, 'the source keeps the level as it was before promotion');
        $this->assertSame($rows[0]->id, (int) $rows[1]->previous_enrollment_id);
    }

    public function test_graduates_get_no_follow_up_and_held_back_stay_on_their_level(): void
    {
        $this->setCentralSetting(self::FLAG, '1');
        $grad = $this->enrollStudent($this->branchA, ['current_study_year_id' => $this->level(3)->id]);
        $held = $this->enrollStudent($this->branchA);
        $course = \App\Models\Course::first();
        if ($course === null) {
            $this->markTestSkipped('seeded courses are required to fail a student');
        }
        $batch = \App\Models\GradeBatch::create([
            'batch_code' => 'B-' . uniqid(), 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->currentYear()->id,
            'study_year_id' => $this->level(1)->id, 'department_id' => $held->department_id, 'semester' => 1, 'status' => 'DRAFT',
        ]);
        DB::table('student_grades')->insert([
            'student_id' => $held->id, 'course_id' => $course->id, 'grade_batch_id' => $batch->id,
            'passed_total_rule' => 0, 'total_grade' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->progress()->assertOk();

        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $grad->id)->count(), 'only the source row');
        $heldRows = StudentEnrollment::withoutGlobalScopes()->where('student_id', $held->id)->orderBy('id')->get();
        $this->assertCount(2, $heldRows);
        $this->assertSame($this->level(1)->id, (int) $heldRows[1]->study_year_id);
        $this->assertSame($this->otherYear()->id, (int) $heldRows[1]->academic_year_id);
    }

    public function test_flag_off_means_no_ledger_writes_and_legacy_behaviour(): void
    {
        $this->setCentralSetting(self::FLAG, '0');
        $s = $this->enrollStudent($this->branchA);

        $this->progress()->assertOk();

        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->count());
        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame($this->level(2)->id, (int) $fresh->current_study_year_id);
        $this->assertSame($this->otherYear()->id, (int) $fresh->enrolled_academic_year_id);
    }

    public function test_a_missing_flag_row_counts_as_on(): void
    {
        // decision M-12: the ledger hook is ON by default, so a missing row writes the ledger
        DB::table('system_central_settings')->where('setting_key', self::FLAG)->delete();
        $s = $this->enrollStudent($this->branchA);

        $this->progress()->assertOk();

        $this->assertSame(2, StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->count(), 'source row + follow-up row');
        $this->assertTrue(app(\App\Services\Academic\EnrollmentLedger::class)->promotionHookEnabled());
    }

    public function test_create_follow_up_syncs_legacy_columns_only_behind_the_flag(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $src = app(EnrollmentLedger::class)->create([
            'student_id' => $s->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'BACKFILL',
        ]);

        $this->setCentralSetting(self::FLAG, '0');
        $next = app(EnrollmentLedger::class)->createFollowUp($src, $this->level(2)->id, 'REGULAR', $this->otherYear()->id);
        $this->assertSame($this->level(1)->id, (int) Student::withoutGlobalScopes()->find($s->id)->current_study_year_id, 'flag off: no legacy sync');
        $this->assertSame('PROMOTION', $next->source);

        $s2 = $this->enrollStudent($this->branchA);
        $src2 = app(EnrollmentLedger::class)->create([
            'student_id' => $s2->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'BACKFILL',
        ]);
        $this->setCentralSetting(self::FLAG, '1');
        app(EnrollmentLedger::class)->createFollowUp($src2, $this->level(2)->id, 'REGULAR', $this->otherYear()->id);
        $fresh = Student::withoutGlobalScopes()->find($s2->id);
        $this->assertSame($this->level(2)->id, (int) $fresh->current_study_year_id);
        $this->assertSame($this->otherYear()->id, (int) $fresh->enrolled_academic_year_id);
    }

    public function test_create_follow_up_is_idempotent_and_supports_a_provisional_intisab_renewal(): void
    {
        $s = $this->enrollStudent($this->branchA, ['study_type' => 'INTISAB']);
        $src = app(EnrollmentLedger::class)->create([
            'student_id' => $s->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'INTISAB', 'source' => 'BACKFILL',
        ]);

        $a = app(EnrollmentLedger::class)->createFollowUp($src, $this->level(1)->id, 'INTISAB', $this->otherYear()->id, ['annual_status' => 'PROVISIONAL']);
        $b = app(EnrollmentLedger::class)->createFollowUp($src, $this->level(1)->id, 'INTISAB', $this->otherYear()->id, ['annual_status' => 'PROVISIONAL']);

        $this->assertSame($a->id, $b->id);
        $this->assertSame('PROVISIONAL', $a->annual_status);
        $this->assertSame(2, StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->count());
    }

    public function test_a_failing_hook_rolls_the_whole_progression_back(): void
    {
        $this->setCentralSetting(self::FLAG, '1');
        $s = $this->enrollStudent($this->branchA);
        $real = app(EnrollmentLedger::class);
        $this->app->instance(EnrollmentLedger::class, new class($real) extends EnrollmentLedger {
            public function __construct(private EnrollmentLedger $real) {}

            public function createFollowUp(StudentEnrollment $source, int $studyYearId, string $enrollmentType, int $toAcademicYearId, array $opts = []): StudentEnrollment
            {
                throw new \RuntimeException('simulated ledger failure');
            }

            public function promotionHookEnabled(): bool
            {
                return true;
            }

            public function sourceForProgression(Student $student, int $fromYearId): ?StudentEnrollment
            {
                return $this->real->sourceForProgression($student, $fromYearId);
            }
        });

        $response = $this->progress();

        $this->assertGreaterThanOrEqual(500, $response->status());
        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame($this->level(1)->id, (int) $fresh->current_study_year_id, 'the student step is rolled back');
        $this->assertSame($this->currentYear()->id, (int) $fresh->enrolled_academic_year_id);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->count(), 'the source row is rolled back too');
    }
}
