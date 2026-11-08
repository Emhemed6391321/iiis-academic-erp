<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** contracts/routes.md "templates". Foundation lists the three template types and their version; the xlsx download comes with the templates story. */
class TemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $labels = ['students' => 'الطلبة', 'enrollments' => 'القيود السنوية', 'marks' => 'الدرجات'];
        $items = array_map(fn (string $type) => [
            'type' => $type, 'label' => $labels[$type] ?? $type, 'version' => (int) config('import.template_version', 1),
        ], (array) config('import.template_types', []));

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم جلب قوالب الاستيراد.', 'data' => ['items' => $items]]);
    }
}
