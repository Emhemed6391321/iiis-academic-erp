<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Support\Facades\DB;

/** T040: POST /sheets/{id}/sync-roster. Late enrollments join; people who left stay on the sheet as EXCLUDED with their value. */
class RosterSyncTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    private function sync($user, $sheet)
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster");
    }

    public function test_a_late_enrollment_is_added_with_empty_frozen_limits_and_the_sync_is_idempotent(): void
    {
        [$user, , $one] = $this->entryWorld(2);
        $late = $this->enrollmentFor($this->branchA);
        $this->assertSame(0, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->where('enrollment_id', $late->id)->count());

        $r = $this->sync($user, $one)->assertOk();
        $this->assertSame(1, $r->json('data.added'));
        $this->assertSame(0, $r->json('data.excluded'));

        $m = $this->markOf($one, $late);
        $this->assertSame('EMPTY', $m->entry_status);
        $this->assertSame('ACTIVE', $m->roster_state);
        $this->assertSame('56.00', $m->max_value, 'limits are frozen from the sheet rule-set version');
        $this->assertSame($this->branchA->id, (int) $m->branch_id);

        $again = $this->sync($user, $one)->assertOk();
        $this->assertSame(0, $again->json('data.added'));
        $this->assertSame(3, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count());
    }

    public function test_a_transferred_or_suspended_student_becomes_excluded_keeping_value_and_row(): void
    {
        [$user, [$e, $f], $one] = $this->entryWorld(2);
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 31, 'expected_version' => 1]])->assertOk();
        $ledger = app(EnrollmentLedger::class);
        $ledger->changeStatus($e->fresh(), 'TRANSFERRED', 'انتقل إلى فرع آخر');
        $ledger->changeStatus($f->fresh(), 'SUSPENDED', 'إيقاف قيد');

        $r = $this->sync($user, $one)->assertOk();

        $this->assertSame(2, $r->json('data.excluded'));
        $m = $this->markOf($one, $e);
        $this->assertSame('EXCLUDED', $m->roster_state);
        $this->assertSame('31.00', $m->raw_value, 'the value is kept');
        $this->assertSame('EXCLUDED', $this->markOf($one, $f)->roster_state);
        $this->assertSame(2, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count(), 'no row is deleted');

        $cell = collect($this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.cells'))->firstWhere('enrollment_id', $e->id);
        $this->assertFalse($cell['editable']);
        $this->saveSheet($user, $one, [['mark_id' => $m->id, 'value' => 5, 'expected_version' => 2]])->assertStatus(422);

        $this->assertSame(0, $this->sync($user, $one)->json('data.excluded'), 'second run changes nothing');
    }

    public function test_a_student_who_returns_to_enrolled_is_reactivated_with_the_value_kept(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 18, 'expected_version' => 1]])->assertOk();
        $ledger = app(EnrollmentLedger::class);
        $ledger->changeStatus($e->fresh(), 'SUSPENDED', 'إيقاف قيد مؤقت');
        $this->sync($user, $one)->assertOk();
        $ledger->changeStatus($e->fresh(), 'ENROLLED', 'عودة الطالب');

        $r = $this->sync($user, $one)->assertOk();

        $this->assertSame(1, $r->json('data.reactivated'));
        $this->assertSame('ACTIVE', $this->markOf($one, $e)->roster_state);
        $this->assertSame('18.00', $this->markOf($one, $e)->raw_value);
    }

    public function test_excluded_rows_never_block_approval_progress(): void
    {
        [$user, [$e, $f], $one] = $this->entryWorld(2);
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 30, 'expected_version' => 1]])->assertOk();
        app(EnrollmentLedger::class)->changeStatus($f->fresh(), 'TRANSFERRED', 'انتقال');
        $this->sync($user, $one)->assertOk();

        $progress = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->json('data.progress');

        $this->assertSame(1, $progress['required'], 'the excluded student is not required');
        $this->assertSame(1, $progress['filled_required']);
    }

    public function test_every_roster_change_is_audited_in_the_same_transaction_and_a_no_op_writes_nothing(): void
    {
        [$user, , $one] = $this->entryWorld(1);
        $this->enrollmentFor($this->branchA);

        $this->sync($user, $one)->assertOk();
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_ROSTER_SYNCED')->count());
        $audit = $this->auditCount();
        $this->sync($user, $one)->assertOk();
        $this->assertSame($audit, $this->auditCount());
    }

    public function test_sync_is_refused_on_a_locked_sheet_and_in_a_closed_period(): void
    {
        [$user, , $one, $two] = $this->entryWorld(1);
        $this->enrollmentFor($this->branchA);

        DB::table('mark_sheets')->where('id', $one->id)->update(['status' => 'branch_approved']);
        $this->sync($user, $one)->assertStatus(423)->assertJson(['code' => 'locked']);

        $this->openPeriod('S1_EXAM', null, false);
        $this->sync($user, $two)->assertStatus(422)->assertJson(['code' => 'period_closed']);
        $this->assertSame(1, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count());
        $this->assertSame(1, Mark::withoutGlobalScopes()->where('mark_sheet_id', $two->id)->count());
    }
}
