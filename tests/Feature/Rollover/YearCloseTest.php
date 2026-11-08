<?php

namespace Tests\Feature\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\Results\YearClosingEvent;
use App\Models\RuleSetVersion;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Marks\SheetFactory;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/**
 * T083 (US7.8 / FR-037): closing needs every branch's run COMPLETED, or a central decision listing the exceptions; the lifecycle write
 * is 003's AcademicYearLifecycleService (005 binds YearCloseGuard); a closed year is frozen (rules, compute, recompute, rollover FROM
 * it, new sheets); reopening needs year.close + reason + decision and appends an event; the events are append-only; nothing is deleted.
 */
class YearCloseTest extends RolloverTestCase
{
    private function close(array $body = [], ?int $year = null, $user = null)
    {
        return ($user ? $this->actingAs($user) : $this->actingAs($this->director()))
            ->postJson('/api/v1/rollover/years/' . ($year ?? $this->yearId) . '/close', $body + ['basis' => 'ALL_ROLLED', 'reason' => 'اكتمل ترحيل كل الفروع']);
    }

    private function rolledBranchA(): void
    {
        $this->cohortWorld();
        $this->finish($this->startRun($this->plan()));
    }

    public function test_all_rolled_closes_the_year_through_the_lifecycle_service(): void
    {
        $this->rolledBranchA();

        $this->close()->assertCreated()->assertJsonPath('data.action', 'CLOSE')->assertJsonPath('data.basis', 'ALL_ROLLED');

        $year = AcademicYear::findOrFail($this->yearId);
        $this->assertSame('CLOSED', $year->lifecycle);
        $this->assertTrue((bool) $year->is_locked);
        $this->assertSame(1, YearClosingEvent::where('academic_year_id', $this->yearId)->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_CLOSED')->where('entity_id', $this->yearId)->count(), 'the lifecycle service wrote its own entry');
        $yearAudit = DB::table('system_audit_trails')->where('event_type', 'YEAR_CLOSED')->where('entity_id', $this->yearId)->first();
        $this->assertNotNull($yearAudit);
        $this->assertSame('اكتمل ترحيل كل الفروع', $yearAudit->reason);
        $this->assertStringStartsWith('AD-', $yearAudit->request_no);
    }

    public function test_an_unfinished_branch_blocks_all_rolled(): void
    {
        $this->rolledBranchA();
        $this->enrollIn($this->yearId, $this->branchB);   // branch B holds an enrollment of the year and was never rolled

        $this->close()->assertStatus(422)->assertJsonPath('code', 'blocked')->assertJsonPath('errors.branches.0', $this->branchB->id);

        $this->assertSame('DRAFT', AcademicYear::findOrFail($this->yearId)->lifecycle);
        $this->assertSame(0, YearClosingEvent::count());
    }

    public function test_a_central_decision_must_list_every_exception(): void
    {
        $this->rolledBranchA();
        $this->enrollIn($this->yearId, $this->branchB);

        $this->close(['basis' => 'CENTRAL_DECISION', 'reason' => 'فرع ب خارج الخدمة لهذا العام'])->assertStatus(422);
        $this->close(['basis' => 'CENTRAL_DECISION', 'reason' => 'فرع ب خارج الخدمة لهذا العام', 'exception_branch_ids' => [$this->branchA->id]])->assertStatus(422);

        $this->close(['basis' => 'CENTRAL_DECISION', 'reason' => 'فرع ب خارج الخدمة لهذا العام', 'exception_branch_ids' => [$this->branchB->id]])
            ->assertCreated()->assertJsonPath('data.basis', 'CENTRAL_DECISION');
        $request = DB::table('administrative_requests')->where('source_type', 'academic_year_close')->first();
        $this->assertSame([$this->branchB->id], json_decode($request->payload, true)['exception_branch_ids']);
        $this->assertSame('YEAR_CLOSE', json_decode($request->payload, true)['kind']);
    }

    public function test_a_reason_is_required(): void
    {
        $this->rolledBranchA();

        $this->close(['reason' => ''])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('DRAFT', AcademicYear::findOrFail($this->yearId)->lifecycle);
    }

    public function test_the_guard_vetoes_the_plain_lifecycle_close_while_branches_are_unfinished(): void
    {
        $this->enrollIn($this->yearId, $this->branchA);   // not rolled

        $this->expectException(\App\Exceptions\Academic\AcademicYearException::class);
        app(AcademicYearLifecycleService::class)->close($this->year(), 'إغلاق مباشر من واجهة قديمة');
    }

    public function test_the_guard_is_inert_while_the_module_is_closed(): void
    {
        $this->enrollIn($this->yearId, $this->branchA);
        FeatureSwitch::set('results_rollover', false);

        $closed = app(AcademicYearLifecycleService::class)->close($this->year(), 'إغلاق عام قديم كما كان قبل الوحدة');

        $this->assertSame('CLOSED', $closed->lifecycle);
    }

    public function test_a_closed_year_is_frozen(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();

        // rules frozen
        $this->assertSame(0, RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $this->yearId))->where('status', 'PUBLISHED')->count());
        // no new compute, no recompute run
        $this->actingAs($this->director())->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST', 'branch' => $this->branchA->id])->assertStatus(422)->assertJsonPath('code', 'year_closed');
        $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->assertStatus(422)->assertJsonPath('code', 'year_closed');
        // no rollover FROM it (a fresh branch with approved results)
        $this->enrolled('PROMOTED', 1, 'REGULAR', $this->branchB);
        $this->release($this->branchB);
        $this->actingAs($this->director())->postJson('/api/v1/rollover/runs', ['branch' => $this->branchB->id, 'from_year' => $this->yearId, 'to_year' => $this->yearBId])
            ->assertStatus(422)->assertJsonPath('code', 'year_closed');
        // no new mark sheet (T094)
        try {
            app(SheetFactory::class)->open($this->director(), $this->branchA->id, [
                'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $this->subjectByCode(1101), 'period_key' => 'S1_EXAM', 'round' => 'FIRST',
            ]);
            $this->fail('a closed year opens no sheet');
        } catch (\App\Exceptions\Marks\InvalidMarkInput $e) {
            $this->assertStringContainsString('مغلق', $e->getMessage());
        }
    }

    public function test_reopening_needs_the_permission_a_reason_and_appends_an_event(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();
        $this->stepCurrentYearAside();
        $closer = $this->userWithPermissions(['year.close'], null, 'GLOBAL_SCOPE');
        $branchHolder = $this->userWithPermissions(['year.close'], $this->branchA);

        $this->actingAs($this->userWithPermissions(['rollover.plan'], $this->branchA))->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ'])->assertForbidden();
        $this->actingAs($branchHolder)->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ'])->assertForbidden();   // HQ only even with the permission
        $this->actingAs($closer)->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('CLOSED', AcademicYear::findOrFail($this->yearId)->lifecycle);

        $this->actingAs($closer)->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ في نتيجة طالب'])->assertCreated()->assertJsonPath('data.action', 'REOPEN');

        $reopened = AcademicYear::findOrFail($this->yearId);   // M-15: back to ACTIVE (open for work), mirror flags synced
        $this->assertSame('ACTIVE', $reopened->lifecycle);
        $this->assertTrue((bool) $reopened->is_current);
        $this->assertFalse((bool) $reopened->is_locked);
        $this->assertSame(['CLOSE', 'REOPEN'], YearClosingEvent::where('academic_year_id', $this->yearId)->orderBy('id')->pluck('action')->all());
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'YEAR_REOPENED')->where('entity_id', $this->yearId)->first());
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_REOPENED')->where('entity_id', $this->yearId)->first());
        $this->assertSame(RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $this->yearId))->count(), RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $this->yearId))->where('status', 'FROZEN')->count(), 'frozen rules stay frozen');
    }

    /** The fixture keeps a separate current ACTIVE year; M-15 needs it out of the way before a closed year may return to ACTIVE. */
    private function stepCurrentYearAside(): void
    {
        DB::table('academic_years')->where('id', '!=', $this->yearId)->where('lifecycle', 'ACTIVE')->update(['lifecycle' => 'DRAFT', 'is_current' => 0, 'status' => 'DRAFT']);
    }

    public function test_reopening_is_refused_while_another_year_is_the_current_active_one(): void   // M-15: never silently demote the current year
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();
        $current = AcademicYear::where('lifecycle', 'ACTIVE')->where('id', '!=', $this->yearId)->firstOrFail();
        $eventsBefore = YearClosingEvent::count();

        $this->actingAs($this->director())->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ في نتيجة طالب'])
            ->assertStatus(422)->assertJsonPath('code', 'another_year_active')->assertJsonPath('message', fn ($m) => str_contains($m, 'عام دراسي نشط واحد') && str_contains($m, $current->name));

        $this->assertSame('CLOSED', AcademicYear::findOrFail($this->yearId)->lifecycle);
        $this->assertSame('ACTIVE', $current->fresh()->lifecycle, 'the current year is untouched');
        $this->assertTrue((bool) $current->fresh()->is_current);
        $this->assertSame($eventsBefore, YearClosingEvent::count(), 'nothing was recorded');
        $this->assertSame(1, AcademicYear::where('lifecycle', 'ACTIVE')->count());

        $this->stepCurrentYearAside();   // once the current year is no longer active, the reopen goes through
        $this->actingAs($this->director())->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ في نتيجة طالب'])->assertCreated();
        $this->assertSame('ACTIVE', AcademicYear::findOrFail($this->yearId)->lifecycle);
        $this->assertSame(1, AcademicYear::where('lifecycle', 'ACTIVE')->count());
    }

    public function test_close_can_follow_a_reopen_again(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();
        $this->stepCurrentYearAside();
        $this->actingAs($this->director())->postJson("/api/v1/rollover/years/{$this->yearId}/reopen", ['reason' => 'تصحيح خطأ في نتيجة طالب'])->assertCreated();

        $this->close(['reason' => 'إغلاق ثانٍ بعد التصحيح'])->assertCreated();

        $this->assertSame(['CLOSE', 'REOPEN', 'CLOSE'], YearClosingEvent::where('academic_year_id', $this->yearId)->orderBy('id')->pluck('action')->all());
    }

    public function test_closing_events_are_append_only(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();
        $event = YearClosingEvent::firstOrFail();

        $this->expectException(\LogicException::class);
        $event->forceFill(['reason' => 'تعديل'])->save();
    }

    public function test_the_database_also_refuses_to_change_or_delete_a_closing_event(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('year_closing_events')->delete();
    }

    public function test_closing_twice_and_reopening_an_open_year_are_conflicts(): void
    {
        $this->rolledBranchA();
        $this->close()->assertCreated();
        $this->close()->assertStatus(409);
        $this->actingAs($this->director())->postJson("/api/v1/rollover/years/{$this->yearBId}/reopen", ['reason' => 'عام غير مغلق'])->assertStatus(409);
    }

    public function test_the_status_endpoint_lists_unfinished_branches_by_name(): void
    {
        $this->enrollIn($this->yearId, $this->branchA);

        $data = $this->actingAs($this->director())->getJson("/api/v1/rollover/years/{$this->yearId}/status")->assertOk()->json('data');

        $this->assertFalse($data['closed']);
        $this->assertSame([$this->branchA->name], array_column($data['unfinished_branches'], 'name'));
    }

    private function year(): AcademicYear
    {
        return AcademicYear::findOrFail($this->yearId);
    }
}
