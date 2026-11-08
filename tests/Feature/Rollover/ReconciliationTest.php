<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Services\Rollover\ReconciliationReporter;
use Illuminate\Support\Facades\DB;

/**
 * T078 (SC-006 / SC-011): the identity source_total = promoted + repeated + graduated + exceptional + resumed + deferred + blocked
 * + errors + skipped, the cross-checks against the ledger and the stored results, COMPLETED only when it balances, a highlighted
 * discrepancy otherwise, the report stored on the run and printable.
 */
class ReconciliationTest extends RolloverTestCase
{
    /** A mixed branch: every kind of outcome. */
    private function mixedWorld(): array
    {
        $w = $this->cohortWorld();
        $w['blocked'] = $this->enrollIn($this->yearId, $this->branchA);          // no result: INCOMPLETE
        $w['deferred'] = $this->enrolled('PROMOTED');
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($w['deferred'], 'SUSPENDED', 'إيقاف قيد بقرار مركزي');
        $w['left'] = $this->enrolled('PROMOTED');
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($w['left'], 'TRANSFERRED', 'انتقل إلى فرع آخر بقرار');

        return $w;
    }

    public function test_the_identity_balances_and_the_run_completes(): void
    {
        $this->mixedWorld();

        $run = $this->finish($this->startRun($this->plan()));

        $report = $run->reconciliation;
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);
        $this->assertTrue($report['balanced']);
        $this->assertSame(6, $report['source_total']);
        $this->assertSame(['promoted' => 1, 'repeated' => 1, 'graduated' => 1, 'exceptional' => 0, 'resumed' => 0, 'deferred' => 1, 'blocked' => 1, 'skipped' => 1, 'errors' => 0], $report['counts']);
        $this->assertSame($report['source_total'], array_sum($report['counts']));
        $this->assertSame(2, $report['targets_expected']);
        $this->assertSame(2, $report['targets_actual']);
        $this->assertSame([], $report['discrepancies']);
        $this->assertSame(['INCOMPLETE' => 1], $report['blocked_by_reason']);
    }

    public function test_an_item_in_error_makes_the_run_completed_with_errors(): void
    {
        ['repeat' => $repeat] = $this->cohortWorld();
        app(\App\Services\Academic\EnrollmentLedger::class)->create([
            'student_id' => $repeat->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $this->level(3)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);

        $run = $this->finish($this->startRun($this->plan()));

        $this->assertSame(RolloverRun::STATUS_COMPLETED_WITH_ERRORS, $run->status);
        $this->assertSame(1, $run->reconciliation['errors']);
        $this->assertSame($run->reconciliation['source_total'], array_sum($run->reconciliation['counts']), 'the identity still balances: the error is counted');
    }

    public function test_an_injected_discrepancy_is_highlighted_and_blocks_completion(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        $this->assertSame(RolloverRun::STATUS_COMPLETED, $run->status);

        // someone removes a new enrollment behind the system's back (raw delete: the model refuses it)
        DB::table('rollover_items')->where('run_id', $run->id)->update(['target_enrollment_id' => null]);
        DB::table('student_enrollments')->where('previous_enrollment_id', $promoted->id)->delete();

        $report = app(ReconciliationReporter::class)->build($run);

        $codes = array_column($report['discrepancies'], 'code');
        $this->assertContains('TARGETS', $codes);
        $this->assertSame(2, $report['targets_expected']);
        $this->assertSame(1, $report['targets_actual']);
    }

    public function test_an_extra_enrollment_added_after_the_plan_is_flagged(): void
    {
        $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        $this->enrolled('PROMOTED');

        $report = app(ReconciliationReporter::class)->build($run->fresh());

        $this->assertContains('SOURCE_COUNT', array_column($report['discrepancies'], 'code'));
    }

    public function test_a_changed_source_is_flagged_by_the_fingerprint(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        DB::table('student_enrollments')->where('id', $promoted->id)->update(['enrollment_type' => 'INTISAB']);

        $this->assertContains('SOURCE_CHANGED', array_column(app(ReconciliationReporter::class)->build($run)['discrepancies'], 'code'));
    }

    public function test_the_item_must_agree_with_the_stored_result(): void
    {
        ['promoted' => $promoted] = $this->cohortWorld();
        $run = $this->finish($this->startRun($this->plan()));
        DB::table('enrollment_results')->where('enrollment_id', $promoted->id)->update(['outcome' => 'REPEAT']);

        $this->assertContains('RESULT_MISMATCH', array_column(app(ReconciliationReporter::class)->build($run)['discrepancies'], 'code'));
    }

    public function test_the_report_is_stored_served_and_printable(): void
    {
        $this->mixedWorld();
        $run = $this->finish($this->startRun($this->plan()));

        $json = $this->actingAs($this->director())->getJson("/api/v1/rollover/runs/{$run->id}/reconciliation")->assertOk()->json('data');
        $this->assertTrue($json['stored']);
        $this->assertSame($run->reconciliation['counts'], $json['report']['counts']);

        $html = $this->actingAs($this->director())->get("/api/v1/rollover/runs/{$run->id}/reconciliation?print=1")->assertOk()->getContent();
        $this->assertStringContainsString('تقرير مطابقة الترحيل', $html);
        $this->assertStringContainsString(ReconciliationReporter::LABELS['promoted'], $html);
        $this->assertStringContainsString($this->branchA->name, $html);
        $this->assertStringNotContainsString('PROMOTE', $html);
        $this->assertStringNotContainsString('TWO_CONSECUTIVE_FAILS', $html);
    }

    public function test_no_student_ends_with_two_enrollments_in_the_new_year(): void
    {
        $this->mixedWorld();
        $this->finish($this->startRun($this->plan()));

        $this->assertSame(0, DB::table('student_enrollments')->where('academic_year_id', $this->yearBId)->whereNull('voided_at')->groupBy('student_id')->havingRaw('count(*) > 1')->count());
        $this->assertSame(2, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->yearBId)->count());
    }
}
