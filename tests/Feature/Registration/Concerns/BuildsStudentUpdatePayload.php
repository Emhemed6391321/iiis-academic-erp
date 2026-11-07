<?php

namespace Tests\Feature\Registration\Concerns;

use App\Models\Student;

/**
 * A complete PUT /students/{id} body built from the STORED values of the student, so only the overrides differ.
 * (The registration payload uses other names, which would look like core-data changes.)
 */
trait BuildsStudentUpdatePayload
{
    protected function storedUpdatePayload(Student $s, array $overrides = []): array
    {
        $payload = [
            'nationality_category' => $s->nationality_category ?: 'LIBYAN',
            'national_id' => $s->national_id,
            'first_name' => $s->first_name, 'father_name' => $s->father_name,
            'grandfather_name' => $s->grandfather_name, 'family_name' => $s->family_name,
            'mother_name' => $s->mother_name ?: 'فاطمة محمد علي',
            'gender' => $s->gender,
            'birth_date' => $s->birth_date?->format('Y-m-d'),
            'birth_place' => $s->birth_place,
            'nationality' => 'ليبي',
            'phone' => $s->phone ?: '0910000000',
            'guardian_phone' => $s->guardian_phone ?: '0920000000',
            'department_id' => $s->department_id,
            'current_study_year_id' => $s->current_study_year_id,
            'study_type' => $s->study_type ?: 'REGULAR',
            'health_status' => $s->health_status,
            'has_disability' => (bool) $s->has_disability,
            'disability_type' => $s->disability_type,
            'chronic_diseases_list' => [],
        ];

        return array_merge($payload, $overrides);
    }
}
