<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/**
 * T084 (FR-025): GET /api/v1/marks/audit?enrollment=&subject=&sheet= shows the history of a cell (who changed it, when, who
 * approved) to holders of marks.audit_view, inside their own branch only.
 */
class AuditHistoryEndpointTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSeats;
    use BuildsSheets;
    use BuildsUnlockRequests;

    private const URL = '/api/v1/marks/audit';

    /** Gives the branch manager role the audit permission (it is a central permission by default). */
    private function grantAuditViewToBranchManagers(): void
    {
        $role = DB::table('roles')->where('name', 'branch_manager')->value('id');
        $perm = DB::table('permissions')->where('code', 'marks.audit_view')->value('id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $perm]);
    }

    /** @return array{0: \App\Models\Marks\MarkSheet, 1: \App\Models\Marks\Mark, 2: \App\Models\Marks\Mark} a locked sheet whose first cell went through a whole unlock cycle */
    private function historyWorld(): array
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell, $sibling] = $this->cells($sheet);
        $this->openCell($cell);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $this->reapprove($sheet)->assertOk();

        return [$sheet, $cell, $sibling];
    }

    private function history(array $query, $user)
    {
        return $this->actingAs($user)->getJson(self::URL . '?' . http_build_query($query));
    }

    /**
     * @isolates GET /api/v1/marks/audit
     */
    public function test_permission_branch_isolation_and_the_shape_of_the_answer(): void
    {
        [$sheet, $cell] = $this->historyWorld();
        $query = ['enrollment' => $cell->enrollment_id, 'subject' => $sheet->subject_id, 'sheet' => $sheet->id];

        // (c) branch roles without the permission: 403
        foreach ([$this->asBranch(), $this->branchUser('branch_exams_officer'), $this->userWithRole('hq_exams_director')] as $user) {
            $this->history($query, $user)->assertStatus(403);
        }

        // (a) a holder of the permission in the own branch
        $this->grantAuditViewToBranchManagers();
        $manager = $this->branchUser('branch_manager');
        $own = $this->history($query, $manager)->assertOk()->assertJson(['success' => true]);
        $this->assertNotEmpty($own->json('data.entries'));

        // (b) another branch: 404 for the sheet and for the enrollment, nothing leaks
        $other = $this->otherBranchManager();
        $this->history($query, $other)->assertStatus(404);
        $this->history(['sheet' => $sheet->id], $other)->assertStatus(404);
        $this->history(['enrollment' => $cell->enrollment_id], $other)->assertStatus(404);

        // HQ with the permission reads any branch
        $this->history($query, $this->director())->assertOk();
        $this->history($query, $this->superAdmin())->assertOk();
    }

    public function test_it_shows_who_changed_when_and_who_approved(): void
    {
        [$sheet, $cell, $sibling] = $this->historyWorld();
        $director = $this->director();
        $manager = $this->asBranch();

        $entries = $this->history(['enrollment' => $cell->enrollment_id, 'subject' => $sheet->subject_id, 'sheet' => $sheet->id], $director)
            ->assertOk()->json('data.entries');
        $types = collect($entries)->pluck('event_type')->all();

        foreach (['MARK_ENTERED', 'UNLOCK_REQUESTED', 'UNLOCK_APPROVED', 'MARK_CHANGED', 'CELL_RELOCKED'] as $expected) {
            $this->assertContains($expected, $types, $expected);
        }
        $this->assertNotContains('SHEET_BRANCH_APPROVED', $types, 'sheet events are not cell events');
        foreach ($entries as $e) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $e['at']);
            $this->assertNotEmpty($e['event_label']);
            $this->assertDoesNotMatchRegularExpression('/^[A-Z_]+$/', $e['event_label'], 'an Arabic label, not the raw code');
            $this->assertNotNull($e['actor']['name']);
            $this->assertSame($cell->enrollment_id, $e['enrollment_id']);
        }
        $this->assertSame($entries, collect($entries)->sortByDesc(fn ($e) => [$e['at'], $e['id']])->values()->all(), 'newest first');

        $edit = collect($entries)->firstWhere('event_type', 'MARK_CHANGED');
        $this->assertSame($manager->name, $edit['actor']['name']);
        $this->assertSame($director->name, $edit['approver']['name']);
        $this->assertSame('خطأ في نقل الدرجة من ورقة الإجابة', $edit['reason']);
        $this->assertMatchesRegularExpression('/^UR-\d{4}-\d{6}$/', $edit['request_no']);
        $this->assertEquals(20, $edit['old']['value']);
        $this->assertEquals(25, $edit['new']['value']);

        // the other student's cell has its own history
        $siblingEntries = $this->history(['enrollment' => $sibling->enrollment_id, 'sheet' => $sheet->id], $director)->assertOk()->json('data.entries');
        $this->assertSame(['MARK_ENTERED'], array_values(array_unique(array_column($siblingEntries, 'event_type'))));
    }

    public function test_by_sheet_it_includes_the_approval_trail(): void
    {
        [$sheet] = $this->historyWorld();

        $types = collect($this->history(['sheet' => $sheet->id], $this->director())->assertOk()->json('data.entries'))->pluck('event_type')->unique()->all();

        foreach (['SHEET_BRANCH_APPROVED', 'SHEET_CENTRAL_APPROVED', 'SHEET_REAPPROVED', 'MARK_ENTERED', 'UNLOCK_APPROVED'] as $expected) {
            $this->assertContains($expected, $types, $expected);
        }
    }

    public function test_it_needs_a_sheet_or_an_enrollment_and_validates_the_ids(): void
    {
        $this->openMarksModule();
        $director = $this->director();
        $this->history([], $director)->assertStatus(422);
        $this->history(['subject' => 5], $director)->assertStatus(422);
        $this->history(['sheet' => 'abc'], $director)->assertStatus(422);
        $this->history(['sheet' => 999999], $director)->assertStatus(404);
    }

    public function test_confidential_numbers_never_appear_in_the_history(): void
    {
        $this->seatWorld();
        $this->readyMarks();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $dir = $this->hqDirector();
        $this->actingAs($dir)->putJson("/api/v1/marks/confidential/{$e->id}", ['code' => 'QX7391'])->assertOk();
        $this->generateSeats($this->branchUser('branch_manager'), 3)->assertOk();

        $body = $this->history(['enrollment' => $e->id], $dir)->assertOk()->getContent();

        $this->assertStringNotContainsString('QX7391', $body);
        $this->assertStringNotContainsString('CONFIDENTIAL', $body);
        $this->assertSame([], $this->history(['enrollment' => $e->id], $dir)->json('data.entries'));
    }

    public function test_the_history_drawer_is_on_the_sheet_page_only_for_audit_viewers(): void
    {
        [$sheet] = $this->historyWorld();

        $without = $this->actingAs($this->asBranch())->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('history-drawer', $without);
        $this->assertStringNotContainsString('@click="openHistory(', $without);
        $this->assertStringNotContainsString('سجل الخانة', $without);

        $with = $this->actingAs($this->director())->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();
        $this->assertStringContainsString('id="history-drawer"', $with);
        $this->assertStringContainsString('سجل الخانة', $with);
        $this->assertStringContainsString('/api/v1/marks/audit', $with);
    }
}
