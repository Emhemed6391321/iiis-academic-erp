<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T081 (SC-005, US8.1, US8.2): every audit event type feature 004 writes carries the actor, a second-precision time and the
 * old/new values, plus the reason, the UR- request number and the approver where the event needs them. One entry per changed
 * cell, written as one contiguous block; unchanged cells yield none.
 */
class AuditFieldsTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSeats;
    use BuildsSheets;
    use BuildsUnlockRequests;

    private const ENTITY = '/^enrollment:\d+\/subject:\d+\/sheet:\d+$/';

    /** @return Collection<int, object> */
    private function audit(string $type): Collection
    {
        return DB::table('system_audit_trails')->where('event_type', $type)->orderBy('id')->get();
    }

    private function assertBase(object $row, ?int $actorId = null): void
    {
        $this->assertNotNull($row->user_id, "{$row->event_type}: actor");
        if ($actorId !== null) {
            $this->assertSame($actorId, (int) $row->user_id, "{$row->event_type}: actor id");
        }
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row->created_at, "{$row->event_type}: second precision");
        $this->assertNotNull($row->old_values ?? $row->new_values, "{$row->event_type}: old or new values");
        $this->assertNotNull($row->chain_seq, "{$row->event_type}: chained");
    }

    private function assertMarkFields(object $row): void
    {
        $this->assertSame('mark', $row->entity_type);
        $this->assertMatchesRegularExpression(self::ENTITY, (string) $row->entity_id);
        $this->assertNotNull($row->old_values, "{$row->event_type}: old");
        $this->assertNotNull($row->new_values, "{$row->event_type}: new");
    }

    public function test_draft_save_writes_one_entry_per_changed_cell_in_one_contiguous_block(): void
    {
        $this->centralWorld();
        $this->enrollmentFor($this->branchA);
        $sheet = $this->filledSheet('S1_EXAM');
        $manager = $this->branchUser('branch_manager');

        $entered = $this->audit('MARK_ENTERED');
        $this->assertCount(count($this->cells($sheet)), $entered, 'one entry per changed cell');
        foreach ($entered as $row) {
            $this->assertBase($row);
            $this->assertMarkFields($row);
            $this->assertNull($row->request_no, 'draft edit has no request number');
            $this->assertNull($row->approver_id, 'draft edit has no approver');
            $this->assertNull($row->reason);
            $this->assertNull(json_decode($row->old_values, true)['value']);
            $this->assertEquals(20, json_decode($row->new_values, true)['value']);
        }
        $seqs = $entered->pluck('chain_seq')->map(fn ($s) => (int) $s)->all();
        $this->assertSame(range($seqs[0], $seqs[0] + count($seqs) - 1), $seqs, 'contiguous chain_seq block');
        $this->assertCount(1, $entered->pluck('created_at')->unique(), 'one shared timestamp for the batch');

        // editing one cell in the draft: one MARK_CHANGED, with old and new, still without request or approver
        [$cell, $other] = $this->cells($sheet);
        $before = DB::table('system_audit_trails')->count();
        $this->saveCell($sheet, $cell, 18, $manager)->assertOk();
        $changed = $this->audit('MARK_CHANGED');
        $this->assertCount(1, $changed);
        $this->assertBase($changed[0], $manager->id);
        $this->assertMarkFields($changed[0]);
        $this->assertEquals(20, json_decode($changed[0]->old_values, true)['value']);
        $this->assertEquals(18, json_decode($changed[0]->new_values, true)['value']);
        $this->assertNull($changed[0]->request_no);
        $this->assertNull($changed[0]->approver_id);
        $this->assertSame($before + 1, DB::table('system_audit_trails')->count());

        // saving the same values again changes nothing and audits nothing
        $before = DB::table('system_audit_trails')->count();
        $this->saveCell($sheet, $cell, 18, $manager)->assertOk();
        $this->saveCell($sheet, $other, 20, $manager)->assertOk();
        $this->assertSame($before, DB::table('system_audit_trails')->count(), 'unchanged cells yield no audit entry');
    }

    public function test_the_whole_unlock_cycle_carries_reason_request_number_and_approver(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell, $sibling] = $this->cells($sheet);
        $manager = $this->asBranch();
        $director = $this->director();

        // sheet approvals (state machine, actor passed explicitly)
        foreach (['SHEET_BRANCH_APPROVED', 'SHEET_CENTRAL_APPROVED'] as $type) {
            $row = $this->audit($type)->first();
            $this->assertBase($row, null);
            $this->assertSame('mark_sheet', $row->entity_type);
            $this->assertSame("sheet:{$sheet->id}", $row->entity_id);
            $this->assertNotNull($row->old_values);
            $this->assertNotNull($row->new_values);
        }

        // request
        $unlock = $this->requestUnlock($cell)->assertStatus(201);
        $number = $unlock->json('data.request_number');
        $requested = $this->audit('UNLOCK_REQUESTED')->first();
        $this->assertBase($requested, $manager->id);
        $this->assertMarkFields($requested);
        $this->assertSame($number, $requested->request_no);
        $this->assertSame('خطأ في نقل الدرجة من ورقة الإجابة', $requested->reason);
        $this->assertMatchesRegularExpression('/^UR-\d{4}-\d{6}$/', $requested->request_no);

        // approval
        $this->decideUnlock((int) $unlock->json('data.id'))->assertOk();
        $approved = $this->audit('UNLOCK_APPROVED')->first();
        $this->assertBase($approved, $director->id);
        $this->assertMarkFields($approved);
        $this->assertSame($number, $approved->request_no);
        $this->assertSame($director->id, (int) $approved->approver_id);
        $this->assertNotNull($approved->reason);

        // edit of the unlocked cell: unlock reason + UR- number + approver
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $edit = $this->audit('MARK_CHANGED')->last();
        $this->assertBase($edit, $manager->id);
        $this->assertMarkFields($edit);
        $this->assertSame('خطأ في نقل الدرجة من ورقة الإجابة', $edit->reason);
        $this->assertSame($number, $edit->request_no);
        $this->assertSame($director->id, (int) $edit->approver_id);
        $this->assertEquals(20, json_decode($edit->old_values, true)['value']);
        $this->assertEquals(25, json_decode($edit->new_values, true)['value']);

        // re-approval and relock
        $this->reapprove($sheet)->assertOk();
        $reapproved = $this->audit('SHEET_REAPPROVED')->first();
        $this->assertBase($reapproved, $manager->id);
        $this->assertSame("sheet:{$sheet->id}", $reapproved->entity_id);
        $relocked = $this->audit('CELL_RELOCKED')->first();
        $this->assertBase($relocked, $manager->id);
        $this->assertMarkFields($relocked);
        $this->assertSame($number, $relocked->request_no);
        $this->assertSame($director->id, (int) $relocked->approver_id);
        $this->assertNotNull($relocked->reason);

        // rejection of another request: reason, number and the deciding approver
        $second = $this->requestUnlock($sibling, ['requested_value' => 22])->assertStatus(201);
        $this->decideUnlock((int) $second->json('data.id'), 'REJECTED', 'القيمة المدخلة صحيحة بحسب الورقة')->assertOk();
        $rejected = $this->audit('UNLOCK_REJECTED')->first();
        $this->assertBase($rejected, $director->id);
        $this->assertMarkFields($rejected);
        $this->assertSame($second->json('data.request_number'), $rejected->request_no);
        $this->assertSame('القيمة المدخلة صحيحة بحسب الورقة', $rejected->reason);
        $this->assertSame($director->id, (int) $rejected->approver_id);

        // withdrawal by the requester
        $third = $this->requestUnlock($sibling, ['requested_value' => 21])->assertStatus(201);
        $this->actingAs($manager)->postJson('/api/v1/marks/unlock-requests/' . $third->json('data.id') . '/cancel')->assertOk();
        $cancelled = $this->audit('UNLOCK_CANCELLED')->first();
        $this->assertBase($cancelled, $manager->id);
        $this->assertMarkFields($cancelled);
        $this->assertSame($third->json('data.request_number'), $cancelled->request_no);
        $this->assertNotNull($cancelled->reason);
    }

    public function test_central_return_carries_the_reason(): void
    {
        $this->centralWorld();
        $sheet = $this->approvedSheet('S2_EXAM', 1, 1102);
        $hq = $this->hq();

        $this->actingAs($hq)->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", [
            'version' => $this->sheetNow($sheet)->version, 'reason' => 'درجات المقرر تحتاج مراجعة',
        ])->assertOk();

        $row = $this->audit('SHEET_RETURNED')->first();
        $this->assertBase($row, $hq->id);
        $this->assertSame("sheet:{$sheet->id}", $row->entity_id);
        $this->assertSame('درجات المقرر تحتاج مراجعة', $row->reason);
        $this->assertNotNull(json_decode($row->old_values, true)['status']);
        $this->assertNotNull(json_decode($row->new_values, true)['status']);
    }

    public function test_seat_confidential_and_period_override_events(): void
    {
        $this->seatWorld();
        $this->readyMarks();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $seatOwner = $this->named($this->branchA, 'بلال');
        $manager = $this->branchUser('branch_manager');
        $dir = $this->hqDirector();

        $this->generateSeats($manager)->assertOk();
        $seat = $this->audit('SEAT_ISSUED')->first();
        $this->assertBase($seat, $manager->id);
        $this->assertSame("enrollment:{$seatOwner->id}/seat:" . DB::table('seat_numbers')->where('enrollment_id', $seatOwner->id)->value('id'), $seat->entity_id);
        $this->assertNotNull($seat->new_values);

        $this->actingAs($dir)->putJson("/api/v1/marks/confidential/{$e->id}", ['code' => 'QX7391'])->assertOk();
        $conf = $this->audit('CONFIDENTIAL_SET')->first();
        $this->assertBase($conf, $dir->id);
        $this->assertSame("enrollment:{$e->id}", $conf->entity_id);
        $this->assertSame(['set' => false], json_decode($conf->old_values, true));
        $this->assertSame(['set' => true], json_decode($conf->new_values, true));
        $this->assertStringNotContainsString('QX7391', json_encode((array) $conf), 'the secret code never reaches the ledger');

        $this->openPeriod('S1_EXAM', null, false);
        $super = $this->superAdmin();
        $this->sheetFor($super, $this->sheetPayload('S1_EXAM', 1, 1101, ['branch_id' => $this->branchA->id]));
        $override = $this->audit('PERIOD_OVERRIDE_USED')->first();
        $this->assertBase($override, $super->id);
        $this->assertGreaterThanOrEqual(5, mb_strlen((string) $override->reason), 'override reason is mandatory');
        $this->assertSame('S1_EXAM', json_decode($override->new_values, true)['period_key']);
    }
}
