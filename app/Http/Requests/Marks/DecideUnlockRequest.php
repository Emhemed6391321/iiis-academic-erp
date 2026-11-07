<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** POST /unlock-requests/{id}/decide: approve or reject; a rejection must say why. */
class DecideUnlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'outcome' => ['required', 'string', 'in:APPROVED,REJECTED'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['outcome.required' => 'حدّد القرار: موافقة أو رفض.', 'outcome.in' => 'القرار يجب أن يكون موافقة أو رفضاً.'];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
