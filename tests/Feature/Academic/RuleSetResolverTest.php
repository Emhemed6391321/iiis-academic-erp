<?php

namespace Tests\Feature\Academic;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Models\RuleSetVersion;
use App\Services\Academic\MarkLimits;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetIntegrityException;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetSnapshotBuilder;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T068 / INTEGRATION 2 "Rule set resolution": snapshot + hash verification, limits, central-approval requirement. */
class RuleSetResolverTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private RuleSetResolver $resolver;
    private int $yearId;

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->actingAs($this->superAdmin());
        $this->resolver = app(RuleSetResolver::class);
        $this->yearId = $this->yearId('2019-2020');
    }

    private function publish(): RuleSetVersion
    {
        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId)));
    }

    public function test_effective_for_returns_the_snapshot_and_verifies_the_hash(): void
    {
        $version = $this->publish();

        $snapshot = $this->resolver->effectiveFor($this->yearId);

        $this->assertInstanceOf(RuleSetSnapshot::class, $snapshot);
        $this->assertSame($version->id, $snapshot->versionId);
        $this->assertSame($this->yearId, $snapshot->academicYearId);
        $this->assertSame($version->content_hash, $snapshot->contentHash);
        $this->assertSame([1, 2, 3], $snapshot->levels);
        $this->assertTrue($this->resolver->hasEffective($this->yearId));
    }

    public function test_a_tampered_stored_snapshot_is_an_error(): void
    {
        $version = $this->publish();
        $snapshot = $version->snapshot;
        $snapshot['rules'][0]['max_mark'] = '999.00';
        DB::table('rule_set_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot)]);

        $this->expectException(RuleSetIntegrityException::class);
        $this->resolver->effectiveFor($this->yearId);
    }

    public function test_no_effective_version_throws(): void
    {
        $this->assertFalse($this->resolver->hasEffective($this->yearId));
        $this->draftFromFixture($this->yearId); // a draft is not effective

        try {
            $this->resolver->effectiveFor($this->yearId);
            $this->fail('NoEffectiveRuleSet expected');
        } catch (NoEffectiveRuleSet $e) {
            $this->assertSame($this->yearId, $e->academicYearId);
        }
        $this->assertFalse($this->resolver->hasEffective($this->yearId));
    }

    public function test_limits_for_returns_mark_limits_or_null(): void
    {
        $this->publish();
        $snapshot = $this->resolver->effectiveFor($this->yearId);
        $quran = (int) DB::table('subjects')->where('official_code', 1101)->value('id');

        $coursework = $this->resolver->limitsFor($snapshot, $quran, 'REGULAR', 'COURSEWORK');
        $exam = $this->resolver->limitsFor($snapshot, $quran, 'REGULAR', 'EXAM');
        $total = $this->resolver->limitsFor($snapshot, $quran, 'REGULAR', 'TOTAL');

        $this->assertInstanceOf(MarkLimits::class, $coursework);
        $this->assertSame(2400, $coursework->max, 'hundredths');
        $this->assertSame(5600, $exam->max);
        $this->assertSame(2200, $exam->min, 'exam minimum computed from the 40% rule');
        $this->assertSame(8000, $total->max);
        $this->assertSame(4000, $total->min);
        $this->assertNull($this->resolver->limitsFor($snapshot, 999999, 'REGULAR', 'EXAM'));
        $this->assertNull($this->resolver->limitsFor($snapshot, $quran, 'NO_SUCH_TYPE', 'EXAM'));
        $this->expectException(\InvalidArgumentException::class);
        $this->resolver->limitsFor($snapshot, $quran, 'REGULAR', 'NO_SUCH_COMPONENT');
    }

    public function test_requires_central_follows_the_policy_and_always_covers_diploma_sheets(): void
    {
        $this->publish();
        $snapshot = $this->resolver->effectiveFor($this->yearId);

        foreach (['S2_EXAM', 'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'] as $key) {
            $this->assertTrue($this->resolver->requiresCentral($snapshot, $key, 'FIRST', 1), $key);
        }
        foreach (['S1_COURSEWORK', 'S1_EXAM', 'S2_COURSEWORK', 'P1_COURSEWORK', 'REGISTRATION'] as $key) {
            $this->assertFalse($this->resolver->requiresCentral($snapshot, $key, 'FIRST', 1), $key);
        }

        // a policy that lists no key still treats the diploma sheets as central
        $raw = $snapshot->policyRaw;
        $raw['central_approval']['required_period_keys'] = [];
        $stripped = RuleSetSnapshot::fromArray(['version_id' => 1, 'policy' => $raw, 'rules' => [], 'levels' => [1, 2, 3]]);
        $this->assertFalse($this->resolver->requiresCentral($stripped, 'S2_EXAM', 'FIRST', 1));
        $this->assertTrue($this->resolver->requiresCentral($stripped, 'DIPLOMA_FINAL', 'FIRST', 3));
        $this->assertTrue($this->resolver->requiresCentral($stripped, 'SECOND_ROUND_DIPLOMA', 'SECOND', 3));
    }

    public function test_canonical_hash_is_stable_under_key_reordering(): void
    {
        $builder = app(RuleSetSnapshotBuilder::class);
        $version = $this->publish();
        $content = $version->snapshot;

        $reordered = $content;
        $reordered['policy'] = array_reverse($content['policy'], true);
        $reordered['policy']['appeals'] = array_reverse($content['policy']['appeals'], true);
        $reordered['rules'][0] = array_reverse($content['rules'][0], true);

        $this->assertSame($builder->hash($content), $builder->hash($reordered));
        $changed = $content;
        $changed['rules'][0]['max_mark'] = '81.00';
        $this->assertNotSame($builder->hash($content), $builder->hash($changed));
        $this->assertSame($version->content_hash, $builder->hash($content));
    }

    public function test_the_snapshot_drives_the_pure_engine(): void
    {
        $this->publish();
        $snapshot = $this->resolver->effectiveFor($this->yearId);

        $this->assertCount(12, $snapshot->subjectRules(1, 'REGULAR'));
        $this->assertCount(12, $snapshot->subjectRules(1, 'INTISAB'));
        $this->assertSame(88000, $snapshot->policy->expectedTotals[1]);
    }
}
