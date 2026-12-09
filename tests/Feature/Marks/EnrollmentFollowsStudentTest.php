<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\BuildsStudentUpdatePayload;

/**
 * Owner decision 2026-12-09: a student whose level or enrollment type is changed on the student record during the year must not
 * stay in the old level's mark sheets. The current year's enrollment follows the record (old row voided, corrected row created),
 * and the next roster sync takes the student out of the old sheet. A year with a final status refuses the edit, saving nothing.
 */
class EnrollmentFollowsStudentTest extends MarksTestCase
{
    use BuildsSheets;
    use BuildsStudentUpdatePayload;

    private function edit(Student $student, array $overrides)
    {
        // a national number that passes the registration rules (first digit follows the gender), stored first so it is no change
        $student->forceFill(['national_id' => ($student->gender === 'FEMALE' ? '2' : '1') . str_pad((string) $student->id, 11, '0', STR_PAD_LEFT)])->saveQuietly();

        return $this->actingAs($this->superAdmin())->putJson("/api/v1/students/{$student->id}",
            $this->storedUpdatePayload($student->fresh(), $overrides + ['reason' => 'تصحيح السنة الدراسية بعد مراجعة الملف']));
    }

    public function test_a_new_level_on_the_record_moves_this_year_enrollment_and_the_sheet_drops_the_student(): void
    {
        $this->readyMarks();
        $enrollment = $this->enrollmentFor($this->branchA);
        $manager = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($manager, $this->sheetPayload());
        $this->assertSame(Mark::ROSTER_ACTIVE, Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $enrollment->id)->value('roster_state'));

        $student = Student::withoutGlobalScopes()->findOrFail($enrollment->student_id);
        $student->forceFill(['current_study_year_id' => $enrollment->study_year_id, 'study_type' => $enrollment->enrollment_type])->saveQuietly();
        $third = $this->level(3)->id;

        $res = $this->edit($student, ['current_study_year_id' => $third])->assertOk();
        $this->assertNotNull($res->json('enrollment_corrected'));
        $this->assertStringContainsString('صُحّح قيد الطالب لهذا العام', $res->json('message'));

        $old = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
        $this->assertNotNull($old->voided_at, 'the old row is voided, never edited or deleted');
        $this->assertSame((int) $enrollment->study_year_id, (int) $old->study_year_id);
        $live = StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)->where('academic_year_id', $enrollment->academic_year_id)->where('active_slot', 1)->firstOrFail();
        $this->assertSame($third, (int) $live->study_year_id);
        $this->assertSame('REGULAR', $live->enrollment_type);
        $this->assertSame((int) $enrollment->branch_id, (int) $live->branch_id);

        $this->actingAs($manager)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster")->assertOk();
        $this->assertNotSame(Mark::ROSTER_ACTIVE, Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $enrollment->id)->value('roster_state'));
        $this->assertFalse(Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $live->id)->exists(), 'the corrected row belongs to another level');
    }

    public function test_a_new_enrollment_type_on_the_record_creates_a_row_of_that_type_in_the_same_level(): void
    {
        $this->readyMarks();
        $enrollment = $this->enrollmentFor($this->branchA);
        $student = Student::withoutGlobalScopes()->findOrFail($enrollment->student_id);
        $student->forceFill(['current_study_year_id' => $enrollment->study_year_id, 'study_type' => 'REGULAR'])->saveQuietly();

        $this->edit($student, ['study_type' => 'INTISAB'])->assertOk();

        $live = StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)->where('academic_year_id', $enrollment->academic_year_id)->where('active_slot', 1)->firstOrFail();
        $this->assertNotSame($enrollment->id, $live->id);
        $this->assertSame('INTISAB', $live->enrollment_type);
        $this->assertSame((int) $enrollment->study_year_id, (int) $live->study_year_id);
    }

    public function test_a_year_with_a_final_status_refuses_the_edit_and_saves_nothing(): void
    {
        $this->readyMarks();
        $enrollment = $this->enrollmentFor($this->branchA);
        $student = Student::withoutGlobalScopes()->findOrFail($enrollment->student_id);
        $student->forceFill(['current_study_year_id' => $enrollment->study_year_id, 'study_type' => 'REGULAR'])->saveQuietly();
        DB::table('student_enrollments')->where('id', $enrollment->id)->update(['annual_status' => 'PROMOTED']);

        $this->edit($student, ['current_study_year_id' => $this->level(3)->id])->assertStatus(422)->assertJsonPath('code', 'ENROLLMENT_FINAL');

        $this->assertSame((int) $enrollment->study_year_id, (int) $student->fresh()->current_study_year_id, 'the record is not changed either');
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id)->voided_at);
    }

    public function test_an_edit_that_does_not_touch_level_or_type_leaves_the_enrollment_alone(): void
    {
        $this->readyMarks();
        $enrollment = $this->enrollmentFor($this->branchA);
        $student = Student::withoutGlobalScopes()->findOrFail($enrollment->student_id);

        $this->edit($student, ['phone' => '0911111111'])->assertOk()->assertJsonPath('enrollment_corrected', null);
        $this->assertNull(StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id)->voided_at);
    }
}
