<?php

namespace Tests\Feature\Results;

use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\ReleaseAnnounced;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * T048: branch request -> central approval -> announcement. Forward only, no skipping; the general sheet is delivered at
 * BRANCH_READY while the lists are not; central approval closes observations, freezes the rule version, issues an AD-
 * decision of type RESULTS_APPROVAL (kind RELEASE) and fires 003's CentralResultsApproved; announcing snapshots the appeal policy.
 */
class ReleaseFlowTest extends ResultsTestCase
{
    /** @var StudentEnrollment[] */
    private array $enrollments = [];

    private function world(bool $withResults = true): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $this->enrollments = [$this->enrollIn($this->yearId, $this->branchA), $this->enrollIn($this->yearId, $this->branchA)];
        if ($withResults) {
            foreach ($this->enrollments as $i => $e) {
                $r = EnrollmentResult::factory()->create([
                    'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId,
                    'outcome' => $i === 0 ? 'PROMOTED' : 'FAILED', 'percentage' => $i === 0 ? 80 : 30,
                ]);
                SubjectResult::withoutGlobalScopes()->create([
                    'branch_id' => $this->branchA->id, 'enrollment_id' => $e->id, 'subject_id' => 1, 'round' => 'FIRST',
                    'state' => 'COMPUTED', 'outcome' => $i === 0 ? 'PASS' : 'FAIL', 'source' => 'COMPUTED', 'computed_at' => now(),
                ]);
            }
            $this->approvedSheet($this->branchA, 1, 1101);
        }
    }

    private function manager(): \App\Models\User
    {
        return $this->resultsUser('branch_manager', $this->branchA);
    }

    private function request(?\App\Models\User $user = null, ?int $year = null)
    {
        return $this->actingAs($user ?? $this->manager())->postJson('/api/v1/releases/request', ['year' => $year ?? $this->yearId, 'round' => 'FIRST']);
    }

    private function releaseId(): int
    {
        return (int) ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->where('academic_year_id', $this->yearId)->value('id');
    }

    public function test_a_request_without_results_is_refused_as_incomplete(): void
    {
        $this->world(false);
        $this->request()->assertStatus(422)->assertJsonPath('code', 'incomplete_results');
        $this->assertSame(0, ResultRelease::withoutGlobalScopes()->count());
    }

    public function test_every_required_sheet_must_be_approved(): void
    {
        $this->world();
        MarkSheet::factory()->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id,
            'subject_id' => $this->subjectByCode(1102), 'period_key' => 'S2_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => MarkSheet::STATUS_DRAFT,
        ]);
        $this->request()->assertStatus(422)->assertJsonPath('code', 'incomplete_results')->assertJsonPath('errors.unapproved_sheets', 1);
        $this->assertNull(ResultRelease::withoutGlobalScopes()->first());
    }

    public function test_a_stale_result_blocks_the_request(): void
    {
        $this->world();
        EnrollmentResult::query()->where('enrollment_id', $this->enrollments[0]->id)->update(['state' => 'STALE']);
        $this->request()->assertStatus(422)->assertJsonPath('code', 'incomplete_results');
    }

    public function test_a_result_missing_for_an_enrolled_student_blocks_the_request(): void
    {
        $this->world();
        $this->enrollIn($this->yearId, $this->branchA); // third student without a result
        $this->request()->assertStatus(422)->assertJsonPath('code', 'incomplete_results')->assertJsonCount(1, 'errors.missing_enrollments');
    }

    public function test_the_request_marks_the_release_branch_ready_audits_and_fires_the_event(): void
    {
        $this->world();
        Event::fake([BranchResultsFinalized::class]);
        $manager = $this->manager();

        $this->request($manager)->assertOk()->assertJsonPath('data.state', 'BRANCH_READY');

        $release = ResultRelease::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('BRANCH_READY', $release->state);
        $this->assertSame($manager->id, (int) $release->branch_ready_by);
        $this->assertNotNull($release->branch_ready_at);
        Event::assertDispatched(BranchResultsFinalized::class, fn ($e) => $e->academicYearId === $this->yearId && $e->branchId === $this->branchA->id
            && $e->round === 'FIRST' && $e->releaseId === $release->id && $e->studyLevelIds === [(int) $this->level(1)->id]);
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'RELEASE_BRANCH_READY')->where('entity_id', $release->id)->exists());
        // results are still only computed, not approved
        $this->assertSame(0, EnrollmentResult::query()->where('state', 'APPROVED')->count());
    }

    public function test_a_second_request_and_a_request_by_an_officer_are_refused(): void
    {
        $this->world();
        $this->request()->assertOk();
        $this->request()->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->request($this->resultsUser('branch_exams_officer', $this->branchA))->assertForbidden();
    }

    public function test_the_general_sheet_is_delivered_at_branch_ready_while_the_lists_are_not(): void
    {
        $this->world();
        $this->request()->assertOk();
        $manager = $this->manager();

        $sheet = $this->actingAs($manager)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}&round=FIRST")->assertOk();
        $this->assertCount(2, $sheet->json('data.rows'));
        $this->assertSame('PRELIMINARY', $sheet->json('data.approval_state'));
        $this->assertSame(['PRELIMINARY'], array_values(array_unique(array_column($sheet->json('data.rows'), 'approval_state'))));
        $this->actingAs($manager)->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST")->assertStatus(422)->assertJsonPath('code', 'gate_denied');
        $this->actingAs($manager)->getJson("/api/v1/releases/success-sheets?year={$this->yearId}&round=FIRST")->assertStatus(422)->assertJsonPath('code', 'gate_denied');
    }

    public function test_central_approval_freezes_the_version_issues_the_decision_and_approves_the_results(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $director = $this->hqExamsDirector();

        $this->actingAs($director)->postJson("/api/v1/releases/{$id}/approve-central", [])->assertStatus(422); // notes required

        $res = $this->actingAs($director)->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد نتائج الدور الأول'])->assertOk();
        $number = $res->json('data.decision_number');
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $number);

        $release = ResultRelease::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('CENTRAL_APPROVED', $release->state);
        $this->assertNotNull($release->observations_closed_at);
        $this->assertSame($director->id, (int) $release->observations_closed_by);
        $this->assertSame($director->id, (int) $release->central_approved_by);

        $decision = AdministrativeDecision::findOrFail($release->administrative_decision_id);
        $this->assertSame($number, $decision->decision_number);
        $request = AdministrativeRequest::withoutGlobalScopes()->findOrFail($decision->request_id);
        $this->assertSame('RESULTS_APPROVAL', $request->request_type);
        $this->assertSame('RELEASE', $request->payload['kind']);
        $this->assertSame($id, (int) $request->payload['release_id']);

        $version = RuleSetVersion::findOrFail($release->rule_set_version_id);
        $this->assertSame(RuleSetVersion::FROZEN, $version->status, '003 listener froze the effective version');

        $this->assertSame(0, EnrollmentResult::query()->where('state', '!=', 'APPROVED')->count());
        $this->assertSame(0, SubjectResult::query()->where('state', '!=', 'APPROVED')->count());
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'RELEASE_CENTRAL_APPROVED')->where('entity_id', $id)->where('request_no', $number)->exists());
        // 2.22.1: the report aggregates are rebuilt after the results read APPROVED, not before (they stayed PRELIMINARY)
        $slices = DB::table('aggregate_slices')->where('branch_id', $this->branchA->id)->where('academic_year_id', $this->yearId)->where('round', 'FIRST')->pluck('approval_state');
        $this->assertNotEmpty($slices);
        $this->assertSame(['APPROVED'], $slices->unique()->values()->all());

        // the lists open now
        $this->actingAs($this->manager())->getJson("/api/v1/releases/lists?year={$this->yearId}&round=FIRST")->assertOk()
            ->assertJsonCount(1, 'data.passed')->assertJsonCount(1, 'data.failed');
        $this->actingAs($this->manager())->getJson("/api/v1/releases/success-sheets?year={$this->yearId}&round=FIRST")->assertOk()->assertJsonCount(1, 'data.levels.0.rows');
    }

    public function test_central_approval_dispatches_the_003_event_with_the_full_payload(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        Event::fake([CentralResultsApproved::class]);

        $number = $this->actingAs($this->hqExamsDirector())->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد'.' النتائج'])->assertOk()->json('data.decision_number');

        Event::assertDispatched(CentralResultsApproved::class, fn (CentralResultsApproved $e) => $e->academicYearId === $this->yearId
            && $e->approvalRef === $number && $e->branchId === $this->branchA->id && $e->round === 'FIRST' && $e->releaseId === $id
            && $e->approvedBy !== null && $e->approvedAt instanceof \DateTimeImmutable);
    }

    public function test_central_approval_cannot_skip_the_branch_request(): void
    {
        $this->world();
        $release = ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => 'NONE']);
        $director = $this->hqExamsDirector();
        $this->actingAs($director)->postJson("/api/v1/releases/{$release->id}/approve-central", ['notes' => 'محاولة قفز'])->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->request()->assertOk(); // a NONE row is the same as no row: the branch request moves it to BRANCH_READY
        $this->assertSame('BRANCH_READY', $release->fresh()->state);
    }

    public function test_a_request_is_accepted_from_a_none_row_and_approval_is_not_repeatable(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $director = $this->hqExamsDirector();
        $this->actingAs($director)->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد أول'])->assertOk();
        $this->actingAs($director)->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد ثان'])->assertStatus(409);
        $this->assertSame(1, AdministrativeRequest::withoutGlobalScopes()->where('request_type', 'RESULTS_APPROVAL')->count());
    }

    public function test_approval_without_an_effective_rule_set_is_rolled_back(): void
    {
        $this->publishRulesFor($this->yearId, $this->policyA());
        $this->openResultsModule();
        $e = $this->enrollIn($this->yearBId, $this->branchA); // year B has no published rules
        $release = ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearBId, 'round' => 'FIRST', 'state' => 'BRANCH_READY']);
        EnrollmentResult::factory()->create(['enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearBId]);

        $this->actingAs($this->hqExamsDirector())->postJson("/api/v1/releases/{$release->id}/approve-central", ['notes' => 'اعتماد بلا قواعد'])
            ->assertStatus(422)->assertJsonPath('code', 'no_rule_set');

        $this->assertSame('BRANCH_READY', $release->fresh()->state);
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->where('request_type', 'RESULTS_APPROVAL')->count());
        $this->assertSame('COMPUTED', EnrollmentResult::query()->first()->state);
    }

    public function test_announcing_requires_central_approval_the_permission_and_snapshots_the_policy(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $manager = $this->manager();

        $this->actingAs($manager)->postJson("/api/v1/releases/{$id}/announce")->assertStatus(409)->assertJsonPath('code', 'state_conflict'); // no skipping
        $this->actingAs($this->hqExamsDirector())->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد النتائج'])->assertOk();
        $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->postJson("/api/v1/releases/{$id}/announce")->assertForbidden();

        Event::fake([ReleaseAnnounced::class]);
        $this->actingAs($manager)->postJson("/api/v1/releases/{$id}/announce")->assertOk()->assertJsonPath('data.state', 'ANNOUNCED');

        $release = ResultRelease::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('ANNOUNCED', $release->state);
        $this->assertSame($manager->id, (int) $release->announced_by);
        $this->assertNotNull($release->announced_at);
        $this->assertNotNull($release->appeal_deadline_at);
        $this->assertSame(3, (int) $release->appeal_days_snapshot);       // policy A of the fixture year
        $this->assertSame(3, (int) $release->appeal_max_subjects_snapshot);
        Event::assertDispatched(ReleaseAnnounced::class, fn ($e) => $e->releaseId === $id && $e->branchId === $this->branchA->id && $e->round === 'FIRST');
        $this->assertTrue(DB::table('system_audit_trails')->where('event_type', 'RELEASE_ANNOUNCED')->where('entity_id', $id)->exists());

        $this->actingAs($manager)->postJson("/api/v1/releases/{$id}/announce")->assertStatus(409); // forward only
        $this->request()->assertStatus(409);
    }

    public function test_the_stored_deadline_is_not_recomputed_when_the_calendar_setting_changes_later(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $this->actingAs($this->hqExamsDirector())->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد النتائج'])->assertOk();
        $this->actingAs($this->manager())->postJson("/api/v1/releases/{$id}/announce")->assertOk();
        $before = ResultRelease::withoutGlobalScopes()->find($id)->only(['appeal_deadline_at', 'appeal_days_snapshot', 'appeal_max_subjects_snapshot']);

        DB::table('system_central_settings')->updateOrInsert(['setting_key' => 'weekend_days'], ['setting_value' => json_encode(['sunday', 'monday'])]);

        $this->assertEquals($before, ResultRelease::withoutGlobalScopes()->find($id)->only(['appeal_deadline_at', 'appeal_days_snapshot', 'appeal_max_subjects_snapshot']));
        $this->actingAs($this->manager())->get("/releases?year={$this->yearId}&round=FIRST")->assertOk()
            ->assertSee($before['appeal_deadline_at']->format('Y-m-d'), false);
    }

    public function test_a_foreign_branch_manager_gets_404_on_approve_and_announce(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $foreign = $this->resultsUser('branch_manager', $this->branchB);
        $this->actingAs($foreign)->postJson("/api/v1/releases/{$id}/announce")->assertNotFound();
        $foreignDirector = $this->userWithPermissions(['results.approve_release'], $this->branchB);
        $this->actingAs($foreignDirector)->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'محاولة فرع آخر'])->assertForbidden(); // M-14: HQ-only, a branch-bound holder is refused (was 404)
        $this->assertSame('BRANCH_READY', ResultRelease::withoutGlobalScopes()->find($id)->state);
    }

    public function test_m14_central_approval_is_hq_only_even_for_a_holder_bound_to_the_release_own_branch(): void
    {
        $this->world();
        $this->request()->assertOk();
        $id = $this->releaseId();
        $branchHolder = $this->userWithPermissions(['results.approve_release'], $this->branchA);
        $this->actingAs($branchHolder)->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد من الفرع'])->assertForbidden();
        $this->assertSame('BRANCH_READY', ResultRelease::withoutGlobalScopes()->find($id)->state);
        $this->actingAs($this->hqExamsDirector())->postJson("/api/v1/releases/{$id}/approve-central", ['notes' => 'اعتماد الإدارة العامة'])->assertOk();
    }

    public function test_the_central_board_lists_releases_across_branches_for_hq_only(): void
    {
        $this->world();
        $this->request()->assertOk();
        $other = $this->enrollIn($this->yearId, $this->branchB);
        EnrollmentResult::factory()->create(['enrollment_id' => $other->id, 'branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId]);
        ResultRelease::withoutGlobalScopes()->create(['branch_id' => $this->branchB->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => 'BRANCH_READY']);

        $rows = $this->actingAs($this->hqExamsDirector())->getJson("/api/v1/releases/central-board?year={$this->yearId}")->assertOk()->json('data.rows');
        $this->assertEqualsCanonicalizing([$this->branchA->id, $this->branchB->id], array_column($rows, 'branch_id'));
        $this->assertNotContains(null, array_column($rows, 'state_label'));
        $this->actingAs($this->hqExamsDirector())->getJson('/api/v1/releases/central-board?year=' . $this->yearId . '&state=ANNOUNCED')->assertOk()->assertJsonCount(0, 'data.rows');
    }

    public function test_the_expected_statuses_mirror_the_computation_service(): void
    {
        $const = (new \ReflectionClass(\App\Services\Results\ResultComputationService::class))->getReflectionConstant('COMPUTABLE_STATUSES');
        $this->assertSame($const->getValue(), \App\Services\Results\ReleaseService::COMPUTABLE_STATUSES);
    }
}
