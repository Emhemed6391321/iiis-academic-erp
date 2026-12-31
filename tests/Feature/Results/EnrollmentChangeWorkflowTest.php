<?php

namespace Tests\Feature\Results;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * T062: submit -> PENDING_HQ -> decide (AD- number, still no effect) -> apply (the only effect, approval consumed once); decision
 * permission per type; the numbers of several decisions are unique.
 */
class EnrollmentChangeWorkflowTest extends EnrollmentChangeTestCase
{
    /** @return array<string, array{0: string, 1: StudentEnrollment, 2: array<string, mixed>}> one prepared case per type */
    private function cases(): array
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $suspended = $this->fresh();
        app(\App\Services\Academic\EnrollmentLedger::class)->changeStatus($suspended, 'SUSPENDED', 'إيقاف سابق للاختبار');

        return [
            'EXCEPTIONAL_YEAR' => ['EXCEPTIONAL_YEAR', $this->failedTwice(), []],
            'SUSPENSION' => ['SUSPENSION', $this->fresh(), []],
            'RESUME' => ['RESUME', $suspended, []],
            'WITHDRAWAL' => ['WITHDRAWAL', $this->fresh(), []],
            'TYPE_CHANGE' => ['TYPE_CHANGE', $this->fresh(), ['target_type' => 'INTISAB', 'age_exception_note' => 'استثناء بعد دراسة الحالة']],
        ];
    }

    public function test_submit_then_decide_change_nothing_and_apply_is_the_only_effect_for_every_type(): void
    {
        foreach ($this->cases() as $key => [$type, $enrollment, $extra]) {
            $tables = ['students', 'student_enrollments', 'enrollment_status_changes'];
            $before = Fingerprint::take($tables);

            $id = (int) $this->submit($type, $enrollment, $extra)->assertStatus(201)->json('data.id');
            $this->assertSame('PENDING_HQ', $this->change($id)->status, $key);
            $this->assertSame($before, Fingerprint::take($tables), "{$key}: submit must not touch enrollments");

            $res = $this->decideChange($id)->assertOk();
            $this->assertSame('APPROVED', $this->change($id)->status, $key);
            $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', (string) $res->json('data.decision_number'), $key);
            $this->assertSame($before, Fingerprint::take($tables), "{$key}: an approval alone has no effect (FR-025)");

            $this->applyChange($id)->assertOk();
            $this->assertSame('APPLIED', $this->change($id)->status, $key);
            $this->assertNotSame($before, Fingerprint::take($tables), "{$key}: apply is the step with the effect");
        }
    }

    public function test_the_approval_is_consumed_once_and_a_second_apply_is_refused(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $e = $this->fresh();
        $id = $this->approved('SUSPENSION', $e);

        $this->applyChange($id)->assertOk();
        $request = AdministrativeRequest::withoutGlobalScopes()->findOrFail($this->change($id)->administrative_request_id);
        $this->assertNotNull($request->consumed_at, 'approval consumed on apply');

        $this->applyChange($id)->assertStatus(409);
        $this->assertSame('SUSPENDED', $e->fresh()->annual_status);
        $this->assertSame(1, \App\Models\EnrollmentStatusChange::where('enrollment_id', $e->id)->count(), 'one status change only');
    }

    public function test_a_rejected_request_never_takes_effect_and_frees_the_open_slot(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $e = $this->fresh();
        $before = Fingerprint::take(['student_enrollments']);
        $id = (int) $this->submit('WITHDRAWAL', $e)->assertStatus(201)->json('data.id');

        $this->decideChange($id, 'REJECTED', null, null)->assertStatus(422); // a rejection needs its reason
        $this->decideChange($id, 'REJECTED', null, 'الأسباب المقدمة غير كافية')->assertOk();
        $this->assertSame('REJECTED', $this->change($id)->status);
        $this->assertNull($this->change($id)->open_key);
        $this->applyChange($id)->assertStatus(409);
        $this->assertSame($before, Fingerprint::take(['student_enrollments']));

        $this->submit('WITHDRAWAL', $e)->assertStatus(201); // a new request is allowed after a rejection
    }

    public function test_each_type_needs_its_own_decision_permission(): void
    {
        foreach (['SUSPENSION', 'RESUME', 'WITHDRAWAL', 'TYPE_CHANGE'] as $type) {
            $this->assertSame('enrollment_changes.decide', app(\App\Services\AdminRequests\RequestTypeRegistry::class)->decidePermission(\App\Services\Enrollment\EnrollmentChangeService::REQUEST_TYPE[$type]), $type);
        }
        $this->assertSame('admin_requests.decide.exceptional_year', app(\App\Services\AdminRequests\RequestTypeRegistry::class)->decidePermission('EXCEPTIONAL_YEAR'));

        Carbon::setTestNow($this->yearStart()->addDays(5));
        $suspension = (int) $this->submit('SUSPENSION', $this->fresh())->assertStatus(201)->json('data.id');
        $exceptional = (int) $this->submit('EXCEPTIONAL_YEAR', $this->failedTwice())->assertStatus(201)->json('data.id');

        $changesOnly = $this->central(['enrollment_changes.decide']);
        $exceptionalOnly = $this->central(['admin_requests.decide.exceptional_year']);
        $this->decideChange($exceptional, 'APPROVED', $changesOnly)->assertForbidden();
        $this->decideChange($suspension, 'APPROVED', $exceptionalOnly)->assertForbidden();
        $this->assertSame('PENDING_HQ', $this->change($exceptional)->status);

        $this->decideChange($suspension, 'APPROVED', $changesOnly)->assertOk();
        $this->decideChange($exceptional, 'APPROVED', $exceptionalOnly)->assertOk();
    }

    public function test_a_branch_user_cannot_decide_even_with_the_permission(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $id = (int) $this->submit('SUSPENSION', $this->fresh())->assertStatus(201)->json('data.id');
        $branchDecider = $this->userWithPermissions(['enrollment_changes.decide'], $this->branchA);

        $this->decideChange($id, 'APPROVED', $branchDecider)->assertForbidden();
        $this->assertSame('PENDING_HQ', $this->change($id)->status);
    }

    public function test_decision_numbers_are_unique_across_several_decisions(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $ids = [];
        foreach (range(1, 4) as $i) {
            $ids[] = (int) $this->submit('WITHDRAWAL', $this->fresh())->assertStatus(201)->json('data.id');
        }
        $numbers = [];
        foreach ($ids as $id) {
            $numbers[] = (string) $this->decideChange($id)->assertOk()->json('data.decision_number');
        }

        $this->assertCount(4, array_unique($numbers));
        $this->assertSame(4, AdministrativeDecision::where('decision_type', 'FILE_WITHDRAWAL')->count());
    }

    public function test_the_decision_taken_from_the_generic_requests_screen_updates_the_domain_row_too(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $id = (int) $this->submit('WITHDRAWAL', $this->fresh())->assertStatus(201)->json('data.id');
        $request = AdministrativeRequest::withoutGlobalScopes()->findOrFail($this->change($id)->administrative_request_id);

        app(\App\Services\AdministrativeRequestService::class)->decide($request, $this->superAdmin(), 'APPROVED', 'قرار من شاشة الطلبات العامة');

        $this->assertSame('APPROVED', $this->change($id)->status, 'the handler mirrors the decision');
    }

    public function test_data_safety_grades_marks_and_old_enrollment_rows_never_change_through_any_type(): void
    {
        $cases = $this->cases();
        $guarded = ['grade_batches', 'student_grades', 'marks', 'mark_sheets', 'enrollment_results', 'subject_results'];
        $before = Fingerprint::take($guarded);
        $oldRows = [];
        foreach ($cases as $key => [$type, $enrollment]) {
            $oldRows[$key] = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id)->only(['student_id', 'academic_year_id', 'study_year_id', 'branch_id', 'enrollment_type', 'previous_enrollment_id', 'voided_at']);
        }
        $studentsBefore = Fingerprint::take(['students']);

        foreach ($cases as $key => [$type, $enrollment, $extra]) {
            $this->applyChange($this->approved($type, $enrollment, $extra))->assertOk();
        }

        $this->assertSame($before, Fingerprint::take($guarded), 'grades, marks and results are untouched');
        foreach ($cases as $key => [$type, $enrollment]) {
            $now = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
            $this->assertSame($oldRows[$key], $now->only(array_keys($oldRows[$key])), "{$key}: identity of the old row is immutable");
            $this->assertNull($now->voided_at, "{$key}: nothing is voided or deleted");
        }
        $this->assertSame(count($cases), StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_map(fn ($c) => $c[1]->id, $cases))->count());
        $this->assertSame(['students'], array_keys($studentsBefore));
    }

    public function test_suspension_leaves_the_students_table_and_withdrawal_marks_the_student(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $a = $this->fresh();
        $b = $this->fresh();
        $before = Fingerprint::take(['students']);

        $this->applyChange($this->approved('SUSPENSION', $a))->assertOk();
        $this->assertSame($before, Fingerprint::take(['students']), 'a suspension lives in the enrollment ledger only');

        $this->applyChange($this->approved('WITHDRAWAL', $b))->assertOk();
        $this->assertSame('DISCONTINUED', DB::table('students')->where('id', $b->student_id)->value('academic_status'), 'a withdrawal is also the student\'s own status');
    }

    public function test_the_audit_trail_records_request_decision_and_application(): void
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $id = $this->approved('WITHDRAWAL', $this->fresh());
        $this->applyChange($id)->assertOk();

        foreach (['ENROLLMENT_CHANGE_REQUESTED', 'ENROLLMENT_CHANGE_APPROVED', 'ENROLLMENT_CHANGE_APPLIED'] as $event) {
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('system_audit_trails')->where('event_type', $event)->where('entity_id', $id)->count(), $event);
        }
    }
}
