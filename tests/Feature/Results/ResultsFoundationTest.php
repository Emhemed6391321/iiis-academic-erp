<?php

namespace Tests\Feature\Results;

use App\Contracts\Results\ResultsReadModel;
use App\Events\BranchResultsFinalized;
use App\Events\ReleaseAnnounced;
use App\Events\ResultsChanged;
use App\Events\ResultsComputed;
use App\Events\RolloverCompleted;
use App\Events\YearClosed;
use App\Models\AdministrativeRequest;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Results\YearClosingEvent;
use App\Services\Results\Dto\AbsenceFacts;
use App\Services\Results\Dto\ComputeReport;
use App\Services\Results\Dto\EnrollmentFacts;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\Dto\YearOutcome;
use App\Support\Modules\FeatureSwitch;
use ReflectionClass;
use Tests\Support\AcademicTestCase;

/** T017-T023: models, events, request types, read-model binding, audit types, module switch and DTOs of the foundation. */
class ResultsFoundationTest extends AcademicTestCase
{
    /** @return string[] */
    private function constructorParams(string $class): array
    {
        return array_map(fn ($p) => $p->getName(), (new ReflectionClass($class))->getConstructor()->getParameters());
    }

    public function test_the_audit_event_types_of_005_are_registered(): void
    {
        $registered = array_keys(config('audit.events')) === range(0, count(config('audit.events')) - 1) ? config('audit.events') : array_keys(config('audit.events'));
        foreach ([
            'RESULT_COMPUTED', 'RESULT_STALE', 'RESULT_RECOMPUTED', 'RECOMPUTE_APPROVED', 'RELEASE_BRANCH_READY', 'RELEASE_CENTRAL_APPROVED',
            'RELEASE_ANNOUNCED', 'ROUND_ASSIGNED', 'ROUND_ASSIGNMENT_CANCELLED', 'APPEAL_FILED', 'APPEAL_REVIEWED', 'APPEAL_DECIDED',
            'ENROLLMENT_CHANGE_REQUESTED', 'ENROLLMENT_CHANGE_APPROVED', 'ENROLLMENT_CHANGE_REJECTED', 'ENROLLMENT_CHANGE_APPLIED',
            'ROLLOVER_PLANNED', 'ROLLOVER_STARTED', 'ROLLOVER_ITEM_DONE', 'ROLLOVER_ITEM_ERROR', 'ROLLOVER_COMPLETED', 'ROLLOVER_REVERTED',
            'YEAR_CLOSED', 'YEAR_REOPENED',
        ] as $type) {
            $this->assertContains($type, $registered, $type);
        }
    }

    public function test_the_event_payloads_follow_integration_4_8(): void
    {
        $this->assertSame(['academicYearId', 'branchId', 'round', 'enrollmentIds'], $this->constructorParams(ResultsComputed::class));
        $this->assertSame(['academicYearId', 'branchId', 'round', 'releaseId', 'studyLevelIds'], $this->constructorParams(BranchResultsFinalized::class));
        $this->assertSame(['academicYearId', 'branchId', 'studyLevelId', 'round', 'enrollmentIds', 'cause'], $this->constructorParams(ResultsChanged::class));
        $this->assertSame(['runId'], $this->constructorParams(RolloverCompleted::class));
        $this->assertSame(['academicYearId'], $this->constructorParams(YearClosed::class));
        $this->assertContains('releaseId', $this->constructorParams(ReleaseAnnounced::class));

        $event = new ResultsChanged(1, 2, null, 'FIRST', [5], ResultsChanged::CAUSE_RECOMPUTE);
        $this->assertSame('RECOMPUTE', $event->cause);
        $this->assertSame(['APPEAL', 'UNLOCK', 'RECOMPUTE', 'CORRECTION'], ResultsChanged::CAUSES);
    }

    public function test_the_new_administrative_request_types_are_registered_with_their_decide_permissions(): void
    {
        $types = config('admin_requests.types');
        $this->assertSame('results.approve_release', $types['RESULTS_APPROVAL']['decide_permission']);
        foreach (['ENROLLMENT_SUSPENSION', 'ENROLLMENT_RESUME', 'FILE_WITHDRAWAL', 'NEXT_YEAR_TYPE_CHANGE'] as $type) {
            $this->assertArrayHasKey($type, $types, $type);
            $this->assertSame('enrollment_changes.decide', $types[$type]['decide_permission'], $type);
            $this->assertFalse($types[$type]['workflow_managed']);
        }
        $this->assertSame('admin_requests.decide.exceptional_year', $types['EXCEPTIONAL_YEAR']['decide_permission'], 'stays 002\'s type');
        $this->assertSame('RESULTS_APPROVAL', AdministrativeRequest::TYPE_RESULTS_APPROVAL);
        $this->assertSame('ENROLLMENT_SUSPENSION', AdministrativeRequest::TYPE_ENROLLMENT_SUSPENSION);
        $this->assertSame('ENROLLMENT_RESUME', AdministrativeRequest::TYPE_ENROLLMENT_RESUME);
        $this->assertSame('FILE_WITHDRAWAL', AdministrativeRequest::TYPE_FILE_WITHDRAWAL);
        $this->assertSame('NEXT_YEAR_TYPE_CHANGE', AdministrativeRequest::TYPE_NEXT_YEAR_TYPE_CHANGE);
        // the workflow-managed 002 type keeps its own name: 005's rename avoided the collision
        $this->assertSame('ENROLLMENT_TYPE_CHANGE', AdministrativeRequest::TYPE_ENROLLMENT_TYPE_CHANGE);
    }

