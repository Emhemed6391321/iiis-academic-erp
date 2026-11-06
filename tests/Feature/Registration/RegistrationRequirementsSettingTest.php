<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use App\Services\AdminSettingsService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * US2 / FR-011..014: the mandatory fields and documents are data in administrative_settings,
 * read by the resolver for the UI and by the server on submit.
 */
class RegistrationRequirementsSettingTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    private function requirements(): array
    {
        return $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-requirements')
            ->assertOk()->json('requirements');
    }

    private function resolve(array $ctx, $user = null): array
    {
        return $this->actingAs($user ?? $this->managerA)->postJson('/api/v1/students/registration-requirements/resolve', $ctx)
            ->assertOk()->json();
    }

    private function fieldKeys(array $resolved, bool $requiredOnly = true): array
    {
        return collect($resolved['fields'])->when($requiredOnly, fn ($c) => $c->where('required', true))->pluck('key')->all();
    }

    private function docTypes(array $resolved, bool $requiredOnly = true): array
    {
        return collect($resolved['documents'])->when($requiredOnly, fn ($c) => $c->where('required', true))->pluck('type')->sort()->values()->all();
    }

    public function test_seeded_defaults_match_fr013_and_fr014(): void
    {
        $r = $this->resolve(['nationality_category' => 'LIBYAN']);
        $required = $this->fieldKeys($r);

        foreach (['first_name', 'father_name', 'grandfather_name', 'family_name', 'mother_name', 'national_id', 'birth_date',
            'gender', 'nationality', 'birth_place', 'department_id', 'study_type', 'current_study_year_id', 'health_status',
            'phone', 'guardian_phone'] as $key) {
            $this->assertContains($key, $required, "{$key} must be mandatory by default");
        }
        // C-4: both phones are seeded as required (client decision), not optional.
        $phone = collect($r['fields'])->firstWhere('key', 'phone');
        $this->assertTrue($phone['required']);
        $this->assertSame(2, collect($r['fields'])->firstWhere('key', 'phone')['step']);

        $this->assertSame(['BASIC_EDUCATION_CERT', 'BIRTH_CERT'], $this->docTypes($r));
    }

    public function test_documents_change_with_the_student_category(): void
    {
        $other = $this->resolve(['nationality_category' => 'OTHER']);
        $this->assertSame(['BASIC_EDUCATION_CERT', 'FOREIGN_BIRTH_CERT', 'PASSPORT_COPY', 'RESIDENCE_PERMIT'], $this->docTypes($other));
        $this->assertContains('passport_number', $this->fieldKeys($other));
        $this->assertNotContains('national_id', $this->fieldKeys($other));

        $noId = $this->resolve(['nationality_category' => 'LIBYAN_NO_NATIONAL_ID']);
        $this->assertContains('administrative_number', $this->fieldKeys($noId));
        $this->assertNotContains('passport_number', $this->fieldKeys($noId));

        // C-5 / studied abroad: the equivalency certificate replaces the basic-education certificate.
        $abroad = $this->resolve(['nationality_category' => 'LIBYAN', 'studied_abroad' => true]);
        $this->assertContains('EQUIVALENCY_CERT', $this->docTypes($abroad));
        $this->assertNotContains('BASIC_EDUCATION_CERT', $this->docTypes($abroad));

        $blind = $this->resolve(['nationality_category' => 'LIBYAN', 'has_disability' => true, 'disability_type' => 'بصرية / كف بصر']);
        $this->assertContains('DISABILITY_MEDICAL_REP', $this->docTypes($blind));

        $notBlind = $this->resolve(['nationality_category' => 'LIBYAN', 'has_disability' => true, 'disability_type' => 'سمعية / نطقية']);
        $this->assertNotContains('DISABILITY_MEDICAL_REP', $this->docTypes($notBlind));
    }

    public function test_registration_without_phones_is_refused_by_the_server(): void
    {
        $payload = $this->registrationPayload(['phone' => '', 'guardian_phone' => ''], $this->branchA->id);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['phone', 'guardian_phone']);
    }

    public function test_admin_edit_changes_both_resolve_and_server_validation(): void
    {
        $req = $this->requirements();
        $req['fields'] = collect($req['fields'])->map(function ($f) {
            if ($f['key'] === 'phone') {
                $f['required'] = false;
            }
            if ($f['key'] === 'address') {
                $f['required'] = true;
            }

            return $f;
        })->all();
        if (! collect($req['fields'])->contains('key', 'address')) {
            $req['fields'][] = ['key' => 'address', 'step' => 1, 'required' => true];
        }

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $req, 'reason' => 'تعديل تجريبي للمتطلبات'])
            ->assertOk();

        $r = $this->resolve(['nationality_category' => 'LIBYAN']);
        $this->assertNotContains('phone', $this->fieldKeys($r));
        $this->assertContains('address', $this->fieldKeys($r));

        // Server: phone is optional now, address is mandatory now.
        $payload = $this->registrationPayload(['phone' => ''], $this->branchA->id);
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['address'])->assertJsonMissingValidationErrors(['phone']);

        $payload['address'] = 'طرابلس';
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)->assertCreated();
    }

    public function test_unknown_field_document_or_flag_is_rejected(): void
    {
        $base = $this->requirements();

        $badField = $base;
        $badField['fields'][] = ['key' => 'not_a_column', 'step' => 1, 'required' => true];
        $badDoc = $base;
        $badDoc['documents'][] = ['type' => 'NOPE', 'required' => true];
        $badFlag = $base;
        $badFlag['documents'][] = ['type' => 'OTHER', 'required' => true, 'when' => ['moon_phase' => ['full']]];

        foreach ([$badField, $badDoc, $badFlag] as $bad) {
            $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $bad, 'reason' => 'سبب كافٍ للتعديل'])
                ->assertStatus(422);
        }
    }

    public function test_a_category_left_without_an_identity_key_is_rejected(): void
    {
        $req = $this->requirements();
        $req['fields'] = collect($req['fields'])->map(function ($f) {
            if ($f['key'] === 'passport_number') {
                $f['required'] = false;
            }

            return $f;
        })->all();

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $req, 'reason' => 'سبب كافٍ للتعديل'])
            ->assertStatus(422);
    }

    public function test_changes_are_ledgered_with_old_new_and_a_reason_of_five_chars(): void
    {
        $req = $this->requirements();
        $changed = $req;
        $changed['documents'] = collect($req['documents'])->map(function ($d) {
            if ($d['type'] === 'HEALTH_CERT') {
                $d['required'] = true;
            }

            return $d;
        })->all();

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $changed, 'reason' => 'قصير'])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'REGISTRATION_REQUIREMENTS_CHANGED')->count());

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $changed, 'reason' => 'الشهادة الصحية صارت إلزامية'])
            ->assertOk();

        $row = DB::table('system_audit_trails')->where('event_type', 'REGISTRATION_REQUIREMENTS_CHANGED')->first();
        $this->assertNotNull($row);
        $this->assertSame('الشهادة الصحية صارت إلزامية', $row->reason);
        $this->assertNotNull($row->old_values);
        $this->assertNotNull($row->new_values);
        $this->assertSame($this->gm->id, (int) $row->user_id);
    }

    public function test_core_fields_get_and_put(): void
    {
        $get = $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-core-fields')->assertOk()->json('fields');
        $this->assertContains('birth_date', $get);

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-core-fields', ['fields' => ['birth_date', 'first_name'], 'reason' => 'تقليص الحقول الأساسية'])
            ->assertOk();
        $this->assertSame(['birth_date', 'first_name'], $this->actingAs($this->gm)->getJson('/api/v1/settings/registration-core-fields')->json('fields'));

        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-core-fields', ['fields' => ['password'], 'reason' => 'حقل غير مسموح'])
            ->assertStatus(422);
    }

    public function test_settings_are_not_editable_without_the_manage_permission(): void
    {
        $this->actingAs($this->managerA)->putJson('/api/v1/settings/registration-requirements', ['requirements' => [], 'reason' => 'محاولة بلا صلاحية'])
            ->assertForbidden();
        $this->actingAs($this->managerA)->putJson('/api/v1/settings/registration-core-fields', ['fields' => ['birth_date'], 'reason' => 'محاولة بلا صلاحية'])
            ->assertForbidden();
    }

    public function test_required_documents_follow_the_setting_in_the_document_service(): void
    {
        $student = new Student(['nationality_category' => 'LIBYAN']);
        $before = app(\App\Services\StudentDocumentService::class)->requiredTypesFor($student);
        $this->assertEqualsCanonicalizing(['BASIC_EDUCATION_CERT', 'BIRTH_CERT'], $before);

        $req = $this->requirements();
        $req['documents'] = collect($req['documents'])->map(function ($d) {
            if ($d['type'] === 'HEALTH_CERT') {
                $d['required'] = true;
            }

            return $d;
        })->all();
        $this->actingAs($this->gm)->putJson('/api/v1/settings/registration-requirements', ['requirements' => $req, 'reason' => 'الشهادة الصحية إلزامية'])->assertOk();
        AdminSettingsService::clearCache();

        $this->assertContains('HEALTH_CERT', app(\App\Services\StudentDocumentService::class)->requiredTypesFor($student));
    }
}
