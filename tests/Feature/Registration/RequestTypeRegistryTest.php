<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Services\AdminRequests\DecisionIssuer;
use App\Services\AdminRequests\RequestTypeRegistry;
use App\Services\AdministrativeRequestService;
use Illuminate\Support\Facades\DB;

/** T020-T022 support: registry contents, DecisionIssuer, strictest-decider rule, audit events (T004). */
class RequestTypeRegistryTest extends RegistrationTestCase
{
    public function test_registry_lists_all_types_with_their_decide_permissions(): void
    {
        $r = app(RequestTypeRegistry::class);
        foreach (['AGE_EXCEPTION', 'GRADE_LEVEL_ENROLLMENT', 'LATE_REGISTRATION', 'NON_LIBYAN_REGISTRATION', 'LEGACY_REGISTRATION_REVIEW',
            'CORE_DATA_CHANGE', 'ENROLLMENT_TYPE_CHANGE', 'ENROLLMENT_STATUS_CHANGE', 'TRANSFER', 'EXCEPTIONAL_YEAR', 'DECISION_CORRECTION',
            'GRADE_UNLOCK', 'RESULTS_APPROVAL'] as $t) {
            $this->assertTrue($r->has($t), $t);
        }
        $this->assertSame('admin_requests.decide.age_exception', $r->decidePermission('AGE_EXCEPTION'));
        $this->assertSame('admin_requests.decide.transfer', $r->decidePermission('TRANSFER'));
        $this->assertSame('marks.unlock_decide', $r->decidePermission('GRADE_UNLOCK'));
        $this->assertSame('results.approve_release', $r->decidePermission('RESULTS_APPROVAL'));
        $this->assertFalse($r->get('GRADE_UNLOCK')['enabled_in_ui']);
        $this->assertFalse($r->get('RESULTS_APPROVAL')['enabled_in_ui']);
        $this->assertTrue($r->get('TRANSFER')['workflow_managed']);
        $this->assertFalse($r->has('NOPE'));
    }

