<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\StudentMarks;
use App\Domain\Rules\Input\SubjectMarks;
use PHPUnit\Framework\TestCase;

/** T019: G3 (computer minimum is data), G4 (2015-16 Usul 160 pack), G6 (two semesters, summed exam minimum). */
final class GoldenThresholdsTest extends TestCase
{
    public function test_g3_computer_minimum_32_passes_and_40_variant_is_data_not_code(): void
    {
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $at49 = SubjectMarks::fromArray(3111, ['total_only' => 49]);
        $this->assertSame('PASS', $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus'), $at49, $ctx)->toArray()['status']);
        $this->assertSame('PASS', $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus_computer40'), $at49, $ctx)->toArray()['status']);

        $at35 = SubjectMarks::fromArray(3111, ['total_only' => 35]);
        $withMin32 = $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus'), $at35, $ctx)->toArray();
        $this->assertSame('PASS', $withMin32['status']);
        $this->assertSame(3200, $withMin32['min']);

        $withMin40 = $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus_computer40'), $at35, $ctx)->toArray();
        $this->assertSame('FAIL', $withMin40['status']);
        $this->assertSame(4000, $withMin40['min']);
        $this->assertContains('TOTAL_MIN_NOT_MET', $withMin40['reason_codes']);
    }

    public function test_g4_2015_16_usul_needs_80_of_160_and_has_no_exam_minimum(): void
    {
        $engine = new RuleEngine();
        $rules = RuleFixtures::snapshot('y2015_16');
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $at79 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3105, ['total_only' => 79]), $ctx)->toArray();
        $this->assertSame('FAIL', $at79['status']);
        $this->assertContains('TOTAL_MIN_NOT_MET', $at79['reason_codes']);
        $this->assertSame(8000, $at79['min']);
        $this->assertNull($at79['exam_min_effective']);

        $at80 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3105, ['total_only' => 80]), $ctx)->toArray();
        $this->assertSame('PASS', $at80['status']);

        $full = [];
        foreach ($rules->subjectRules(3, 'REGULAR') as $rule) {
            $full[$rule->subjectId] = ['total_only' => $rule->maxMark / 100];
        }
        $level = $engine->evaluate($rules, StudentMarks::fromArray($full), $ctx)->toArray();
        $this->assertSame(112000, $level['total_max']);
    }

    public function test_g6_two_semesters_exam_minimum_is_computed_on_summed_exams_and_fails_at_21(): void
    {
        // C-12 raise (+1 on the exam minimum) would lift 21 to 22, so G6 isolates the threshold by disabling the raise.
        $rules = RuleFixtures::snapshot('y2018_plus', fn (array $raw) => RuleFixtures::withoutRaise($raw));
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(1, 'REGULAR', 'FIRST');

        $at21 = SubjectMarks::fromArray(1101, ['terms' => [
            'S1' => ['coursework' => 12, 'exam' => 10],
            'S2' => ['coursework' => 12, 'exam' => 11],
        ]]);
        $subject = $engine->evaluateSubject($rules, $at21, $ctx)->toArray();

        $this->assertSame(8000, $subject['max'], 'two semesters of 12/28 give 24/56 = 80');
        $this->assertSame(4500, $subject['mark'], 'total 45 >= 40');
        $this->assertSame(2200, $subject['exam_min_effective'], '40% of summed 56 is 22.4, NEAREST gives 22');
        $this->assertSame('FAIL', $subject['status']);
        $this->assertContains('EXAM_MIN_NOT_MET', $subject['reason_codes']);

        $at22 = SubjectMarks::fromArray(1101, ['terms' => [
            'S1' => ['coursework' => 12, 'exam' => 10],
            'S2' => ['coursework' => 12, 'exam' => 12],
        ]]);
        $this->assertSame('PASS', $engine->evaluateSubject($rules, $at22, $ctx)->toArray()['status']);
    }
}
