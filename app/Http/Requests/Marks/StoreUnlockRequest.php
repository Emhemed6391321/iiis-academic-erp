<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** POST /unlock-requests: the cell, the wanted value or status, and the mandatory reason (FR-018). */
class StoreUnlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'mark_id' => ['required', 'integer', 'min:1'],
            'requested_value' => ['nullable'],
            'requested_status' => ['nullable', 'string', 'max:18'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'mark_id.required' => 'حدّد الخانة المطلوب فك اعتمادها.',
            'reason.required' => 'سبب طلب فك الاعتماد مطلوب.',
            'reason.min' => 'سبب طلب فك الاعتماد مطلوب (5 أحرف على الأقل).',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