    public function test_registry_boots_without_the_004_005_permissions_existing(): void
    {
        // marks.unlock_decide is created by feature 004 (T013) since 2.9.0 and results.approve_release by feature 005 (T016) since 2.10.0;
        // the registry never needs them to exist at boot, so it still boots when they are removed.
        $this->assertSame(1, DB::table('permissions')->whereIn('code', ['results.approve_release'])->count());
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->whereIn('code', ['results.approve_release', 'marks.unlock_decide'])->pluck('id'))->delete();
        DB::table('permissions')->whereIn('code', ['results.approve_release', 'marks.unlock_decide'])->delete();
        $this->assertSame(0, DB::table('permissions')->whereIn('code', ['results.approve_release', 'marks.unlock_decide'])->count());
        $this->assertNotEmpty(app(RequestTypeRegistry::class)->all());
        // handlers resolve for the types usable today
        $this->assertNotNull(app(RequestTypeRegistry::class)->handler('GRADE_UNLOCK'));
        $this->assertNotNull(app(RequestTypeRegistry::class)->handler('TRANSFER'));
    }

    public function test_decision_issuer_inserts_a_decided_workflow_managed_row_once_per_source(): void
    {
        $this->actingAs($this->gm);
        $student = $this->studentA;
        $issuer = app(DecisionIssuer::class);

        $d1 = $issuer->issue('TRANSFER', ['type' => 'student_transfers', 'id' => 55, 'student' => $student, 'summary' => 'من فرع إلى فرع'], 'APPROVED', $this->gm, 'تمت الموافقة');
        $d2 = $issuer->issue('TRANSFER', ['type' => 'student_transfers', 'id' => 55, 'student' => $student, 'summary' => 'x'], 'APPROVED', $this->gm, 'تكرار');

        $this->assertSame($d1->id, $d2->id, 'unique per source');
        $req = AdministrativeRequest::withoutGlobalScopes()->find($d1->request_id);
        $this->assertTrue((bool) $req->workflow_managed);
        $this->assertSame('APPROVED', $req->status);
        $this->assertSame('student_transfers', $req->source_type);
        $this->assertSame(55, (int) $req->source_id);
        $this->assertSame($student->id, (int) $req->student_id);
        $this->assertSame($student->branch_id, (int) $req->branch_id);
        $this->assertMatchesRegularExpression('/^REQ-\d{4}-\d{6}$/', $req->request_no);
        $this->assertMatchesRegularExpression('/^AD-\d{4}-\d{6}$/', $d1->decision_number);
        $this->assertSame(1, DB::table('administrative_decisions')->count());
    }

    public function test_decision_issuer_rolls_back_with_the_callers_transaction(): void
    {
        $this->actingAs($this->gm);
        DB::beginTransaction();
        app(DecisionIssuer::class)->issue('TRANSFER', ['type' => 'student_transfers', 'id' => 56, 'student' => $this->studentA, 'summary' => 's'], 'REJECTED', $this->gm, 'رفض');
        DB::rollBack();
        $this->assertSame(0, DB::table('administrative_decisions')->count());
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->count());
    }

    public function test_can_decide_uses_the_strictest_decider_for_every_reason(): void
    {
        $req = $this->makePendingRequest($this->branchA, 'GRADE_LEVEL_ENROLLMENT', '9991000001');
        $req->forceFill(['reasons' => ['GRADE_LEVEL_ENROLLMENT', 'AGE_EXCEPTION']])->save();
        $single = $this->makePendingRequest($this->branchA, 'GRADE_LEVEL_ENROLLMENT', '9991000002');

        // director holds decide.grade_level but not age_exception (and is not DIR_GEN)
        $this->assertTrue(AdministrativeRequestService::canDecide($single, $this->director));
        $this->assertFalse(AdministrativeRequestService::canDecide($req->fresh(), $this->director));
        // GM holds everything
        $this->assertTrue(AdministrativeRequestService::canDecide($req->fresh(), $this->gm));
        // a branch manager never decides
        $this->assertFalse(AdministrativeRequestService::canDecide($single, $this->managerA));
    }

    public function test_the_eight_new_audit_event_types_are_defined_with_their_required_fields(): void
    {
        $events = config('audit.events');
        foreach (['STUDENT_REGISTERED', 'REGISTRATION_ROUTED_EXCEPTIONAL', 'STUDENT_CREATION_BLOCKED', 'REGISTRATION_REQUIREMENTS_CHANGED',
            'CORE_DATA_CHANGED', 'ADMIN_REQUEST_SUBMITTED', 'ADMIN_DECISION_ISSUED', 'DEADLINE_ALERT_SENT'] as $e) {
            $this->assertContains($e, $events, $e);
        }
        $this->assertContains('CORE_DATA_CHANGED', config('audit.reason_required_events'));
        $this->assertContains('CORE_DATA_CHANGED', config('audit.approver_required_events'));
        $this->assertContains('CORE_DATA_CHANGED', config('audit.request_no_required_events'));
        $this->assertContains('ADMIN_DECISION_ISSUED', config('audit.approver_required_events'));
        $this->assertContains('ADMIN_DECISION_ISSUED', config('audit.request_no_required_events'));
        $this->assertContains('REGISTRATION_REQUIREMENTS_CHANGED', config('audit.reason_required_events'));

        $this->expectException(\InvalidArgumentException::class);
        (new \App\Services\Audit\AuditRecord('ADMIN_DECISION_ISSUED'))->validate();
    }

    public function test_decide_writes_a_ledger_row_with_request_no_and_approver(): void
    {
        $this->actingAs($this->gm);
        $req = $this->makePendingRequest($this->branchA, 'GRADE_LEVEL_ENROLLMENT', '9991000003');
        app(AdministrativeRequestService::class)->decide($req, $this->gm, 'APPROVED', 'موافقة');

        $row = DB::table('system_audit_trails')->where('event_type', 'ADMIN_DECISION_ISSUED')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->gm->id, (int) $row->approver_id);
        $this->assertNotEmpty($row->request_no);
        $this->assertSame($this->branchA->id, (int) $row->branch_id);
        $this->assertTrue(app(\App\Services\Audit\AuditLedger::class)->verify()->intact);
        $this->assertInstanceOf(Student::class, $this->studentA);
    }

    public function test_submit_writes_request_no_and_a_ledger_row(): void
    {
        $this->actingAs($this->managerA);
        $r = app(AdministrativeRequestService::class)->submit([
            'request_type' => 'GRADE_LEVEL_ENROLLMENT', 'subject_name' => 'مقدم', 'national_id' => '9992000001', 'justification' => 'سبب كافٍ للطلب',
        ], $this->branchA->id, $this->managerA);

        $this->assertMatchesRegularExpression('/^REQ-\d{4}-\d{6}$/', $r->request_no);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ADMIN_REQUEST_SUBMITTED')->where('request_no', $r->request_no)->count());
    }
}
