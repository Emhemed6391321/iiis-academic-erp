<?php

namespace App\Http\Requests\Marks;

/** POST /marks/by-student: the same cell rules as a sheet save, plus the student (enrollment) the cells belong to. */
class SaveByStudentRequest extends SaveMarksRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + ['enrollment_id' => ['required', 'integer', 'min:1']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return parent::messages() + ['enrollment_id.required' => 'حدّد الطالب.', 'enrollment_id.integer' => 'معرّف الطالب غير صالح.'];
    }
}
