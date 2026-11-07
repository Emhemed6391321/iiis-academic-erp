<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** POST /central/sheets/{id}/return: the sheet version the approver saw plus the mandatory reason. */
class ReturnSheetRequest extends FormRequest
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
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'version.required' => 'رقم نسخة الكشف مطلوب. حدّث الصفحة ثم أعد المحاولة.',
            'reason.required' => 'سبب الإعادة إلى الفرع مطلوب.',
            'reason.min' => 'سبب الإعادة إلى الفرع مطلوب (5 أحرف على الأقل).',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
