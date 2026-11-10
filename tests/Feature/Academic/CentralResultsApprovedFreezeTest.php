<?php

namespace Tests\Feature\Academic;

use App\Events\CentralResultsApproved;
use App\Exceptions\Academic\RuleSetException;
use App\Models\RuleSetVersion;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetVersionService;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T067 / contracts/audit-and-events.md 2: the central approval freezes the effective PUBLISHED version. */
class CentralResultsApprovedFreezeTest extends AcademicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
    }

    use BuildsRuleSets;

    private function event(int $yearId, string $ref = 'APR-2027-0007'): CentralResultsApproved
    {
        return new CentralResultsApproved(
            academicYearId: $yearId, approvalRef: $ref, approvedBy: auth()->id(), approvedAt: new DateTimeImmutable('2027-07-01 10:00:00'),
            studyYearId: 3, branchId: $this->branchA->id, round: 'FIRST', releaseId: 55,
        );
    }

    private function published(int $yearId): RuleSetVersion
    {
        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($yearId)));
    }

    public function test_the_event_carries_the_full_payload(): void
    {
        $e = new CentralResultsApproved(1, 'APR-1', 9, new DateTimeImmutable('2027-01-01'));
        $this->assertNull($e->studyYearId);
        $this->assertNull($e->branchId);
        $this->assertNull($e->round);
        $this->assertNull($e->releaseId);
        $this->assertSame('APR-1', $e->approvalRef);
    }

    public function test_dispatch_freezes_the_effective_published_version_and_audits_it(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->yearId('2019-2020');
        $version = $this->published($yearId);

        Event::dispatch($this->event($yearId));

        $fresh = $version->fresh();
        $this->assertSame('FROZEN', $fresh->status);
        $this->assertSame('APR-2027-0007', $fresh->freeze_ref);
        $this->assertNotNull($fresh->frozen_at);
        $this->assertSame(auth()->id(), (int) $fresh->frozen_by);
        $audit = DB::table('system_audit_trails')->where('event_type', 'RULE_VERSION_FROZEN')->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $version->id, (string) $audit->entity_id);
    }

    public function test_second_dispatch_is_idempotent(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->yearId('2019-2020');
        $version = $this->published($yearId);

        Event::dispatch($this->event($yearId));
        $frozenAt = $version->fresh()->frozen_at;
        Event::dispatch($this->event($yearId, 'APR-2027-0008'));

        $this->assertSame('FROZEN', $version->fresh()->status);
        $this->assertSame('APR-2027-0007', $version->fresh()->freeze_ref, 'the first approval reference is kept');
        $this->assertEquals($frozenAt, $version->fresh()->frozen_at);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RULE_VERSION_FROZEN')->count());
    }

    public function test_no_effective_version_logs_and_throws(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->yearId('2019-2020');
        $this->draftFromFixture($yearId); // a draft is not effective
        Log::spy();

        try {
            Event::dispatch($this->event($yearId));
            $this->fail('NoEffectiveRuleSet expected');
        } catch (NoEffectiveRuleSet) {
            Log::shouldHaveReceived('error')->atLeast()->once();
        }
    }

    public function test_a_later_version_requires_a_reason_and_leaves_the_frozen_one_alone(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->yearId('2019-2020');
        $v1 = $this->published($yearId);
        Event::dispatch($this->event($yearId));
        $service = app(RuleSetVersionService::class);

        try {
            $service->createAmendment($v1->fresh(), '');
            $this->fail('reason required');
        } catch (RuleSetException $e) {
            $this->assertSame('REASON_REQUIRED', $e->codeName);
        }
        $v2 = $service->createAmendment($v1->fresh(), 'تعديل بعد الاعتماد المركزي بقرار رسمي');
        $service->publish($v2);

        $this->assertSame('FROZEN', $v1->fresh()->status);
        $this->assertSame('PUBLISHED', $v2->fresh()->status);
    }

    public function test_the_listener_freezes_the_latest_effective_version_only(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->yearId('2019-2020');
        $v1 = $this->published($yearId);
        $service = app(RuleSetVersionService::class);
        $v2 = $service->publish($service->createAmendment($v1, 'تحديث السياسة قبل الاعتماد'));

        Event::dispatch($this->event($yearId));

        $this->assertSame('FROZEN', $v2->fresh()->status);
        $this->assertSame('PUBLISHED', $v1->fresh()->status, 'a superseded version is not the effective one');
    }
}
