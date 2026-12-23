<?php

namespace Tests\Feature\Results;

use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Services\Results\Dto\Evaluation;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\ResultComputationService;

/** Grade 3: the exam of a period is year coursework in the result; a rule without the split asks for no such cell. */
class PeriodExamResultTest extends ResultsTestCase
{
    use BuildsAppeals;

    private const CODE = 3101;

    /** period key => [term, field, sheet component] */
    private const CELLS = [
        'P1_COURSEWORK' => ['P1', 'coursework', MarkSheet::COMPONENT_PERIOD],
        'P1_EXAM' => ['P1', 'exam', MarkSheet::COMPONENT_PERIOD_EXAM],
        'P2_COURSEWORK' => ['P2', 'coursework', MarkSheet::COMPONENT_PERIOD],
        'P2_EXAM' => ['P2', 'exam', MarkSheet::COMPONENT_PERIOD_EXAM],
        'DIPLOMA_FINAL' => ['FINAL', 'exam', MarkSheet::COMPONENT_DIPLOMA_EXAM],
    ];

    private function split(): callable
    {
        return function (array $raw): array {
            $t = fn (string $k, string $kind, $cw, $ex) => ['key' => $k, 'kind' => $kind, 'label' => $k, 'max_coursework' => $cw, 'max_exam' => $ex, 'min_total' => null, 'min_exam' => null];
            foreach ($raw['rules'] as $i => $rule) {
                if ((int) $rule['subject_id'] === self::CODE && $rule['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['terms'] = [$t('P1', 'PERIOD', 8, 8), $t('P2', 'PERIOD', 8, 8), $t('FINAL', 'EXAM', null, 48)];
                }
            }

            return $raw;
        };
    }

    /**
     * Approved level-3 cells for every subject the rule gives a cell to. The subject under test gets $own (period key => value),
     * the others a middling mark. $skip lists period keys left out for the subject under test.
     *
     * @param  array<string, float>  $own
     */
    private function approveLevelThree(StudentEnrollment $e, array $own, array $skip = []): void
    {
        $snapshot = app(\App\Services\Academic\RuleSetResolver::class)->effectiveFor($this->yearId);
        foreach ($snapshot->subjectRules(3, 'REGULAR') as $rule) {
            $code = (int) $rule->officialCode;
            foreach (self::CELLS as $period => [$term, $field, $component]) {
                if (! $rule->hasCell($term, $field) || ($code === self::CODE && in_array($period, $skip, true))) {
                    continue;
                }
                if ($code === self::CODE) {
                    $value = $own[$period];
                } else {
                    $value = $field === 'exam' ? round($rule->maxExam * 0.8 / 100, 2) : round($rule->maxCoursework * 0.4 / 2 / 100, 2);
                }
                $sheet = $this->approvedSheet($this->branchA, 3, $code, $period, 'FIRST', $this->yearId, $component, $period === 'DIPLOMA_FINAL');
                $this->putMark($sheet, $e, (float) $value);
            }
        }
    }

    private function evaluate(StudentEnrollment $e): Evaluation|Incomplete
    {
        return app(ResultComputationService::class)->evaluate($e->fresh(), 'FIRST');
    }

    public function test_the_year_sheet_prints_the_final_exam_in_one_cell_over_the_coursework_and_exam_lines(): void
    {
        $this->publishRulesFor($this->yearId, $this->split());
        $e = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 3);
        $this->approveLevelThree($e, ['P1_COURSEWORK' => 7, 'P1_EXAM' => 6, 'P2_COURSEWORK' => 5, 'P2_EXAM' => 8, 'DIPLOMA_FINAL' => 30]);
        app(ResultComputationService::class)->computeForEnrollment($e->id, 'FIRST');
        $this->announce($this->branchA, $this->yearId);
        \App\Support\Modules\FeatureSwitch::set('official_documents', true);

        $html = $this->actingAs($this->superAdmin())->get('/api/v1/documents/sheets/term-marks?' . http_build_query([
            'sheet' => 'YEAR', 'year' => $this->yearId, 'level' => $e->study_year_id, 'branch_id' => $this->branchA->id,
        ]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<td class="num "\s+rowspan="2"\s*>30<\/td>/', $html);
    }

    public function test_with_the_split_the_period_exams_are_coursework_and_the_final_alone_is_the_exam(): void
    {
        $this->publishRulesFor($this->yearId, $this->split());
        $e = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 3);
        $this->approveLevelThree($e, ['P1_COURSEWORK' => 7, 'P1_EXAM' => 6, 'P2_COURSEWORK' => 5, 'P2_EXAM' => 8, 'DIPLOMA_FINAL' => 30]);

        $evaluation = $this->evaluate($e);

        $this->assertInstanceOf(Evaluation::class, $evaluation);
        $detail = $evaluation->subjects[$this->subjectByCode(self::CODE)]['detail'];
        $this->assertSame(5600, $detail['mark'], '7 + 6 + 5 + 8 + 30');
        $this->assertSame(2600, $detail['coursework'], 'the four period cells');
        $this->assertSame(3000, $detail['exam'], 'the final exam alone');
    }

    public function test_a_split_rule_with_a_missing_period_exam_cell_is_incomplete(): void
    {
        $this->publishRulesFor($this->yearId, $this->split());
        $e = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 3);
        $this->approveLevelThree($e, ['P1_COURSEWORK' => 7, 'P1_EXAM' => 6, 'P2_COURSEWORK' => 5, 'P2_EXAM' => 8, 'DIPLOMA_FINAL' => 30], ['P2_EXAM']);

        $evaluation = $this->evaluate($e);

        $this->assertInstanceOf(Incomplete::class, $evaluation);
        $this->assertSame([$this->subjectByCode(self::CODE)], $evaluation->missingSubjects);
    }

    public function test_an_un_split_rule_does_not_ask_for_a_period_exam_cell(): void
    {
        $this->publishRulesFor($this->yearId);
        $e = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 3);
        $this->approveLevelThree($e, ['P1_COURSEWORK' => 4, 'P2_COURSEWORK' => 4, 'DIPLOMA_FINAL' => 30]);

        $evaluation = $this->evaluate($e);

        $this->assertInstanceOf(Evaluation::class, $evaluation, $evaluation instanceof Incomplete ? 'missing: ' . json_encode($evaluation->missingSubjects) : '');
        $detail = $evaluation->subjects[$this->subjectByCode(self::CODE)]['detail'];
        $this->assertSame(3800, $detail['mark']);
        $this->assertSame(800, $detail['coursework']);
        $this->assertSame(3000, $detail['exam']);
    }
}
