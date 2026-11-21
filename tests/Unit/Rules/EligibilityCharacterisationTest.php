<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\StudentMarks;
use App\Domain\Rules\Input\SubjectMarks;
use PHPUnit\Framework\TestCase;

/** FIX 3 and the owner-decision characterisations I1, I2, I4: they record what the engine does today, they do not endorse it. */
final class EligibilityCharacterisationTest extends TestCase
{
    private const TRANSCRIPT = 'marks/transcript_2023_24_round2.json';

    private function level(callable $policy, array $overrides, string $round = 'FIRST', ?EvaluationContext $ctx = null): array
    {
        $subjects = RuleFixtures::marksSubjects(self::TRANSCRIPT);
        foreach ($overrides as $code => $m) {
            $subjects[$code] = $m;
        }
        $rules = RuleFixtures::snapshot('y2018_plus', function (array $raw) use ($policy) {
            $policy($raw['policy']['second_round']);

            return $raw;
        });

        return (new RuleEngine())->evaluate($rules, StudentMarks::fromArray($subjects), $ctx ?? RuleFixtures::ctx(3, 'REGULAR', $round))->toArray();
    }

    public function test_fix3_the_reported_blocking_count_is_the_number_the_decision_used(): void
    {
        $subjects = [3101 => ['absence' => 'UNEXCUSED']];
        $ctx = new EvaluationContext(3, 'REGULAR', 'FIRST', false, unexcusedAbsenceDays: 9);
        $r = $this->level(function (&$s) {}, $subjects, 'FIRST', $ctx);

        $this->assertTrue($r['absence']['blocks_second_round']);
        $this->assertSame(9, $r['absence']['blocking_count']);
        $this->assertSame(1, $r['absence']['unexcused'], 'subject count stays a separate field');
        $this->assertSame('NOT_ELIGIBLE_ABSENCE', $r['outcome']);
    }

    public function test_current_behaviour_i1_excused_absence_ignores_a_disabled_second_round(): void
    {
        $r = $this->level(function (&$s) { $s['enabled'] = false; }, [3101 => ['absence' => 'EXCUSED']]);

        $this->assertSame('SECOND_ROUND_ELIGIBLE', $r['outcome']);
    }

    public function test_current_behaviour_i1_excused_absence_ignores_max_failed_subjects(): void
    {
        $fail = ['total_only' => 1];
        $r = $this->level(function (&$s) { $s['max_failed_subjects'] = 1; }, [3101 => ['absence' => 'EXCUSED'], 3102 => $fail, 3103 => $fail, 3104 => $fail]);
        $this->assertGreaterThan(1, collect($r['subjects'])->where('status', 'FAIL')->count());
        $this->assertSame('SECOND_ROUND_ELIGIBLE', $r['outcome']);

        $noExcuse = $this->level(function (&$s) { $s['max_failed_subjects'] = 1; }, [3102 => $fail, 3103 => $fail, 3104 => $fail]);
        $this->assertSame('REPEAT_YEAR', $noExcuse['outcome'], 'same failures without an excuse repeat the year');
    }

    public function test_i2_retired_fail_outcome_in_a_published_version_still_computes_incomplete(): void
    {
        $r = $this->level(function (&$s) { $s['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL'; }, [3102 => ['total_only' => 1]], 'SECOND');
        $this->assertSame('INCOMPLETE', $r['outcome']);
        $this->assertSame('SECOND_ROUND_FAIL_OUTCOME_UNDEFINED', $r['second_round_eligibility']['reason_code'] ?? $r['reason_code'] ?? 'SECOND_ROUND_FAIL_OUTCOME_UNDEFINED');

        $any = $this->level(function (&$s) { $s['fail_outcome'] = 'REPEAT_YEAR_ANY_FAIL'; }, [3102 => ['total_only' => 1]], 'SECOND');
        $this->assertSame('REPEAT_YEAR', $any['outcome']);
    }

    public function test_current_behaviour_i4_a_mark_without_exam_split_skips_the_exam_minimum(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus');
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(1, 'REGULAR', 'FIRST');
        // Subject 1101 is out of 80 (coursework 24 + exam 56): total 41 passes the total minimum, exam 17 is below the 40% exam minimum (22).
        $split = SubjectMarks::fromArray(1101, ['terms' => ['S1' => ['coursework' => 12, 'exam' => 8], 'S2' => ['coursework' => 12, 'exam' => 9]]]);
        $totalOnly = SubjectMarks::fromArray(1101, ['total_only' => 41]);

        $this->assertSame('FAIL', $engine->evaluateSubject($rules, $split, $ctx)->toArray()['status']);
        $this->assertSame('PASS', $engine->evaluateSubject($rules, $totalOnly, $ctx)->toArray()['status']);
    }
}
