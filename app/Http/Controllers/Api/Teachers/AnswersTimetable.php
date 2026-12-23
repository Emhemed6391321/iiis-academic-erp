<?php

namespace App\Http\Controllers\Api\Teachers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Envelope and Arabic validation of the timetable controllers. */
trait AnswersTimetable
{
    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    private function check(Request $request, array $rules, array $attributes): array
    {
        return $request->validate($rules, [
            'required' => 'حقل :attribute مطلوب.', 'integer' => ':attribute يجب أن يكون رقماً صحيحاً.', 'in' => 'قيمة :attribute غير معروفة.',
            'exists' => ':attribute غير موجود.', 'boolean' => 'قيمة :attribute غير صحيحة.', 'string' => 'قيمة :attribute غير صحيحة.',
            'array' => 'قيمة :attribute غير صحيحة.', 'distinct' => ':attribute مكرر.', 'date_format' => 'صيغة :attribute غير صحيحة.',
            'between' => ':attribute خارج الحدود المسموحة (:min إلى :max).',
            'min.string' => ':attribute قصير: :min أحرف على الأقل.', 'max.string' => ':attribute طويل: :max حرفاً على الأكثر.',
            'min.array' => ':attribute فارغ.', 'max.array' => ':attribute يتجاوز :max.',
        ], $attributes);
    }
}
