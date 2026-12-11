<?php

namespace Tests\Feature\Results;

use App\Models\Marks\Mark;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultComputationService;
use ReflectionMethod;

/** Grade 3 re-sit: the second-round mark replaces the final exam alone; the period exams stay, as year coursework. */
class PeriodExamResitTest extends ResultsTestCase
{
    private const CODE = 3101;

    public function test_a_resit_replaces_the_final_exam_and_keeps_the_period_exams(): void
    {
        $this->publishRulesFor($this->yearId, function (array $raw): array {
            $t = fn (string $k, string $kind, $cw, $ex) => ['key' => $k, 'kind' => $kind, 'label' => $k, 'max_coursework' => $cw, 'max_exam' => $ex, 'min_total' => null, 'min_exam' => null];
            foreach ($raw['rules'] as $i => $rule) {
                if ((int) $rule['subject_id'] === self::CODE && $rule['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['terms'] = [$t('P1', 'PERIOD', 8, 8), $t('P2', 'PERIOD', 8, 8), $t('FINAL', 'EXAM', null, 48)];
                }
            }

            return $raw;
        });
        $subject = $this->subjectByCode(self::CODE);
        $rule = app(RuleSetResolver::class)->effectiveFor($this->yearId)->rule(3, $subject, 'REGULAR');

        $inputs = [$subject => ['terms' => [
            'P1' => ['coursework' => 7.0, 'exam' => 6.0],
            'P2' => ['coursework' => 5.0, 'exam' => 8.0],
            'FINAL' => ['exam' => 10.0],
        ]]];
        $value = fn (float $v) => ['status' => Mark::VALUE, 'value' => $v];
        $cells = [$subject => [
            'P1_COURSEWORK' => $value(7), 'P1_EXAM' => $value(6), 'P2_COURSEWORK' => $value(5), 'P2_EXAM' => $value(8), 'DIPLOMA_FINAL' => $value(10),
        ]];

        $method = new ReflectionMethod(ResultComputationService::class, 'replaceExam');
        $method->invokeArgs(app(ResultComputationService::class), [&$inputs, &$cells, $rule, $value(30), true]);

        $this->assertEquals(['coursework' => 7.0, 'exam' => 6.0], $inputs[$subject]['terms']['P1']);
        $this->assertEquals(['coursework' => 5.0, 'exam' => 8.0], $inputs[$subject]['terms']['P2']);
        $this->assertEquals(['exam' => 30.0], $inputs[$subject]['terms']['FINAL']);
        $this->assertTrue($inputs[$subject]['second_round_resit']);
        // the period cells keep their own marks; only the final-exam cells take the round mark
        $this->assertEquals(6.0, $cells[$subject]['P1_EXAM']['value']);
        $this->assertEquals(8.0, $cells[$subject]['P2_EXAM']['value']);
        $this->assertEquals(30.0, $cells[$subject]['DIPLOMA_FINAL']['value']);

        // the first-round exam shown beside the re-sit is the final exam alone
        $first = new ReflectionMethod(ResultComputationService::class, 'firstExamOf');
        $before = ['terms' => ['P1' => ['coursework' => 7.0, 'exam' => 6.0], 'P2' => ['coursework' => 5.0, 'exam' => 8.0], 'FINAL' => ['exam' => 10.0]]];
        $this->assertSame(1000, $first->invoke(app(ResultComputationService::class), $before, $rule)['value']);
    }
}
