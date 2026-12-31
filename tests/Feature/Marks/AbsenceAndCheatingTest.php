<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use Illuminate\Support\Facades\DB;

/** T037: entry statuses. Absence and cheating never store a value; the engine decides what they mean. */
class AbsenceAndCheatingTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    public function test_unexcused_absence_keeps_the_value_null_and_counts_toward_the_absence_counter(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);

        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $two, [['mark_id' => $this->markOf($two, $e)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();

        $m = $this->markOf($one, $e);
        $this->assertSame('ABSENT_UNEXCUSED', $m->entry_status);
        $this->assertNull($m->raw_value);

        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();
        $this->assertSame(2, $r->json('data.exam_absences.unexcused'));
        $this->assertSame(0, $r->json('data.exam_absences.excused'));
        $this->assertSame(0, $r->json('data.absence.blocking'), 'the blocking counter counts attendance days (M-2), not absent cells');

        $derived = collect($this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.cells'))->firstWhere('enrollment_id', $e->id)['derived'];
        $this->assertSame('ABSENT', $derived['result']);
    }

    public function test_excused_absence_is_flagged_but_excluded_from_the_blocking_counter(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);

        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1]])->assertOk();

        $this->assertSame('ABSENT_EXCUSED', $this->markOf($one, $e)->entry_status);
        $this->assertNull($this->markOf($one, $e)->raw_value);
        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();
        $this->assertSame(1, $r->json('data.exam_absences.excused'));
        $this->assertSame(0, $r->json('data.exam_absences.unexcused'));
        $this->assertSame(0, $r->json('data.absence.blocking'));
        $cell = collect($r->json('data.cells'))->firstWhere('mark_id', $this->markOf($one, $e)->id);
        $this->assertSame('ABSENT_EXCUSED', $cell['status']);
    }

    public function test_cheating_stores_null_is_zero_for_the_engine_and_stays_visible_in_sheet_and_audit(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);

        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'CHEATING', 'expected_version' => 1]])->assertOk();

        $this->assertNull($this->markOf($one, $e)->raw_value);
        $cell = collect($this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.cells'))->firstWhere('enrollment_id', $e->id);
        $this->assertSame('CHEATING', $cell['status'], 'the marker stays visible in the sheet');
        $this->assertNull($cell['value']);
        $this->assertSame('CHEATING', $cell['derived']['result']);
        $this->assertEquals(0, $cell['derived']['subject_total'], 'the engine treats cheating as zero');
        $audit = DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->first();
        $this->assertStringContainsString('CHEATING', (string) $audit->new_values);
    }

    public function test_an_explicit_zero_is_a_value_not_an_empty_cell(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);

        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 0, 'expected_version' => 1]])->assertOk();

        $m = $this->markOf($one, $e);
        $this->assertSame('VALUE', $m->entry_status);
        $this->assertSame('0.00', $m->raw_value);
        $this->assertSame(1, $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.progress.filled_required'));
    }

    public function test_clearing_a_cell_back_to_empty_is_a_draft_edit_and_it_is_not_counted_as_filled(): void
    {
        [$user, [$e, $f], $one] = $this->entryWorld(2);

        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'EMPTY', 'expected_version' => 2]])->assertOk();

        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertNull($this->markOf($one, $e)->raw_value);
        $this->assertSame('EMPTY', $this->markOf($one, $f)->entry_status);
        $this->assertSame(0, $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.progress.filled_required'));
    }

    public function test_status_transitions_move_between_value_absence_and_cheating_and_null_the_value(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $id = $this->markOf($one, $e)->id;

        $this->saveSheet($user, $one, [['mark_id' => $id, 'value' => 23, 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $one, [['mark_id' => $id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 2]])->assertOk();
        $this->assertNull($this->markOf($one, $e)->raw_value, 'switching to absence drops the value');
        $this->saveSheet($user, $one, [['mark_id' => $id, 'status' => 'CHEATING', 'expected_version' => 3]])->assertOk();
        $this->saveSheet($user, $one, [['mark_id' => $id, 'value' => 24, 'expected_version' => 4]])->assertOk();

        $m = $this->markOf($one, $e);
        $this->assertSame('VALUE', $m->entry_status);
        $this->assertSame('24.00', $m->raw_value);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
        $this->assertSame(3, DB::table('system_audit_trails')->where('event_type', 'MARK_CHANGED')->count());
    }

    /** 2.46.2: the marks tab of the audit screen names the student, the subject and both values */
    public function test_the_marks_tab_of_the_audit_log_reads_the_marks_events(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $id = $this->markOf($one, $e)->id;
        $this->saveSheet($user, $one, [['mark_id' => $id, 'value' => 23, 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $one, [['mark_id' => $id, 'status' => 'CHEATING', 'expected_version' => 2]])->assertOk();
        \App\Models\SystemAuditTrail::create(['event_type' => 'OTHER', 'description' => 'x', 'ip_address' => '1.1.1.1', 'payload' => []]);
        $gm = \App\Models\User::factory()->create(['role_id' => \App\Models\Role::where('name', 'super_admin')->value('id'), 'branch_id' => null, 'must_change_password' => false]);

        $rows = $this->actingAs($gm)->getJson('/api/v1/audit/system-trails?marks=1')->assertOk()->json('trails');
        $this->assertSame(['MARK_CHANGED', 'MARK_ENTERED'], array_column($rows, 'event_type'));
        $this->assertSame(['تعديل درجة', '23', 'غش'], [$rows[0]['mark']['label'], $rows[0]['mark']['old'], $rows[0]['mark']['new']]);
        $this->assertNotEmpty($rows[0]['mark']['student']);
        $this->assertNotEmpty($rows[0]['mark']['subject']);
        $this->assertContains('OTHER', array_column($this->getJson('/api/v1/audit/system-trails')->json('trails'), 'event_type'));
    }

    public function test_an_invalid_status_and_inconsistent_value_status_pairs_are_rejected_without_a_trace(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $id = $this->markOf($one, $e)->id;
        $before = $this->auditCount();

        $this->saveSheet($user, $one, [['mark_id' => $id, 'status' => 'PRESENT', 'expected_version' => 1]])->assertStatus(422);
        $this->saveSheet($user, $one, [['mark_id' => $id, 'value' => 5, 'status' => 'CHEATING', 'expected_version' => 1]])->assertStatus(422);
        $this->saveSheet($user, $one, [['mark_id' => $id, 'value' => 5, 'status' => 'EMPTY', 'expected_version' => 1]])->assertStatus(422);
        $this->saveSheet($user, $one, [['mark_id' => $id, 'status' => 'VALUE', 'expected_version' => 1]])->assertStatus(422);

        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertSame($before, $this->auditCount());
    }

    public function test_a_cell_unlocked_in_an_approved_sheet_may_change_status_but_never_back_to_empty(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $mark = $this->markOf($one, $e);
        $this->saveSheet($user, $one, [['mark_id' => $mark->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        DB::table('mark_sheets')->where('id', $one->id)->update(['status' => 'branch_approved']);
        $unlockId = DB::table('unlock_requests')->insertGetId([
            'request_number' => 'UR-2031-000001', 'branch_id' => $this->branchA->id, 'mark_sheet_id' => $one->id, 'mark_id' => $mark->id,
            'enrollment_id' => $e->id, 'subject_id' => $one->subject_id, 'reason' => 'تصحيح خطأ إدخال', 'requested_by' => $user->id,
            'status' => 'APPROVED', 'origin_type' => 'BRANCH', 'open_key' => $mark->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('marks')->where('id', $mark->id)->update(['unlock_request_id' => $unlockId]);

        $this->saveSheet($user, $one, [['mark_id' => $mark->id, 'status' => 'EMPTY', 'expected_version' => 2]])->assertStatus(422);
        $this->saveSheet($user, $one, [['mark_id' => $mark->id, 'status' => 'ABSENT_EXCUSED', 'expected_version' => 2]])->assertOk();
        $this->assertSame('ABSENT_EXCUSED', Mark::withoutGlobalScopes()->find($mark->id)->entry_status);
    }
}
