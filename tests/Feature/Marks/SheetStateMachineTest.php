<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Events\SheetBranchApproved;
use App\Events\SheetCentralApproved;
use App\Events\SheetReturned;
use App\Exceptions\Marks\IllegalSheetTransition;
use App\Exceptions\Marks\IncompleteSheetException;
use App\Exceptions\Marks\VersionConflictException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use App\Services\Audit\AuditRecord;
use App\Services\Marks\SheetStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** T047: every legal and illegal move of the sheet state machine, with its event row and audit in one transaction. */
class SheetStateMachineTest extends MarksTestCase
{
    use BuildsSheets;

    private bool $ready = false;

    /** A fully entered sheet of branch A. $period S1_EXAM does not need central approval, S2_EXAM does. */
    private function filled(string $period = 'S1_EXAM'): MarkSheet
    {
        if (! $this->ready) {
            $this->readyMarks();
            $this->enrollmentFor($this->branchA);
            $this->enrollmentFor($this->branchA);
            $this->ready = true;
        }
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload($period));
        $cells = array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 20, 'expected_version' => $m['version']], $this->markRows($sheet));
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();

        return MarkSheet::withoutGlobalScopes()->findOrFail($sheet->id);
    }

    private function machine(): SheetStateMachine
    {
        return app(SheetStateMachine::class);
    }

    private function fresh(MarkSheet $s): MarkSheet
    {
        return MarkSheet::withoutGlobalScopes()->findOrFail($s->id);
    }

    public function test_draft_to_branch_approved_writes_event_audit_and_bumps_the_version(): void
    {
        $sheet = $this->filled();
        $this->assertFalse((bool) $sheet->requires_central);
        $user = $this->branchUser('branch_manager');
        Event::fake([SheetBranchApproved::class]);

        $after = $this->machine()->approveBranch($sheet, $user, $sheet->version);

        $this->assertSame('branch_approved', $after->status);
        $this->assertSame($sheet->version + 1, (int) $after->version);
        $this->assertSame($user->id, (int) $after->branch_approved_by);
        $this->assertNotNull($after->branch_approved_at);
        $event = MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->sole();
        $this->assertSame(['BRANCH_APPROVE', 'draft', 'branch_approved', $user->id], [$event->action, $event->from_status, $event->to_status, (int) $event->actor_id]);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_BRANCH_APPROVED')->count());
        Event::assertDispatched(SheetBranchApproved::class, fn ($e) => $e->sheetId === $sheet->id && $e->periodKey === 'S1_EXAM' && $e->branchId === $this->branchA->id);
        $this->assertTrue($after->isApproved(), 'no central step is required, so branch approval is final');
    }

    public function test_a_sheet_that_requires_central_goes_through_central_approval_and_can_be_returned(): void
    {
        $sheet = $this->filled('S2_EXAM');
        $this->assertTrue((bool) $sheet->requires_central);
        $branch = $this->branchUser('branch_manager');
        $hq = $this->hqDirector();
        Event::fake([SheetCentralApproved::class, SheetReturned::class]);

        $approved = $this->machine()->approveBranch($sheet, $branch, $sheet->version);
        $this->assertFalse($approved->isApproved(), 'central approval is still pending');

        $returned = $this->machine()->returnToBranch($approved, $hq, $approved->version, 'درجات الخانة الثالثة تحتاج مراجعة');
        $this->assertSame('returned', $returned->status);
        $this->assertSame('درجات الخانة الثالثة تحتاج مراجعة', $returned->return_reason);
        Event::assertDispatched(SheetReturned::class);

        $again = $this->machine()->approveBranch($returned, $branch, $returned->version);
        $this->assertSame('branch_approved', $again->status);

        $central = $this->machine()->approveCentral($again, $hq, $again->version);
        $this->assertSame('central_approved', $central->status);
        $this->assertTrue($central->isApproved());
        Event::assertDispatched(SheetCentralApproved::class);
        $this->assertSame(['BRANCH_APPROVE', 'RETURN', 'BRANCH_APPROVE', 'CENTRAL_APPROVE'], MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->orderBy('id')->pluck('action')->all());
        foreach (['SHEET_BRANCH_APPROVED' => 2, 'SHEET_RETURNED' => 1, 'SHEET_CENTRAL_APPROVED' => 1] as $type => $n) {
            $this->assertSame($n, DB::table('system_audit_trails')->where('event_type', $type)->count(), $type);
        }
    }

    public function test_reapproval_after_an_unlock_cycle_returns_a_centrally_approved_sheet_to_the_queue(): void
    {
        $sheet = $this->filled('S2_EXAM');
        $branch = $this->branchUser('branch_manager');
        $hq = $this->hqDirector();
        $sheet = $this->machine()->approveBranch($sheet, $branch, $sheet->version);
        $sheet = $this->machine()->approveCentral($sheet, $hq, $sheet->version);

        // nothing is unlocked yet: a re-approval makes no sense
        try {
            $this->machine()->reapprove($sheet, $branch, $sheet->version);
            $this->fail('re-approval without an open unlock');
        } catch (IllegalSheetTransition) {
            $this->assertSame('central_approved', $this->fresh($sheet)->status);
        }

        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();
        DB::table('marks')->where('id', $cell->id)->update(['unlock_request_id' => 999]);
        $after = $this->machine()->reapprove($sheet, $branch, $sheet->version);

        $this->assertSame('branch_approved', $after->status);
        $this->assertTrue((bool) $after->reapproval);
        $this->assertNull($after->central_approved_at);
        $this->assertNull(Mark::withoutGlobalScopes()->find($cell->id)->unlock_request_id, 'the cell is locked again');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SHEET_REAPPROVED')->count());
        $this->assertSame('REAPPROVE', MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->orderByDesc('id')->value('action'));
    }

    public function test_illegal_moves_are_rejected_and_change_nothing(): void
    {
        $central = $this->filled('S2_EXAM');
        $final = $this->filled('S1_EXAM');
        $user = $this->branchUser('branch_manager');
        $hq = $this->hqDirector();
        $attempts = [
            'draft -> central_approved' => fn () => $this->machine()->approveCentral($central, $hq, $central->version),
            'draft -> returned' => fn () => $this->machine()->returnToBranch($central, $hq, $central->version, 'سبب كافٍ للإعادة'),
            'draft -> reapprove' => fn () => $this->machine()->reapprove($central, $user, $central->version),
            'central step on a sheet that does not need it' => function () use ($final, $user, $hq) {
                $a = $this->machine()->approveBranch($final, $user, $final->version);
                $this->machine()->approveCentral($a, $hq, $a->version);
            },
        ];
        foreach ($attempts as $label => $run) {
            try {
                $run();
                $this->fail("{$label} must be rejected");
            } catch (IllegalSheetTransition $e) {
                $this->assertSame('illegal_transition', $e->errorCode, $label);
            }
        }
        $this->assertSame('draft', $this->fresh($central)->status);
        $this->assertSame('branch_approved', $this->fresh($final)->status, 'only the legal first move happened');

        $approved = $this->machine()->approveBranch($central, $user, $central->version);
        foreach ([fn () => $this->machine()->approveBranch($approved, $user, $approved->version), fn () => $this->machine()->returnToBranch($this->fresh($approved), $hq, $approved->version, 'x')] as $run) {
            try {
                $run();
                $this->fail('rejected');
            } catch (IllegalSheetTransition|\App\Exceptions\Marks\InvalidMarkInput) {
                $this->assertSame('branch_approved', $this->fresh($central)->status);
            }
        }
        $central2 = $this->machine()->approveCentral($this->fresh($central), $hq, $this->fresh($central)->version);
        $this->expectException(IllegalSheetTransition::class);
        $this->machine()->approveBranch($central2, $user, $central2->version);
    }

    public function test_editing_a_branch_approved_sheet_is_refused_with_423(): void
    {
        $sheet = $this->filled();
        $user = $this->branchUser('branch_manager');
        $this->machine()->approveBranch($sheet, $user, $sheet->version);
        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(), 'cells' => [['mark_id' => $cell->id, 'value' => 9, 'expected_version' => $cell->version]],
        ])->assertStatus(423)->assertJson(['code' => 'locked']);
        $this->assertSame('20.00', Mark::withoutGlobalScopes()->find($cell->id)->raw_value);
    }

    public function test_a_stale_version_is_a_409_and_nothing_changes(): void
    {
        $sheet = $this->filled();
        $this->expectException(VersionConflictException::class);
        try {
            $this->machine()->approveBranch($sheet, $this->branchUser('branch_manager'), $sheet->version + 5);
        } finally {
            $this->assertSame('draft', $this->fresh($sheet)->status);
            $this->assertSame(0, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->count());
        }
    }

    public function test_an_incomplete_sheet_cannot_be_approved(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());

        try {
            $this->machine()->approveBranch($sheet, $user, $sheet->version);
            $this->fail('incomplete');
        } catch (IncompleteSheetException $e) {
            $this->assertCount(1, $e->errors['missing']);
        }
        $this->assertSame('draft', $this->fresh($sheet)->status);
    }

    public function test_an_audit_failure_rolls_the_transition_back(): void
    {
        $sheet = $this->filled();
        $user = $this->branchUser('branch_manager');
        $this->app->bind(MarksAuditor::class, fn () => new class implements MarksAuditor {
            public function record(AuditRecord $record): int
            {
                throw new \RuntimeException('audit store down');
            }

            public function recordMany(array $records): array
            {
                throw new \RuntimeException('audit store down');
            }
        });

        try {
            app(SheetStateMachine::class)->approveBranch($sheet, $user, $sheet->version);
            $this->fail('audit failure must fail the approval');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit store down', $e->getMessage());
        }
        $after = $this->fresh($sheet);
        $this->assertSame(['draft', (int) $sheet->version], [$after->status, (int) $after->version]);
        $this->assertSame(0, MarkApprovalEvent::where('mark_sheet_id', $sheet->id)->count());
        $this->assertNull($after->branch_approved_at);
    }

    public function test_the_state_machine_is_the_only_writer_of_the_status_column(): void
    {
        $offenders = [];
        $root = base_path('app');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with(str_replace('\\', '/', $file->getPathname()), 'Services/Marks/SheetStateMachine.php')) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            if (preg_match('/MarkSheet::[^;]*->(update|forceFill|fill)\([^;]*[\'"]status[\'"]/s', $src) || preg_match('/table\([\'"]mark_sheets[\'"]\)[^;]*->update\([^;]*[\'"]status[\'"]/s', $src)) {
                $offenders[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }
        $this->assertSame([], $offenders, 'only SheetStateMachine may write mark_sheets.status');
    }
}
