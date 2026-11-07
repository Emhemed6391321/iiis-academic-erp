<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\StudentMarks;
use PHPUnit\Framework\TestCase;

/** T018: G1 (reference transcript 517/880), G2 (split variant), G5 (2017-18), G18 (determinism). */
final class GoldenTranscriptTest extends TestCase
{
    public function test_g1_reference_transcript_is_517_of_880_acceptable_and_passed(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus');
        $marks = StudentMarks::fromArray(RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json'));

        $result = (new RuleEngine())->evaluate($rules, $marks, RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray();

        $this->assertSame(51700, $result['total_mark']);
        $this->assertSame(88000, $result['total_max']);
        $this->assertSame(5875, $result['percent_bp']);
        $this->assertSame('58.75', $result['percent_display']);
        $this->assertSame(['key' => 'ACCEPTABLE', 'label' => 'مقبول'], $result['grade_band']);
        $this->assertTrue($result['passed_all_subjects']);
        $this->assertSame([], $result['failed_subject_keys']);
        $this->assertSame('PASSED', $result['outcome']);
        $this->assertSame(201, $result['rule_set_version_id']);
        $this->assertSame(hash('sha256', 'fixture:y2018_plus'), $result['content_hash']);

        foreach ($result['subjects'] as $subject) {
            $this->assertSame('PASS', $subject['status'], "subject {$subject['subject_key']}");
        }

        $codes = array_column($this->allTrace($result), 'code');
        $this->assertContains('EXAM_SPLIT_UNKNOWN', $codes);
    }

    public function test_g2_split_variant_gives_same_total_and_effective_exam_minimums(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus');
        $marks = StudentMarks::fromArray(RuleFixtures::marksSubjects('marks/transcript_2023_24_split.json'));

        $result = (new RuleEngine())->evaluate($rules, $marks, RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray();

        $this->assertSame(51700, $result['total_mark']);
        $this->assertSame(5875, $result['percent_bp']);
        $this->assertSame('ACCEPTABLE', $result['grade_band']['key']);
        $this->assertSame('PASSED', $result['outcome']);

        $byKey = [];
        foreach ($result['subjects'] as $subject) {
            $byKey[$subject['subject_key']] = $subject;
            $this->assertSame('PASS', $subject['status'], "subject {$subject['subject_key']}");
        }
        $this->assertSame(1900, $byKey[3101]['exam_min_effective'], 'exam minimum 19 for a 48-mark exam');
        $this->assertSame(1000, $byKey[3106]['exam_min_effective'], 'exam minimum 10 for a 24-mark exam');
        $this->assertNotContains('EXAM_SPLIT_UNKNOWN', $byKey[3101]['reason_codes']);
        $this->assertContains('EXAM_MIN_MET', $byKey[3101]['reason_codes']);
    }

    public function test_g5_2017_18_pack_has_eleven_subjects_and_total_960_marks(): void
    {
        $rules = RuleFixtures::snapshot('y2017_18');
        $marks = [];
        foreach ($rules->subjectRules(3, 'REGULAR') as $rule) {
            $marks[$rule->subjectId] = ['total_only' => $rule->maxMark / 100];
        }

        $result = (new RuleEngine())->evaluate($rules, StudentMarks::fromArray($marks), RuleFixtures::ctx(3, 'REGULAR', 'FIRST'))->toArray();

        $this->assertCount(11, $result['subjects']);
        $this->assertSame(96000, $result['total_max']);
        $this->assertNotContains(9001, array_column($result['subjects'], 'subject_key'), 'السيرة النبوية is absent in 2017-18');
        $this->assertNotContains(9002, array_column($result['subjects'], 'subject_key'), 'الفقه المقارن is absent in 2017-18');
    }

    public function test_g18_determinism_same_bytes_for_repeat_runs_and_shuffled_input(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus');
        $subjects = RuleFixtures::marksSubjects('marks/transcript_2023_24_split.json');
        $engine = new RuleEngine();

        $first = json_encode($engine->evaluate($rules, StudentMarks::fromArray($subjects), RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray(), JSON_UNESCAPED_UNICODE);
        $second = json_encode($engine->evaluate($rules, StudentMarks::fromArray($subjects), RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray(), JSON_UNESCAPED_UNICODE);

        $reversed = array_reverse($subjects, true);
        $shuffled = json_encode($engine->evaluate($rules, StudentMarks::fromArray($reversed), RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray(), JSON_UNESCAPED_UNICODE);

        $this->assertSame($first, $second);
        $this->assertSame($first, $shuffled);
    }

    /** @return array<int, array<string, mixed>> */
    private function allTrace(array $level): array
    {
        $steps = $level['trace'];
        foreach ($level['subjects'] as $subject) {
            $steps = array_merge($steps, $subject['trace']);
        }

        return $steps;
    }
}
