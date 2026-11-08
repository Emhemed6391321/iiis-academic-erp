<?php

namespace Tests\Feature\Import;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Models\Scopes\NotVoided;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T007: HasImportProvenance hides voided imported rows on all six models without disturbing BranchScope. */
class ProvenanceScopeTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private const MODELS = [Student::class, StudentEnrollment::class, MarkSheet::class, Mark::class, EnrollmentResult::class, SubjectResult::class];

    public function test_all_six_models_carry_the_scope_and_the_imported_scope(): void
    {
        foreach (self::MODELS as $class) {
            $sql = $class::query()->toSql(); // booting the model registers its global scopes
            $this->assertTrue($class::hasGlobalScope(NotVoided::class), $class);
            $this->assertStringContainsString('import_voided_at', $sql, $class);
            $this->assertStringContainsString('import_batch_id', $class::imported()->toSql(), $class);
        }
    }

    public function test_a_voided_student_is_hidden_and_found_without_the_scope(): void
    {
        $this->actingAs($this->superAdmin());
        $keep = $this->enrollStudent($this->branchA);
        $voided = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $voided->id)->update(['import_batch_id' => 9, 'import_row_id' => 1, 'import_voided_at' => now()]);

        $this->assertNotNull(Student::find($keep->id));
        $this->assertNull(Student::find($voided->id));
        $this->assertNotNull(Student::withoutGlobalScope(NotVoided::class)->find($voided->id));
        $this->assertSame(1, Student::withoutGlobalScope(NotVoided::class)->imported()->count());
    }

    public function test_the_scope_does_not_replace_the_branch_scope(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchB);
        $voidedA = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $voidedA->id)->update(['import_voided_at' => now(), 'import_batch_id' => 1]);

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $ids = Student::pluck('id')->all();
        $this->assertContains($a->id, $ids);
        $this->assertNotContains($b->id, $ids, 'BranchScope still isolates');
        $this->assertNotContains($voidedA->id, $ids, 'NotVoided still hides');
        $this->assertContains($voidedA->id, Student::withoutGlobalScope(NotVoided::class)->pluck('id')->all());
    }

    public function test_voided_enrollments_are_hidden(): void
    {
        $this->actingAs($this->superAdmin());
        $s = $this->enrollStudent($this->branchA);
        $id = DB::table('student_enrollments')->insertGetId([
            'student_id' => $s->id, 'academic_year_id' => $this->currentYear()->id, 'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'annual_status' => 'ENROLLED', 'source' => 'IMPORT',
            'created_at' => now(), 'updated_at' => now(), 'import_batch_id' => 3, 'import_row_id' => 11,
        ]);
        $this->assertNotNull(StudentEnrollment::find($id));
        DB::table('student_enrollments')->where('id', $id)->update(['import_voided_at' => now()]);
        $this->assertNull(StudentEnrollment::find($id));
        $this->assertNotNull(StudentEnrollment::withoutGlobalScope(NotVoided::class)->find($id));
    }
}
