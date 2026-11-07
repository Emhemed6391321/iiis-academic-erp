<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * US2 / FR-005..007, SC-002: the server is the authoritative gate whatever the UI does.
 */
class RegistrationServerValidationTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    private function submit(array $payload)
    {
        return $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload);
    }

    public function test_a_complete_registration_is_enrolled_with_a_number(): void
    {
        $this->submit($this->registrationPayload([], $this->branchA->id))
            ->assertCreated()->assertJsonPath('student.academic_status', 'ENROLLED_ACTIVE');

        $this->assertNotNull(Student::where('national_id', '119912340001')->value('academic_number'));
    }

    public function test_each_incomplete_step_is_refused_with_errors_grouped_by_step(): void
    {
        $cases = [
            1 => ['first_name', ['first_name' => '']],
            2 => ['department_id', ['department_id' => null]],
            4 => ['health_status', ['health_status' => '']],
        ];

        foreach ($cases as $step => [$field, $override]) {
            $res = $this->submit($this->registrationPayload($override, $this->branchA->id))
                ->assertStatus(422)->assertJsonValidationErrors([$field]);
            $res->assertJsonStructure(['errors_by_step' => [(string) $step]]);
        }

        $this->assertSame(0, Student::where('national_id', '119912340001')->count());
    }

    public function test_phone_missing_is_reported_under_step_two(): void
    {
        $this->submit($this->registrationPayload(['guardian_phone' => ''], $this->branchA->id))
            ->assertStatus(422)->assertJsonValidationErrors(['guardian_phone'])
            ->assertJsonStructure(['errors_by_step' => ['2']]);
    }

    public function test_missing_mandatory_document_creates_no_student_no_number_and_is_logged(): void
    {
        $payload = $this->registrationPayload([], $this->branchA->id);
        array_pop($payload['attached_documents']);
        $before = Student::withoutGlobalScopes()->count();

        $this->submit($payload)->assertStatus(422)
            ->assertJsonPath('code', 'MISSING_DOCUMENTS')
            ->assertJsonStructure(['missing_documents', 'errors_by_step' => ['5']]);

        $this->assertSame($before, Student::withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'STUDENT_CREATION_BLOCKED')->count());
    }

    /**
     * R-2 (client decision): the mother's name stays mandatory but the THREE-WORD rule is removed. This test used to
     * assert that "فاطمة محمد" was refused; it now asserts the decided behaviour (see MotherNameRuleTest).
     */
    public function test_mother_name_is_mandatory_and_has_no_word_count_r2(): void
    {
        $this->submit($this->registrationPayload(['mother_name' => ''], $this->branchA->id))
            ->assertStatus(422)->assertJsonValidationErrors(['mother_name']);

        $this->submit($this->registrationPayload(['mother_name' => 'فاطمة محمد'], $this->branchA->id))->assertCreated();
    }

    public function test_requirements_changed_after_a_draft_save_are_applied_at_submit(): void
    {
        $payload = $this->registrationPayload([], $this->branchA->id);
        $this->submit($payload)->assertCreated();   // sanity: passes under the defaults

        $req = $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-requirements')->json('requirements');
        $req['documents'] = collect($req['documents'])->map(function ($d) {
            if ($d['type'] === 'HEALTH_CERT') {
                $d['required'] = true;
            }

            return $d;
        })->all();
        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $req, 'reason' => 'الصحية صارت إلزامية'])->assertOk();

        $second = $this->registrationPayload([], $this->branchA->id, '119912340002');
        $second['attached_documents'] = array_values(array_filter($second['attached_documents'], fn ($d) => $d['type'] !== 'HEALTH_CERT'));
        $this->submit($second)->assertStatus(422)->assertJsonPath('code', 'MISSING_DOCUMENTS');
    }

    public function test_blind_student_without_a_medical_report_is_refused_with_its_own_code(): void
    {
        $payload = $this->registrationPayload(['has_disability' => true, 'disability_type' => 'بصرية / كف بصر'], $this->branchA->id);
        $payload['attached_documents'] = array_values(array_filter($payload['attached_documents'], fn ($d) => $d['type'] !== 'DISABILITY_MEDICAL_REP'));

        $this->submit($payload)->assertStatus(422)->assertJsonPath('code', 'BLIND_REPORT_REQUIRED');
    }

    public function test_non_libyan_is_routed_to_the_exceptional_path(): void
    {
        $payload = $this->registrationPayload([
            'nationality_category' => 'OTHER', 'national_id' => null, 'passport_number' => 'AB123456', 'nationality' => 'مصري',
        ], $this->branchA->id);

        // FR-015/016: a non-Libyan registration is routed to the exceptional path; POST /students saves nothing.
        $this->submit($payload)->assertStatus(409)->assertJsonPath('reasons.0.type', 'NON_LIBYAN_REGISTRATION');
        $this->assertSame(0, Student::where('passport_number', 'AB123456')->count());
    }
}
