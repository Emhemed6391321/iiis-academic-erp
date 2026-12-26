<?php

namespace Tests\Feature\Tasks;

use App\Models\BranchNotice;
use App\Models\StaffTask;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Tests\Support\AcademicTestCase;

class TaskBoardTest extends AcademicTestCase
{
    private User $hq;

    private User $manager;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        FeatureSwitch::set('task_boards', true);
        $this->hq = $this->superAdmin();
        $this->manager = $this->userWithRole('branch_manager', $this->branchA);
        $this->clerk = $this->userWithRole('branch_registrar', $this->branchA);
    }

    private function add(User $by, array $with = []): StaffTask
    {
        $this->actingAs($by)->postJson('/tasks', $with + ['title' => 'حصر الملفات'])->assertOk();

        return StaffTask::query()->latest('id')->firstOrFail();
    }

    private function move(User $by, StaffTask $task, string $from, string $to): int
    {
        return $this->actingAs($by)->postJson("/tasks/{$task->id}/move", compact('from', 'to'))->status();
    }

    public function test_the_assignee_works_on_the_task_and_the_manager_closes_it(): void
    {
        $task = $this->add($this->manager, ['urgent' => '1', 'assignee_id' => $this->clerk->id, 'due_date' => today()->subDay()->format('Y-m-d'), 'branch_id' => $this->branchB->id]);
        $this->assertSame($this->branchA->id, $task->branch_id); // the branch's own board, whatever board was named
        $this->assertTrue($task->urgent);
        $this->assertSame(1, StaffTask::openFor($this->clerk));
        $page = $this->actingAs($this->clerk)->get('/tasks')->assertOk()->assertSee('لوحة المهام')->assertDontSee('إضافة مهمة');
        $this->assertSame([true, true, ['TODO', 'DOING', 'REVIEW']], array_values(array_intersect_key($page->viewData('cards')[0], array_flip(['late', 'mine', 'targets']))));

        $this->assertSame(403, $this->move($this->clerk, $task, 'TODO', 'DONE'));
        $this->assertSame(200, $this->move($this->clerk, $task, 'TODO', 'REVIEW'));
        $this->assertSame(422, $this->move($this->manager, $task, 'TODO', 'DONE')); // the page was old
        $this->assertSame(200, $this->move($this->manager, $task, 'REVIEW', 'DONE'));
        $this->assertSame(403, $this->move($this->clerk, $task, 'DONE', 'TODO'));
        $this->assertSame(0, StaffTask::openFor($this->clerk));
        $this->assertSame(403, $this->move($this->userWithRole('branch_registrar', $this->branchA), $this->add($this->manager), 'TODO', 'DOING')); // not the assignee
        $this->actingAs($this->hq);
        $this->assertSame(2, SystemAuditTrail::where('event_type', 'TASK_MOVED')->count());

        $task->update(['moved_at' => now()->subDays(40)]);
        $this->assertCount(1, $this->actingAs($this->manager)->get('/tasks')->viewData('cards'));
        $this->assertCount(2, $this->get('/tasks?all=1')->viewData('cards'));
    }

    public function test_the_administration_sends_a_task_to_a_branch_that_cannot_rewrite_it(): void
    {
        $task = $this->add($this->hq, ['branch_id' => $this->branchA->id]);
        $this->assertSame(1, BranchNotice::query()->where('branch_id', $this->branchA->id)->where('body', 'حصر الملفات')->count());

        $this->actingAs($this->manager)->postJson("/tasks/{$task->id}", ['title' => 'غيره', 'assignee_id' => $this->clerk->id])->assertOk();
        $this->assertSame(['حصر الملفات', $this->clerk->id], array_values($task->refresh()->only(['title', 'assignee_id'])));
        $this->postJson("/tasks/{$task->id}/cancel", ['cancel_reason' => 'لا نريدها'])->assertForbidden();

        $this->actingAs($this->hq)->postJson("/tasks/{$task->id}/cancel", ['cancel_reason' => 'لا'])->assertStatus(422);
        $this->postJson("/tasks/{$task->id}/cancel", ['cancel_reason' => 'أُنجزت بطريق آخر'])->assertOk();
        $this->assertCount(0, $this->get('/tasks?branch_id=' . $this->branchA->id)->assertOk()->viewData('cards'));
        $this->assertSame(403, $this->move($this->clerk, $task, 'CANCELLED', 'DONE'));
        $this->assertSame(422, $this->move($this->hq, $task, 'TODO', 'DONE'));
    }

    public function test_a_board_is_closed_to_the_other_branches_and_to_a_closed_module(): void
    {
        $own = $this->add($this->hq);
        $this->assertNull($own->branch_id);
        $task = $this->add($this->manager);
        $other = $this->userWithRole('branch_manager', $this->branchB);
        $this->assertCount(0, $this->actingAs($other)->get('/tasks?branch_id=' . $this->branchA->id)->assertOk()->viewData('cards'));
        $this->assertSame(404, $this->move($other, $task, 'TODO', 'DONE'));
        $this->postJson("/tasks/{$task->id}", ['title' => 'x'])->assertNotFound();
        $this->postJson("/tasks/{$own->id}/cancel", ['cancel_reason' => 'سبب كاف'])->assertNotFound();
        $this->postJson('/tasks', ['title' => 'x', 'assignee_id' => $this->clerk->id])->assertStatus(422); // staff of another branch
        $this->actingAs($this->clerk)->postJson('/tasks', ['title' => 'x'])->assertForbidden();

        // an account of a branch role that was given no branch reads no board, the administration's included
        $this->assertCount(0, $this->actingAs($this->userWithRole('branch_registrar'))->get('/tasks')->assertOk()->viewData('cards'));

        FeatureSwitch::set('task_boards', false);
        $this->assertNotSame(200, $this->actingAs($this->manager)->get('/tasks')->status());
    }
}
