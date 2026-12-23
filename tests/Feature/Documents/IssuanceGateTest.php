<?php

namespace Tests\Feature\Documents;

use App\Exceptions\Results\GateDenied;
use App\Services\Results\ResultGate;
use Illuminate\Support\Facades\DB;

/** T030: every precondition is checked before a serial is consumed (SC-003); approval is asked of 005 only. */
class IssuanceGateTest extends PassFormTestCase
{
    private function assertNothingConsumed(): void
    {
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_before_central_approval_it_is_refused_with_arabic_reason_and_no_serial(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->results->approved = []; // the release is not centrally approved
        $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e));
        $r->assertStatus(422)->assertJson(['success' => false, 'gate' => 'RESULTS_NOT_APPROVED']);
        $this->assertStringContainsString('الاعتماد المركزي', $r->json('message'));
        $this->assertNothingConsumed();
    }

    /** An approved second round holds no result of a student who passed the first: refused before a serial, also by the preflight. */
    public function test_a_round_without_a_result_of_the_student_is_refused_without_a_serial(): void
    {
        $this->openModule();
        $this->fillSignatories(['transfer_transcript']);
        $e = $this->approvedEnrollment();
        $this->results->approved[] = $e->id . '|SECOND';
        $body = $this->body($e, 'TRANSFER_TRANSCRIPT', ['round' => 'SECOND']);
        $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $body);
        $r->assertStatus(422)->assertJson(['gate' => 'NO_RESULT_IN_ROUND']);
        $this->assertStringContainsString('الدور الثاني', $r->json('message'));
        $this->postJson('/api/v1/documents/preflight', $body)->assertJson(['data' => ['allowed' => false]]);
        $this->assertNothingConsumed();
    }

    public function test_the_result_gate_is_the_only_approval_check_and_is_asked_first(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->mock(ResultGate::class)->shouldReceive('assert')->once()->with($e->branch_id, $e->academic_year_id, 'FIRST', ResultGate::OFFICIAL_DOCUMENTS)->andThrow(GateDenied::for(ResultGate::OFFICIAL_DOCUMENTS, 'BRANCH_READY', 'CENTRAL_APPROVED'));
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJson(['gate' => 'RESULTS_NOT_APPROVED']);
        $this->assertNothingConsumed();
    }

    public function test_missing_signatory_blocks_without_a_serial(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')->update(['custom_name_override' => '']);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJson(['gate' => 'SIGNATORY_MISSING']);
        $this->assertNothingConsumed();
    }

    public function test_other_branch_student_no_template_and_not_enrolled(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer($this->branchB))->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJsonValidationErrors('student_id');

        $loose = $this->enrollStudent($this->branchA);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', ['document_type' => 'TRANSFER_PASS_FORM', 'student_id' => $loose->id])
            ->assertStatus(422)->assertJson(['gate' => 'NOT_ENROLLED']);

        DB::table('document_templates')->update(['status' => 'RETIRED']);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJson(['gate' => 'NO_TEMPLATE']);
        $this->assertNothingConsumed();
    }

    public function test_preflight_reports_reasons_without_consuming_a_serial(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/preflight', $this->body($e))
            ->assertOk()->assertJsonPath('data.allowed', true)->assertJsonPath('data.reasons', []);
        $this->results->approved = [];
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/preflight', $this->body($e))
            ->assertOk()->assertJsonPath('data.allowed', false)->assertJsonPath('data.reasons.0.gate', 'RESULTS_NOT_APPROVED');
        $this->assertNothingConsumed();
    }
}
