<?php

namespace Tests\Feature\Rollover;

use App\Models\StudentEnrollment;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssuanceGate;
use App\Services\Results\ReleaseService;
use App\Services\Rollover\ReconciliationReporter;
use App\Services\Rollover\RolloverPlanner;
use App\Services\Rollover\YearCloseGuardImpl;
use Illuminate\Support\Facades\DB;

/**
 * Data-safety audit of feature 007: a historical-import rollback voids rows (import_voided_at) instead of deleting them. Every read that
 * feeds a rollover, a promotion, a release, a document, a roster or a student list must leave voided rows out, even where the query
 * deliberately drops the branch scope with withoutGlobalScopes() (which also drops the NotVoided scope).
 */
class VoidedRowsNeverLeakTest extends RolloverTestCase
{
    private function void(StudentEnrollment $e): void
    {
        DB::table('student_enrollments')->where('id', $e->id)->update(['import_voided_at' => now()]);
        DB::table('enrollment_results')->where('enrollment_id', $e->id)->update(['import_voided_at' => now()]);
    }

    public function test_class_rollover_and_promotion_never_plan_or_count_a_voided_enrollment(): void
    {
        $w = $this->cohortWorld();
        $this->void($w['repeat']);

        $plan = app(RolloverPlanner::class)->preview($this->branchA->id, $this->yearId, $this->yearBId);
        $this->assertSame(2, $plan['summary']['source_total'], 'the voided enrollment is not part of the plan');
        $this->assertArrayNotHasKey($w['repeat']->id, collect($plan['items'])->keyBy('source_enrollment_id')->all());

        $run = $this->plan($this->branchA);
        $report = app(ReconciliationReporter::class);
        $this->assertSame([], collect($report->build($run)['discrepancies'] ?? [])->where('code', 'SOURCE_COUNT')->all(), 'the books count only visible enrollments');
    }

    public function test_class_year_close_guard_ignores_voided_enrollments(): void
    {
        $e = $this->enrolled('PROMOTED', 1);
        $this->assertContains((int) $this->branchA->id, app(YearCloseGuardImpl::class)->unfinishedBranchIds($this->yearId));
        $this->void($e);
        $this->assertNotContains((int) $this->branchA->id, app(YearCloseGuardImpl::class)->unfinishedBranchIds($this->yearId), 'a voided enrollment holds no branch back');
    }

    public function test_class_documents_never_resolve_or_issue_over_a_voided_enrollment(): void
    {
        $e = $this->enrolled('PROMOTED', 1);
        \App\Support\Modules\FeatureSwitch::set('official_documents', true);
        $user = $this->userWithRole('super_admin');
        $this->void($e);

        $this->expectException(IssuanceBlocked::class);
        $this->expectExceptionMessage('غير مقيّد');
        app(IssuanceGate::class)->check(
            \App\Models\DocumentType::where('code', 'CONDUCT_CERTIFICATE')->firstOrFail(),
            \App\Models\Student::withoutGlobalScopes()->findOrFail($e->student_id),
            StudentEnrollment::withoutGlobalScopes()->findOrFail($e->id),
            null,
            $user,
        );
    }

    public function test_class_release_board_and_completeness_skip_voided_results_and_enrollments(): void
    {
        $w = $this->cohortWorld();
        $this->void($w['repeat']);

        $row = collect(\App\Http\Controllers\Api\Results\ReleaseController::boardRows(['year' => $this->yearId]))->firstWhere('branch_id', $this->branchA->id);
        $this->assertNotNull($row);
        $this->assertSame(2, $row['students'], 'the board counts only visible results');

        // the results read model that feeds documents and reports lists only visible results
        $rows = iterator_to_array(app(\App\Contracts\Results\ResultsReadModel::class)->slice($this->yearId, null, null, 'FIRST'), false);
        $this->assertCount(2, $rows);
    }
}
