<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Services\Academic\RuleSetResolver;
use App\Services\Marks\MarkReader;

/** T003: the shared fixtures really build what the 005 story tests assume (two policies, a cohort, approved sheets, factories). */
class ResultsFixturesTest extends ResultsTestCase
{
    public function test_the_two_years_carry_different_year_policies(): void
    {
        $this->publishBothYears();
        $resolver = app(RuleSetResolver::class);
        $a = $resolver->effectiveFor($this->yearId)->policyRaw;
        $b = $resolver->effectiveFor($this->yearBId)->policyRaw;

        $this->assertSame(['REGULAR' => 4, 'INTISAB' => 3], $a['second_round']['absence_limit_by_type']);
        $this->assertSame(['REGULAR' => 3, 'INTISAB' => 3], $b['second_round']['absence_limit_by_type']);
        $this->assertSame('SECOND_ROUND', $a['second_round']['excused_absence_treatment']);
        $this->assertSame('SPECIAL_EXAM', $b['second_round']['excused_absence_treatment']);
        $this->assertSame(22, $a['registration_age']['intisab_min_age']);
        $this->assertSame(19, $b['registration_age']['intisab_min_age']);
        $this->assertSame(3, $a['appeals']['max_subjects']);
        $this->assertSame(2, $b['appeals']['max_subjects']);
    }

    public function test_each_branch_gets_a_six_enrollment_cohort(): void
    {
        $a = $this->cohort($this->branchA);
        $b = $this->cohort($this->branchB);

        $this->assertSame(['pass', 'fail', 'absent4', 'excused', 'round2fail', 'level3'], array_keys($a));
        $this->assertCount(6, $b);
        $this->assertSame(6, \App\Models\StudentEnrollment::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->count());
        $this->assertSame(3, (int) $a['level3']->studyYear->level_order ?? 3);
    }

    public function test_an_approved_sheet_with_marks_is_visible_to_the_004_reader(): void
    {
        $this->publishRules();
        $cohort = $this->cohort($this->branchA);
        $sheet = $this->approvedSheet($this->branchA, 1, 1101, 'S2_EXAM');
        $this->putMark($sheet, $cohort['pass'], 70.0);
        $this->putMark($sheet, $cohort['absent4'], 'ABSENT_UNEXCUSED');

        $marks = app(MarkReader::class)->approvedMarksFor($cohort['pass']->id, 'FIRST');
        $this->assertCount(1, $marks);
        $this->assertSame(70.0, (float) $marks[0]['value']);
        $this->assertSame('ABSENT_UNEXCUSED', app(MarkReader::class)->approvedMarksFor($cohort['absent4']->id, 'FIRST')[0]['status']);
    }

    public function test_the_result_factories_create_rows_with_and_without_provenance(): void
    {
        $this->publishRules();
        $e = $this->cohort($this->branchA)['pass'];

        $computed = EnrollmentResult::factory()->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'enrollment_id' => $e->id]);
        $this->assertSame('COMPUTED', $computed->fresh()->source);

        $imported = EnrollmentResult::factory()->imported()->round('FINAL')->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'enrollment_id' => $e->id]);
        $this->assertNull($imported->fresh()->inputs_hash);
        $this->assertSame('IMPORTED_OFFICIAL', $imported->fresh()->source);

        $subjectId = $this->subjectByCode(1101);
        $row = SubjectResult::factory()->create(['branch_id' => $this->branchA->id, 'enrollment_id' => $e->id, 'subject_id' => $subjectId]);
        $this->assertSame('PASS', $row->fresh()->outcome);
    }
}
