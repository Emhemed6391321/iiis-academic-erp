<?php

namespace Tests\Feature\Results;

use App\Events\ResultsChanged;
use App\Models\AdministrativeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRecomputeRun;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

/**
 * T030 (Q-003b): a new rule version never changes stored results by itself. A central person requests a recompute run,
 * the run previews before / after counts per branch, a SECOND permission approves it with a numbered RESULTS_APPROVAL
 * decision (payload kind RECOMPUTE), and only then is it applied, in chunks, with old -> new audited per enrollment.
 */
class RecomputeRunTest extends ResultsTestCase
{
    private int $v2;

    /** two branches, one passing and one failing enrollment each, decided under policy A (absence limit 4 -> version 1). */
    private function decided(): array
    {
        $this->publishBothYears();
        $out = [];
        foreach ([$this->branchA, $this->branchB] as $branch) {
            $pass = $this->enrollIn($this->yearId, $branch);
            $fail = $this->enrollIn($this->yearId, $branch);
            $this->approveLevelMarks($branch, 1, [$pass->id => 'pass', $fail->id => 'fail1']);
            foreach ([$pass, $fail] as $e) {
                foreach ([1, 2, 3, 4] as $d) {
                    DB::table('student_attendance')->insert([
                        'student_id' => $e->student_id, 'branch_id' => $branch->id, 'academic_year_id' => $this->yearId,
                        'record_date' => '2031-10-0' . $d, 'status' => 'ABSENT', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $out[$branch->id] = ['pass' => $pass, 'fail' => $fail];
            app(ResultComputationService::class)->computeBranch($branch->id, $this->yearId, 'FIRST');
        }

        return $out;
    }

    /** version 2 of the year: absence limit 4 -> 3, so the failing students lose their second round */
    private function publishStricterVersion(): void
    {
        $this->actingAs($this->superAdmin());
        $this->v2 = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw) {
            $raw = ($this->policyA())($raw);
            $raw['policy']['second_round']['absence_limit_by_type']['REGULAR'] = 3;

            return $raw;
        }, 2)))->id;
    }

    public function test_publishing_a_new_rule_version_never_recomputes_by_itself(): void
    {
        $rows = $this->decided();
        $before = EnrollmentResult::withoutGlobalScopes()->orderBy('id')->get(['id', 'outcome', 'rule_set_version_id', 'inputs_hash'])->toArray();
        $audit = DB::table('system_audit_trails')->whereIn('event_type', ['RESULT_COMPUTED', 'RESULT_RECOMPUTED'])->count();

        $this->publishStricterVersion();
        $this->travel(2)->days();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame($before, EnrollmentResult::withoutGlobalScopes()->orderBy('id')->get(['id', 'outcome', 'rule_set_version_id', 'inputs_hash'])->toArray());
        $this->assertSame(['STALE'], EnrollmentResult::withoutGlobalScopes()->distinct()->pluck('state')->all(), 'they are marked as waiting for a recompute');
        $this->assertSame($audit, DB::table('system_audit_trails')->whereIn('event_type', ['RESULT_COMPUTED', 'RESULT_RECOMPUTED'])->count());
        $this->assertSame(0, ResultRecomputeRun::count(), 'no run is created without a person asking for one');
        $this->assertNotNull($rows);
    }

    public function test_nothing_in_the_scheduler_or_the_listeners_can_start_a_run(): void
    {
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode("\n");
        $this->assertStringNotContainsString('results:recompute', $scheduled);

        foreach (glob(app_path('Listeners/Results/*.php')) as $file) {
            $this->assertStringNotContainsString('RecomputePreviewService', file_get_contents($file), basename($file));
        }
        foreach (['Console/Kernel.php', 'Providers/EventServiceProvider.php'] as $file) {
            if (is_file(app_path($file))) {
                $this->assertStringNotContainsString('RecomputePreviewService', file_get_contents(app_path($file)), $file);
            }
        }
        $this->assertNotNull(Schedule::class);
    }

    /**
     * ERR-20261128-94266: a preview asked for a year without a published rule version is refused with 422 and the user's message,
     * and the refusal is NOT recorded in the error monitor as a HIGH error (it is a business rule, not a fault).
     */
    public function test_a_year_without_a_published_rule_version_is_refused_with_422_and_not_logged_as_an_error(): void
    {
        $this->openResultsModule();
        $errors = DB::table('system_error_logs')->count();

        $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_rule_version')
            ->assertJsonPath('message', 'إصدار القواعد غير صالح لهذا العام (يجب أن يكون منشوراً أو مجمّداً وتابعاً للعام نفسه).');

        $this->assertSame($errors, DB::table('system_error_logs')->count(), 'a refusal shown to the user is not an error-monitor entry');
        $this->assertSame(0, \App\Models\Results\ResultRecomputeRun::query()->count(), 'nothing is written');
    }

