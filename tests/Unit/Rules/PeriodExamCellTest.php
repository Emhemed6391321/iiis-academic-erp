<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use PHPUnit\Framework\TestCase;

/** Grade 3: a period may hold an exam mark beside its coursework mark; the exam counts as year coursework. */
final class PeriodExamCellTest extends TestCase
{
    private const SUBJECT = 3101; // level 3, out of 80: coursework 32 + final exam 48, exam minimum 40% = 19

    private function term(string $key, string $kind, mixed $cw, mixed $exam): array
    {
        return ['key' => $key, 'kind' => $kind, 'label' => $key, 'max_coursework' => $cw, 'max_exam' => $exam, 'min_total' => null, 'min_exam' => null];
    }

    /** A rule whose terms are the given ones (the rest is the golden 3101 REGULAR rule). */
    private function ruleWith(array $terms): SubjectRuleSnapshot
    {
        foreach (RuleFixtures::raw('rulesets/y2018_plus.json')['rules'] as $raw) {
            if ((int) $raw['subject_id'] === self::SUBJECT && $raw['enrollment_type'] === 'REGULAR') {
                $raw['terms'] = $terms;

                return SubjectRuleSnapshot::fromArray($raw);
            }
        }
        $this->fail('golden rule 3101 not found');
    }

    private function split(): callable
    {
        return function (array $raw): array {
            $raw = RuleFixtures::withoutRaise($raw);
            foreach ($raw['rules'] as $i => $rule) {
                if ((int) $rule['subject_id'] === self::SUBJECT && $rule['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['terms'] = [
                        $this->term('P1', 'PERIOD', 8, 8),
                        $this->term('P2', 'PERIOD', 8, 8),
                        $this->term('FINAL', 'EXAM', null, 48),
                    ];
                }
            }

            return $raw;
        };
    }

    private function verdict(array $terms): array
    {
        $rules = RuleFixtures::snapshot('y2018_plus', $this->split());

        return (new RuleEngine())->evaluateSubject($rules, SubjectMarks::fromArray(self::SUBJECT, ['terms' => $terms]), RuleFixtures::ctx(3, 'REGULAR', 'FIRST'))->toArray();
    }

    public function test_has_cell_truth_table(): void
    {
        $rule = $this->ruleWith([
            $this->term('P1', 'PERIOD', null, null),   // nothing set
            $this->term('P2', 'PERIOD', 8, 8),         // split
            $this->term('P3', 'PERIOD', 0, 0),         // caps of zero
            $this->term('S1', 'SEMESTER', null, null), // non-period term, caps unset
            $this->term('FINAL', 'EXAM', null, 48),
            $this->term('S2', 'SEMESTER', 0, 0),
        ]);

        // PERIOD kind, exam: unset cap means no cell
        $this->assertFalse($rule->hasCell('P1', 'exam'));
        $this->assertTrue($rule->hasCell('P1', 'coursework'));
        $this->assertTrue($rule->hasCell('P2', 'exam'));
        $this->assertTrue($rule->hasCell('P2', 'coursework'));
        $this->assertFalse($rule->hasCell('P3', 'exam'));
        $this->assertFalse($rule->hasCell('P3', 'coursework'));
        // non-period: unset cap has a cell, zero does not
        $this->assertTrue($rule->hasCell('S1', 'exam'));
        $this->assertTrue($rule->hasCell('S1', 'coursework'));
        $this->assertFalse($rule->hasCell('S2', 'exam'));
        $this->assertFalse($rule->hasCell('S2', 'coursework'));
        $this->assertTrue($rule->hasCell('FINAL', 'exam'));
        // unknown term
        $this->assertFalse($rule->hasCell('P9', 'exam'));
        $this->assertFalse($rule->hasCell('P9', 'coursework'));
    }

    public function test_the_period_exam_counts_as_coursework_and_is_in_the_total(): void
    {
        $r = $this->verdict([
            'P1' => ['coursework' => 8, 'exam' => 8], 'P2' => ['coursework' => 8, 'exam' => 8], 'FINAL' => ['exam' => 30],
        ]);

        $this->assertSame('PASS', $r['status']);
        $this->assertSame(3200, $r['coursework']);
        $this->assertSame(3000, $r['exam']);
        $this->assertSame(6200, $r['mark']);
    }

    public function test_a_full_period_exam_does_not_rescue_a_final_exam_below_the_minimum(): void
    {
        $r = $this->verdict([
            'P1' => ['coursework' => 8, 'exam' => 8], 'P2' => ['coursework' => 8, 'exam' => 8], 'FINAL' => ['exam' => 10],
        ]);

        $this->assertSame(4200, $r['mark'], 'the total alone (42 of 80) would pass');
        $this->assertSame(1000, $r['exam'], 'the exam side is the final alone');
        $this->assertSame('FAIL', $r['status']);
        $this->assertContains('EXAM_MIN_NOT_MET', $r['reason_codes']);
    }

    public function test_a_period_exam_above_its_cap_exceeds_the_maximum(): void
    {
        $r = $this->verdict([
            'P1' => ['coursework' => 8, 'exam' => 9], 'P2' => ['coursework' => 8, 'exam' => 8], 'FINAL' => ['exam' => 30],
        ]);

        $this->assertSame('INCOMPLETE', $r['status']);
        $this->assertContains('MARK_EXCEEDS_MAX', $r['reason_codes']);
    }
}
