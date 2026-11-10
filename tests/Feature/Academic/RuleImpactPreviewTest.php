<?php

namespace Tests\Feature\Academic;

use App\Contracts\Academic\MarkSet;
use App\Contracts\Academic\MarkSetProvider;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;
use Tests\Support\CountsWrites;
use Tests\Support\DbSnapshot;
use Tests\Support\FakeMarkSetProvider;
use Tests\Unit\Rules\RuleFixtures;

/** T095 / Q-003b, FR-078: impact preview compares stored mark sets under two versions, writes nothing, needs a provider. */
class RuleImpactPreviewTest extends AcademicTestCase
{
    use BuildsRuleSets;
    use CountsWrites;

    private const BASE = '/api/v1/academic';

    private int $yearId;

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
        $this->yearId = $this->yearId('2019-2020');
    }

    /** @return MarkSet[] one student who passes 3106 with 23 of 40 and one who clearly passes everything */
    private function sets(): array
    {
        $reference = [];
        foreach (RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json') as $code => $data) {
            $reference[(int) $code] = $data;
        }
        $strong = $reference;
        $strong[3106] = ['total_only' => 38];

        return [
            new MarkSet('student-A', 3, 'REGULAR', 'SECOND', $reference, false, 'PASSED', 11),
            new MarkSet('student-B', 3, 'REGULAR', 'SECOND', $strong, false, 'PASSED', 11),
        ];
    }

    /** @return array{0: int, 1: int} baseline and stricter proposed version ids (3106 minimum raised from 20 to 30) */
    private function versions(): array
    {
        return [
            $this->draftFromFixture($this->yearId),
            $this->draftFromFixture($this->yearId, 'y2018_plus', fn (array $raw) => RuleFixtures::setRule($raw, 3106, 'REGULAR', 'min_mark', '30.00'), 2),
        ];
    }

    public function test_the_affected_list_shows_who_changes_verdict_and_writes_nothing(): void
    {
        [$baseline, $proposed] = $this->versions();
        $provider = new FakeMarkSetProvider($this->sets());
        $this->app->instance(MarkSetProvider::class, $provider);
        $this->startWriteCounter();

        $response = $this->postJson(self::BASE . "/rule-versions/{$proposed}/impact-preview", ['against_version_id' => $baseline])->assertOk();

        $this->assertSame([], $this->writes(), 'impact preview writes nothing, not even an audit row');
        $this->assertSame(1, $provider->calls);
        $this->assertSame(2, $response->json('data.evaluated'));
        $this->assertSame(1, $response->json('data.affected_count'));
        $row = $response->json('data.affected.0');
        $this->assertSame('student-A', $row['reference']);
        $subject = collect($row['changes'])->first(fn ($c) => ($c['official_code'] ?? null) === 3106 && $c['field'] === 'status');
        $this->assertSame(['PASS', 'FAIL'], [$subject['a'], $subject['b']]);
        $overall = collect($row['changes'])->firstWhere('field', 'outcome');
        $this->assertNotNull($overall, 'overall verdict change is listed');
        $this->assertSame('PASSED', $overall['a']);
        $this->assertSame('PASSED', $row['stored_outcome']);
        $this->assertSame($baseline, $response->json('data.baseline.id'));
        $this->assertSame($proposed, $response->json('data.proposed.id'));
    }

    public function test_identical_versions_affect_nobody(): void
    {
        $a = $this->draftFromFixture($this->yearId);
        $b = $this->draftFromFixture($this->yearId, 'y2018_plus', null, 2);
        $this->app->instance(MarkSetProvider::class, new FakeMarkSetProvider($this->sets()));

        $this->postJson(self::BASE . "/rule-versions/{$b}/impact-preview", ['against_version_id' => $a])->assertOk()
            ->assertJsonPath('data.affected_count', 0)
            ->assertJsonPath('data.evaluated', 2);
    }

    public function test_publishing_a_new_version_changes_no_stored_result(): void
    {
        [$baseline, $proposed] = $this->versions();
        $service = app(RuleSetVersionService::class);
        $service->publish(RuleSetVersion::findOrFail($baseline));
        $tables = ['student_enrollments', 'enrollment_status_changes', 'subject_rules', 'rule_simulation_cases'];
        $before = DbSnapshot::capture($tables);
        $baselineHash = RuleSetVersion::findOrFail($baseline)->content_hash;
        $baselineSnapshot = RuleSetVersion::findOrFail($baseline)->snapshot;

        $service->publish(RuleSetVersion::findOrFail($proposed));

        $after = DbSnapshot::capture($tables);
        $this->assertSame([], DbSnapshot::changed($before, $after), 'no result, enrollment or rule row moves');
        $this->assertSame($baselineHash, RuleSetVersion::findOrFail($baseline)->content_hash);
        $this->assertSame($baselineSnapshot, RuleSetVersion::findOrFail($baseline)->snapshot, 'the older version keeps the exact rules it was published with');

        // a stored result still points at the version it was computed with; the preview reports it unchanged
        $this->app->instance(MarkSetProvider::class, new FakeMarkSetProvider($this->sets()));
        $this->postJson(self::BASE . "/rule-versions/{$proposed}/impact-preview", ['against_version_id' => $baseline])->assertOk()
            ->assertJsonPath('data.affected.0.stored_rule_set_version_id', 11);
    }

    public function test_without_a_bound_provider_the_endpoint_is_not_available_yet(): void
    {
        [$baseline, $proposed] = $this->versions();
        $this->assertFalse($this->app->bound(MarkSetProvider::class));

        $this->postJson(self::BASE . "/rule-versions/{$proposed}/impact-preview", ['against_version_id' => $baseline])
            ->assertStatus(501)->assertJsonPath('code', 'NOT_AVAILABLE_YET');
    }

    public function test_the_permission_rules_impact_preview_is_required(): void
    {
        [$baseline, $proposed] = $this->versions();
        $this->app->instance(MarkSetProvider::class, new FakeMarkSetProvider($this->sets()));

        $this->actingAs($this->userWithRole('hq_exams_director'));
        $this->postJson(self::BASE . "/rule-versions/{$proposed}/impact-preview", ['against_version_id' => $baseline])->assertForbidden();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->postJson(self::BASE . "/rule-versions/{$proposed}/impact-preview", ['against_version_id' => $baseline])->assertForbidden();
    }

    public function test_versions_of_different_years_cannot_be_compared(): void
    {
        $a = $this->draftFromFixture($this->yearId);
        $other = $this->draftFromFixture($this->yearId('2020-2021'));
        $this->app->instance(MarkSetProvider::class, new FakeMarkSetProvider($this->sets()));

        $this->postJson(self::BASE . "/rule-versions/{$other}/impact-preview", ['against_version_id' => $a])
            ->assertStatus(422)->assertJsonPath('code', 'DIFFERENT_YEARS');
        $this->postJson(self::BASE . "/rule-versions/{$other}/impact-preview", [])->assertStatus(422);
    }
}
