<?php

namespace Tests\Support;

use App\Models\AcademicYear;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Rules\RuleFixtures;

/**
 * Feature 003 US4 helpers: inserts a DRAFT rule-set version straight into the tables (not through the service under test)
 * from a golden fixture. Fixture subject ids are official codes; rows are mapped to the seeded catalogue ids.
 */
trait BuildsRuleSets
{
    protected function yearId(string $code): int
    {
        return (int) AcademicYear::where('code', $code)->firstOrFail()->id;
    }

    /** @param  callable(array<string,mixed>):array<string,mixed>|null  $mutate  edits the raw fixture before inserting */
    protected function draftFromFixture(int $yearId, string $fixture = 'y2018_plus', ?callable $mutate = null, int $versionNo = 1): int
    {
        $raw = RuleFixtures::raw("rulesets/{$fixture}.json");
        if ($mutate) {
            $raw = $mutate($raw);
        }

        $ruleSetId = DB::table('rule_sets')->where('academic_year_id', $yearId)->value('id')
            ?? DB::table('rule_sets')->insertGetId(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);

        $versionId = DB::table('rule_set_versions')->insertGetId([
            'rule_set_id' => $ruleSetId, 'version_no' => $versionNo, 'status' => 'DRAFT',
            'policy' => json_encode($raw['policy']), 'policy_schema_version' => 1, 'row_version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $levels = DB::table('study_years')->pluck('id', 'level_order')->all();
        $subjects = DB::table('subjects')->whereNotNull('official_code')->pluck('id', 'official_code')->all();
        foreach ($raw['rules'] as $rule) {
            DB::table('subject_rules')->insert([
                'rule_set_version_id' => $versionId,
                'study_year_id' => $levels[$rule['level']],
                'subject_id' => $subjects[$rule['subject_id']],
                'enrollment_type' => $rule['enrollment_type'],
                'max_mark' => $rule['max_mark'], 'min_mark' => $rule['min_mark'],
                'max_coursework' => $rule['max_coursework'], 'max_exam' => $rule['max_exam'],
                'exam_min_mode' => $rule['exam_min_mode'], 'exam_min_percent_bp' => $rule['exam_min_percent_bp'],
                'exam_min_rounding' => $rule['exam_min_rounding'], 'exam_min_value' => $rule['exam_min_value'],
                'require_total_min' => $rule['require_total_min'], 'require_exam_min' => $rule['require_exam_min'],
                'raise_points' => $rule['raise_points'], 'raise_scope' => $rule['raise_scope'],
                'raise_in_second_round' => $rule['raise_in_second_round'], 'second_round_max_exam' => $rule['second_round_max_exam'],
                'second_round_min_mark' => $rule['second_round_min_mark'] ?? null, 'second_round_exam_min' => $rule['second_round_exam_min'] ?? null,
                'is_exemptible' => $rule['is_exemptible'], 'term_scheme' => $rule['term_scheme'],
                'combine_method' => $rule['combine_method'], 'terms' => json_encode($rule['terms']),
                'row_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $versionId;
    }

    /** Inserts the golden reference simulation case exactly as the pack seeder does (these tests do not run the pack seeder). */
    protected function seedGoldenCase(): int
    {
        $case = (require database_path('data/academic/simulation_cases.php'))[0];

        return (int) DB::table('rule_simulation_cases')->insertGetId([
            'name' => $case['name'], 'study_year_id' => DB::table('study_years')->where('level_order', $case['level'])->value('id'),
            'enrollment_type' => $case['enrollment_type'], 'round' => $case['round'], 'marks' => json_encode($case['marks']),
            'flags' => json_encode($case['flags']), 'expected' => json_encode($case['expected']), 'is_golden' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
