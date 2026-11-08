<?php

namespace Tests\Feature\Results;

use App\Events\MarkChangedAfterApproval;
use App\Events\SheetCentralApproved;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/** T027: stale flags after a post-approval mark change, the central-approval trigger, and what the inputs hash covers. */
class ResultStalenessTest extends ResultsTestCase
{
    private function service(): ResultComputationService
    {
        return app(ResultComputationService::class);
    }

    public function test_a_mark_changed_after_approval_flips_the_rows_to_stale_and_audits_it(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $this->service()->computeForEnrollment($e->id, 'FIRST');

        event(new MarkChangedAfterApproval($e->id, $this->subjectByCode(1101), $this->yearId, $this->branchA->id, 'FIRST'));

        $row = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->firstOrFail();
        $this->assertSame('STALE', $row->state);
        $this->assertSame('PROMOTED', $row->outcome, 'a stale row keeps its last value until recomputed');
        $this->assertSame('STALE', SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('subject_id', $this->subjectByCode(1101))->value('state'));
        $this->assertSame('COMPUTED', SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('subject_id', $this->subjectByCode(1102))->value('state'), 'only the changed subject is flagged');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RESULT_STALE')->count());

        // idempotent: a second event for the same enrollment adds nothing
        event(new MarkChangedAfterApproval($e->id, $this->subjectByCode(1101), $this->yearId, $this->branchA->id, 'FIRST'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RESULT_STALE')->count());
    }

    public function test_recomputing_restores_computed(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $this->service()->computeForEnrollment($e->id, 'FIRST');
        $this->service()->markStale($e->id, 'FIRST', $this->subjectByCode(1101));
        DB::table('marks')->where('mark_sheet_id', $sheets['1101:S2_EXAM']->id)->update(['raw_value' => 2.0]);

        $row = $this->service()->computeForEnrollment($e->id, 'FIRST');

        $this->assertSame('COMPUTED', $row->state);
        $this->assertSame('COMPUTED', SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('subject_id', $this->subjectByCode(1101))->value('state'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->count());
    }

    public function test_stale_rows_with_unchanged_inputs_are_also_restored(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $this->service()->computeForEnrollment($e->id, 'FIRST');
        $this->service()->markStale($e->id, 'FIRST');

        $this->assertSame('COMPUTED', $this->service()->computeForEnrollment($e->id, 'FIRST')->state);
    }

    public function test_central_approval_of_a_sheet_tries_to_compute_while_the_module_is_open(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $last = $sheets['1112:S2_EXAM'];
        $last->forceFill(['status' => MarkSheet::STATUS_BRANCH_APPROVED, 'requires_central' => true])->save();
        $event = new SheetCentralApproved($last->id, $this->branchA->id, $this->yearId, $this->level(1)->id, $last->subject_id, 'S2_EXAM', 'FIRST');

        // module closed (the default): the event is ignored, nothing is written
        event($event);
        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->count());

        $this->openResultsModule();
        event($event);
        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->count(), 'the last sheet is not centrally approved yet: still incomplete');

        $last->forceFill(['status' => MarkSheet::STATUS_CENTRAL_APPROVED])->save();
        event($event);
        $this->assertSame('PROMOTED', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->value('outcome'));

        $audit = DB::table('system_audit_trails')->where('event_type', 'RESULT_COMPUTED')->count();
        event($event); // idempotent
        $this->assertSame($audit, DB::table('system_audit_trails')->where('event_type', 'RESULT_COMPUTED')->count());
        $this->assertSame(1, EnrollmentResult::withoutGlobalScopes()->count());
    }

    public function test_a_failure_while_computing_never_breaks_the_central_approval(): void
    {
        $this->openResultsModule();
        $e = $this->enrollIn($this->yearId, $this->branchA); // the year has NO published rule set
        $sheet = $this->approvedSheet($this->branchA, 1, 1101, 'S2_EXAM', 'FIRST', $this->yearId, 'EXAM', true);
        $this->putMark($sheet, $e, 40.0);

        event(new SheetCentralApproved($sheet->id, $this->branchA->id, $this->yearId, $this->level(1)->id, $sheet->subject_id, 'S2_EXAM', 'FIRST'));

        $this->assertSame(0, EnrollmentResult::withoutGlobalScopes()->count());
    }

    public function test_the_inputs_hash_covers_marks_absences_type_exemptions_and_the_policy(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $sheets = $this->approveLevelMarks($this->branchA, 1, [$e->id => 'pass']);
        $enrollment = \App\Models\StudentEnrollment::withoutGlobalScopes()->findOrFail($e->id);
        $hash = fn (?\App\Domain\Rules\Snapshot\RuleSetSnapshot $snapshot = null) => $this->service()->evaluate($enrollment->fresh(), 'FIRST', $snapshot)->inputsHash;
        $base = $hash();

        $this->assertSame($base, $hash(), 'the same inputs hash the same');

        // 1. a raw mark
        DB::table('marks')->where('mark_sheet_id', $sheets['1102:S1_EXAM']->id)->update(['raw_value' => 20.0]);
        $byMark = $hash();
        $this->assertNotSame($base, $byMark);

        // 2. attendance: one more unexcused absence day inside the year
        DB::table('student_attendance')->insert([
            'student_id' => $e->student_id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId,
            'record_date' => '2031-10-05', 'status' => 'ABSENT', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $byAbsence = $hash();
        $this->assertNotSame($byMark, $byAbsence);

        // 3. exemption: the computer exemption drops subject 1111 from the inputs
        DB::table('students')->where('id', $e->student_id)->update(['computer_exempt' => true]);
        $byExemption = $hash();
        $this->assertNotSame($byAbsence, $byExemption);

        // 4. the rule set / policy content
        $v2 = $this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw) {
            $raw = ($this->policyA())($raw);
            $raw['policy']['second_round']['absence_limit_by_type']['REGULAR'] = 2;

            return $raw;
        }, 2);
        $this->actingAs($this->superAdmin());
        $published = app(\App\Services\Academic\RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($v2));
        $snapshot = app(RuleSetResolver::class)->snapshotOf($published);
        $byPolicy = $hash($snapshot);
        $this->assertNotSame($byExemption, $byPolicy);

        // 5. the enrollment type is part of the inputs (a different enrollment of the other type, same marks pattern)
        $intisab = $this->enrollIn($this->yearId, $this->branchB, 'INTISAB'); // another branch: the sheet slot of branch A is taken
        $this->approveLevelMarks($this->branchB, 1, [$intisab->id => 'pass'], 'INTISAB');
        $other = $this->service()->evaluate(\App\Models\StudentEnrollment::withoutGlobalScopes()->findOrFail($intisab->id), 'FIRST');
        $this->assertNotSame($base, $other->inputsHash);
    }
}
