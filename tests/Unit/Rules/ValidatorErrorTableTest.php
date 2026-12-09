<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Validation\RuleSetValidator;
use App\Domain\Rules\Validation\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** T022 (validator part): every blocking code of contracts/rule-engine.md with path and Arabic message; warnings do not block (Q-003a). */
final class ValidatorErrorTableTest extends TestCase
{
    /** @return array<string, array{0: callable(array):array, 1: string}> */
    public static function blockingCases(): array
    {
        return [
            'MIN_GT_MAX' => [fn (array $r) => RuleFixtures::setRule($r, 3101, 'REGULAR', 'min_mark', 90), 'MIN_GT_MAX'],
            'NEGATIVE_VALUE' => [fn (array $r) => RuleFixtures::setRule($r, 3101, 'REGULAR', 'min_mark', -5), 'NEGATIVE_VALUE'],
            'SPLIT_SUM_MISMATCH' => [fn (array $r) => RuleFixtures::setRule($r, 3101, 'REGULAR', 'max_coursework', 30), 'SPLIT_SUM_MISMATCH'],
            'EXAM_MIN_GT_EXAM_MAX' => [fn (array $r) => RuleFixtures::setRule(RuleFixtures::setRule($r, 3101, 'REGULAR', 'exam_min_mode', 'ABSOLUTE'), 3101, 'REGULAR', 'exam_min_value', 60), 'EXAM_MIN_GT_EXAM_MAX'],
            'EXAM_MIN_PERCENT_REQUIRED' => [fn (array $r) => RuleFixtures::setRule($r, 3101, 'REGULAR', 'exam_min_percent_bp', null), 'EXAM_MIN_PERCENT_REQUIRED'],
            'TERMS_SUM_MISMATCH' => [fn (array $r) => RuleFixtures::setRule($r, 1101, 'REGULAR', 'terms', [
                ['key' => 'S1', 'kind' => 'SEMESTER', 'label' => 'الفصل الأول', 'max_coursework' => 12, 'max_exam' => 28, 'min_total' => null, 'min_exam' => null],
                ['key' => 'S2', 'kind' => 'SEMESTER', 'label' => 'الفصل الثاني', 'max_coursework' => 10, 'max_exam' => 28, 'min_total' => null, 'min_exam' => null],
            ]), 'TERMS_SUM_MISMATCH'],
            // the studies office (2026-12-09): an Intisab student sits one exam at the end of the year, nothing in the first semester
            'INTISAB_FINAL_EXAM_ONLY' => [fn (array $r) => RuleFixtures::setRule($r, 1101, 'INTISAB', 'terms', [
                ['key' => 'S1', 'kind' => 'SEMESTER', 'label' => 'الفصل الأول', 'max_coursework' => 0, 'max_exam' => 40, 'min_total' => null, 'min_exam' => null],
                ['key' => 'S2', 'kind' => 'SEMESTER', 'label' => 'الفصل الثاني', 'max_coursework' => 0, 'max_exam' => 40, 'min_total' => null, 'min_exam' => null],
            ]), 'INTISAB_FINAL_EXAM_ONLY'],
            'LEVEL_TOTAL_MISMATCH' => [fn (array $r) => self::withPolicy($r, ['expected_totals' => ['3' => 80000]]), 'LEVEL_TOTAL_MISMATCH'],
            'RULE_MISSING_FOR_ENROLLMENT_TYPE' => [fn (array $r) => self::withoutRule($r, 3101, 'INTISAB'), 'RULE_MISSING_FOR_ENROLLMENT_TYPE'],
            'ABSENCE_LIMIT_INVALID' => [fn (array $r) => self::withPolicy($r, ['second_round' => ['absence_limit_by_type' => ['REGULAR' => -1, 'INTISAB' => 3]]]), 'ABSENCE_LIMIT_INVALID'],
            'APPEALS_INVALID' => [fn (array $r) => self::withPolicy($r, ['appeals' => ['day_counting' => 'SOMETIME']]), 'APPEALS_INVALID'],
            'UNKNOWN_POLICY_KEY' => [fn (array $r) => self::withPolicy($r, ['absence_limit_regular' => 4]), 'UNKNOWN_POLICY_KEY'],
            'SUBJECT_MISSING' => [fn (array $r) => RuleFixtures::setRule($r, 3101, 'REGULAR', 'name', ''), 'SUBJECT_MISSING'],
        ];
    }

    #[DataProvider('blockingCases')]
    public function test_blocking_error_is_reported_with_path_and_arabic_message(callable $mutate, string $code): void
    {
        $snapshot = RuleFixtures::snapshot('y2018_plus', $mutate);

        $violations = (new RuleSetValidator())->validate($snapshot);
        $matches = array_values(array_filter($violations, fn (Violation $v) => $v->code === $code));

        $this->assertNotEmpty($matches, "expected {$code}");
        $this->assertSame('ERROR', $matches[0]->severity);
        $this->assertNotSame('', $matches[0]->path);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $matches[0]->messageAr);
    }

    public function test_the_shipped_2018_plus_pack_has_no_blocking_error(): void
    {
        $errors = array_filter((new RuleSetValidator())->validate(RuleFixtures::snapshot('y2018_plus')), fn (Violation $v) => $v->severity === 'ERROR');

        $this->assertSame([], array_values($errors));
    }

    public function test_a_configured_level_without_rules_is_a_warning_not_an_error(): void
    {
        $snapshot = RuleFixtures::snapshot('y2015_16', function (array $raw) {
            $raw['levels'] = [1, 2, 3];

            return $raw;
        });
        $violations = (new RuleSetValidator())->validate($snapshot);

        $warnings = array_values(array_filter($violations, fn (Violation $v) => $v->code === 'LEVEL_HAS_NO_RULES'));
        $this->assertCount(2, $warnings);
        $this->assertSame('WARNING', $warnings[0]->severity);
        $this->assertSame([], array_values(array_filter($violations, fn (Violation $v) => $v->severity === 'ERROR')));
    }

    /** @param  array<string, mixed>  $policy */
    private static function withPolicy(array $raw, array $policy): array
    {
        foreach ($policy as $key => $value) {
            if (is_array($value) && isset($raw['policy'][$key]) && is_array($raw['policy'][$key])) {
                $raw['policy'][$key] = array_replace_recursive($raw['policy'][$key], $value);
            } else {
                $raw['policy'][$key] = $value;
            }
        }

        return $raw;
    }

    private static function withoutRule(array $raw, int $subjectId, string $type): array
    {
        $raw['rules'] = array_values(array_filter($raw['rules'], fn ($r) => ! ((int) $r['subject_id'] === $subjectId && $r['enrollment_type'] === $type)));

        return $raw;
    }
}
