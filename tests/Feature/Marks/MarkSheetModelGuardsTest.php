<?php

namespace Tests\Feature\Marks;

use App\Exceptions\DeletionBlockedException;
use App\Models\Marks\ConfidentialNumber;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\SeatNumber;
use App\Models\Marks\UnlockRequest;
use App\Models\Traits\BelongsToBranch;
use App\Services\Safety\DeletionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** T008 / data-model: append-only approval events, branch isolation of the four branch-owned models, deletion refusal. */
class MarkSheetModelGuardsTest extends MarksTestCase
{
    private function sheet(int $branchId, string $period = 'S1_EXAM', int $subjectOffset = 0): MarkSheet
    {
        $subjectId = (int) DB::table('subjects')->orderBy('id')->skip($subjectOffset)->value('id');
        $id = DB::table('mark_sheets')->insertGetId([
            'branch_id' => $branchId, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id,
            'subject_id' => $subjectId, 'period_key' => $period, 'source' => 'ENTRY', 'round' => 'FIRST', 'component' => 'EXAM',
            'requires_central' => false, 'status' => 'draft', 'reapproval' => false, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return MarkSheet::withoutGlobalScopes()->findOrFail($id);
    }

    private function mark(MarkSheet $sheet, int $enrollmentId): Mark
    {
        $id = DB::table('marks')->insertGetId([
            'mark_sheet_id' => $sheet->id, 'enrollment_id' => $enrollmentId, 'branch_id' => $sheet->branch_id,
            'entry_status' => 'EMPTY', 'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Mark::withoutGlobalScopes()->findOrFail($id);
    }

    private function event(MarkSheet $sheet, int $actorId): MarkApprovalEvent
    {
        return MarkApprovalEvent::create([
            'mark_sheet_id' => $sheet->id, 'action' => 'BRANCH_APPROVE', 'from_status' => 'draft', 'to_status' => 'branch_approved',
            'actor_id' => $actorId, 'note' => null,
        ]);
    }

    public function test_approval_events_cannot_be_updated_or_deleted(): void
    {
        $actor = $this->branchUser('branch_manager');
        $event = $this->event($this->sheet($this->branchA->id), $actor->id);

        foreach ([
            fn () => $event->update(['note' => 'x']),
            fn () => $event->delete(),
            fn () => MarkApprovalEvent::query()->update(['note' => 'x']),
            fn () => MarkApprovalEvent::query()->delete(),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} must be refused");
            } catch (\LogicException|\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('mark_approval_events')->count());
    }

    public function test_the_database_trigger_refuses_raw_mutation_of_approval_events(): void
    {
        $this->event($this->sheet($this->branchA->id), $this->branchUser('branch_manager')->id);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('MARK_EVENT_APPEND_ONLY');
        DB::table('mark_approval_events')->update(['note' => 'tamper']);
    }

    public function test_the_database_trigger_refuses_raw_deletion_of_approval_events(): void
    {
        $this->event($this->sheet($this->branchA->id), $this->branchUser('branch_manager')->id);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('MARK_EVENT_APPEND_ONLY');
        DB::table('mark_approval_events')->delete();
    }

    public function test_the_four_branch_owned_models_use_the_branch_scope(): void
    {
        foreach ([MarkSheet::class, Mark::class, UnlockRequest::class, SeatNumber::class] as $model) {
            $this->assertContains(BelongsToBranch::class, class_uses_recursive($model), $model);
        }
        $this->assertNotContains(BelongsToBranch::class, class_uses_recursive(ConfidentialNumber::class), 'confidential numbers are central only');
    }

    public function test_a_branch_b_user_cannot_load_branch_a_sheets_or_marks(): void
    {
        $sheetA = $this->sheet($this->branchA->id);
        $sheetB = $this->sheet($this->branchB->id, 'S1_EXAM', 1);
        $enrollmentA = $this->enrollmentFor($this->branchA);
        $markA = $this->mark($sheetA, $enrollmentA->id);

        $userB = $this->branchUser('branch_manager', $this->branchB);
        $this->actingAs($userB);
        $this->assertSame([$sheetB->id], MarkSheet::query()->pluck('id')->all());
        $this->assertNull(MarkSheet::find($sheetA->id));
        $this->assertNull(Mark::find($markA->id));
        $this->assertSame(0, Mark::count());

        $this->actingAs($this->hqDirector());
        $this->assertSame(2, MarkSheet::count(), 'a global user sees every branch');
        $this->actingAs($this->branchUser('branch_manager', $this->branchA));
        $this->assertSame([$sheetA->id], MarkSheet::query()->pluck('id')->all());
    }

    public function test_deletion_guard_refuses_deleting_a_student_or_enrollment_that_owns_marks(): void
    {
        $enrollment = $this->enrollmentFor($this->branchA);
        $guard = app(DeletionGuard::class);
        $this->assertTrue($guard->check('student_enrollments', $enrollment->id)->allowed, 'no marks yet');

        $this->mark($this->sheet($this->branchA->id), $enrollment->id);

        $studentResult = $guard->check('students', $enrollment->student_id);
        $this->assertFalse($studentResult->allowed);
        $this->assertContains('marks', array_column($studentResult->blockers, 'table'));
        $this->assertFalse($guard->check('student_enrollments', $enrollment->id)->allowed);
        try {
            $guard->assertDeletable('student_enrollments', $enrollment->id);
            $this->fail('deletion must be refused');
        } catch (DeletionBlockedException $e) {
            $this->assertStringContainsString('درجات', $e->getMessage());
        }
    }

    public function test_deletion_guard_refuses_deleting_references_of_a_sheet(): void
    {
        $sheet = $this->sheet($this->branchA->id);
        $guard = app(DeletionGuard::class);

        $this->assertContains('mark_sheets', array_column($guard->check('branches', $this->branchA->id)->blockers, 'table'));
        $this->assertContains('mark_sheets', array_column($guard->check('academic_years', $sheet->academic_year_id)->blockers, 'table'));
        $this->assertContains('mark_sheets', array_column($guard->check('study_years', $sheet->study_level_id)->blockers, 'table'));
        $this->assertContains('mark_sheets', array_column($guard->check('subjects', $sheet->subject_id)->blockers, 'table'));
    }

    public function test_factories_build_valid_rows_and_isapproved_follows_the_central_flag(): void
    {
        $this->actingAs($this->superAdmin());
        $enrollment = $this->enrollmentFor($this->branchA);
        $sheet = MarkSheet::factory()->create(['branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'period_key' => 'S2_EXAM']);
        $mark = Mark::factory()->value(37.5)->create(['mark_sheet_id' => $sheet->id, 'enrollment_id' => $enrollment->id, 'branch_id' => $this->branchA->id]);

        $this->assertSame('37.50', $mark->fresh()->raw_value);
        $this->assertFalse($sheet->isApproved());
        $this->assertTrue($sheet->forceFill(['status' => 'branch_approved'])->isApproved(), 'no central step: final at branch approval');
        $this->assertFalse($sheet->forceFill(['requires_central' => true])->isApproved());
        $this->assertTrue($sheet->forceFill(['status' => 'central_approved'])->isApproved());
        $this->assertFalse($sheet->forceFill(['status' => 'returned'])->isApproved());
    }
}
