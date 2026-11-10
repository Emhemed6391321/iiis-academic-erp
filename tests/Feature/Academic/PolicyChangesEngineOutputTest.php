<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;
use Tests\Unit\Rules\RuleFixtures;

/** T091 / SC-002 second half: changing a policy value in a draft changes the simulation output immediately. */
class PolicyChangesEngineOutputTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    private int $versionId;

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
        $this->versionId = $this->draftFromFixture($this->yearId('2019-2020'));
    }

    private function simulate(array $marksOverride = [], array $extra = []): array
    {
        $marks = [];
        foreach (RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json') as $code => $data) {
            $marks[(string) $code] = $data;
        }

        return $this->postJson(self::BASE . "/rule-versions/{$this->versionId}/simulate", $extra + [
            'level' => 3, 'enrollment_type' => 'REGULAR', 'round' => 'FIRST', 'marks' => $marksOverride + $marks,
        ])->assertOk()->json('data.result');
    }

    private function putPolicy(callable $change): void
    {
        $show = $this->getJson(self::BASE . "/rule-versions/{$this->versionId}")->assertOk();
        $this->putJson(self::BASE . "/rule-versions/{$this->versionId}/policy", [
            'policy' => $change($show->json('data.policy')), 'row_version' => $show->json('data.row_version'),
        ])->assertOk();
    }

    public function test_changing_a_grade_band_threshold_changes_the_band_at_once(): void
    {
        $this->assertSame('ACCEPTABLE', $this->simulate()['grade_band']['key']); // 58.75 percent

        $this->putPolicy(function (array $policy): array {
            $policy['grade_bands'][1]['from_bp'] = 6000; // acceptable now starts at 60 percent
            $policy['grade_bands'][2]['from_bp'] = 7000;
            $policy['grade_bands'][3]['from_bp'] = 8000;
            $policy['grade_bands'][4]['from_bp'] = 9000;

            return $policy;
        });

        $this->assertSame('FAIL', $this->simulate()['grade_band']['key']);
    }

    public function test_changing_the_absence_limit_of_one_year_changes_the_simulated_limit(): void
    {
        $this->assertSame(4, $this->simulate()['absence']['limit']);

        $this->putPolicy(function (array $policy): array {
            $policy['second_round']['absence_limit_by_type']['REGULAR'] = 2;

            return $policy;
        });

        $this->assertSame(2, $this->simulate()['absence']['limit']);
    }

    public function test_changing_a_rule_value_changes_a_subject_verdict(): void
    {
        $this->assertSame('PASS', collect($this->simulate()['subjects'])->firstWhere('official_code', 3106)['status']);

        $row = DB::table('subject_rules')->where('rule_set_version_id', $this->versionId)->where('subject_id', DB::table('subjects')->where('official_code', 3106)->value('id'))->where('enrollment_type', 'REGULAR')->first();
        $this->putJson(self::BASE . "/rule-versions/{$this->versionId}/rules", ['rules' => [[
            'level' => 3, 'subject_id' => $row->subject_id, 'enrollment_type' => 'REGULAR', 'min_mark' => 30, 'row_version' => $row->row_version,
        ]]])->assertOk();

        $this->assertSame('FAIL', collect($this->simulate()['subjects'])->firstWhere('official_code', 3106)['status']);
    }
}
