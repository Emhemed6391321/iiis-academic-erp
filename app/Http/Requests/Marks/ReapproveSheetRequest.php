<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** POST /sheets/{id}/reapprove: the sheet version, plus the open cells the branch confirms are correct as they stand. */
class ReapproveSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'confirm_unchanged_marks' => ['sometimes', 'nullable', 'array', 'max:500'],
            'confirm_unchanged_marks.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['version.required' => 'رقم نسخة الكشف مطلوب. حدّث الصفحة ثم أعد المحاولة.', 'version.integer' => 'رقم نسخة الكشف غير صالح.'];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
