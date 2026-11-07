<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\StudentMarks;
use PHPUnit\Framework\TestCase;

/** T021: G10 (blind exemption, total out of 800), G11 (absence limit is data), G12 (excused absence route), G13 (round-2 fail outcome). */
final class GoldenExemptionAbsenceTest extends TestCase
{
    private const CONFIRMED_TRANSCRIPT = 'marks/transcript_2023_24_round2.json';

    public function test_g10_blind_exemption_with_medical_report_divides_by_800(): void
    {
        $subjects = RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT);
        $subjects[3111] = ['total_only' => 49, 'exempt_requested' => true];
        $engine = new RuleEngine();

        $result = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray($subjects), RuleFixtures::ctx(3, 'REGULAR', 'SECOND', true))->toArray();

        $this->assertSame(80000, $result['total_max']);
        $this->assertSame(46800, $result['total_mark']);
        $this->assertSame(5850, $result['percent_bp'], '468 of 800 = 58.5%');
        $computer = $this->subject($result, 3111);
        $this->assertSame('EXEMPT', $computer['status']);
        $this->assertTrue($computer['exempt']);
        $this->assertContains('EXEMPT_APPLIED', $computer['reason_codes']);
    }

    public function test_g10_without_medical_report_the_exemption_is_rejected_and_subject_is_graded(): void
    {
        $subjects = RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT);
        $subjects[3111] = ['total_only' => 49, 'exempt_requested' => true];
        $engine = new RuleEngine();

        $result = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray($subjects), RuleFixtures::ctx(3, 'REGULAR', 'SECOND', false))->toArray();

        $this->assertSame(88000, $result['total_max']);
        $computer = $this->subject($result, 3111);
        $this->assertSame('PASS', $computer['status']);
        $this->assertFalse($computer['exempt']);
        $this->assertContains('EXEMPT_REJECTED_NO_REPORT', $computer['reason_codes']);
    }

    public function test_g11_unexcused_absence_in_four_subjects_blocks_only_when_the_limit_is_three(): void
    {
        $subjects = RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT);
        foreach ([3101, 3102, 3103, 3104] as $code) {
            $subjects[$code] = ['absence' => 'UNEXCUSED'];
        }
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $limit4 = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame(4, $limit4['absence']['unexcused']);
        $this->assertFalse($limit4['absence']['blocks_second_round']);
        $this->assertSame('SECOND_ROUND_ELIGIBLE', $limit4['outcome']);

        $limit3 = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['second_round']['absence_limit_by_type']['REGULAR'] = 3;

            return $raw;
        });
        $blocked = $engine->evaluate($limit3, StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertTrue($blocked['absence']['blocks_second_round']);
        $this->assertSame('NOT_ELIGIBLE_ABSENCE', $blocked['outcome']);
    }

    public function test_g12_excused_absence_goes_to_second_round_or_special_exam_by_setting(): void
    {
        $subjects = RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT);
        $subjects[3101] = ['absence' => 'EXCUSED'];
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'FIRST');

        $second = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame('SECOND_ROUND_ELIGIBLE', $second['outcome']);
        $this->assertSame('EXCUSED_TO_SECOND_ROUND', $second['second_round_eligibility']['reason_code']);
        $this->assertSame(1, $second['absence']['excused']);

        $special = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['second_round']['excused_absence_treatment'] = 'SPECIAL_EXAM';

            return $raw;
        });
        $result = $engine->evaluate($special, StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame('SPECIAL_EXAM_ELIGIBLE', $result['outcome']);
        $this->assertSame('EXCUSED_TO_SPECIAL_EXAM', $result['second_round_eligibility']['reason_code']);
    }

    public function test_g13_round_two_fail_outcome_has_both_values(): void
    {
        $subjects = RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT);
        $subjects[3101] = ['total_only' => 30];
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(3, 'REGULAR', 'SECOND');

        $anyFail = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame('REPEAT_YEAR', $anyFail['outcome']);
        $this->assertSame('SECOND_ROUND_FAIL_REPEAT_YEAR', $anyFail['second_round_eligibility']['reason_code']);

        $ifAbsent = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';

            return $raw;
        });
        $failOnly = $engine->evaluate($ifAbsent, StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame('INCOMPLETE', $failOnly['outcome'], 'no repeat without unexcused absence and the year is not decided');
        $this->assertSame('SECOND_ROUND_FAIL_OUTCOME_UNDEFINED', $failOnly['second_round_eligibility']['reason_code']);

        $subjects[3102] = ['absence' => 'UNEXCUSED'];
        $withAbsence = $engine->evaluate($ifAbsent, StudentMarks::fromArray($subjects), $ctx)->toArray();
        $this->assertSame('REPEAT_YEAR', $withAbsence['outcome']);

        $allPass = $engine->evaluate(RuleFixtures::snapshot('y2018_plus'), StudentMarks::fromArray(RuleFixtures::marksSubjects(self::CONFIRMED_TRANSCRIPT)), $ctx)->toArray();
        $this->assertSame('PASSED', $allPass['outcome']);
    }

    /** @return array<string, mixed> */
    private function subject(array $level, int $subjectId): array
    {
        foreach ($level['subjects'] as $subject) {
            if ($subject['subject_key'] === $subjectId) {
                return $subject;
            }
        }
        $this->fail("subject {$subjectId} not in result");
    }
}
