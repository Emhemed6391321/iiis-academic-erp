<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Validation\PolicyShapeValidator;
use App\Domain\Rules\Validation\Violation;
use PHPUnit\Framework\TestCase;

/** T017: the JSON contracts parse, every fixture and the data-model sample validate, canonical keys exist, retired keys are rejected. */
final class PolicyAndSubjectRuleSchemaTest extends TestCase
{
    private const CONTRACTS = __DIR__ . '/../../../specs/003-academic-structure-rules/contracts/';

    /** data-model.md section 3.1, verbatim sample of rule_set_versions.policy. */
    private const SAMPLE = [
        'schema_version' => 1,
        'total_rounding' => ['mode' => 'HALF_UP'],
        'grade_bands' => [
            ['key' => 'FAIL', 'label' => 'راسب', 'from_bp' => 0],
            ['key' => 'ACCEPTABLE', 'label' => 'مقبول', 'from_bp' => 5000],
            ['key' => 'GOOD', 'label' => 'جيد', 'from_bp' => 6500],
            ['key' => 'VERY_GOOD', 'label' => 'جيد جداً', 'from_bp' => 7500],
            ['key' => 'EXCELLENT', 'label' => 'ممتاز', 'from_bp' => 8500],
        ],
        'expected_totals' => ['1' => 88000, '2' => 88000, '3' => 88000],
        'overall_pass' => 'ALL_SUBJECTS',
        'second_round' => [
            'enabled' => true,
            'max_failed_subjects' => null,
            'absence_limit_by_type' => ['REGULAR' => 4, 'INTISAB' => 3],
            'excused_absence_treatment' => 'SECOND_ROUND',
            'fail_outcome' => 'REPEAT_YEAR_ANY_FAIL',
        ],
        'repeat' => [
            'max_consecutive_by_type' => ['REGULAR' => null, 'INTISAB' => null],
            'exceptional_year' => ['enabled' => true, 'count' => 1, 'then' => 'CONVERT_TO_INTISAB'],
        ],
        'appeals' => ['max_subjects' => 3, 'deadline_days' => 3, 'day_counting' => 'ANNOUNCEMENT_IS_DAY_1', 'failed_only' => true],
        'central_approval' => ['required_period_keys' => ['S2_EXAM', 'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA']],
        'enrollment_changes' => ['suspension_window_days' => null],
        'reports' => ['top_students_count' => 10, 'tie_mode' => 'DENSE'],
        'supplementary' => ['enabled' => false, 'max_subjects' => null],
        'exemption' => ['require_medical_report' => true],
        'registration_age' => ['intisab_min_age' => 19],
        'overall_raise' => ['points' => null, 'target' => 'NONE'],
    ];

    public function test_both_contract_schemas_are_valid_json(): void
    {
        foreach (['year-policy.schema.json', 'subject-rule.schema.json'] as $file) {
            $decoded = json_decode((string) file_get_contents(self::CONTRACTS . $file), true);
            $this->assertIsArray($decoded, "{$file} must parse");
            $this->assertSame(JSON_ERROR_NONE, json_last_error(), $file);
        }
    }

    public function test_data_model_sample_and_every_fixture_policy_validate_without_errors(): void
    {
        $validator = new PolicyShapeValidator();

        $this->assertSame([], self::errors($validator->validate(self::SAMPLE)));
        foreach (['y2015_16', 'y2017_18', 'y2018_plus', 'y2018_plus_computer40'] as $name) {
            $this->assertSame([], self::errors($validator->validate(RuleFixtures::raw("rulesets/{$name}.json")['policy'])), $name);
        }
    }

    public function test_canonical_integration_keys_are_present_in_the_sample(): void
    {
        $this->assertSame(19, self::SAMPLE['registration_age']['intisab_min_age']);
        $this->assertSame('ANNOUNCEMENT_IS_DAY_1', self::SAMPLE['appeals']['day_counting']);
        $this->assertSame(['S2_EXAM', 'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'], self::SAMPLE['central_approval']['required_period_keys']);
        $this->assertArrayHasKey('suspension_window_days', self::SAMPLE['enrollment_changes']);
        $this->assertSame(10, self::SAMPLE['reports']['top_students_count']);
        $this->assertSame('DENSE', self::SAMPLE['reports']['tie_mode']);
        $this->assertSame(['REGULAR' => 4, 'INTISAB' => 3], self::SAMPLE['second_round']['absence_limit_by_type']);
        $this->assertArrayHasKey('max_consecutive_by_type', self::SAMPLE['repeat']);
        $this->assertArrayHasKey('enabled', self::SAMPLE['supplementary']);
    }

    public function test_retired_keys_are_rejected_as_unknown(): void
    {
        $retiredNested = self::SAMPLE;
        $retiredNested['registration_age'] = ['REGULAR' => ['max_age' => 25], 'intisab_min_age' => 19];
        $this->assertContains('UNKNOWN_POLICY_KEY', self::codes((new PolicyShapeValidator())->validate($retiredNested)));

        $retiredFlat = self::SAMPLE;
        $retiredFlat['absence_limit_regular'] = 4;
        $this->assertContains('UNKNOWN_POLICY_KEY', self::codes((new PolicyShapeValidator())->validate($retiredFlat)));
    }

    public function test_day_counting_accepts_the_three_client_values_and_rejects_others(): void
    {
        $validator = new PolicyShapeValidator();
        foreach (['ANNOUNCEMENT_IS_DAY_1', 'NEXT_DAY', 'WORKING_DAYS'] as $value) {
            $policy = self::SAMPLE;
            $policy['appeals']['day_counting'] = $value;
            $this->assertSame([], self::errors($validator->validate($policy)), $value);
        }
        $policy = self::SAMPLE;
        $policy['appeals']['day_counting'] = 'NOW';
        $this->assertContains('APPEALS_INVALID', self::codes($validator->validate($policy)));
    }

    public function test_policy_schema_top_level_properties_match_the_validator_known_keys(): void
    {
        $schema = json_decode((string) file_get_contents(self::CONTRACTS . 'year-policy.schema.json'), true);
        $this->assertSame(array_keys($schema['properties']), PolicyShapeValidator::KNOWN_TOP_LEVEL_KEYS);
    }

    public function test_every_fixture_subject_rule_key_is_declared_by_the_subject_rule_schema(): void
    {
        $schema = json_decode((string) file_get_contents(self::CONTRACTS . 'subject-rule.schema.json'), true);
        $declared = array_keys($schema['properties']);
        $keys = [];
        foreach (RuleFixtures::raw('rulesets/y2018_plus.json')['rules'] as $rule) {
            $keys = array_merge($keys, array_keys($rule));
        }
        $keys = array_values(array_unique($keys));

        $extra = array_values(array_diff($keys, array_merge($declared, ['official_code', 'name', 'sort_order'])));
        $this->assertSame([], $extra, 'fixture rule keys not in the schema');
        $this->assertSame([], array_values(array_diff($schema['required'], $keys)));
    }

    /** @param  Violation[]  $violations */
    private static function errors(array $violations): array
    {
        return array_values(array_map(fn (Violation $v) => $v->code, array_filter($violations, fn (Violation $v) => $v->severity === 'ERROR')));
    }

    /** @param  Violation[]  $violations */
    private static function codes(array $violations): array
    {
        return array_map(fn (Violation $v) => $v->code, $violations);
    }
}
