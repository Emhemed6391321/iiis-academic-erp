<?php

namespace Tests\Feature\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\Student;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverGate;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/**
 * T079 (SC-009 / FR-036): RolloverGate::assertStudentMovable guards the student update (level / enrollment type), transfer and status
 * request endpoints: a student whose last enrollment belongs to an earlier year than the current one and has no DONE rollover item
 * cannot be moved. Terminal states are ignored; a per-student exception is a numbered central decision; rollover.override bypasses
 * with an audit entry; the whole gate is inert while the module is closed.
 */
class RolloverGateMovementTest extends RolloverTestCase
{
    private function gate(): RolloverGate
    {
        return app(RolloverGate::class);
    }

    private function newYearBegins(): void
    {
        app(AcademicYearLifecycleService::class)->activate($this->yearB());
    }

    private function student(int $id): Student
    {
        return Student::withoutGlobalScopes()->findOrFail($id);
    }

    private function mover()
    {
        return $this->userWithPermissions(['students.view', 'students.create', 'students.transfer'], $this->branchA);
    }

    public function test_a_student_whose_record_is_not_rolled_cannot_be_moved(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $this->newYearBegins();

        $this->assertFalse($this->gate()->isMovable($this->student($promoted->student_id)));
        $this->expectException(ResultsException::class);
        $this->gate()->assertStudentMovable($this->student($promoted->student_id));
    }

    public function test_the_endpoints_refuse_the_movement_with_a_clear_message(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $this->newYearBegins();
        $user = $this->mover();
        $id = $promoted->student_id;

        $this->actingAs($user)->postJson("/api/v1/students/{$id}/file/transfer", ['to_branch_id' => $this->branchB->id, 'reason' => 'انتقال الطالب'])
            ->assertStatus(422)->assertJsonPath('code', 'blocked')->assertJsonFragment(['message' => 'لا يمكن إجراء حركة على الطالب قبل اكتمال ترحيل قيده من العام السابق.']);
        $this->actingAs($user)->postJson("/api/v1/students/{$id}/file/status-requests", ['request_type' => 'PAUSE', 'reason' => 'طلب إيقاف قيد للطالب'])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->actingAs($user)->putJson("/api/v1/students/{$id}", ['study_type' => 'INTISAB'])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');
        $this->actingAs($user)->putJson("/api/v1/students/{$id}", ['current_study_year_id' => $this->level(3)->id])
            ->assertStatus(422)->assertJsonPath('code', 'blocked');

        $this->assertSame($this->branchA->id, (int) DB::table('students')->where('id', $id)->value('branch_id'), 'nothing moved');
    }

    public function test_a_transfer_opened_before_the_year_turned_is_not_completed_before_the_rollover(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $workflow = app(\App\Services\StudentTransferWorkflow::class);
        $transfer = $workflow->initiateTransfer($this->student($promoted->student_id), $this->branchB->id, 'انتقال الطالب', $this->mover());
        DB::table('student_transfers')->where('id', $transfer->id)->update(['transfer_stage' => $workflow::STAGE_DESTINATION_ACCEPTED]);
        $this->newYearBegins();

        try {
            $workflow->approveHQFinal($transfer->fresh(), 'اعتماد نهائي', $this->userWithPermissions(['students.transfer'], null, 'GLOBAL_SCOPE'));
            $this->fail('the final approval moved a student whose record is not rolled over');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame('لا يمكن إجراء حركة على الطالب قبل اكتمال ترحيل قيده من العام السابق.', $e->getMessage());
        }
        $this->assertSame($this->branchA->id, (int) DB::table('students')->where('id', $promoted->student_id)->value('branch_id'), 'nothing moved');
    }

    public function test_editing_other_data_is_not_a_movement(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $this->newYearBegins();
        $student = $this->student($promoted->student_id);

        // same level and type as stored: the hook does not fire (validation of the rest of the form is another story)
        $response = $this->actingAs($this->mover())->putJson("/api/v1/students/{$student->id}", ['study_type' => $student->study_type, 'current_study_year_id' => $student->current_study_year_id]);

        $this->assertNotSame('blocked', $response->json('code'));
    }

    public function test_after_the_rollover_the_student_is_movable(): void
    {
        ['promoted' => $promoted, 'repeat' => $repeat, 'graduate' => $graduate] = $this->cohortWorld();
        $this->finish($this->startRun($this->plan()));
        $this->newYearBegins();

        foreach ([$promoted, $repeat, $graduate] as $e) {
            $this->assertTrue($this->gate()->isMovable($this->student($e->student_id)), "student of enrollment {$e->id}");
        }
    }