    public function test_a_server_fault_inside_the_results_module_is_still_reported(): void
    {
        $this->assertFalse((new \App\Exceptions\Results\ResultsException('عطل', 'fault', 500))->report(), '5xx keeps the normal reporting');
        $this->assertTrue((new \App\Exceptions\Results\ResultsException('رفض', 'refused', 409))->report());
        $this->assertTrue((new \App\Services\Marks\PeriodClosedException('S1_COURSEWORK', 'CLOSED'))->report());
    }

    public function test_the_request_creates_a_previewed_run_with_before_after_and_per_branch_counts_and_writes_no_result(): void
    {
        $rows = $this->decided();
        $this->openResultsModule();
        $this->publishStricterVersion();
        $snapshot = EnrollmentResult::withoutGlobalScopes()->orderBy('id')->get(['id', 'outcome', 'rule_set_version_id'])->toArray();

        $r = $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearId]);

        $r->assertCreated()->assertJsonPath('data.status', 'PREVIEWED')->assertJsonPath('data.to_version_id', $this->v2);
        $r->assertJsonPath('data.trigger', 'RULE_VERSION_CHANGED')->assertJsonPath('data.summary.examined', 4)->assertJsonPath('data.summary.changed', 2);
        $r->assertJsonPath('data.summary.before.SECOND_ROUND', 2)->assertJsonPath('data.summary.after.REPEAT', 2);
        foreach ([$this->branchA, $this->branchB] as $branch) {
            $r->assertJsonPath("data.summary.by_branch.{$branch->id}.examined", 2)->assertJsonPath("data.summary.by_branch.{$branch->id}.changed", 1);
        }
        $this->assertCount(2, $r->json('data.changes'));
        $this->assertSame($snapshot, EnrollmentResult::withoutGlobalScopes()->orderBy('id')->get(['id', 'outcome', 'rule_set_version_id'])->toArray(), 'a preview writes no result');
        $this->assertNotNull($rows);
    }

    public function test_approval_needs_the_second_permission_and_a_results_approval_decision_of_kind_recompute(): void
    {
        $this->decided();
        $this->openResultsModule();
        $this->publishStricterVersion();
        $requester = $this->userWithPermissions(['results.recompute_request'], null, 'GLOBAL_SCOPE');
        $approver = $this->userWithPermissions(['results.recompute_approve'], null, 'GLOBAL_SCOPE');

        $id = $this->actingAs($requester)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->assertCreated()->json('data.id');

        // request vs approve are separated in both directions
        $this->actingAs($requester)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'اعتماد تجريبي'])->assertForbidden();
        $this->actingAs($approver)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->assertForbidden();
        $this->actingAs($approver)->postJson("/api/v1/recompute-runs/{$id}/apply")->assertStatus(409); // not approved yet
        $this->actingAs($approver)->postJson("/api/v1/recompute-runs/{$id}/approve", [])->assertStatus(422);

        $r = $this->actingAs($approver)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'تشديد حد الغياب المعتمد للعام'])->assertOk();
        $r->assertJsonPath('data.status', 'APPROVED');
        $decision = DB::table('administrative_decisions')->where('id', $r->json('data.administrative_decision_id'))->first();
        $this->assertNotNull($decision);
        $request = AdministrativeRequest::query()->where('id', $decision->request_id)->first();
        $blob = json_encode([$decision, $request?->toArray()], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('RESULTS_APPROVAL', $blob);
        $this->assertStringContainsString('RECOMPUTE', $blob);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'RECOMPUTE_APPROVED')->count());

        // approving twice is a conflict
        $this->actingAs($approver)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'مرة ثانية للاختبار'])->assertStatus(409);
    }

    public function test_apply_moves_the_rows_to_the_new_version_audits_old_new_and_dispatches_results_changed(): void
    {
        $rows = $this->decided();
        $this->openResultsModule();
        $this->publishStricterVersion();
        $oldVersion = (int) EnrollmentResult::withoutGlobalScopes()->value('rule_set_version_id');
        $director = $this->director();
        $id = $this->actingAs($director)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->json('data.id');
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'تشديد حد الغياب المعتمد للعام'])->assertOk();
        Event::fake([ResultsChanged::class]);
        $auditBefore = DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->count();

        $r = $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/apply")->assertOk();

        $r->assertJsonPath('data.status', 'APPLIED');
        foreach ($rows as $pair) {
            $fail = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $pair['fail']->id)->firstOrFail();
            $pass = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $pair['pass']->id)->firstOrFail();
            $this->assertSame('REPEAT', $fail->outcome);
            $this->assertSame($this->v2, (int) $fail->rule_set_version_id);
            $this->assertSame($this->v2, (int) $pass->rule_set_version_id, 'unchanged outcomes also move to the version they are now judged by');
            $this->assertSame('PROMOTED', $pass->outcome);
            $this->assertNotSame($oldVersion, (int) $fail->rule_set_version_id);
            $this->assertSame($this->v2, (int) SubjectResult::withoutGlobalScopes()->where('enrollment_id', $fail->enrollment_id)->value('rule_set_version_id'));
        }
        $this->assertGreaterThanOrEqual($auditBefore + 2, DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->count());
        $entry = json_encode(DB::table('system_audit_trails')->where('event_type', 'RESULT_RECOMPUTED')->latest('id')->first(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('SECOND_ROUND', $entry);
        $this->assertStringContainsString('REPEAT', $entry);
        Event::assertDispatched(ResultsChanged::class, fn (ResultsChanged $e) => $e->cause === ResultsChanged::CAUSE_RECOMPUTE);

        // applied runs cannot be applied again
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/apply")->assertStatus(409);
    }

    public function test_apply_runs_through_the_chunked_computation_path(): void
    {
        $this->assertLessThanOrEqual(50, ResultComputationService::CHUNK, 'chunks of at most 50 enrollments per IMMEDIATE transaction');
        $source = file_get_contents(app_path('Services/Results/RecomputePreviewService.php'));
        $this->assertStringContainsString('computeMany(', $source, 'apply goes through ResultComputationService::computeMany (array_chunk by CHUNK)');
    }

    public function test_the_cli_applies_only_an_approved_run(): void
    {
        $this->decided();
        $this->publishStricterVersion();
        $director = $this->director();
        $this->openResultsModule();
        $id = $this->actingAs($director)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])->json('data.id');

        $this->artisan('results:recompute', ['run' => $id])->assertFailed();
        $this->assertSame('PREVIEWED', ResultRecomputeRun::findOrFail($id)->status);

        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'تشديد حد الغياب المعتمد للعام'])->assertOk();
        $this->artisan('results:recompute', ['run' => $id])->assertSuccessful();
        $this->assertSame('APPLIED', ResultRecomputeRun::findOrFail($id)->status);
        $this->assertSame(['REPEAT'], EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', DB::table('student_enrollments')->pluck('id'))->whereNotIn('outcome', ['PROMOTED'])->pluck('outcome')->unique()->values()->all());
    }

    public function test_a_closed_year_rejects_a_new_run(): void
    {
        $this->decided();
        $this->openResultsModule();
        $this->publishStricterVersion();
        DB::table('academic_years')->where('id', $this->yearId)->update(['lifecycle' => 'CLOSED']);

        $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearId])
            ->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }

    public function test_a_version_of_another_year_or_an_unpublished_one_is_refused_and_a_year_without_results_has_nothing_to_preview(): void
    {
        $this->decided();
        $this->openResultsModule();
        $other = app(RuleSetResolver::class)->effectiveVersion($this->yearBId)->id;

        $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearId, 'to_version_id' => $other])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_rule_version');
        $this->actingAs($this->director())->postJson('/api/v1/recompute-runs', ['year' => $this->yearBId])
            ->assertStatus(422)->assertJsonPath('code', 'no_results');
    }

    public function test_a_run_scoped_to_one_branch_leaves_the_other_untouched(): void
    {
        $rows = $this->decided();
        $this->openResultsModule();
        $this->publishStricterVersion();
        $director = $this->director();
        $id = $this->actingAs($director)->postJson('/api/v1/recompute-runs', ['year' => $this->yearId, 'branch_ids' => [$this->branchA->id]])->assertCreated()->json('data.id');
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/approve", ['notes' => 'تشديد حد الغياب لفرع واحد'])->assertOk();
        $this->actingAs($director)->postJson("/api/v1/recompute-runs/{$id}/apply")->assertOk();

        $this->assertSame('REPEAT', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $rows[$this->branchA->id]['fail']->id)->value('outcome'));
        $this->assertSame('SECOND_ROUND', EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $rows[$this->branchB->id]['fail']->id)->value('outcome'));
    }
}