    public function test_the_results_read_model_is_bound_and_its_shape_is_the_integration_contract(): void
    {
        $this->assertTrue(interface_exists(ResultsReadModel::class));
        $this->assertInstanceOf(ResultsReadModel::class, app(ResultsReadModel::class));
        foreach (['centralApproved', 'forDocument', 'slice', 'subjectRows'] as $method) {
            $this->assertTrue(method_exists(ResultsReadModel::class, $method), $method);
        }
        $row = new \App\Contracts\Results\ResultRow(
            enrollment_id: 1, academic_year_id: 2, branch_id: 3, study_level_id: 4, round: 'FIRST', gender: 'MALE', enrollment_type: 'REGULAR',
            is_blind: false, percentage: 71.5, exam_total: 60.0, band_code: 'GOOD', stat_outcome: 'PASSED', approval_state: 'PRELIMINARY',
            source: 'COMPUTED', updated_at: null,
        );
        $this->assertSame('PASSED', $row->stat_outcome);
        $this->assertSame(['PASSED', 'FAILED', 'ABSENT', 'ABSENT_EXCUSED', 'TRANSFERRED', 'PENDING'], \App\Contracts\Results\ResultRow::STAT_OUTCOMES);
        $this->assertSame(['PRELIMINARY', 'APPROVED'], \App\Contracts\Results\ResultRow::APPROVAL_STATES);
    }

    public function test_the_results_module_is_closed_on_a_clean_database(): void
    {
        $this->assertTrue(FeatureSwitch::isClosed('results_rollover'));
    }

    public function test_status_constants_follow_the_data_model_state_machines(): void
    {
        $this->assertSame(['NONE', 'BRANCH_READY', 'CENTRAL_APPROVED', 'ANNOUNCED'], ResultRelease::STATES);
        $this->assertSame(['SUGGESTED', 'PENDING_HQ', 'APPROVED', 'APPLIED', 'REJECTED', 'CANCELLED'], EnrollmentChangeRequest::STATUSES);
        $this->assertSame(['EXCEPTIONAL_YEAR', 'SUSPENSION', 'RESUME', 'WITHDRAWAL', 'TYPE_CHANGE'], EnrollmentChangeRequest::TYPES);
        $this->assertSame(['PLANNED', 'RUNNING', 'PAUSED', 'COMPLETED', 'COMPLETED_WITH_ERRORS', 'CANCELLED', 'REVERTED'], RolloverRun::STATUSES);
        $this->assertSame(['PENDING', 'DONE', 'ERROR', 'SKIPPED', 'REVERTED'], RolloverItem::STATUSES);
        $this->assertSame(['CLOSE', 'REOPEN'], YearClosingEvent::ACTIONS);
    }

    public function test_the_dtos_are_plain_immutable_value_objects(): void
    {
        $facts = new EnrollmentFacts(
            enrollmentId: 10, levelOrder: 2, enrollmentType: 'REGULAR', annualStatus: 'ENROLLED', isExceptionalYear: false,
            previousResults: [['academic_year_id' => 1, 'round' => 'FINAL', 'outcome' => 'REPEAT']], absence: new AbsenceFacts(unexcusedDays: 4, excusedDays: 1),
        );
        $this->assertSame(4, $facts->absence->unexcusedDays, 'M-2: absence is counted in attendance DAYS');
        $this->assertSame(1, $facts->absence->excusedDays);

        $outcome = new YearOutcome(outcome: 'REPEAT', reasons: ['NOT_ELIGIBLE_ABSENCE'], roundAssignments: [], consecutiveFails: 2);
        $this->assertSame(2, $outcome->consecutiveFails);

        $incomplete = new Incomplete(enrollmentId: 10, missingSubjects: [3, 4]);
        $report = new ComputeReport(computed: [10 => 'PROMOTED'], incomplete: [$incomplete]);
        $this->assertSame([['enrollment_id' => 10, 'missing_subjects' => [3, 4]]], $report->incompleteAsArray());
        $this->assertTrue((new ReflectionClass($facts))->isReadOnly());
        $this->assertTrue((new ReflectionClass($outcome))->isReadOnly());
    }

    public function test_the_005_routes_group_exists_behind_the_module_switch(): void
    {
        $source = file_get_contents(base_path('routes/api.php'));
        $this->assertStringContainsString("module.closed:results_rollover", $source);
    }

    public function test_deletion_guard_rows_cover_the_enrollment_dependants(): void
    {
        $blockers = collect(config('deletion_guard.entities.student_enrollments.blockers'))->keyBy('table');
        foreach (['enrollment_results', 'subject_results', 'appeals'] as $table) {
            $this->assertSame('enrollment_id', $blockers[$table]['fk'], $table);
        }
        $this->assertSame('source_enrollment_id', $blockers['rollover_items']['fk']);
    }
}
