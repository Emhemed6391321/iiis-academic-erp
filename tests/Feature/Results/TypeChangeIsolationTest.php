<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentChangeRequest as Change;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;

/** T071: the automatic proposals (suggested list, one proposal, its submission) are scoped to the branch; HQ sees every branch. */
class TypeChangeIsolationTest extends EnrollmentChangeTestCase
{
    private int $own;

    private int $foreign;

    private \App\Models\StudentEnrollment $foreignEnrollment;

    private function failedTwiceIn(\App\Models\Branch $branch): \App\Models\StudentEnrollment
    {
        $ledger = app(EnrollmentLedger::class);
        $old = (int) DB::table('academic_years')->where('code', '2030-2031')->value('id')
            ?: $this->yearWithPolicy('2030-2031', fn (array $raw) => $this->withRepeatLimit(($this->policyA())($raw)));
        $this->actingAs($this->superAdmin());
        $student = $this->enrollStudent($branch);
        $prev = $ledger->create(['student_id' => $student->id, 'academic_year_id' => $old, 'study_year_id' => $this->level(1)->id, 'branch_id' => $branch->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL']);
        $this->storeResult($prev, 'REPEAT', 'FINAL');
        $e = $ledger->create(['student_id' => $student->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id, 'branch_id' => $branch->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'previous_enrollment_id' => $prev->id]);
        $this->storeResult($e, 'REPEAT');

        return $e;
    }

    private function world(): void
    {
        $own = $this->failedTwiceIn($this->branchA);
        $this->foreignEnrollment = $this->failedTwiceIn($this->branchB);
        $this->release($this->branchA);
        $this->release($this->branchB);
        $this->plan($this->branchA);
        $this->plan($this->branchB);
        $this->own = (int) Change::withoutGlobalScopes()->where('enrollment_id', $own->id)->value('id');
        $this->foreign = (int) Change::withoutGlobalScopes()->where('enrollment_id', $this->foreignEnrollment->id)->value('id');
    }

    public function test_each_branch_sees_only_its_own_proposals(): void
    {
        $this->world();
        $this->assertGreaterThan(0, $this->own);
        $this->assertGreaterThan(0, $this->foreign);

        $rows = $this->actingAs($this->manager())->getJson('/api/v1/enrollment-changes/suggested')->assertOk()->json('data.rows');
        $this->assertSame([$this->own], array_column($rows, 'id'));
        $rows = $this->actingAs($this->manager($this->branchB))->getJson('/api/v1/enrollment-changes/suggested')->assertOk()->json('data.rows');
        $this->assertSame([$this->foreign], array_column($rows, 'id'));

        $this->actingAs($this->manager())->getJson("/api/v1/enrollment-changes/{$this->foreign}")->assertNotFound();
        $this->actingAs($this->manager())->getJson("/api/v1/enrollment-changes/suggested?branch={$this->branchB->id}")->assertNotFound();
    }

    public function test_a_branch_cannot_submit_or_cancel_another_branchs_proposal(): void
    {
        $this->world();

        $this->submit('TYPE_CHANGE', $this->foreignEnrollment, ['target_type' => 'INTISAB'])->assertNotFound();
        $this->actingAs($this->manager())->postJson("/api/v1/enrollment-changes/{$this->foreign}/cancel", ['reason' => 'محاولة من فرع آخر'])->assertNotFound();
        $this->assertSame('SUGGESTED', $this->change($this->foreign)->status);
    }

    public function test_hq_sees_every_branchs_proposals_and_the_page_lists_only_the_visible_ones(): void
    {
        $this->world();

        $rows = $this->actingAs($this->director())->getJson('/api/v1/enrollment-changes/suggested')->assertOk()->json('data.rows');
        $this->assertEqualsCanonicalizing([$this->own, $this->foreign], array_column($rows, 'id'));

        $page = $this->actingAs($this->manager())->get('/enrollment-changes?status=SUGGESTED')->assertOk()->getContent();
        $this->assertStringContainsString('data-change="' . $this->own . '"', $page);
        $this->assertStringNotContainsString('data-change="' . $this->foreign . '"', $page);
        $this->assertStringContainsString('رسوب عامين متتاليين', $page);
    }
}
