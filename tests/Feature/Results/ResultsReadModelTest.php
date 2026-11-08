<?php

namespace Tests\Feature\Results;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Results\ResultsException;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\StudentEnrollment;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/** T029: the one place that derives "passed" and "approved" for documents (006) and reports (008). */
class ResultsReadModelTest extends ResultsTestCase
{
    private function model(): ResultsReadModel
    {
        return app(ResultsReadModel::class);
    }

    private function release(string $state, ?int $branchId = null, string $round = 'FIRST', ?int $yearId = null): ResultRelease
    {
        return ResultRelease::withoutGlobalScopes()->updateOrCreate(
            ['branch_id' => $branchId ?? $this->branchA->id, 'academic_year_id' => $yearId ?? $this->yearId, 'round' => $round],
            ['state' => $state],
        );
    }

    /** @return array{0: StudentEnrollment, 1: EnrollmentResult} */
    private function computed(string $preset = 'pass'): array
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$e->id => $preset]);

        return [$e, app(ResultComputationService::class)->computeForEnrollment($e->id, 'FIRST')];
    }

    private function slice(?int $branchId = null, ?int $levelId = null, ?int $yearId = null): array
    {
        return iterator_to_array($this->model()->slice($yearId ?? $this->yearId, $branchId, $levelId, 'FIRST'), false);
    }

    public function test_the_contract_is_bound_to_the_eloquent_read_model(): void
    {
        $this->assertInstanceOf(\App\Services\Results\EloquentResultsReadModel::class, $this->model());
    }

    public function test_approval_state_follows_the_release_and_nothing_is_offered_before_it(): void
    {
        [$e] = $this->computed();

        $this->assertFalse($this->model()->centralApproved($e->id, 'FIRST'), 'no release yet');
        $this->assertSame([], $this->slice());

        $this->release(ResultRelease::STATE_NONE);
        $this->assertFalse($this->model()->centralApproved($e->id, 'FIRST'));
        $this->assertSame([], $this->slice());

        $this->release(ResultRelease::STATE_BRANCH_READY);
        $this->assertFalse($this->model()->centralApproved($e->id, 'FIRST'));
        $rows = $this->slice($this->branchA->id);
        $this->assertCount(1, $rows);
        $this->assertSame('PRELIMINARY', $rows[0]->approval_state);

        foreach ([ResultRelease::STATE_CENTRAL_APPROVED, ResultRelease::STATE_ANNOUNCED] as $state) {
            $this->release($state);
            $this->assertTrue($this->model()->centralApproved($e->id, 'FIRST'), $state);
            $this->assertSame('APPROVED', $this->slice()[0]->approval_state, $state);
        }
    }

    public function test_for_document_refuses_a_result_that_is_not_centrally_approved(): void
    {
        [$e] = $this->computed();
        $this->release(ResultRelease::STATE_BRANCH_READY);

        try {
            $this->model()->forDocument($e->id, 'FIRST');
            $this->fail('a preliminary result must not reach a document');
        } catch (ResultsException $x) {
            $this->assertSame('result_not_approved', $x->errorCode);
        }
    }

    public function test_for_document_returns_the_row_the_subject_lines_and_the_provenance(): void
    {
        [$e, $result] = $this->computed();
        $release = $this->release(ResultRelease::STATE_CENTRAL_APPROVED);

        $view = $this->model()->forDocument($e->id, 'FIRST');

        $this->assertSame('PROMOTED', $view->outcome);
        $this->assertSame((int) $release->id, $view->releaseId);
        $this->assertSame((int) $result->rule_set_version_id, $view->ruleSetVersionId);
        $this->assertCount(12, $view->subjects);
        $this->assertSame('PASS', $view->subjects[0]['outcome']);
        $this->assertSame($this->branchA->id, $view->row->branch_id);
        $this->assertSame('PASSED', $view->row->stat_outcome);
        $this->assertSame('COMPUTED', $view->row->source);
        $this->assertSame($result->grade_band, $view->row->band_code);
        $this->assertEqualsWithDelta((float) $result->percentage, $view->row->percentage, 0.001);
    }

    public function test_stat_outcome_is_derived_in_one_place_for_every_kind_of_result(): void
    {
        $this->publishBothYears();
        $pass = $this->enrollIn($this->yearId, $this->branchA);
        $fail = $this->enrollIn($this->yearId, $this->branchA);
        $this->approveLevelMarks($this->branchA, 1, [$pass->id => 'pass', $fail->id => 'fail3']);
        app(ResultComputationService::class)->computeBranch($this->branchA->id, $this->yearId, 'FIRST');
        $this->release(ResultRelease::STATE_CENTRAL_APPROVED);
        $stat = fn (int $id) => $this->model()->forDocument($id, 'FIRST')->row->stat_outcome;

        $this->assertSame('PASSED', $stat($pass->id));
        $this->assertSame('PENDING', $stat($fail->id), 'second round eligible: decided by a later round');

        $row = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $fail->id)->firstOrFail();
        $row->forceFill(['outcome' => 'REPEAT'])->save();
        $this->assertSame('FAILED', $stat($fail->id));

        foreach (['UNEXCUSED' => 'ABSENT', 'EXCUSED' => 'ABSENT_EXCUSED'] as $kind => $expected) {
            $row->forceFill(['detail' => ['all_absent' => $kind]])->save();
            $this->assertSame($expected, $stat($fail->id), $kind);
        }

        DB::table('student_enrollments')->where('id', $fail->id)->update(['annual_status' => 'TRANSFERRED']);
        $this->assertSame('TRANSFERRED', $stat($fail->id));

        $view = $this->model()->forDocument($pass->id, 'FIRST')->row;
        $this->assertContains($view->stat_outcome, ResultRow::STAT_OUTCOMES);
        $this->assertContains($view->approval_state, ResultRow::APPROVAL_STATES);
    }

    public function test_slice_filters_by_year_branch_and_level_and_never_leaks_across_them(): void
    {
        $this->publishBothYears();
        $a = $this->enrollIn($this->yearId, $this->branchA);
        $b = $this->enrollIn($this->yearId, $this->branchB);
        $this->approveLevelMarks($this->branchA, 1, [$a->id => 'pass']);
        $this->approveLevelMarks($this->branchB, 1, [$b->id => 'pass']);
        $service = app(ResultComputationService::class);
        $service->computeBranch($this->branchA->id, $this->yearId, 'FIRST');
        $service->computeBranch($this->branchB->id, $this->yearId, 'FIRST');
        $this->release(ResultRelease::STATE_CENTRAL_APPROVED, $this->branchA->id);
        $this->release(ResultRelease::STATE_BRANCH_READY, $this->branchB->id);

        $all = collect($this->slice());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $all->pluck('enrollment_id')->all());
        $this->assertSame('APPROVED', $all->firstWhere('enrollment_id', $a->id)->approval_state);
        $this->assertSame('PRELIMINARY', $all->firstWhere('enrollment_id', $b->id)->approval_state);

        $this->assertSame([$b->id], collect($this->slice($this->branchB->id))->pluck('enrollment_id')->all());
        $this->assertCount(2, $this->slice(null, $this->level(1)->id));
        $this->assertSame([], $this->slice(null, $this->level(2)->id));
        $this->assertSame([], $this->slice(null, null, $this->yearBId));
    }

    public function test_subject_rows_expose_the_per_subject_outcome_and_detail(): void
    {
        [$e] = $this->computed();

        $rows = iterator_to_array($this->model()->subjectRows($e->id, 'FIRST'), false);

        $this->assertCount(12, $rows);
        $this->assertSame(['PASS'], collect($rows)->pluck('outcome')->unique()->values()->all());
        $this->assertArrayHasKey('percentage', $rows[0]['detail']);
        $this->assertNotNull($rows[0]['rule_set_version_id']);
        $this->assertSame([], iterator_to_array($this->model()->subjectRows($e->id, 'SECOND'), false));
    }

    public function test_an_imported_official_row_without_a_version_or_hash_is_readable(): void
    {
        $this->publishBothYears();
        $e = $this->enrollIn($this->yearId, $this->branchA);
        EnrollmentResult::factory()->imported()->create([
            'enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'percentage' => 71.5,
        ]);
        $this->release(ResultRelease::STATE_ANNOUNCED);

        $view = $this->model()->forDocument($e->id, 'FIRST');

        $this->assertSame('IMPORTED_OFFICIAL', $view->row->source);
        $this->assertNull($view->ruleSetVersionId);
        $this->assertSame('PASSED', $view->row->stat_outcome);
        $this->assertSame([], $view->subjects);
        $this->assertSame('IMPORTED_OFFICIAL', $this->slice()[0]->source);
    }
}
