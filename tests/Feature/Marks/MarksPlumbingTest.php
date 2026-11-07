<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Events\MarkChangedAfterApproval;
use App\Events\SheetBranchApproved;
use App\Events\SheetCentralApproved;
use App\Events\SheetReturned;
use App\Events\UnlockCycleCompleted;
use App\Services\Marks\LedgerMarksAuditor;
use App\Services\Marks\MarksPeriodGate;
use App\Services\Marks\PeriodClosedException;
use App\Support\Database\BusyRetry;
use App\Support\Database\RetryLaterException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** T019..T022: events, auditor binding, busy retry and the period gate. */
class MarksPlumbingTest extends MarksTestCase
{
    protected function tearDown(): void
    {
        BusyRetry::$sleeper = null;
        parent::tearDown();
    }

    public function test_the_auditor_is_bound_to_the_ledger_without_a_writer_of_its_own(): void
    {
        $this->assertInstanceOf(LedgerMarksAuditor::class, app(MarksAuditor::class));
        $source = (string) file_get_contents(app_path('Services/Marks/LedgerMarksAuditor.php'));
        $this->assertStringNotContainsString('DB::', $source);
        $this->assertStringNotContainsString('foreach', $source, 'no per-entry fallback loop');
    }

    public function test_events_carry_the_contract_payload(): void
    {
        $e = new SheetBranchApproved(1, 2, 3, 4, 5, 'S1_EXAM', 'FIRST');
        $this->assertSame([1, 2, 3, 4, 5, 'S1_EXAM', 'FIRST'], [$e->sheetId, $e->branchId, $e->academicYearId, $e->studyLevelId, $e->subjectId, $e->periodKey, $e->round]);
        $this->assertInstanceOf(SheetCentralApproved::class, new SheetCentralApproved(1, 2, 3, 4, 5, 'S2_EXAM', 'FIRST'));
        $this->assertInstanceOf(SheetReturned::class, new SheetReturned(1, 2, 3, 4, 5, 'S2_EXAM', 'FIRST'));
        $m = new MarkChangedAfterApproval(10, 20, 30, 40, 'FIRST');
        $this->assertSame([10, 20, 30, 40, 'FIRST'], [$m->enrollmentId, $m->subjectId, $m->academicYearId, $m->branchId, $m->round]);
        $u = new UnlockCycleCompleted(7, 8, 9);
        $this->assertSame([7, 8, 9], [$u->unlockRequestId, $u->markId, $u->enrollmentId]);
    }

    public function test_busy_retry_replays_up_to_three_times_then_succeeds(): void
    {
        $pauses = [];
        BusyRetry::$sleeper = function (int $micro) use (&$pauses): void {
            $pauses[] = $micro;
        };
        $calls = 0;

        $result = BusyRetry::run(function () use (&$calls) {
            if (++$calls <= 3) {
                throw new RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked');
            }

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(4, $calls);
        $this->assertCount(3, $pauses);
        foreach ([50, 150, 400] as $i => $base) {
            $this->assertGreaterThanOrEqual($base * 1000, $pauses[$i]);
            $this->assertLessThanOrEqual((int) ($base * 1.5) * 1000, $pauses[$i]);
        }
    }

    public function test_busy_retry_gives_up_with_retry_later_and_never_swallows_other_errors(): void
    {
        BusyRetry::$sleeper = fn (int $micro) => null;
        $calls = 0;
        try {
            BusyRetry::run(function () use (&$calls) {
                $calls++;
                throw new RuntimeException('database is locked');
            });
            $this->fail('RetryLaterException expected');
        } catch (RetryLaterException $e) {
            $this->assertSame(4, $calls);
        }

        $other = 0;
        try {
            BusyRetry::run(function () use (&$other) {
                $other++;
                throw new RuntimeException('constraint failed');
            });
            $this->fail('the original error must pass through');
        } catch (RuntimeException $e) {
            $this->assertSame('constraint failed', $e->getMessage());
            $this->assertSame(1, $other);
        }
    }

    public function test_retry_later_renders_as_503_for_json(): void
    {
        $response = (new RetryLaterException)->render(\Illuminate\Http\Request::create('/x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('retry_later', $response->getData()->code);
    }

    public function test_period_gate_open_closed_and_branch_extension(): void
    {
        $this->openPeriod('S1_EXAM');
        $gate = app(MarksPeriodGate::class);
        $this->assertTrue($gate->isOpen('S1_EXAM', $this->branchA->id, $this->yearId));
        $this->assertTrue($gate->status('S1_EXAM', $this->branchB->id, $this->yearId)['open']);

        $this->openPeriodForBranchAOnly('S2_EXAM');
        $this->assertTrue($gate->isOpen('S2_EXAM', $this->branchA->id, $this->yearId), 'branch A holds an extension');
        $closed = $gate->status('S2_EXAM', $this->branchB->id, $this->yearId);
        $this->assertFalse($closed['open']);
        $this->assertSame('CLOSED', $closed['reason_code']);
        $this->assertNotNull($closed['until'], 'the end date is returned for the message');
    }

    public function test_period_gate_blocks_everybody_but_audits_a_super_admin_override(): void
    {
        $this->openPeriod('S1_EXAM', null, false);
        $gate = app(MarksPeriodGate::class);
        $manager = $this->branchUser('branch_manager');

        try {
            $gate->assertOpen('S1_EXAM', $this->branchA->id, $this->yearId, 1, $manager);
            $this->fail('closed period must refuse a branch user');
        } catch (PeriodClosedException $e) {
            $this->assertSame('CLOSED', $e->reasonCode);
            $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->count());
        }

        $super = $this->superAdmin();
        $this->actingAs($super);
        $this->assertTrue($gate->assertOpen('S1_EXAM', $this->branchA->id, $this->yearId, 1, $super, 'إدخال طارئ بقرار الإدارة'));
        $audit = DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->first();
        $this->assertNotNull($audit);
        $this->assertSame('إدخال طارئ بقرار الإدارة', $audit->reason);

        $this->openPeriod('S1_EXAM');
        $this->assertFalse($gate->assertOpen('S1_EXAM', $this->branchA->id, $this->yearId, 1, $super), 'open period: no override, no audit');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->count());
    }

    public function test_period_closed_exception_renders_422_period_closed(): void
    {
        $response = (new PeriodClosedException('S1_EXAM', 'CLOSED', '2026-12-01T10:00:00+00:00'))
            ->render(\Illuminate\Http\Request::create('/x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('period_closed', $response->getData()->code);
    }
}
