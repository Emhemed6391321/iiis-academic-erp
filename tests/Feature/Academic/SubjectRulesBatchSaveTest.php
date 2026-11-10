<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Unit\Rules\RuleFixtures;

/** T082 / FR-054 / contracts/api.md: PUT rule-versions/{id}/rules (batch) and DELETE rule-versions/{id}/rules/{rule}. */
class SubjectRulesBatchSaveTest extends AcademicTestCase
{
    private const BASE = '/api/v1/academic';

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules and names, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
    }

    private function blank(string $year = '2019-2020'): int
    {
        $yearId = (int) AcademicYear::where('code', $year)->value('id');

        return (int) $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertCreated()->json('data.id');
    }

    private function subjectId(int $officialCode): int
    {
        return (int) DB::table('subjects')->where('official_code', $officialCode)->value('id');
    }

    /** @return array<string, mixed> a complete SEMESTRAL rule (80 = 24 + 56) */
    private function rule(int $level, int $code, string $type = 'REGULAR', array $over = []): array
    {
        return array_replace([
            'level' => $level, 'subject_id' => $this->subjectId($code), 'enrollment_type' => $type,
            'max_mark' => 80, 'min_mark' => 40, 'max_coursework' => 24, 'max_exam' => 56,
            'exam_min_mode' => 'PERCENT', 'exam_min_percent_bp' => 4000, 'exam_min_rounding' => 'NEAREST',
            'require_total_min' => true, 'require_exam_min' => true, 'raise_scope' => 'NONE',
            'term_scheme' => 'SEMESTRAL', 'combine_method' => 'SUM_TERMS',
            'terms' => [
                ['key' => 'S1', 'kind' => 'SEMESTER', 'label' => 'الفصل الأول', 'max_coursework' => 12, 'max_exam' => 28],
                ['key' => 'S2', 'kind' => 'SEMESTER', 'label' => 'الفصل الثاني', 'max_coursework' => 12, 'max_exam' => 28],
            ],
        ], $over);
    }

    private function intisab(int $level, int $code): array
    {
        return $this->rule($level, $code, 'INTISAB', ['max_coursework' => 0, 'max_exam' => 80, 'terms' => [
            ['key' => 'S1', 'kind' => 'SEMESTER', 'label' => 'الفصل الأول', 'max_coursework' => 0, 'max_exam' => 40],
            ['key' => 'S2', 'kind' => 'SEMESTER', 'label' => 'الفصل الثاني', 'max_coursework' => 0, 'max_exam' => 40],
        ]]);
    }

    private function ruleCount(int $versionId): int
    {
        return DB::table('subject_rules')->where('rule_set_version_id', $versionId)->count();
    }

    private function audit(string $event)
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->orderByDesc('id')->first();
    }

    /** a publishable draft: level 3, two subjects, both enrollment types, expected total 160.00 */
    private function publishableDraft(): int
    {
        $id = $this->blank();
        $policy = RuleFixtures::raw('rulesets/y2018_plus.json')['policy'];
        $policy['expected_totals'] = ['3' => 16000];
        $this->putJson(self::BASE . "/rule-versions/{$id}/policy", ['policy' => $policy, 'row_version' => 1])->assertOk();
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            $this->rule(3, 3101), $this->intisab(3, 3101), $this->rule(3, 3102), $this->intisab(3, 3102),
        ]])->assertOk();

        return $id;
    }

    public function test_a_valid_batch_saves_every_rule_and_returns_row_versions(): void
    {
        $id = $this->blank();
        $response = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            $this->rule(1, 1101), $this->intisab(1, 1101), $this->rule(1, 1102),
        ]]);

        $response->assertOk()->assertJsonPath('success', true)->assertJsonPath('status', 'success');
        $this->assertSame(3, $this->ruleCount($id));
        $this->assertCount(3, $response->json('data.rules'));
        $this->assertSame(1, $response->json('data.rules.0.row_version'));
    }

    public function test_batch_limit_is_one_hundred(): void
    {
        $id = $this->blank();
        $rules = [];
        for ($i = 0; $i < 101; $i++) {
            $rules[] = $this->rule(1, 1101);
        }
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => $rules])->assertStatus(422)->assertJsonPath('code', 'BATCH_TOO_LARGE');
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => []])->assertStatus(422);
        $this->assertSame(0, $this->ruleCount($id));
    }

    public function test_a_full_year_of_seventy_two_rules_saves_in_one_batch(): void
    {
        $id = $this->blank();
        $rules = [];
        foreach ([1, 2, 3] as $level) {
            for ($n = 101; $n <= 112; $n++) {
                $rules[] = $this->rule($level, $level * 1000 + $n);
                $rules[] = $this->intisab($level, $level * 1000 + $n);
            }
        }
        $this->assertCount(72, $rules);
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => $rules])->assertOk();
        $this->assertSame(72, $this->ruleCount($id));
    }

    public function test_the_whole_batch_is_rejected_on_any_error_with_a_path_per_cell(): void
    {
        $id = $this->blank();
        $response = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            $this->rule(1, 1101),
            $this->rule(1, 1102, 'REGULAR', ['max_exam' => -5]),
            $this->rule(1, 1103, 'REGULAR', ['exam_min_mode' => 'WRONG', 'min_mark' => 90]),
        ]]);

        $response->assertStatus(422)->assertJsonPath('code', 'RULES_INVALID');
        $errors = collect($response->json('errors'));
        $this->assertTrue($errors->contains('path', 'rules.1.max_exam'));
        $this->assertTrue($errors->contains('path', 'rules.2.exam_min_mode'));
        $this->assertTrue($errors->contains('path', 'rules.2.min_mark'));
        $this->assertFalse($errors->contains(fn ($e) => str_starts_with($e['path'], 'rules.0.')));
        foreach ($errors as $error) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $error['message'], 'messages are Arabic');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $error['cell'], 'each error names its cell in Arabic');
        }
        $this->assertSame(0, $this->ruleCount($id), 'a partial save never happens');
    }

    public function test_unknown_subject_wrong_level_duplicates_and_bad_terms_are_cell_errors(): void
    {
        $id = $this->blank();
        $response = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            $this->rule(1, 1101, 'REGULAR', ['subject_id' => 999999]),
            $this->rule(2, 1101),                                    // subject 1101 belongs to level 1
            $this->rule(1, 1102),
            $this->rule(1, 1102),                                    // duplicate key in the same batch
            $this->rule(1, 1103, 'REGULAR', ['enrollment_type' => 'GUEST']),
            $this->rule(1, 1104, 'REGULAR', ['terms' => [['key' => 'bad key', 'kind' => 'NOPE']]]),
        ]]);

        $response->assertStatus(422);
        $codes = collect($response->json('errors'))->mapWithKeys(fn ($e) => [$e['path'] => $e['code']]);
        $this->assertSame('SUBJECT_UNKNOWN', $codes['rules.0.subject_id']);
        $this->assertSame('SUBJECT_LEVEL_MISMATCH', $codes['rules.1.subject_id']);
        $this->assertSame('DUPLICATE_RULE_KEY', $codes['rules.3.subject_id']);
        $this->assertArrayHasKey('rules.4.enrollment_type', $codes->all());
        $this->assertArrayHasKey('rules.5.terms.0.key', $codes->all());
        $this->assertSame(0, $this->ruleCount($id));
    }

    public function test_a_stale_row_version_rejects_the_whole_batch_with_409(): void
    {
        $id = $this->blank();
        $first = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101), $this->rule(1, 1102)]])->assertOk();
        $ruleA = $first->json('data.rules.0');

        // somebody else saves rule A first
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            ['level' => 1, 'subject_id' => $ruleA['subject_id'], 'enrollment_type' => 'REGULAR', 'min_mark' => 41, 'row_version' => 1],
        ]])->assertOk();

        $stale = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            $this->rule(1, 1103),                                                  // a new rule that would be fine alone
            ['level' => 1, 'subject_id' => $ruleA['subject_id'], 'enrollment_type' => 'REGULAR', 'min_mark' => 42, 'row_version' => 1],
        ]]);

        $stale->assertStatus(409)->assertJsonPath('code', 'STALE_ROW_VERSION');
        $this->assertSame(2, $this->ruleCount($id), 'the new rule of the rejected batch was not saved');
        $this->assertEquals(41, DB::table('subject_rules')->where('subject_id', $ruleA['subject_id'])->where('rule_set_version_id', $id)->value('min_mark'));
    }

    public function test_regular_and_intisab_are_stored_independently(): void
    {
        $id = $this->blank();
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101), $this->intisab(1, 1101)]])->assertOk();

        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            ['level' => 1, 'subject_id' => $this->subjectId(1101), 'enrollment_type' => 'INTISAB', 'min_mark' => 36],
        ]])->assertOk();

        $rows = DB::table('subject_rules')->where('rule_set_version_id', $id)->get()->keyBy('enrollment_type');
        $this->assertEquals(36, $rows['INTISAB']->min_mark);
        $this->assertEquals(40, $rows['REGULAR']->min_mark);
        $this->assertEquals(0, $rows['INTISAB']->max_coursework);
        $this->assertEquals(24, $rows['REGULAR']->max_coursework);
    }

    public function test_audit_lists_rule_field_old_and_new(): void
    {
        $id = $this->blank();
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101)]])->assertOk();
        $created = $this->audit('RULES_CHANGED');
        $this->assertSame($id, (int) $created->entity_id);

        $subject = $this->subjectId(1101);
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [
            ['level' => 1, 'subject_id' => $subject, 'enrollment_type' => 'REGULAR', 'min_mark' => 38, 'raise_points' => 1],
        ]])->assertOk();

        $changes = json_decode($this->audit('RULES_CHANGED')->payload, true)['changes'] ?? null;
        $this->assertNotNull($changes, 'the audit payload carries the change list');
        $byField = collect($changes)->keyBy('field');
        $this->assertEquals(40, $byField['min_mark']['old']);
        $this->assertEquals(38, $byField['min_mark']['new']);
        $this->assertNull($byField['raise_points']['old']);
        $this->assertEquals(1, $byField['raise_points']['new']);
        $this->assertSame($subject, $byField['min_mark']['subject_id']);
        $this->assertArrayHasKey('rule_id', $byField['min_mark']);
    }

    public function test_a_subject_absent_in_the_batch_does_not_appear_for_its_level(): void
    {
        $id = $this->blank();
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101), $this->intisab(1, 1101)]])->assertOk();

        $show = $this->getJson(self::BASE . "/rule-versions/{$id}")->assertOk();
        $this->assertCount(2, $show->json('data.levels.1'));
        $this->assertSame([], $show->json('data.levels.2'));
        $this->assertSame([$this->subjectId(1101)], array_values(array_unique(array_column($show->json('data.levels.1'), 'subject_id'))));
    }

    public function test_a_level_without_rules_and_without_expected_total_publishes_with_a_warning(): void
    {
        $id = $this->publishableDraft();

        $response = $this->postJson(self::BASE . "/rule-versions/{$id}/publish");
        $response->assertOk()->assertJsonPath('data.status', 'PUBLISHED');
        $warnings = collect($response->json('data.warnings'));
        $this->assertTrue($warnings->contains('path', 'levels.1'));
        $this->assertTrue($warnings->contains('path', 'levels.2'));
        // decision M-6: level-3 rules without a period cap now carry the PERIOD_CAP_MISSING warning (never an error)
        $this->assertSame(['LEVEL_HAS_NO_RULES', 'PERIOD_CAP_MISSING'], $warnings->pluck('code')->unique()->sort()->values()->all());
        $this->assertTrue($warnings->where('code', 'PERIOD_CAP_MISSING')->every(fn ($w) => str_starts_with($w['path'], 'rules.3.')));
    }

    public function test_delete_is_allowed_only_on_a_draft_and_is_audited(): void
    {
        $id = $this->blank();
        $saved = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101), $this->rule(1, 1102)]])->assertOk();
        $ruleId = $saved->json('data.rules.0.id');

        $this->deleteJson(self::BASE . "/rule-versions/{$id}/rules/{$ruleId}")->assertOk();
        $this->assertSame(1, $this->ruleCount($id));
        $this->assertNull(DB::table('subject_rules')->where('id', $ruleId)->first());
        $row = $this->audit('RULES_CHANGED');
        $this->assertSame('deleted', json_decode($row->payload, true)['operation']);
        $this->assertNotNull(json_decode($row->old_values, true));

        // a rule of another version is not addressable through this one
        $other = $this->blank('2020-2021');
        $otherRule = $this->putJson(self::BASE . "/rule-versions/{$other}/rules", ['rules' => [$this->rule(1, 1101)]])->json('data.rules.0.id');
        $this->deleteJson(self::BASE . "/rule-versions/{$id}/rules/{$otherRule}")->assertNotFound();
    }

    public function test_published_and_frozen_versions_accept_no_write_and_no_delete(): void
    {
        $id = $this->publishableDraft();
        $ruleId = (int) DB::table('subject_rules')->where('rule_set_version_id', $id)->value('id');
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertOk();

        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(3, 3103)]])->assertStatus(409)->assertJsonPath('code', 'VERSION_NOT_EDITABLE');
        $this->deleteJson(self::BASE . "/rule-versions/{$id}/rules/{$ruleId}")->assertStatus(409)->assertJsonPath('code', 'VERSION_NOT_EDITABLE');
        $this->assertSame(4, $this->ruleCount($id));

        app(RuleSetVersionService::class)->freeze(RuleSetVersion::findOrFail($id), 'APPROVAL-1');
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(3, 3103)]])->assertStatus(409)->assertJsonPath('code', 'FROZEN_IMMUTABLE');
        $this->deleteJson(self::BASE . "/rule-versions/{$id}/rules/{$ruleId}")->assertStatus(409)->assertJsonPath('code', 'FROZEN_IMMUTABLE');
        $this->assertSame(4, $this->ruleCount($id));
    }

    public function test_writes_need_rules_edit(): void
    {
        $id = $this->blank();
        $ruleId = $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1101)]])->json('data.rules.0.id');

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => [$this->rule(1, 1102)]])->assertForbidden();
        $this->deleteJson(self::BASE . "/rule-versions/{$id}/rules/{$ruleId}")->assertForbidden();
        $this->assertSame(1, $this->ruleCount($id));
    }

    public function test_unknown_ids_are_404(): void
    {
        $this->putJson(self::BASE . '/rule-versions/999999/rules', ['rules' => [$this->rule(1, 1101)]])->assertNotFound();
        $this->deleteJson(self::BASE . '/rule-versions/999999/rules/1')->assertNotFound();
    }
}
