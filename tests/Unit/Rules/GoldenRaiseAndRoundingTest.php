<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\SubjectMarks;
use PHPUnit\Framework\TestCase;

/** T020: G7 (+1 on subject total), G8 (+1 on exam minimum), G8b (C-12 both), G9 (rounding half up). */
final class GoldenRaiseAndRoundingTest extends TestCase
{
    public function test_g7_total_one_mark_short_is_raised_and_two_marks_short_is_not(): void
    {
        $engine = new RuleEngine();
        $rules = RuleFixtures::snapshot('y2018_plus');

        $at39 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['total_only' => 39]), RuleFixtures::ctx(3, 'REGULAR', 'FIRST'))->toArray();
        $this->assertSame('PASS', $at39['status']);
        $this->assertTrue($at39['raised']);
        $this->assertSame(4000, $at39['mark']);
        $this->assertContains('RAISED_SUBJECT_TOTAL', $at39['reason_codes']);

        $at38 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['total_only' => 38]), RuleFixtures::ctx(3, 'REGULAR', 'FIRST'))->toArray();
        $this->assertSame('FAIL', $at38['status']);
        $this->assertFalse($at38['raised']);
        $this->assertContains('RAISE_DEFICIT_TOO_LARGE', $at38['reason_codes']);
    }

    public function test_g7_second_round_without_raise_in_second_round_is_not_applicable(): void
    {
        $engine = new RuleEngine();
        $mark = SubjectMarks::fromArray(3101, ['total_only' => 39]);

        $off = RuleFixtures::snapshot('y2018_plus', fn (array $raw) => RuleFixtures::setRule($raw, 3101, 'REGULAR', 'raise_in_second_round', false));
        $result = $engine->evaluateSubject($off, $mark, RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray();
        $this->assertSame('FAIL', $result['status']);
        $this->assertContains('RAISE_NOT_APPLICABLE_ROUND', $result['reason_codes']);

        $on = $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus'), $mark, RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray();
        $this->assertSame('PASS', $on['status']);
    }

    public function test_g8_exam_one_mark_short_is_raised_and_two_are_not(): void
    {
        $engine = new RuleEngine();
        $rules = RuleFixtures::snapshot('y2018_plus');
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $at18 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['terms' => [
            'P1' => ['coursework' => 30], 'FINAL' => ['exam' => 18],
        ]]), $ctx)->toArray();
        $this->assertSame('PASS', $at18['status']);
        $this->assertSame(1900, $at18['exam_min_effective']);
        $this->assertContains('RAISED_EXAM_MIN', $at18['reason_codes']);

        $at17 = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['terms' => [
            'P1' => ['coursework' => 31], 'FINAL' => ['exam' => 17],
        ]]), $ctx)->toArray();
        $this->assertSame('FAIL', $at17['status']);
        $this->assertContains('RAISE_DEFICIT_TOO_LARGE', $at17['reason_codes']);
    }

    public function test_g8b_c12_exam_one_short_and_total_one_short_are_both_raised(): void
    {
        $engine = new RuleEngine();
        $rules = RuleFixtures::snapshot('y2018_plus');
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $both = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['terms' => [
            'P1' => ['coursework' => 21], 'FINAL' => ['exam' => 18],
        ]]), $ctx)->toArray();
        $this->assertSame('PASS', $both['status']);
        $this->assertTrue($both['raised']);
        $this->assertContains('RAISED_SUBJECT_TOTAL', $both['reason_codes']);
        $this->assertContains('RAISED_EXAM_MIN', $both['reason_codes']);

        $examTwoShort = $engine->evaluateSubject($rules, SubjectMarks::fromArray(3101, ['terms' => [
            'P1' => ['coursework' => 22], 'FINAL' => ['exam' => 17],
        ]]), $ctx)->toArray();
        $this->assertSame('FAIL', $examTwoShort['status']);
        $this->assertContains('RAISE_DEFICIT_TOO_LARGE', $examTwoShort['reason_codes']);
    }

    public function test_g9_half_a_mark_rounds_up_only_when_rounding_is_half_up(): void
    {
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');
        $mark = SubjectMarks::fromArray(3101, ['terms' => ['P1' => ['coursework' => 19.5], 'FINAL' => ['exam' => 20]]]);

        $half = $engine->evaluateSubject(RuleFixtures::snapshot('y2018_plus'), $mark, $ctx)->toArray();
        $this->assertSame(4000, $half['mark']);
        $this->assertSame('PASS', $half['status']);
        $this->assertContains('ROUNDED_HALF_UP', $half['reason_codes']);

        // Rounding NONE and no raise: 39.5 stays below the minimum of 40.
        $none = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw = RuleFixtures::withoutRaise($raw);
            $raw['policy']['total_rounding']['mode'] = 'NONE';

            return $raw;
        });
        $fail = $engine->evaluateSubject($none, $mark, $ctx)->toArray();
        $this->assertSame(3950, $fail['mark']);
        $this->assertSame('FAIL', $fail['status']);
        $this->assertContains('TOTAL_MIN_NOT_MET', $fail['reason_codes']);
    }
}