    public function test_a_student_without_a_done_item_stays_blocked_while_others_are_rolled(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $late = $this->enrolled('PROMOTED');    // added after the plan: has no item
        $run = $this->startRun($this->plan());   // the start refreshes the plan
        $late2 = $this->enrolled('PROMOTED');    // enrolled after the start: no item
        $this->finish($run);
        $this->newYearBegins();

        $this->assertTrue($this->gate()->isMovable($this->student($promoted->student_id)));
        $this->assertTrue($this->gate()->isMovable($this->student($late->student_id)));
        $this->assertFalse($this->gate()->isMovable($this->student($late2->student_id)), 'enrolled after the run started: no item, so not yet rolled');
    }

    public function test_terminal_states_and_students_already_in_the_current_year_are_ignored(): void
    {
        $graduated = $this->enrolled('GRADUATED', 3);
        $left = $this->enrolled('PROMOTED');
        $current = $this->enrollIn($this->yearBId, $this->branchA);
        app(EnrollmentLedger::class)->changeStatus($graduated, 'GRADUATED', 'تخرج الطالب');
        app(EnrollmentLedger::class)->changeStatus($left, 'DISCONTINUED', 'انقطاع الطالب');
        $none = $this->enrollStudent($this->branchA);   // a student with no enrollment at all
        $this->release($this->branchA);
        $this->newYearBegins();

        foreach ([$graduated->student_id, $left->student_id, $current->student_id, $none->id] as $id) {
            $this->assertTrue($this->gate()->isMovable($this->student($id)), "student {$id}");
        }
    }

    public function test_deferred_students_are_movable_because_the_rollover_decided_there_was_nothing_to_do(): void
    {
        $suspended = $this->enrolled('PROMOTED');
        app(EnrollmentLedger::class)->changeStatus($suspended, 'SUSPENDED', 'إيقاف قيد بقرار مركزي');
        $this->release($this->branchA);
        $this->finish($this->startRun($this->plan()));
        $this->newYearBegins();

        $this->assertTrue($this->gate()->isMovable($this->student($suspended->student_id)));
    }

    public function test_a_central_decision_lifts_the_block_for_one_student_only(): void
    {
        ['promoted' => $promoted, 'repeat' => $repeat] = $this->cohortWorld();
        $this->newYearBegins();

        $this->actingAs($this->mover())->postJson("/api/v1/rollover/students/{$promoted->student_id}/movement-exception", ['reason' => 'استثناء حركة'])->assertForbidden();
        $this->actingAs($this->director())->postJson("/api/v1/rollover/students/{$promoted->student_id}/movement-exception", ['reason' => 'نقل عاجل بتوصية الإدارة'])
            ->assertCreated()->assertJsonPath('data.decision_number', fn ($n) => str_starts_with($n, 'AD-'));

        $this->assertTrue($this->gate()->isMovable($this->student($promoted->student_id)));
        $this->assertFalse($this->gate()->isMovable($this->student($repeat->student_id)));
        $this->actingAs($this->director())->postJson("/api/v1/rollover/students/{$promoted->student_id}/movement-exception", ['reason' => 'تكرار الطلب نفسه'])->assertCreated();   // idempotent
        $this->assertSame(1, DB::table('administrative_requests')->where('source_type', 'rollover_movement_exception')->where('student_id', $promoted->student_id)->count());
    }

    public function test_the_override_permission_passes_and_every_pass_is_audited(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $this->newYearBegins();
        $overrider = $this->userWithPermissions(['rollover.override'], $this->branchA);

        $this->gate()->assertStudentMovable($this->student($promoted->student_id), $overrider);

        $entry = DB::table('system_audit_trails')->where('event_type', 'ROLLOVER_MOVEMENT_OVERRIDE')->where('entity_id', $promoted->student_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame($overrider->id, (int) $entry->user_id);
        $this->assertNotEmpty($entry->reason);
    }

    public function test_the_gate_is_inert_while_the_module_is_closed(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $this->newYearBegins();
        FeatureSwitch::set('results_rollover', false);

        $this->assertTrue($this->gate()->isMovable($this->student($promoted->student_id)));
    }
}
