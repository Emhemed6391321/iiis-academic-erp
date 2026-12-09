<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Engine\BandResolver;
use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Validation\RuleSetValidator;
use PHPUnit\Framework\TestCase;

/** T022: G14 (intisab: coursework 0, exam = full mark), G15 (band boundaries), G16 (bands cover the scale). */
final class GoldenEnrollmentTypeAndBandsTest extends TestCase
{
    public function test_g14_intisab_rule_is_independent_of_regular_and_takes_the_full_exam_mark(): void
    {
        $rules = RuleFixtures::snapshot('y2018_plus');
        $engine = new RuleEngine();
        $ctx = RuleFixtures::ctx(1, 'INTISAB', 'FIRST');

        // one exam at the end of the year (the second-semester exam), out of the whole maximum (studies office, 2026-12-09)
        $intisab = $engine->evaluateSubject($rules, SubjectMarks::fromArray(1101, ['terms' => [
            'S2' => ['exam' => 80],
        ]]), $ctx)->toArray();
        $this->assertSame('PASS', $intisab['status']);
        $this->assertSame(8000, $intisab['mark']);

        $firstSemester = $engine->evaluateSubject($rules, SubjectMarks::fromArray(1101, ['terms' => [
            'S1' => ['exam' => 40], 'S2' => ['exam' => 40],
        ]]), $ctx)->toArray();
        $this->assertSame('INCOMPLETE', $firstSemester['status'], 'no first-semester exam for an Intisab student');
        $this->assertContains('MARK_EXCEEDS_MAX', $firstSemester['reason_codes']);

        $withCoursework = $engine->evaluateSubject($rules, SubjectMarks::fromArray(1101, ['terms' => [
            'S2' => ['coursework' => 5, 'exam' => 75],
        ]]), $ctx)->toArray();
        $this->assertSame('INCOMPLETE', $withCoursework['status']);
        $this->assertContains('MARK_EXCEEDS_MAX', $withCoursework['reason_codes']);

        $regular = $rules->rule(1, 1101, 'REGULAR');
        $this->assertNotNull($regular);
        $this->assertSame(2400, $regular->maxCoursework, 'the regular rule keeps its coursework');
        $intisabRule = $rules->rule(1, 1101, 'INTISAB');
        $this->assertSame(0, $intisabRule->maxCoursework);
        $this->assertSame(8000, $intisabRule->maxExam);
    }

    public function test_g15_band_boundaries_are_exact_by_cross_multiplication(): void
    {
        $policy = RuleFixtures::snapshot('y2018_plus')->policy;
        $cases = [
            [4999, 'FAIL'], [5000, 'ACCEPTABLE'], [6499, 'ACCEPTABLE'], [6500, 'GOOD'],
            [7499, 'GOOD'], [7500, 'VERY_GOOD'], [8499, 'VERY_GOOD'], [8500, 'EXCELLENT'], [10000, 'EXCELLENT'],
        ];
        foreach ($cases as [$total, $key]) {
            // total is in hundredths of a mark; totalMax 10000 means the percentage equals total / 100.
            $this->assertSame($key, BandResolver::resolve($policy, $total, 10000)->key, "total {$total}");
        }
        $this->assertSame('ACCEPTABLE', BandResolver::resolve($policy, 4000, 8000)->key, '50% of 80 is exactly the boundary');
    }

    public function test_g16_bands_must_start_at_zero_and_increase_strictly_and_stay_within_scale(): void
    {
        $validator = new RuleSetValidator();

        $noZero = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['grade_bands'][0]['from_bp'] = 10;

            return $raw;
        });
        $this->assertContainsCode($validator->validate($noZero), 'BANDS_NOT_COVERING');

        $notIncreasing = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['grade_bands'][2]['from_bp'] = 5000;

            return $raw;
        });
        $this->assertContainsCode($validator->validate($notIncreasing), 'BANDS_NOT_COVERING');

        $beyond = RuleFixtures::snapshot('y2018_plus', function (array $raw) {
            $raw['policy']['grade_bands'][4]['from_bp'] = 10001;

            return $raw;
        });
        $this->assertContainsCode($validator->validate($beyond), 'BANDS_NOT_COVERING');

        $this->assertSame([], array_values(array_filter(
            $validator->validate(RuleFixtures::snapshot('y2018_plus')),
            fn ($v) => $v->severity === 'ERROR'
        )));
    }

    /** @param  \App\Domain\Rules\Validation\Violation[]  $violations */
    private function assertContainsCode(array $violations, string $code): void
    {
        $codes = array_map(fn ($v) => $v->code, $violations);
        $this->assertContains($code, $codes, 'expected violation ' . $code);
    }
}
