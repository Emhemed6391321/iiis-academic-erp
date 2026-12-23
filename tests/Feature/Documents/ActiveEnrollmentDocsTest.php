<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\StudentBehavior;
use Illuminate\Support\Facades\DB;

/** T058 (US5): the conduct certificate and the student ID letter need an active enrollment, not approved results (R9). */
class ActiveEnrollmentDocsTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['conduct_cert', 'student_id_letter']);
        $this->openModule();
    }

    public function test_both_issue_for_an_active_enrollment_without_any_approved_result(): void
    {
        $e = $this->approvedEnrollment();
        $this->results->approved = []; // nothing is centrally approved
        foreach (['CONDUCT_CERTIFICATE' => 'CCT-', 'STUDENT_ID_LETTER' => 'SIL-'] as $code => $prefix) {
            $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(201);
            $this->assertStringStartsWith($prefix, $r->json('data.serial_label'));
            $this->assertSame('VALID', $r->json('data.status'));
        }
    }

    public function test_each_gets_a_serial_and_a_qr_in_the_same_registry(): void
    {
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'STUDENT_ID_LETTER'))->json('data.id');
        $doc = IssuedDocument::withoutGlobalScopes()->find($id);
        $this->assertNotEmpty($doc->document_uuid);
        $html = $this->archivedBytes($doc);
        $this->assertStringContainsString('data-qr="verify"', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString($e->student->full_name, $html);
        $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk()->assertJsonPath('data.is_valid', true);
    }

    public function test_a_voided_or_withdrawn_enrollment_is_refused(): void
    {
        $e = $this->approvedEnrollment();
        DB::table('student_enrollments')->where('id', $e->id)->update(['annual_status' => 'WITHDRAWN']);
        foreach (['CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER'] as $code) {
            $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(422)->assertJson(['gate' => 'NOT_ENROLLED']);
        }

        DB::table('student_enrollments')->where('id', $e->id)->update(['annual_status' => 'ENROLLED', 'voided_at' => now()]);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'STUDENT_ID_LETTER'))->assertStatus(422)->assertJson(['gate' => 'NOT_ENROLLED']);
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_a_suspended_student_gets_neither_letter(): void
    {
        $e = $this->approvedEnrollment();
        DB::table('students')->where('id', $e->student_id)->update(['academic_status' => 'SUSPENDED']);
        foreach (['CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER'] as $code) {
            $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(422)->assertJson(['gate' => 'NOT_ENROLLED']);
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_a_student_without_any_enrollment_is_refused(): void
    {
        $loose = $this->enrollStudent($this->branchA);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', ['document_type' => 'CONDUCT_CERTIFICATE', 'student_id' => $loose->id])
            ->assertStatus(422)->assertJson(['gate' => 'NOT_ENROLLED']);
    }

    public function test_a_severe_violation_blocks_the_conduct_certificate_only(): void
    {
        $e = $this->approvedEnrollment();
        StudentBehavior::create(['student_id' => $e->student_id, 'violation_type' => 'مخالفة اختبارية', 'warning_level' => 'LEVEL_3', 'violation_date' => '2026-10-01']);
        $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'CONDUCT_CERTIFICATE'))->assertStatus(422);
        $this->assertSame('CONDUCT_RECORD', $r->json('gate'));
        $this->assertSame(0, DB::table('issued_documents')->count());
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'STUDENT_ID_LETTER'))->assertStatus(201);
        // a minor warning does not block
        $e2 = $this->approvedEnrollment();
        StudentBehavior::create(['student_id' => $e2->student_id, 'violation_type' => 'تنبيه', 'warning_level' => 'LEVEL_1', 'violation_date' => '2026-10-01']);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e2, 'CONDUCT_CERTIFICATE'))->assertStatus(201);
    }

    public function test_other_branch_student_is_refused(): void
    {
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer($this->branchB))->postJson('/api/v1/documents/issue', $this->body($e, 'CONDUCT_CERTIFICATE'))->assertStatus(422)->assertJsonValidationErrors('student_id');
    }
}
