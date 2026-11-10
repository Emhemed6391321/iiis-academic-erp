<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Validation\RuleSetValidator;
use PHPUnit\Framework\TestCase;

/** Client decision 2026-11-10: the second-round pass criteria are rule values; an empty value keeps the first-round criterion. */
final class SecondRoundCriteriaTest extends TestCase
{
    private const SUBJECT = 1101; // level 1, out of 80: coursework 24 + exam 56

    private function rules(array $set = [])
    {
        return RuleFixtures::snapshot('y2018_plus', function (array $raw) use ($set): array {
            $raw = RuleFixtures::withoutRaise($raw);
            foreach ($set as $field => $value) {
                $raw = RuleFixtures::setRule($raw, self::SUBJECT, 'REGULAR', $field, $value);
            }

            return $raw;
        });
    }

    /** Coursework 24 and a re-sit exam of 26: total 50. */
    private function marks(bool $resit = true): SubjectMarks
    {
        return SubjectMarks::fromArray(self::SUBJECT, [
            'terms' => ['S1' => ['coursework' => 12, 'exam' => 13], 'S2' => ['coursework' => 12, 'exam' => 13]],
            'second_round_resit' => $resit,
        ]);
    }

    private function verdict(array $set, bool $resit = true): string
    {
        return (new RuleEngine())->evaluateSubject($this->rules($set), $this->marks($resit), RuleFixtures::ctx(1, 'REGULAR', 'SECOND'))->toArray()['status'];
    }

    public function test_empty_criteria_keep_the_first_round_ones(): void
    {
        $this->assertSame('PASS', $this->verdict([]));
    }

    public function test_the_second_round_pass_mark_applies_to_a_resat_subject(): void
    {
        $this->assertSame('FAIL', $this->verdict(['second_round_min_mark' => 60]));
        $this->assertSame('PASS', $this->verdict(['second_round_min_mark' => 50]));
    }

    public function test_the_second_round_exam_minimum_is_an_absolute_mark(): void
    {
        $this->assertSame('FAIL', $this->verdict(['second_round_exam_min' => 30]));
        $this->assertSame('PASS', $this->verdict(['second_round_exam_min' => 26]));
    }

    public function test_a_subject_not_resat_keeps_the_first_round_criteria(): void
    {
        $this->assertSame('PASS', $this->verdict(['second_round_min_mark' => 60, 'second_round_exam_min' => 30], false));
    }

    public function test_the_raise_follows_the_second_round_pass_mark_and_its_own_switch(): void
    {
        $engine = new RuleEngine();
        $one = fn (bool $allowed) => RuleFixtures::snapshot('y2018_plus', function (array $raw) use ($allowed): array {
            foreach (['second_round_min_mark' => 51, 'raise_points' => 1, 'raise_scope' => 'SUBJECT_TOTAL', 'raise_in_second_round' => $allowed] as $field => $value) {
                $raw = RuleFixtures::setRule($raw, self::SUBJECT, 'REGULAR', $field, $value);
            }

            return $raw;
        });

        $this->assertSame('PASS', $engine->evaluateSubject($one(true), $this->marks(), RuleFixtures::ctx(1, 'REGULAR', 'SECOND'))->toArray()['status']);
        $this->assertSame('FAIL', $engine->evaluateSubject($one(false), $this->marks(), RuleFixtures::ctx(1, 'REGULAR', 'SECOND'))->toArray()['status']);
    }

    /** @return string[] */
    private function codes(array $set): array
    {
        return array_map(fn ($v) => $v->code, (new RuleSetValidator())->validate($this->rules($set)));
    }

    public function test_the_validator_refuses_values_outside_the_subject(): void
    {
        $this->assertContains('SECOND_ROUND_CAP_INVALID', $this->codes(['second_round_max_exam' => 57]));
        $this->assertContains('SECOND_ROUND_MIN_INVALID', $this->codes(['second_round_min_mark' => 81]));
        $this->assertContains('SECOND_ROUND_EXAM_MIN_INVALID', $this->codes(['second_round_max_exam' => 30, 'second_round_exam_min' => 31]));
        $this->assertNotContains('SECOND_ROUND_CAP_INVALID', $this->codes(['second_round_max_exam' => 40]));
    }
}
