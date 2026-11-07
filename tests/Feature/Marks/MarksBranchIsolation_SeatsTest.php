<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** T072: branch isolation, permission and module-lock matrix of /seats/* and /confidential*. */
class MarksBranchIsolation_SeatsTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    /**
     * @isolates POST api/v1/marks/seats/generate
     * @isolates GET api/v1/marks/seats/summary
     * @isolates GET api/v1/marks/seats/pattern
     */
    public function test_branch_generation_is_own_branch_only(): void
    {
        $this->seatWorld();
        $own = $this->named($this->branchA, 'أحمد');
        $foreign = $this->named($this->branchB, 'بلال');
        $manager = $this->branchUser('branch_manager');

        // (a) own branch
        $this->generateSeats($manager)->assertOk();
        $this->actingAs($manager)->getJson("/api/v1/marks/seats/summary?year={$this->yearId}")->assertOk()->assertJsonPath('data.levels.0.numbered', 1);
        $this->actingAs($manager)->getJson("/api/v1/marks/seats/pattern?year={$this->yearId}&scope=BRANCH")->assertOk();
        $this->assertNotNull($this->seatOf($own));

        // (b) naming the other branch is a 404 and changes nothing
        $audit = $this->seatAuditCount();
        $this->generateSeats($manager, 1, ['branch_id' => $this->branchB->id])->assertStatus(404);
        $this->actingAs($manager)->getJson("/api/v1/marks/seats/summary?year={$this->yearId}&branch_id={$this->branchB->id}")->assertStatus(404);
        $this->assertNull($this->seatOf($foreign));
        $this->assertSame($audit, $this->seatAuditCount());
        // the manager of the other branch only numbers their own students
        $this->generateSeats($this->otherBranchManager())->assertOk();
        $this->assertStringStartsWith('202', $this->seatOf($foreign));

        // (c) without the permission
        foreach ([$this->userWithRole('hq_exams_director'), $this->userWithRole('hq_it_office')] as $user) {
            $this->generateSeats($user, 1, ['branch_id' => $this->branchA->id])->assertStatus(403);
            $this->actingAs($user)->getJson("/api/v1/marks/seats/summary?year={$this->yearId}&branch_id={$this->branchA->id}")->assertStatus(403);
            $this->actingAs($user)->getJson("/api/v1/marks/seats/pattern?year={$this->yearId}&scope=BRANCH")->assertStatus(403);
        }
    }

    /**
     * @isolates POST api/v1/marks/seats/generate
     */
    public function test_headquarters_must_name_the_branch(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $hq = $this->hqDirector();

        $this->generateSeats($hq)->assertStatus(422)->assertJsonValidationErrors('branch_id');
        $this->generateSeats($hq, 1, ['branch_id' => $this->branchA->id])->assertOk()->assertJsonPath('data.issued', 1);
    }

    /**
     * @isolates POST api/v1/marks/seats/generate-central
     * @isolates POST api/v1/marks/seats/send-central
     * @isolates PUT api/v1/marks/seats/pattern
     * @isolates GET api/v1/marks/seats/pattern
     * @isolates GET api/v1/marks/seats/summary
     */
    public function test_central_routes_are_headquarters_only(): void
    {
        $this->seatWorld();
        $diploma = $this->named($this->branchA, 'أحمد', 3);
        $hq = $this->hqDirector();
        $y = $this->yearId;

        // (a) HQ with the permission
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $y])->assertOk();
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $y])->assertOk();
        $this->actingAs($hq)->putJson('/api/v1/marks/seats/pattern', ['year' => $y, 'scope' => 'BRANCH', 'pattern' => '{branch_code}{seq:4}'])->assertOk();
        $this->actingAs($hq)->getJson("/api/v1/marks/seats/pattern?year={$y}&scope=CENTRAL")->assertOk();
        $this->actingAs($hq)->getJson("/api/v1/marks/seats/summary?year={$y}&scope=CENTRAL")->assertOk();

        // (b)+(c) branch roles, even of the branch that owns the diploma student, and an HQ user without the permission
        $before = DB::table('seat_numbers')->count();
        $patternBefore = DB::table('seat_number_patterns')->where('scope', 'BRANCH')->value('pattern');
        foreach ([$this->branchUser('branch_manager'), $this->branchUser('branch_exams_officer'), $this->otherBranchManager(), $this->userWithRole('hq_exams_director')] as $user) {
            $this->actingAs($user)->postJson('/api/v1/marks/seats/generate-central', ['year' => $y])->assertStatus(403);
            $this->actingAs($user)->postJson('/api/v1/marks/seats/send-central', ['year' => $y])->assertStatus(403);
            $this->actingAs($user)->putJson('/api/v1/marks/seats/pattern', ['year' => $y, 'scope' => 'BRANCH', 'pattern' => 'X{branch_code}{seq:2}'])->assertStatus(403);
        }
        foreach ([$this->branchUser('branch_manager'), $this->otherBranchManager()] as $manager) {
            $this->actingAs($manager)->getJson("/api/v1/marks/seats/pattern?year={$y}&scope=CENTRAL")->assertStatus(403);
            $this->actingAs($manager)->getJson("/api/v1/marks/seats/summary?year={$y}&scope=CENTRAL")->assertStatus(403);
        }
        $this->assertSame($before, DB::table('seat_numbers')->count());
        $this->assertSame($patternBefore, DB::table('seat_number_patterns')->where('scope', 'BRANCH')->value('pattern'));
        $this->assertNotNull($this->seatOf($diploma, 'CENTRAL'));
    }

    /**
     * @isolates GET api/v1/marks/confidential
     * @isolates PUT api/v1/marks/confidential/{enrollment}
     */
    public function test_confidential_routes_are_for_the_committee_only(): void
    {
        $this->seatWorld();
        $own = $this->named($this->branchA, 'أحمد', 3);
        $foreign = $this->named($this->branchB, 'بلال', 3);
        $dir = $this->hqDirector();

        $this->actingAs($dir)->putJson("/api/v1/marks/confidential/{$own->id}", ['code' => 'A100'])->assertOk();
        $this->actingAs($dir)->putJson("/api/v1/marks/confidential/{$foreign->id}", ['code' => 'A101'])->assertOk();
        $rows = $this->actingAs($dir)->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertOk()->json('data');
        $this->assertCount(2, $rows, 'the committee sees every branch');

        foreach ([$this->branchUser('branch_manager'), $this->otherBranchManager()] as $user) {
            foreach ([$own, $foreign] as $e) {
                $this->actingAs($user)->putJson("/api/v1/marks/confidential/{$e->id}", ['code' => 'HACK1'])->assertStatus(403);
            }
            $this->actingAs($user)->getJson("/api/v1/marks/confidential?year={$this->yearId}")->assertStatus(403);
        }
        $this->assertSame(['A100', 'A101'], DB::table('confidential_numbers')->orderBy('id')->pluck('code')->all());
    }

    /**
     * @isolates POST api/v1/marks/seats/generate
     * @isolates POST api/v1/marks/seats/generate-central
     * @isolates POST api/v1/marks/seats/send-central
     * @isolates GET api/v1/marks/seats/pattern
     * @isolates PUT api/v1/marks/seats/pattern
     * @isolates GET api/v1/marks/seats/summary
     * @isolates GET api/v1/marks/confidential
     * @isolates PUT api/v1/marks/confidential/{enrollment}
     */
    public function test_the_module_lock_blocks_every_route(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $this->actingAs($this->superAdmin())->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => false, 'reason' => 'إغلاق اختباري'])->assertOk();
        $hq = $this->hqDirector();
        $y = $this->yearId;

        $this->generateSeats($this->branchUser('branch_manager'))->assertStatus(423);
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $y])->assertStatus(423);
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $y])->assertStatus(423);
        $this->actingAs($hq)->getJson("/api/v1/marks/seats/pattern?year={$y}&scope=BRANCH")->assertStatus(423);
        $this->actingAs($hq)->putJson('/api/v1/marks/seats/pattern', ['year' => $y, 'scope' => 'BRANCH', 'pattern' => '{branch_code}{seq:4}'])->assertStatus(423);
        $this->actingAs($hq)->getJson("/api/v1/marks/seats/summary?year={$y}&branch_id={$this->branchA->id}")->assertStatus(423);
        $this->actingAs($hq)->getJson("/api/v1/marks/confidential?year={$y}")->assertStatus(423);
        $this->actingAs($hq)->putJson("/api/v1/marks/confidential/{$e->id}", ['code' => 'A100'])->assertStatus(423);
        foreach (['/marks/seats', '/marks/confidential', '/marks/diploma'] as $page) {
            $this->actingAs($hq)->get($page)->assertStatus(423);
        }
        $this->assertSame(0, DB::table('seat_numbers')->count() + DB::table('confidential_numbers')->count());
    }
}
