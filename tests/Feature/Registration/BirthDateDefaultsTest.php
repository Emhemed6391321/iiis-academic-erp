<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * US1 (FR-001..003): no default birth date/place in the form; the server never accepts a blank or impossible one.
 */
class BirthDateDefaultsTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    public function test_no_default_birth_date_literal_remains_anywhere_in_the_front_end(): void
    {
        $hits = [];
        foreach ([resource_path(), public_path('js')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if (! in_array($file->getExtension(), ['php', 'js', 'html'], true)) {
                    continue;
                }
                if (str_contains(File::get($file->getPathname()), '2006-01-01')) {
                    $hits[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $hits, 'the 2006-01-01 default must not appear in resources/ or public/js');
    }

    public function test_create_and_edit_modal_initial_state_has_blank_birth_fields(): void
    {
        $js = File::get(resource_path('views/dashboard/modals/scripts.blade.php'));

        $this->assertDoesNotMatchRegularExpression("/birth_date:\\s*'\\d{4}-\\d{2}-\\d{2}'/", $js);
        $this->assertDoesNotMatchRegularExpression("/birth_place:\\s*'[^']+'/", $js);
        $this->assertGreaterThanOrEqual(3, preg_match_all("/birth_date:\\s*''/", $js));
    }

    public function test_birth_date_input_uses_a_placeholder_not_a_value(): void
    {
        $html = File::get(resource_path('views/dashboard/sections/students.blade.php'));

        $this->assertMatchesRegularExpression('/<input[^>]*createStudentModal\.form\.birth_date[^>]*placeholder=/s', $html);
    }

    #[DataProvider('badBirthDates')]
    public function test_server_rejects_blank_or_impossible_birth_date(mixed $value): void
    {
        $payload = $this->registrationPayload(['birth_date' => $value], $this->branchA->id);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['birth_date']);

        $this->assertSame(0, Student::where('national_id', '119912340001')->count());
    }

    public static function badBirthDates(): array
    {
        return [
            'blank' => [''], 'spaces' => ['   '], 'null' => [null],
            'future' => [now()->addDay()->format('Y-m-d')],
            'too old' => ['1890-01-01'],
        ];
    }

    #[DataProvider('badBirthPlaces')]
    public function test_server_rejects_blank_birth_place(mixed $value): void
    {
        $payload = $this->registrationPayload(['birth_place' => $value], $this->branchA->id);

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['birth_place']);
    }

    public static function badBirthPlaces(): array
    {
        return ['blank' => [''], 'spaces' => ['   '], 'null' => [null]];
    }

    public function test_a_manually_typed_2006_01_01_is_judged_by_the_age_rule_only_not_treated_as_a_sentinel(): void
    {
        // The date is not special: with an approved age exception (or a rule that allows it) it is stored as typed.
        $payload = $this->registrationPayload(['birth_date' => '2006-01-01'], $this->branchA->id);
        $res = $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload);

        if ($res->status() === 201) {
            $this->assertSame('2006-01-01', Student::where('national_id', '119912340001')->firstOrFail()->birth_date->format('Y-m-d'));

            return;
        }
        // FR-015: the age rule still judges the date; an out-of-range age is routed as the AGE_EXCEPTION reason (409), nothing saved.
        $res->assertStatus(409);
        $this->assertSame('AGE_EXCEPTION', $res->json('reasons.0.type'));
        $this->assertStringContainsString('العمر المحسوب', $res->json('reasons.0.detail'));
        $this->assertSame(0, Student::where('national_id', '119912340001')->count());
    }

    public function test_update_rejects_a_future_birth_date_and_leaves_existing_data_unchanged(): void
    {
        $student = $this->makeStudent($this->branchA, '100000000077');
        $before = $student->birth_date->format('Y-m-d');

        $this->actingAs($this->managerA)->putJson("/api/v1/students/{$student->id}", $this->updatePayload($student, ['birth_date' => now()->addYear()->format('Y-m-d')]))
            ->assertStatus(422)->assertJsonValidationErrors(['birth_date']);

        $this->assertSame($before, $student->fresh()->birth_date->format('Y-m-d'));
    }

    public function test_editing_an_existing_student_does_not_touch_birth_data(): void
    {
        $student = $this->makeStudent($this->branchA, '100000000078');
        $student->forceFill(['birth_date' => '2006-01-01', 'birth_place' => 'مصراتة'])->save();

        $this->actingAs($this->managerA)->putJson("/api/v1/students/{$student->id}", $this->updatePayload($student->fresh(), ['phone' => '0911111111']))
            ->assertOk();

        $fresh = $student->fresh();
        $this->assertSame('2006-01-01', $fresh->birth_date->format('Y-m-d'));
        $this->assertSame('مصراتة', $fresh->birth_place);
        $this->assertSame('0911111111', $fresh->phone);
    }

    private function updatePayload(Student $s, array $over = []): array
    {
        return array_merge([
            'nationality_category' => 'LIBYAN', 'national_id' => $s->national_id,
            'first_name' => $s->first_name, 'father_name' => $s->father_name, 'grandfather_name' => $s->grandfather_name,
            'family_name' => $s->family_name, 'mother_name' => $s->mother_name, 'gender' => $s->gender,
            'birth_date' => $s->birth_date->format('Y-m-d'), 'birth_place' => $s->birth_place, 'nationality' => 'ليبي',
            'phone' => $s->phone, 'guardian_phone' => $s->guardian_phone, 'department_id' => $s->department_id,
            'current_study_year_id' => $s->current_study_year_id, 'study_type' => $s->study_type,
        ], $over);
    }
}
