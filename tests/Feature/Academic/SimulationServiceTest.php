<?php

namespace Tests\Feature\Academic;

use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;
use Tests\Support\CountsWrites;
use Tests\Unit\Rules\RuleFixtures;

/** T094 / FR-064..067, SC-011: simulation writes nothing, reports per subject, compares two versions, runs saved cases. */
class SimulationServiceTest extends AcademicTestCase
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

    /** @return array<string, array<string, int>> reference marks keyed by official code */
    private function marks(): array
    {
        $out = [];
        foreach (RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json') as $code => $data) {
            $out[(string) $code] = $data;
        }

        return $out;
    }

    private function body(array $extra = []): array
    {
        return $extra + ['level' => 3, 'enrollment_type' => 'REGULAR', 'round' => 'SECOND', 'marks' => $this->marks(), 'flags' => ['medical_report' => false]];
    }

    public function test_simulation_on_a_draft_writes_nothing_and_reports_every_subject(): void
    {
        $id = $this->draftFromFixture($this->yearId);
        $this->startWriteCounter();

        $response = $this->postJson(self::BASE . "/rule-versions/{$id}/simulate", $this->body())->assertOk();

        $this->assertSame([], $this->writes(), 'simulation must not write anything, not even an audit entry');
        $result = $response->json('data.result');
        $this->assertSame(51700, $result['total_mark']);
        $this->assertSame(88000, $result['total_max']);
        $this->assertSame('58.75', $result['percent_display']);
        $this->assertSame('ACCEPTABLE', $result['grade_band']['key']);
        $this->assertCount(12, $result['subjects']);
        foreach ($result['subjects'] as $subject) {
            foreach (['name', 'max', 'min', 'mark', 'status', 'reason_codes', 'raised', 'raise_detail'] as $key) {
                $this->assertArrayHasKey($key, $subject, "FR-065: {$key}");
            }
        }
        $this->assertArrayHasKey('second_round_eligibility', $result);
        $this->assertSame($id, $response->json('data.version.id'));
        $this->assertSame('DRAFT', $response->json('data.version.status'));
    }

    public function test_simulation_on_a_published_version_writes_nothing_and_leaves_first_used_untouched(): void
    {
        $version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId)));
        $this->startWriteCounter();

        $this->postJson(self::BASE . "/rule-versions/{$version->id}/simulate", $this->body())->assertOk()
            ->assertJsonPath('data.result.rule_set_version_id', $version->id)
            ->assertJsonPath('data.result.content_hash', $version->content_hash);

        $this->assertSame([], $this->writes());
        $this->assertNull($version->fresh()->first_used_at);
    }

    public function test_compare_with_returns_both_results_side_by_side(): void
    {
        $a = $this->draftFromFixture($this->yearId);
        $b = $this->draftFromFixture($this->yearId, 'y2018_plus', fn (array $raw) => RuleFixtures::setRule($raw, 3106, 'REGULAR', 'min_mark', '30.00'), 2);
        $this->startWriteCounter();

        $response = $this->postJson(self::BASE . "/rule-versions/{$a}/simulate?compare_with={$b}", $this->body())->assertOk();

        $this->assertSame([], $this->writes());
        $this->assertSame($a, $response->json('data.version.id'));
        $this->assertSame($b, $response->json('data.compare_with.version.id'));
        $diffs = collect($response->json('data.differences'));
        $subject = $diffs->first(fn ($d) => ($d['official_code'] ?? null) === 3106 && $d['field'] === 'status');
        $this->assertNotNull($subject, 'the 3106 verdict difference is reported');
        $this->assertSame('PASS', $subject['a']);
        $this->assertSame('FAIL', $subject['b']);
        $this->assertNotNull($diffs->firstWhere('field', 'outcome'));
    }

    public function test_twelve_subjects_are_computed_in_under_three_seconds(): void
    {
        $id = $this->draftFromFixture($this->yearId);

        $start = microtime(true);
        $this->postJson(self::BASE . "/rule-versions/{$id}/simulate", $this->body())->assertOk();
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(3.0, $elapsed, "SC-011: 12 subjects in {$elapsed}s");
    }

    public function test_the_golden_reference_case_yields_517_of_880(): void
    {
        $id = $this->draftFromFixture($this->yearId);
        $caseId = $this->seedGoldenCase();
        $this->startWriteCounter();

        $response = $this->postJson(self::BASE . "/simulation-cases/{$caseId}/run", ['version_id' => $id])->assertOk();

        $this->assertSame([], $this->writes());
        $this->assertSame(51700, $response->json('data.result.total_mark'));
        $this->assertSame(88000, $response->json('data.result.total_max'));
        $this->assertSame('58.75', $response->json('data.result.percent_display'));
        $this->assertTrue($response->json('data.matches_expected'));
        $this->assertSame([], $response->json('data.mismatches'));
    }

    public function test_a_case_whose_expectation_no_longer_holds_reports_the_mismatch(): void
    {
        $id = $this->draftFromFixture($this->yearId, 'y2018_plus', fn (array $raw) => RuleFixtures::setRule($raw, 3106, 'REGULAR', 'min_mark', '30.00'));
        $caseId = $this->seedGoldenCase();

        $response = $this->postJson(self::BASE . "/simulation-cases/{$caseId}/run", ['version_id' => $id])->assertOk();

        $this->assertFalse($response->json('data.matches_expected'));
        $this->assertContains('outcome', $response->json('data.mismatches'));
    }

    public function test_named_cases_crud_with_a_protected_golden_case(): void
    {
        $golden = $this->seedGoldenCase();
        $created = $this->postJson(self::BASE . '/simulation-cases', $this->body(['name' => 'حالة تجريبية']))->assertCreated();
        $caseId = $created->json('data.id');
        $this->assertSame('حالة تجريبية', DB::table('rule_simulation_cases')->where('id', $caseId)->value('name'));
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'SIMULATION_CASE_SAVED']);

        $names = collect($this->getJson(self::BASE . '/simulation-cases')->assertOk()->json('data'))->pluck('name');
        $this->assertTrue($names->contains('حالة تجريبية') && $names->contains('كشف 2023-2024 المرجعي'));

        $this->deleteJson(self::BASE . "/simulation-cases/{$caseId}")->assertOk();
        $this->assertDatabaseMissing('rule_simulation_cases', ['id' => $caseId]);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'SIMULATION_CASE_DELETED']);

        $this->deleteJson(self::BASE . "/simulation-cases/{$golden}")->assertStatus(409)->assertJsonPath('code', 'GOLDEN_UNDELETABLE');
        $this->assertDatabaseHas('rule_simulation_cases', ['id' => $golden]);
    }

    public function test_a_duplicate_case_name_is_rejected(): void
    {
        $this->seedGoldenCase();
        $this->postJson(self::BASE . '/simulation-cases', $this->body(['name' => 'كشف 2023-2024 المرجعي']))->assertStatus(422);
    }
}
