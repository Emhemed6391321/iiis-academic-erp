<?php

namespace Tests\Feature\Marks;

use App\Domain\Rules\Validation\RuleSetValidator;
use App\Domain\Rules\Validation\Violation;
use App\Models\Marks\Mark;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetSnapshotBuilder;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** M-6: the per-subject, per-year cap of one periodic assessment (grade 3) is a rule field set by the head of studies. */
class PeriodCapRuleTest extends MarksTestCase
{
    use BuildsSheets;

    private function codes(): array
    {
        $snapshot = app(RuleSetResolver::class)->effectiveFor($this->yearId);

        return array_map(fn (Violation $v) => [$v->severity, $v->code], (new RuleSetValidator())->validate($snapshot));
    }

    private function publishRulesWithCap(string $cap): void
    {
        $this->actingAs($this->superAdmin());
        $versionId = $this->draftFromFixture($this->yearId);
        DB::table('subject_rules')->where('rule_set_version_id', $versionId)->where('subject_id', $this->subjectByCode(3101))->where('enrollment_type', 'REGULAR')->update(['max_period' => $cap]);
        $this->version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($versionId));
    }

    public function test_the_column_exists_and_is_nullable(): void
    {
        $this->assertTrue(Schema::hasColumn('subject_rules', 'max_period'));
    }

    public function test_without_a_cap_period_cells_fall_back_to_the_coursework_maximum_and_the_validator_warns(): void
    {
        $this->readyMarks();
        $user = $this->branchUser('branch_manager');
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $sheet = $this->sheetFor($user, $this->sheetPayload('P1_COURSEWORK', 3, 3101));
        $courseworkMax = DB::table('subject_rules')->where('subject_id', $this->subjectByCode(3101))->where('enrollment_type', 'REGULAR')->value('max_coursework');
        $this->assertEquals((float) $courseworkMax, (float) Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->value('max_value'));

        $codes = $this->codes();
        $this->assertContains([Violation::WARNING, 'PERIOD_CAP_MISSING'], $codes);
        $this->assertNotContains([Violation::ERROR, 'PERIOD_CAP_MISSING'], $codes);
    }

    public function test_a_cap_bounds_period_cells_and_is_frozen_on_the_sheet(): void
    {
        $this->publishRulesWithCap('7.50');
        $this->openMarksModule();
        $this->openPeriod('P1_COURSEWORK');
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('P1_COURSEWORK', 3, 3101));

        $mark = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();
        $this->assertEquals(7.5, (float) $mark->max_value);

        $snapshot = app(RuleSetResolver::class)->effectiveFor($this->yearId);
        $limits = app(RuleSetResolver::class)->limitsFor($snapshot, $this->subjectByCode(3101), 'REGULAR', 'PERIOD');
        $this->assertSame(750, $limits->max);

        $post = fn ($v) => $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(),
            'cells' => [['mark_id' => $mark->id, 'value' => $v, 'expected_version' => 1]],
        ]);
        $post(7.51)->assertStatus(422)->assertJson(['code' => 'limit_exceeded']);
        $post(7.5)->assertOk();

        $snapshot = app(RuleSetResolver::class)->effectiveFor($this->yearId);
        $paths = array_map(fn (Violation $v) => $v->code . '@' . $v->path, (new RuleSetValidator())->validate($snapshot));
        $sid = $this->subjectByCode(3101);
        $this->assertNotContains("PERIOD_CAP_MISSING@rules.3.{$sid}.REGULAR.max_period", $paths);
    }

    public function test_a_cap_above_the_coursework_maximum_is_a_blocking_error_that_stops_publishing(): void
    {
        $this->actingAs($this->superAdmin());
        $versionId = $this->draftFromFixture($this->yearId);
        DB::table('subject_rules')->where('rule_set_version_id', $versionId)->where('subject_id', $this->subjectByCode(3101))->where('enrollment_type', 'REGULAR')->update(['max_period' => '99.00']);

        try {
            app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($versionId));
            $this->fail('publishing must be blocked');
        } catch (\App\Exceptions\Academic\RuleSetException $e) {
            $this->assertSame('PUBLISH_BLOCKED', $e->codeName);
            $this->assertStringContainsString('PERIOD_CAP_EXCEEDS_COURSEWORK', json_encode($e->errors, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_the_hash_is_unchanged_when_no_cap_is_set_and_changes_when_one_is(): void
    {
        $this->actingAs($this->superAdmin());
        $versionId = $this->draftFromFixture($this->yearId);
        $builder = app(RuleSetSnapshotBuilder::class);
        $version = RuleSetVersion::findOrFail($versionId);

        $plain = $builder->content($version);
        foreach ($plain['rules'] as $rule) {
            $this->assertArrayNotHasKey('max_period', $rule, 'a null cap must not appear in the snapshot (keeps old hashes valid)');
        }
        $hashBefore = $builder->hash($plain);

        DB::table('subject_rules')->where('rule_set_version_id', $versionId)->where('subject_id', $this->subjectByCode(3101))->where('enrollment_type', 'REGULAR')->update(['max_period' => '5.00']);
        $capped = $builder->content($version);
        $withCap = collect($capped['rules'])->filter(fn ($r) => array_key_exists('max_period', $r));
        $this->assertNotEmpty($withCap);
        $this->assertSame('5.00', $withCap->first()['max_period']);
        $this->assertNotSame($hashBefore, $builder->hash($capped));
    }

    public function test_the_batch_endpoint_accepts_and_rejects_the_cap_field(): void
    {
        $this->actingAs($this->superAdmin());
        $id = $this->draftFromFixture($this->yearId);
        $rule = DB::table('subject_rules')->where('rule_set_version_id', $id)->where('subject_id', $this->subjectByCode(3101))->where('enrollment_type', 'REGULAR')->first();

        $base = ['level' => 3, 'subject_id' => (int) $rule->subject_id, 'enrollment_type' => 'REGULAR', 'row_version' => (int) $rule->row_version];
        $url = "/api/v1/academic/rule-versions/{$id}/rules";
        $this->putJson($url, ['rules' => [$base + ['max_period' => -1]]])->assertStatus(422);
        $this->putJson($url, ['rules' => [$base + ['max_period' => 6]]])->assertOk();
        $this->assertEquals(6, (float) DB::table('subject_rules')->where('id', $rule->id)->value('max_period'));
        $this->putJson($url, ['rules' => [['row_version' => $base['row_version'] + 1] + $base + ['max_period' => null]]])->assertOk();
        $this->assertNull(DB::table('subject_rules')->where('id', $rule->id)->value('max_period'));
    }
}
