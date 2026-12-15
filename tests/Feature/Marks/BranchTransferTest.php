<?php

namespace Tests\Feature\Marks;

use App\Models\AdministrativeDecision;
use App\Models\Marks\MarkSheet;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransfer;
use App\Services\Marks\MarkReader;
use App\Services\Marks\SheetFactory;
use App\Services\StudentTransferWorkflow;
use Illuminate\Support\Facades\DB;

/** A student who moves to another branch during the year: the enrollment, the marks already entered, and the seat number. */
class BranchTransferTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSeats;
    use BuildsSheets;

    private function transfer(StudentEnrollment $e, $to = null)
    {
        return $this->actingAs($this->superAdmin())->postJson("/api/v1/students/{$e->student_id}/file/transfer", [
            'to_branch_id' => ($to ?? $this->branchB)->id, 'reason' => 'انتقال سكن الأسرة',
        ]);
    }

    private function branchOf(StudentEnrollment $e): int
    {
        return (int) DB::table('student_enrollments')->where('id', $e->id)->value('branch_id');
    }

    /** @return int[] enrollments the sheet would ask for today */
    private function drift(MarkSheet $sheet): array
    {
        $d = app(SheetFactory::class)->rosterDrift($sheet->fresh());

        return ['added' => array_column($d['added'], 'enrollment_id'), 'left' => array_column($d['left'], 'enrollment_id')];
    }

    public function test_the_enrollment_moves_the_entered_mark_stays_counted_and_the_new_branch_enters_the_rest(): void
    {
        [$userA, [$e, $stays], $one, $two] = $this->entryWorld(2); // S1_EXAM of two subjects
        $this->saveSheet($userA, $one, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 21, 'expected_version' => 1],
            ['mark_id' => $this->markOf($one, $stays)->id, 'value' => 15, 'expected_version' => 1],
        ])->assertOk();

        $this->transfer($e)->assertOk();

        $this->assertSame($this->branchB->id, $this->branchOf($e));
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->count(), 'the same row moves');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_BRANCH_CHANGED')->count());

        // old branch: the sheet with the entered mark keeps the student; the sheet without one lets him go
        $this->assertSame(['added' => [], 'left' => []], $this->drift($one));
        $this->assertSame(['added' => [], 'left' => [$e->id]], $this->drift($two));
        MarkSheet::withoutGlobalScopes()->whereKey($one->id)->update(['status' => MarkSheet::STATUS_BRANCH_APPROVED, 'requires_central' => false]);
        $this->assertSame([21.0], array_column(app(MarkReader::class)->approvedMarksFor($e->id), 'value'));

        // new branch: only the mark that is still missing is asked for, even before the old branch synced its sheet
        $userB = $this->branchUser('branch_manager', $this->branchB);
        $view = $this->actingAs($userB)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->json('data');
        $this->assertCount(1, $view['cells']);
        $this->assertFalse($view['cells'][0]['editable'], 'the old branch owns its mark');
        $this->actingAs($userB)->postJson("/api/v1/marks/by-student/{$e->id}/prepare")->assertOk();
        $cellsB = DB::table('marks')->join('mark_sheets', 'mark_sheets.id', '=', 'marks.mark_sheet_id')->where('mark_sheets.branch_id', $this->branchB->id)
            ->where('marks.enrollment_id', $e->id)->where('mark_sheets.period_key', 'S1_EXAM')->pluck('mark_sheets.subject_id')->map(fn ($id) => (int) $id);
        $this->assertTrue($cellsB->contains($two->subject_id));
        $this->assertFalse($cellsB->contains($one->subject_id), 'a mark is never entered twice');
    }

    public function test_the_transfer_decision_is_visible_to_the_receiving_branch(): void
    {
        [, [$e]] = $this->entryWorld(1);

        $id = $this->transfer($e)->assertOk()->json('decision.id');

        $this->assertSame($this->branchB->id, (int) AdministrativeDecision::withoutGlobalScopes()->findOrFail($id)->counterparty_branch_id);
    }

    public function test_the_old_seat_number_is_retired_and_never_given_to_another_student(): void
    {
        $this->seatWorld();
        $moves = $this->named($this->branchA, 'أحمد');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->assertSame('2011001', $this->seatOf($moves));

        $this->transfer($moves)->assertOk();
        $this->assertNull($this->seatOf($moves));
        $this->assertNull(DB::table('student_enrollments')->where('id', $moves->id)->value('seat_number'));

        $new = $this->named($this->branchA, 'سالم');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->generateSeats($this->branchUser('branch_manager', $this->branchB))->assertOk();
        $this->assertSame('2011002', $this->seatOf($new), 'the retired number is skipped');
        $this->assertSame('2021001', $this->seatOf($moves), 'the new branch issues its own number');

        $this->transfer($moves, $this->branchA)->assertOk(); // and back again
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->assertSame('2011003', $this->seatOf($moves));
    }

    public function test_an_approved_result_refuses_the_transfer_and_saves_nothing_while_a_computed_one_moves_as_stale(): void
    {
        [, [$e]] = $this->entryWorld(1);
        $id = DB::table('enrollment_results')->insertGetId([
            'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST',
            'outcome' => 'PASS', 'state' => 'APPROVED', 'source' => 'COMPUTED', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->transfer($e)->assertStatus(422)->assertJsonPath('code', 'RESULT_APPROVED');
        $this->assertSame($this->branchA->id, $this->branchOf($e));
        $this->assertSame($this->branchA->id, (int) Student::withoutGlobalScopes()->find($e->student_id)->branch_id);
        $this->assertSame(0, StudentTransfer::withoutGlobalScopes()->count());

        DB::table('enrollment_results')->where('id', $id)->update(['state' => 'COMPUTED']);
        $this->transfer($e)->assertOk();
        $row = DB::table('enrollment_results')->find($id);
        $this->assertSame([$this->branchB->id, 'STALE'], [(int) $row->branch_id, $row->state]);
    }

    public function test_the_four_stage_transfer_and_a_branch_changed_on_the_record_move_the_enrollment_too(): void
    {
        [, [$e, $f]] = $this->entryWorld(2);
        $flow = app(StudentTransferWorkflow::class);
        $hq = $this->superAdmin();
        $t = $flow->initiateTransfer(Student::withoutGlobalScopes()->find($e->student_id), $this->branchB->id, 'انتقال سكن الأسرة', $this->branchUser('branch_manager'));
        $flow->reviewAcademicAffairs($t->fresh(), 'مستوف', true, $hq);
        $flow->acceptDestinationBranch($t->fresh(), 'مقبول', true, $this->branchUser('branch_manager', $this->branchB));
        $this->assertSame($this->branchA->id, $this->branchOf($e), 'nothing moves before the final approval');
        $flow->approveHQFinal($t->fresh(), 'اعتماد', $hq);
        $this->assertSame($this->branchB->id, $this->branchOf($e));

        DB::table('students')->where('id', $f->student_id)->update(['national_id' => '119980099887', 'gender' => 'MALE', 'birth_date' => '1998-01-01', 'birth_place' => 'طرابلس']);
        $student = Student::withoutGlobalScopes()->find($f->student_id);
        $this->actingAs($hq)->putJson("/api/v1/students/{$student->id}", ['branch_id' => $this->branchB->id, 'reason' => 'تصحيح فرع الطالب', 'birth_date' => '1998-01-01', 'birth_place' => 'طرابلس'] + $student->only([
            'first_name', 'father_name', 'grandfather_name', 'family_name', 'national_id', 'gender', 'study_type', 'current_study_year_id', 'department_id',
        ]))->assertOk();
        $this->assertSame($this->branchB->id, $this->branchOf($f));
    }

    public function test_an_enrollment_of_an_earlier_year_keeps_its_branch(): void
    {
        [, [$e]] = $this->entryWorld(1);
        DB::table('academic_years')->update(['is_current' => false]);
        DB::table('academic_years')->insert(['code' => '2032-2033', 'name' => 'عام 2032-2033', 'start_date' => '2032-09-01', 'end_date' => '2033-06-30', 'is_current' => true, 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->transfer($e)->assertOk();

        $this->assertSame($this->branchA->id, $this->branchOf($e));
    }
}
