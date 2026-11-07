<?php

namespace App\Http\Requests\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Services\Marks\MarkInputValidator;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /sheets/{id}/marks. Derived keys anywhere in the request are refused before anything else (FR-006); the shape
 * of each cell is validated by MarkInputValidator inside MarkWriter so the answer can name every bad cell at once.
 */
class SaveMarksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $found = (new MarkInputValidator)->derivedKeys($this->all());
        if ($found !== []) {
            throw new InvalidMarkInput('لا يُقبل إدخال قيمة محسوبة (المجموع أو النسبة أو التقدير أو النتيجة)؛ تُحسب تلقائياً من القواعد.', InvalidMarkInput::DERIVED);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'batch_uuid' => ['sometimes', 'nullable', 'uuid'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'cells' => ['required', 'array', 'min:1', 'max:' . MarkInputValidator::MAX_CELLS],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'cells.required' => 'لا توجد خانات للحفظ.',
            'cells.min' => 'لا توجد خانات للحفظ.',
            'cells.max' => 'الحد الأقصى ' . MarkInputValidator::MAX_CELLS . ' خانة في الطلب الواحد.',
            'cells.array' => 'صيغة الخانات غير صالحة.',
            'batch_uuid.uuid' => 'معرّف الدفعة غير صالح.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new InvalidMarkInput($validator->errors()->first(), InvalidMarkInput::VALIDATION, $validator->errors()->toArray());
    }
}
