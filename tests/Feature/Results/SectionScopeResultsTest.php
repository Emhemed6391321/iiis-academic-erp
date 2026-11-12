<?php

namespace Tests\Feature\Results;

use App\Models\Branch;
use App\Models\Department;
use App\Models\Results\Appeal;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RoundAssignment;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Owner decision 2026-11-12: a user assigned to sections sees only those sections' students on every results screen. */
class SectionScopeResultsTest extends ResultsTestCase
{
    private const REFUSED = 'هذا الإجراء لمن يرى الفرع كله.';

    private StudentEnrollment $a;

    private StudentEnrollment $b;

    private StudentEnrollment $none;

    private Department $secA;

    private Department $secB;

    /** Three first-round results in branch A: section A, section B, no section. */
    private function world(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $this->secA = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        $this->secB = Department::create(['name' => 'شعبة ب', 'code' => 'SB']);
        $this->a = $this->enrollIn($this->yearId, $this->branchA);
        $this->b = $this->enrollIn($this->yearId, $this->branchA);
        $this->none = $this->enrollIn($this->yearId, $this->branchA);
        DB::table('student_enrollments')->where('id', $this->a->id)->update(['department_id' => $this->secA->id]);
        DB::table('student_enrollments')->where('id', $this->b->id)->update(['department_id' => $this->secB->id]);
        DB::table('student_enrollments')->where('id', $this->none->id)->update(['department_id' => null]);
        foreach ([$this->a, $this->b, $this->none] as $i => $e) {
            EnrollmentResult::factory()->create([
                'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId,
                'outcome' => $i === 1 ? 'FAILED' : 'PROMOTED', 'percentage' => $i === 1 ? 30 : 80,
            ]);
        }
    }

    private function permissions(): array
    {
        return ['results.view', 'results.compute', 'results.request_release', 'results.announce', 'appeals.file', 'appeals.review', 'appeals.decide',
            'enrollments.change_status', 'enrollment_changes.request', 'enrollment_changes.decide', 'rollover.plan', 'rollover.run'];
    }

