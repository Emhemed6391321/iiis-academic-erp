<?php

namespace Tests\Feature\Reports;

use App\Exceptions\AuditWriteFailedException;
use App\Models\ReportRun;
use App\Services\Audit\AuditLedger;
use App\Services\Reports\NamedListAuditor;
use Illuminate\Support\Facades\DB;

/** T028 / FR-022: every export or print of a named list leaves a report_runs row and a protected audit entry BEFORE any file is produced. */
class NamedListAuditTest extends ReportsTestCase
{
    public function test_an_export_creates_a_run_row_and_a_ledger_entry(): void
    {
        $user = $this->hq();
        $this->actingAs($user);
        $filters = ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id, 'round' => 'FIRST'];

        $run = app(NamedListAuditor::class)->record($user, 'lists.passed', $filters, 42, 'xlsx');

        $this->assertTrue($run->is_named_list);
        $this->assertSame([$user->id, 'lists.passed', 42, 'xlsx'], [$run->user_id, $run->report_code, $run->row_count, $run->format]);
        $this->assertSame($filters, $run->filters);
        $entry = DB::table('system_audit_trails')->where('id', $run->audit_entry_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('REPORT_NAMED_LIST_EXPORTED', $entry->event_type);
        $this->assertSame($user->id, (int) $entry->user_id);
        $this->assertStringContainsString('"row_count":42', (string) $entry->new_values . (string) ($entry->payload ?? ''));
    }

    public function test_the_audit_comes_before_the_file(): void
    {
        $user = $this->hq();
        $this->actingAs($user);
        $order = [];
        DB::listen(function ($q) use (&$order): void {
            if (str_contains($q->sql, 'system_audit_trails') && str_starts_with(strtolower(ltrim($q->sql)), 'insert')) {
                $order[] = 'audit';
            }
        });

        app(NamedListAuditor::class)->export($user, 'lists.failed', [], 3, 'pdf', function () use (&$order): string {
            $order[] = 'file';

            return 'bytes';
        });

        $this->assertSame(['audit', 'file'], array_values(array_unique($order)));
        $this->assertSame(1, ReportRun::where('is_named_list', true)->count());
    }

    public function test_when_the_audit_fails_no_file_is_produced_and_no_run_row_remains(): void
    {
        $user = $this->hq();
        $this->actingAs($user);
        $this->mock(AuditLedger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new AuditWriteFailedException('x')));
        $produced = false;

        try {
            app(NamedListAuditor::class)->export($user, 'lists.passed', [], 1, 'xlsx', function () use (&$produced): string {
                $produced = true;

                return 'bytes';
            });
            $this->fail('the export must fail with the audit');
        } catch (AuditWriteFailedException) {
            // expected
        }

        $this->assertFalse($produced);
        $this->assertSame(0, ReportRun::count());
    }

    public function test_the_run_log_is_append_only(): void
    {
        $user = $this->hq();
        $this->actingAs($user);
        $run = app(NamedListAuditor::class)->record($user, 'lists.passed', [], 1, 'xlsx');

        $this->expectException(\Throwable::class);
        $run->update(['row_count' => 9]);
    }

    public function test_only_named_report_codes_are_accepted(): void
    {
        $this->actingAs($this->hq());

        $this->expectException(\InvalidArgumentException::class);
        app(NamedListAuditor::class)->record($this->hq(), 'comparison.branches', [], 1, 'xlsx');
    }
}
