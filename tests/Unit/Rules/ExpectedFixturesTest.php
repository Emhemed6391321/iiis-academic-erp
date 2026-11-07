<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\StudentMarks;
use PHPUnit\Framework\TestCase;

/** T016: the expected/*.json golden file agrees with the engine (reason codes, not texts). */
final class ExpectedFixturesTest extends TestCase
{
    public function test_reference_transcript_expectations_hold_for_total_only_and_split_marks(): void
    {
        $expected = RuleFixtures::raw('expected/g1_g2_reference_transcript.json');
        $rules = RuleFixtures::snapshot('y2018_plus');
        $ctx = RuleFixtures::ctx($expected['level'], $expected['enrollment_type'], $expected['round']);
        $engine = new RuleEngine();

        foreach (['marks/transcript_2023_24_round2.json', 'marks/transcript_2023_24_split.json'] as $file) {
            $level = $engine->evaluate($rules, StudentMarks::fromArray(RuleFixtures::marksSubjects($file)), $ctx)->toArray();

            foreach ($expected['level_result'] as $field => $value) {
                $actual = $field === 'grade_band' ? $level['grade_band']['key'] : $level[$field];
                $this->assertSame($value, $actual, "{$file}: {$field}");
            }
            foreach ($expected['subjects'] as $key => $want) {
                $subject = $this->subject($level, (int) $key);
                $this->assertSame($want['status'], $subject['status'], "{$file}: subject {$key}");
                $this->assertSame($want['max'], $subject['max'], "{$file}: max {$key}");
                $this->assertSame($want['min'], $subject['min'], "{$file}: min {$key}");
                $this->assertSame($want['exam_min_effective'], $subject['exam_min_effective'], "{$file}: exam minimum {$key}");
            }
        }

        $totalOnly = $engine->evaluate($rules, StudentMarks::fromArray(RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json')), $ctx)->toArray();
        $this->assertContains($expected['g1_only_reason'], $this->subject($totalOnly, 3101)['reason_codes']);

        $split = $engine->evaluate($rules, StudentMarks::fromArray(RuleFixtures::marksSubjects('marks/transcript_2023_24_split.json')), $ctx)->toArray();
        $this->assertNotContains($expected['g2_must_not_contain_reason'], $this->subject($split, 3101)['reason_codes']);
    }

    /** @return array<string, mixed> */
    private function subject(array $level, int $subjectId): array
    {
        foreach ($level['subjects'] as $subject) {
            if ($subject['subject_key'] === $subjectId) {
                return $subject;
            }
        }
        $this->fail("subject {$subjectId} missing");
    }
}