    private function user(bool $restricted): User
    {
        $u = $this->userWithPermissions($this->permissions(), $this->branchA);
        if ($restricted) {
            DB::table('user_sections')->insert(['user_id' => $u->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    private function ids($response, string $key = 'data.rows'): array
    {
        $col = array_column($response->json($key), 'enrollment_id');
        sort($col);

        return $col;
    }

    private function sorted(int ...$ids): array
    {
        sort($ids);

        return $ids;
    }

    public function test_the_results_list_is_unchanged_for_an_unrestricted_user(): void
    {
        $this->world();
        $r = $this->actingAs($this->user(false))->getJson("/api/v1/results?year={$this->yearId}")->assertOk();
        $this->assertSame($this->sorted($this->a->id, $this->b->id, $this->none->id), $this->ids($r));
        $this->assertSame(3, $r->json('data.total'));
    }

    public function test_a_restricted_user_sees_only_their_section_with_a_matching_total(): void
    {
        $this->world();
        $r = $this->actingAs($this->user(true))->getJson("/api/v1/results?year={$this->yearId}")->assertOk();
        $this->assertSame([$this->a->id], $this->ids($r));
        $this->assertSame(1, $r->json('data.total'));
    }

    public function test_hq_is_not_limited_even_with_section_rows(): void
    {
        $this->world();
        $hq = $this->director();
        DB::table('user_sections')->insert(['user_id' => $hq->id, 'department_id' => $this->secA->id, 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->actingAs($hq)->getJson("/api/v1/results?year={$this->yearId}&branch={$this->branchA->id}")->assertOk();
        $this->assertSame(3, $r->json('data.total'));
    }

    public function test_one_result_of_a_foreign_or_sectionless_student_is_a_404(): void
    {
        $this->world();
        $u = $this->user(true);
        $this->actingAs($u)->getJson("/api/v1/results/enrollments/{$this->a->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/results/enrollments/{$this->b->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/results/enrollments/{$this->none->id}")->assertNotFound();
        $this->actingAs($this->user(false))->getJson("/api/v1/results/enrollments/{$this->b->id}")->assertOk();
    }

    public function test_compute_and_round_actions_are_refused_for_a_restricted_user(): void
    {
        $this->world();
        $u = $this->user(true);
        $this->actingAs($u)->postJson('/api/v1/results/compute', ['year' => $this->yearId, 'round' => 'FIRST'])->assertForbidden()->assertJsonPath('message', self::REFUSED);
        $this->actingAs($u)->postJson('/api/v1/rounds/assignments/propose', ['year' => $this->yearId])->assertForbidden()->assertJsonPath('message', self::REFUSED);
        $this->actingAs($u)->postJson('/api/v1/rounds/assignments/confirm', ['year' => $this->yearId])->assertForbidden()->assertJsonPath('message', self::REFUSED);
        $this->actingAs($this->user(false))->postJson('/api/v1/rounds/assignments/propose', ['year' => $this->yearId])->assertOk();
    }

    public function test_release_outputs_are_filtered_and_actions_refused(): void
    {
        $this->world();
        ResultRelease::withoutGlobalScopes()->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => 'BRANCH_READY', 'branch_ready_at' => now(),
        ]);
        $u = $this->user(true);
        $all = $this->actingAs($this->user(false))->getJson("/api/v1/releases/general-sheet?year={$this->yearId}")->assertOk();
        $this->assertCount(3, $all->json('data.rows'));
        $this->assertNull($all->json('data.section_note'));

        $mine = $this->actingAs($u)->getJson("/api/v1/releases/general-sheet?year={$this->yearId}")->assertOk();
        $this->assertSame([$this->a->id], $this->ids($mine));
        $this->assertSame('تعرض طلاب شعبك فقط.', $mine->json('data.section_note'));

        $this->actingAs($u)->postJson('/api/v1/releases/request', ['year' => $this->yearId, 'round' => 'FIRST'])->assertForbidden()->assertJsonPath('message', self::REFUSED);
        $id = ResultRelease::withoutGlobalScopes()->value('id');
        $this->actingAs($u)->postJson("/api/v1/releases/{$id}/announce")->assertForbidden()->assertJsonPath('message', self::REFUSED);

        $page = $this->actingAs($u)->get("/releases?year={$this->yearId}")->assertOk();
        $page->assertSee('تعرض طلاب شعبك فقط.');
    }

    public function test_appeals_are_filtered_and_a_foreign_one_is_a_404(): void
    {
        $this->world();
        $release = ResultRelease::withoutGlobalScopes()->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'FIRST', 'state' => 'ANNOUNCED',
            'announced_at' => now(), 'appeal_deadline_at' => now()->addDays(3), 'appeal_max_subjects_snapshot' => 3, 'appeal_days_snapshot' => 3,
        ]);
        $make = function (StudentEnrollment $e, string $n) use ($release): Appeal {
            return Appeal::withoutGlobalScopes()->create([
                'appeal_number' => $n, 'branch_id' => $this->branchA->id, 'enrollment_id' => $e->id, 'release_id' => $release->id, 'round' => 'FIRST',
                'filed_by' => $this->user(false)->id, 'filed_at' => now(), 'deadline_at' => now()->addDays(3), 'status' => 'FILED', 'open_key' => $e->id * 10 + 1,
            ]);
        };
        $mine = $make($this->a, 'AP-2099-000001');
        $foreign = $make($this->b, 'AP-2099-000002');
        $nosec = $make($this->none, 'AP-2099-000003');
        $u = $this->user(true);

        $this->assertCount(3, $this->actingAs($this->user(false))->getJson('/api/v1/appeals')->assertOk()->json('data.rows'));
        $this->assertSame([$this->a->id], $this->ids($this->actingAs($u)->getJson('/api/v1/appeals')->assertOk()));
        $this->actingAs($u)->getJson("/api/v1/appeals/{$mine->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/appeals/{$foreign->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/appeals/{$nosec->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/appeals/eligible-subjects?enrollment_id={$this->b->id}&round=FIRST")->assertNotFound();
        $this->actingAs($u)->putJson("/api/v1/appeals/{$foreign->id}/review", [])->assertNotFound();
        $this->actingAs($u)->postJson("/api/v1/appeals/{$foreign->id}/decide", [])->assertNotFound();
        $this->actingAs($u)->postJson('/api/v1/appeals', ['enrollment_id' => $this->b->id, 'round' => 'FIRST', 'subject_ids' => [1], 'reason' => 'سبب كاف للطعن'])->assertNotFound();
    }

    public function test_round_assignments_are_filtered(): void
    {
        $this->world();
        foreach ([$this->a, $this->b, $this->none] as $e) {
            RoundAssignment::withoutGlobalScopes()->create([
                'branch_id' => $this->branchA->id, 'enrollment_id' => $e->id, 'academic_year_id' => $this->yearId, 'round' => 'SECOND', 'reason' => 'FAILED', 'status' => 'PROPOSED',
            ]);
        }
        $this->assertCount(3, $this->actingAs($this->user(false))->getJson("/api/v1/rounds/assignments?year={$this->yearId}")->assertOk()->json('data.rows'));
        $r = $this->actingAs($this->user(true))->getJson("/api/v1/rounds/assignments?year={$this->yearId}")->assertOk();
        $this->assertSame([$this->a->id], $this->ids($r));
    }

    public function test_lookup_and_enrollment_status_are_filtered(): void
    {
        $this->world();
        $term = mb_substr((string) $this->a->student->first_name, 0, 2);
        $u = $this->user(true);
        $lookup = $this->actingAs($u)->getJson("/api/v1/enrollment-lookup?q=" . urlencode($term) . "&year_id={$this->yearId}")->assertOk();
        foreach ($lookup->json('data') as $row) {
            $this->assertContains($row['enrollment_id'], [$this->a->id]);
        }
        $this->actingAs($u)->getJson("/api/v1/enrollment-status/{$this->a->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/enrollment-status/{$this->b->id}")->assertNotFound();
        $this->actingAs($u)->getJson("/api/v1/enrollment-status/{$this->none->id}")->assertNotFound();
        $this->actingAs($u)->postJson("/api/v1/enrollment-status/{$this->b->id}", ['status' => 'DROPPED', 'reason' => 'سبب كاف للتغيير'])->assertNotFound();
        $this->actingAs($this->user(false))->getJson("/api/v1/enrollment-status/{$this->b->id}")->assertOk();
    }

    public function test_enrollment_changes_are_filtered_and_a_foreign_one_is_a_404(): void
    {
        $this->world();
        $n = 0;
        $make = function (StudentEnrollment $e) use (&$n): EnrollmentChangeRequest {
            return EnrollmentChangeRequest::withoutGlobalScopes()->create([
                'request_number' => 'EC-2099-00000' . ++$n, 'branch_id' => $this->branchA->id, 'student_id' => $e->student_id, 'enrollment_id' => $e->id,
                'type' => 'SUSPENSION', 'origin' => 'MANUAL', 'status' => 'PENDING_HQ', 'payload' => [],
            ]);
        };
        $mine = $make($this->a);
        $foreign = $make($this->b);
        $make($this->none);
        $u = $this->user(true);
        $this->assertCount(3, $this->actingAs($this->user(false))->getJson('/api/v1/enrollment-changes')->assertOk()->json('data.rows'));
        $this->assertCount(1, $this->actingAs($u)->getJson('/api/v1/enrollment-changes')->assertOk()->json('data.rows'));
        $this->actingAs($u)->getJson("/api/v1/enrollment-changes/{$mine->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/enrollment-changes/{$foreign->id}")->assertNotFound();
        $this->actingAs($u)->postJson("/api/v1/enrollment-changes/{$foreign->id}/cancel", ['reason' => 'سبب كاف للإلغاء'])->assertNotFound();
        $this->actingAs($u)->postJson('/api/v1/enrollment-changes', ['type' => 'SUSPENSION', 'enrollment_id' => $this->b->id, 'reason' => 'سبب كاف للطلب'])->assertNotFound();
    }

    public function test_the_rollover_is_refused_for_a_restricted_user_and_renewals_are_filtered(): void
    {
        $this->world();
        $u = $this->user(true);
        $this->actingAs($u)->getJson("/api/v1/rollover/preview?from_year={$this->yearId}&to_year={$this->yearBId}")->assertForbidden()->assertJsonPath('message', self::REFUSED);
        $this->actingAs($u)->postJson('/api/v1/rollover/runs', ['from_year' => $this->yearId, 'to_year' => $this->yearBId])->assertForbidden()->assertJsonPath('message', self::REFUSED);

        foreach ([$this->a, $this->b, $this->none] as $e) {
            DB::table('student_enrollments')->where('id', $e->id)->update(['enrollment_type' => 'INTISAB', 'annual_status' => 'PROVISIONAL']);
        }
        $all = $this->actingAs($this->user(false))->getJson('/api/v1/rollover/intisab/pending')->assertOk()->json('data.rows');
        $this->assertCount(3, $all);
        $mine = $this->actingAs($u)->getJson('/api/v1/rollover/intisab/pending')->assertOk()->json('data.rows');
        $this->assertSame([$this->a->id], array_column($mine, 'enrollment_id'));
        $this->actingAs($u)->postJson("/api/v1/rollover/intisab/{$this->b->id}/confirm")->assertNotFound();
    }
}
