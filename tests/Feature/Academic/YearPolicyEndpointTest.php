<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Unit\Rules\RuleFixtures;

/** T090 + the test part of T093a / contracts/api.md: PUT rule-versions/{id}/policy per year, draft only, row_version. */
class YearPolicyEndpointTest extends AcademicTestCase
{
    private const BASE = '/api/v1/academic';

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
    }

    /** @return array{0: int, 1: array<string, mixed>} blank draft id and a valid full policy */
    private function draft(string $year = '2019-2020'): array
    {
        $yearId = (int) AcademicYear::where('code', $year)->value('id');
        $id = (int) $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertCreated()->json('data.id');

        return [$id, RuleFixtures::raw('rulesets/y2018_plus.json')['policy']];
    }

    private function savePolicy(int $id, array $policy, int $rowVersion, array $extra = [])
    {
        return $this->putJson(self::BASE . "/rule-versions/{$id}/policy", ['policy' => $policy, 'row_version' => $rowVersion] + $extra);
    }

    private function stored(int $id): array
    {
        return json_decode((string) DB::table('rule_set_versions')->where('id', $id)->value('policy'), true);
    }

    public function test_policy_persists_per_year_independently(): void
    {
        [$a, $policy] = $this->draft('2019-2020');
        [$b] = $this->draft('2020-2021');

        $four = $policy;
        $four['second_round']['absence_limit_by_type'] = ['REGULAR' => 4, 'INTISAB' => 3];
        $three = $policy;
        $three['second_round']['absence_limit_by_type'] = ['REGULAR' => 3, 'INTISAB' => 3];

        $this->savePolicy($a, $four, 1)->assertOk()->assertJsonPath('data.row_version', 2);
        $this->savePolicy($b, $three, 1)->assertOk();

        $this->assertSame(4, $this->stored($a)['second_round']['absence_limit_by_type']['REGULAR']);
        $this->assertSame(3, $this->stored($b)['second_round']['absence_limit_by_type']['REGULAR']);
    }

    public function test_excused_treatment_and_fail_outcome_accept_both_values_and_reject_others(): void
    {
        [$id, $policy] = $this->draft();
        $rv = 1;
        foreach (['SPECIAL_EXAM', 'SECOND_ROUND'] as $treatment) {
            $policy['second_round']['excused_absence_treatment'] = $treatment;
            $this->savePolicy($id, $policy, $rv++)->assertOk();
            $this->assertSame($treatment, $this->stored($id)['second_round']['excused_absence_treatment']);
        }
        foreach (['REPEAT_YEAR_ANY_FAIL'] as $outcome) {
            $policy['second_round']['fail_outcome'] = $outcome;
            $this->savePolicy($id, $policy, $rv++)->assertOk();
            $this->assertSame($outcome, $this->stored($id)['second_round']['fail_outcome']);
        }

        $bad = $policy;
        $bad['second_round']['excused_absence_treatment'] = 'IGNORE';
        $this->savePolicy($id, $bad, $rv)->assertStatus(422)->assertJsonPath('code', 'POLICY_INVALID');
        $bad = $policy;
        $bad['second_round']['fail_outcome'] = 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL';
        $this->savePolicy($id, $bad, $rv)->assertStatus(422)->assertJsonPath('code', 'POLICY_INVALID');
        $bad = $policy;
        $bad['second_round']['fail_outcome'] = 'EXPEL';
        $this->savePolicy($id, $bad, $rv)->assertStatus(422);
    }

    public function test_repeat_limits_exceptional_year_exemption_and_supplementary(): void
    {
        [$id, $policy] = $this->draft();
        $policy['repeat'] = [
            'max_consecutive_by_type' => ['REGULAR' => 2, 'INTISAB' => null],
            'exceptional_year' => ['enabled' => true, 'count' => 2, 'then' => 'NONE'],
        ];
        $policy['exemption'] = ['require_medical_report' => false];
        $policy['supplementary'] = ['enabled' => true, 'max_subjects' => 2];
        $this->savePolicy($id, $policy, 1)->assertOk();

        $stored = $this->stored($id);
        $this->assertSame(2, $stored['repeat']['max_consecutive_by_type']['REGULAR']);
        $this->assertNull($stored['repeat']['max_consecutive_by_type']['INTISAB']);
        $this->assertSame(['enabled' => true, 'count' => 2, 'then' => 'NONE'], $stored['repeat']['exceptional_year']);
        $this->assertFalse($stored['exemption']['require_medical_report']);
        $this->assertSame(['enabled' => true, 'max_subjects' => 2], $stored['supplementary']);
    }

    public function test_supplementary_is_disabled_by_default_in_a_fresh_policy_and_reads_back_as_such(): void
    {
        [$id, $policy] = $this->draft();
        unset($policy['supplementary']);
        $this->savePolicy($id, $policy, 1)->assertOk();

        $show = $this->getJson(self::BASE . "/rule-versions/{$id}")->assertOk();
        $this->assertArrayNotHasKey('supplementary', $show->json('data.policy'));
        $snapshot = app(\App\Services\Academic\RuleSetSnapshotBuilder::class);
        $hydrated = $snapshot->hydrate(RuleSetVersion::findOrFail($id), $snapshot->content(RuleSetVersion::findOrFail($id)));
        $this->assertFalse($hydrated->policy->supplementary['enabled']);
    }

    public function test_appeals_fields_and_each_day_counting_value_persist_and_unknown_is_rejected(): void
    {
        [$id, $policy] = $this->draft();
        $rv = 1;
        foreach (['NEXT_DAY', 'WORKING_DAYS', 'ANNOUNCEMENT_IS_DAY_1'] as $mode) {
            $policy['appeals'] = ['max_subjects' => 2, 'deadline_days' => 5, 'failed_only' => false, 'day_counting' => $mode];
            $this->savePolicy($id, $policy, $rv++, ['reason' => 'اختيار طريقة احتساب أيام التظلم'])->assertOk();
            $this->assertSame($mode, $this->stored($id)['appeals']['day_counting']);
        }
        $this->assertSame(['max_subjects' => 2, 'deadline_days' => 5, 'failed_only' => false, 'day_counting' => 'ANNOUNCEMENT_IS_DAY_1'], $this->stored($id)['appeals']);

        $policy['appeals']['day_counting'] = 'CALENDAR';
        $response = $this->savePolicy($id, $policy, $rv)->assertStatus(422);
        $this->assertTrue(collect($response->json('errors'))->contains('path', 'appeals.day_counting'));
        $this->assertSame('ANNOUNCEMENT_IS_DAY_1', $this->stored($id)['appeals']['day_counting']);
    }

    public function test_day_counting_change_is_audited_with_its_reason(): void
    {
        [$id, $policy] = $this->draft();
        $this->savePolicy($id, $policy, 1)->assertOk();
        $policy['appeals']['day_counting'] = 'WORKING_DAYS';
        $this->savePolicy($id, $policy, 2, ['reason' => 'قرار المكتب باحتساب أيام العمل'])->assertOk();

        $row = DB::table('system_audit_trails')->where('event_type', 'RULE_POLICY_CHANGED')->orderByDesc('id')->first();
        $this->assertSame('قرار المكتب باحتساب أيام العمل', $row->reason);
        $this->assertSame('ANNOUNCEMENT_IS_DAY_1', json_decode($row->old_values, true)['appeals.day_counting']);
        $this->assertSame('WORKING_DAYS', json_decode($row->new_values, true)['appeals.day_counting']);
    }

    public function test_band_gap_overlap_and_a_missing_zero_start_are_rejected(): void
    {
        [$id, $policy] = $this->draft();

        $noZero = $policy;
        $noZero['grade_bands'][0]['from_bp'] = 100;
        $overlap = $policy;
        $overlap['grade_bands'][2]['from_bp'] = $overlap['grade_bands'][1]['from_bp'];
        $descending = $policy;
        $descending['grade_bands'][3]['from_bp'] = 1000;
        $beyond = $policy;
        $beyond['grade_bands'][4]['from_bp'] = 10001;
        $none = $policy;
        $none['grade_bands'] = [];

        foreach ([$noZero, $overlap, $descending, $beyond, $none] as $bad) {
            $response = $this->savePolicy($id, $bad, 1)->assertStatus(422);
            $this->assertContains('BANDS_NOT_COVERING', array_column($response->json('errors'), 'code'));
        }
        $this->assertSame(1, (int) DB::table('rule_set_versions')->where('id', $id)->value('row_version'), 'nothing was saved');
    }

    public function test_non_integer_and_negative_limits_are_rejected(): void
    {
        [$id, $policy] = $this->draft();
        $cases = [
            'second_round.absence_limit_by_type.REGULAR' => fn (array $p) => data_set($p, 'second_round.absence_limit_by_type.REGULAR', -1),
            'second_round.max_failed_subjects' => fn (array $p) => data_set($p, 'second_round.max_failed_subjects', 1.5),
            'repeat.max_consecutive_by_type.REGULAR' => fn (array $p) => data_set($p, 'repeat.max_consecutive_by_type.REGULAR', -2),
            'repeat.exceptional_year.count' => fn (array $p) => data_set($p, 'repeat.exceptional_year.count', '1'),
            'appeals.max_subjects' => fn (array $p) => data_set($p, 'appeals.max_subjects', 2.5),
            'appeals.deadline_days' => fn (array $p) => data_set($p, 'appeals.deadline_days', -3),
            'supplementary.max_subjects' => fn (array $p) => data_set($p, 'supplementary.max_subjects', -1),
            'registration_age.intisab_min_age' => fn (array $p) => data_set($p, 'registration_age.intisab_min_age', 0),
            'enrollment_changes.suspension_window_days' => fn (array $p) => data_set($p, 'enrollment_changes.suspension_window_days', -5),
            'reports.top_students_count' => fn (array $p) => data_set($p, 'reports.top_students_count', 0),
        ];
        foreach ($cases as $path => $mutate) {
            $response = $this->savePolicy($id, $mutate($policy), 1)->assertStatus(422);
            $this->assertTrue(collect($response->json('errors'))->contains('path', $path), "{$path} must be reported");
        }
        $this->assertSame(1, (int) DB::table('rule_set_versions')->where('id', $id)->value('row_version'));
    }

    public function test_unknown_and_retired_keys_are_rejected(): void
    {
        [$id, $policy] = $this->draft();

        $retired = $policy;
        $retired['pass_percent'] = 50;
        $nested = $policy;
        $nested['appeals']['grace_days'] = 2;
        $nestedRetired = $policy;
        $nestedRetired['second_round']['allow_third_round'] = true;

        foreach ([$retired, $nested, $nestedRetired] as $bad) {
            $response = $this->savePolicy($id, $bad, 1)->assertStatus(422);
            $this->assertContains('UNKNOWN_POLICY_KEY', array_column($response->json('errors'), 'code'));
        }
    }

    public function test_expected_totals_per_level_are_optional(): void
    {
        [$id, $policy] = $this->draft();
        unset($policy['expected_totals']);
        $this->savePolicy($id, $policy, 1)->assertOk();
        $policy['expected_totals'] = ['3' => 88000];
        $this->savePolicy($id, $policy, 2)->assertOk();
        $this->assertSame(['3' => 88000], $this->stored($id)['expected_totals']);

        $policy['expected_totals'] = ['4' => 88000];
        $this->savePolicy($id, $policy, 3)->assertStatus(422);
        $policy['expected_totals'] = ['3' => 0];
        $this->savePolicy($id, $policy, 3)->assertStatus(422);
    }

    public function test_only_a_draft_accepts_a_policy_and_a_stale_row_version_is_a_409(): void
    {
        [$id, $policy] = $this->draft();
        $this->savePolicy($id, $policy, 1)->assertOk();
        $this->savePolicy($id, $policy + [], 1)->assertOk(); // identical content: nothing to save, no conflict
        $changed = $policy;
        $changed['reports']['top_students_count'] = 5;
        $this->savePolicy($id, $changed, 1)->assertStatus(409)->assertJsonPath('code', 'STALE_ROW_VERSION');

        DB::table('rule_set_versions')->where('id', $id)->update(['status' => 'PUBLISHED']);
        $this->savePolicy($id, $changed, 2)->assertStatus(409)->assertJsonPath('code', 'VERSION_NOT_EDITABLE');
        DB::table('rule_set_versions')->where('id', $id)->update(['status' => 'FROZEN']);
        $this->savePolicy($id, $changed, 2)->assertStatus(409)->assertJsonPath('code', 'FROZEN_IMMUTABLE');
    }

    public function test_a_policy_change_is_audited_with_a_diff(): void
    {
        [$id, $policy] = $this->draft();
        $this->savePolicy($id, $policy, 1)->assertOk();
        $policy['second_round']['absence_limit_by_type']['REGULAR'] = 3;
        $policy['appeals']['deadline_days'] = 7;
        $this->savePolicy($id, $policy, 2)->assertOk();

        $row = DB::table('system_audit_trails')->where('event_type', 'RULE_POLICY_CHANGED')->orderByDesc('id')->first();
        $this->assertSame($id, (int) $row->entity_id);
        $old = json_decode($row->old_values, true);
        $new = json_decode($row->new_values, true);
        $this->assertSame(4, $old['second_round.absence_limit_by_type.REGULAR']);
        $this->assertSame(3, $new['second_round.absence_limit_by_type.REGULAR']);
        $this->assertSame(3, $old['appeals.deadline_days']);
        $this->assertSame(7, $new['appeals.deadline_days']);
    }

    public function test_validation_input_shape_and_permissions(): void
    {
        [$id, $policy] = $this->draft();
        $this->putJson(self::BASE . "/rule-versions/{$id}/policy", ['policy' => 'x', 'row_version' => 1])->assertStatus(422);
        $this->putJson(self::BASE . "/rule-versions/{$id}/policy", ['policy' => $policy])->assertStatus(422);
        $this->putJson(self::BASE . '/rule-versions/999999/policy', ['policy' => $policy, 'row_version' => 1])->assertNotFound();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->savePolicy($id, $policy, 1)->assertForbidden();
        $this->actingAs($this->userWithRole('hq_it_office'));
        $this->savePolicy($id, $policy, 1)->assertForbidden();
    }

    public function test_the_service_path_matches_the_endpoint(): void
    {
        [$id, $policy] = $this->draft();
        $policy['reports']['top_students_count'] = 7;
        $version = app(RuleSetVersionService::class)->updatePolicy(RuleSetVersion::findOrFail($id), $policy, 1);
        $this->assertSame(2, $version->row_version);
        $this->assertSame(7, $this->stored($id)['reports']['top_students_count']);
    }
}
