<?php

namespace Tests\Feature\Marks;

use App\Events\MarkChangedAfterApproval;
use App\Events\UnlockCycleCompleted;
use App\Models\Marks\Mark;
use App\Models\Marks\UnlockRequest;
use App\Services\Marks\UnlockRequestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** T062: one open request per cell (FR-022), INTEGRATION events, the appeal hook, imported sheets and the SC-009 latency. */
class UnlockDuplicateAndEventsTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    public function test_a_second_open_request_for_the_same_cell_is_refused_but_other_cells_are_allowed(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $sibling] = $this->cells($sheet);

        $this->requestUnlock($cell)->assertStatus(201);
        $this->requestUnlock($cell)->assertStatus(422); // pending
        $this->requestUnlock($sibling)->assertStatus(201); // another student, same sheet

        $id = (int) UnlockRequest::withoutGlobalScopes()->where('mark_id', $cell->id)->value('id');
        $this->decideUnlock($id)->assertOk();
        $this->requestUnlock($cell)->assertStatus(422); // approved and not yet consumed
        $this->assertSame(2, UnlockRequest::withoutGlobalScopes()->count());

        // the unique key itself backs the rule, not only the pre-check
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('unlock_requests')->where('id', $id)->update(['open_key' => $sibling->id]);
    }

    public function test_the_same_student_may_have_open_requests_in_two_subjects(): void
    {
        $a = $this->lockedSheet('S2_EXAM', true, 1101);
        $b = $this->lockedSheet('S2_EXAM', true, 1102);
        [$cellA] = $this->cells($a);
        $cellB = collect($this->cells($b))->firstWhere('enrollment_id', $cellA->enrollment_id);

        $this->requestUnlock($cellA)->assertStatus(201);
        $this->requestUnlock($cellB)->assertStatus(201);
    }

    public function test_editing_an_approved_cell_dispatches_mark_changed_and_the_cycle_completes_with_its_event(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell] = $this->cells($sheet);
        $unlock = $this->openCell($cell);

        Event::fake([MarkChangedAfterApproval::class, UnlockCycleCompleted::class]);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        Event::assertDispatched(MarkChangedAfterApproval::class, fn ($e) => $e->enrollmentId === $cell->enrollment_id
            && $e->subjectId === $sheet->subject_id && $e->academicYearId === $sheet->academic_year_id
            && $e->branchId === $sheet->branch_id && $e->round === $sheet->round);

        $this->reapprove($sheet)->assertOk();
        Event::assertDispatched(UnlockCycleCompleted::class, fn ($e) => $e->unlockRequestId === $unlock->id
            && $e->markId === $cell->id && $e->enrollmentId === $cell->enrollment_id);
        Event::assertDispatchedTimes(UnlockCycleCompleted::class, 1);
    }

    public function test_create_from_appeal_sets_the_origin_and_follows_the_normal_decision_path(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell] = $this->cells($sheet);
        $this->actingAs($this->director());

        $unlock = app(UnlockRequestService::class)->createFromAppeal(77, $cell->id, '21.50', 'نتيجة التظلم رقم 77: خطأ في جمع الدرجات');

        $this->assertSame('APPEAL', $unlock->origin_type);
        $this->assertSame(77, (int) $unlock->origin_id);
        $this->assertSame('PENDING', $unlock->status);
        $this->assertEquals(21.5, $unlock->requested_value);
        $this->assertMatchesRegularExpression('/^UR-\d{4}-\d{6}$/', $unlock->request_number);
        $this->assertSame($sheet->branch_id, (int) $unlock->branch_id);

        $this->decideUnlock($unlock->id)->assertOk();
        $this->assertNotNull($this->markNow($cell)->unlock_request_id);

        // a second appeal on the same open cell is refused
        $this->expectException(\App\Exceptions\Marks\InvalidMarkInput::class);
        app(UnlockRequestService::class)->createFromAppeal(78, $cell->id, '20', 'تظلم ثان على الخانة نفسها');
    }

    public function test_an_imported_sheet_is_changed_only_through_the_unlock_path(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        DB::table('mark_sheets')->where('id', $sheet->id)->update(['source' => 'IMPORT', 'status' => 'central_approved']);
        [$cell, $sibling] = $this->cells($sheet);

        $this->saveCell($sheet, $cell, 20)->assertStatus(423);
        $unlock = $this->openCell($cell);
        $this->saveCell($sheet, $sibling, 20)->assertStatus(423);
        $this->saveCell($sheet, $cell, 22)->assertOk();

        $r = $this->reapprove($sheet)->assertOk();
        $this->assertSame('central_approved', $r->json('data.status'), 'imported history stays final and out of the central queue');
        $this->assertSame('IMPORT', $r->json('data.source'));
        $this->assertSame('CONSUMED', UnlockRequest::withoutGlobalScopes()->find($unlock->id)->status);
        $this->assertNull($this->markNow($cell)->unlock_request_id);
        $this->assertSame([], $this->actingAs($this->director())->getJson('/api/v1/marks/central/queue')->json('data'));
    }

    public function test_approval_to_an_editable_cell_takes_well_under_a_minute(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->json('data.id');

        $start = microtime(true);
        $this->decideUnlock($id)->assertOk();
        $this->saveCell($sheet, $cell, 25)->assertOk();

        $this->assertLessThan(60.0, microtime(true) - $start, 'SC-009: decision to active edit in under one minute');
        $this->assertInstanceOf(Mark::class, $this->markNow($cell));
    }
}
