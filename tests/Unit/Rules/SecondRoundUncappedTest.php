<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\SubjectMarks;
use PHPUnit\Framework\TestCase;

/** Owner decision 2026-11-12: an excused-absence sitting of the second round is judged as a first-round sitting. */
final class SecondRoundUncappedTest extends TestCase
{
    private const SUBJECT = 1101; // level 1, out of 80: coursework 24 + exam 56, pass 40

    private function verdict(array $flags): array
    {
        $rules = RuleFixtures::snapshot('y2018_plus', function (array $raw): array {
            $raw = RuleFixtures::withoutRaise($raw);
            $raw = RuleFixtures::setRule($raw, self::SUBJECT, 'REGULAR', 'second_round_min_mark', 60);
            $raw = RuleFixtures::setRule($raw, self::SUBJECT, 'REGULAR', 'second_round_exam_min', 30);

            return $raw;
        });
        // coursework 24 and an exam of 26: total 50, above the first-round 40, below the second-round 60
        $marks = SubjectMarks::fromArray(self::SUBJECT, [
            'terms' => ['S1' => ['coursework' => 12, 'exam' => 13], 'S2' => ['coursework' => 12, 'exam' => 13]],
        ] + $flags);

        return (new RuleEngine())->evaluateSubject($rules, $marks, RuleFixtures::ctx(1, 'REGULAR', 'SECOND'))->toArray();
    }

    public function test_a_capped_resit_fails_the_second_round_criteria(): void
    {
        $this->assertSame('FAIL', $this->verdict(['second_round_resit' => true])['status']);
    }

    public function test_an_uncapped_sitting_uses_the_first_round_criteria_and_says_so(): void
    {
        $r = $this->verdict(['second_round_resit' => false, 'second_round_uncapped' => true]);

        $this->assertSame('PASS', $r['status']);
        $this->assertContains('SECOND_ROUND_UNCAPPED', array_column($r['trace'], 'code'));
    }

    public function test_an_uncapped_sitting_still_fails_below_the_first_round_minimum(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus', fn (array $raw) => RuleFixtures::withoutRaise($raw));
        $marks = SubjectMarks::fromArray(self::SUBJECT, [
            'terms' => ['S1' => ['coursework' => 6, 'exam' => 7], 'S2' => ['coursework' => 6, 'exam' => 7]],
            'second_round_uncapped' => true,
        ]);

        $this->assertSame('FAIL', (new RuleEngine())->evaluateSubject($rules, $marks, RuleFixtures::ctx(1, 'REGULAR', 'SECOND'))->toArray()['status']);
    }

    public function test_the_flag_is_off_by_default(): void
    {
        $this->assertFalse(SubjectMarks::fromArray(self::SUBJECT, ['terms' => []])->secondRoundUncapped);
        $this->assertNotContains('SECOND_ROUND_UNCAPPED', array_column($this->verdict([])['trace'], 'code'));
    }
}
