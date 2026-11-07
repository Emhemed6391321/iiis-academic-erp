<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\Marks\MarkSheet;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /sheets: the natural key of the sheet. Permission is the route's; branch scope is applied by the controller. */
class CreateSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'study_level_id' => ['required', 'integer', 'exists:study_years,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'period_key' => ['required', 'string', 'max:30'],
            'round' => ['sometimes', 'string', Rule::in(MarkSheet::ROUNDS)],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'teacher_name' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'academic_year_id' => 'العام الدراسي', 'study_level_id' => 'المرحلة الدراسية', 'subject_id' => 'المقرر',
            'period_key' => 'فترة الرصد', 'round' => 'الدور', 'branch_id' => 'الفرع', 'teacher_name' => 'اسم المدرس',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
