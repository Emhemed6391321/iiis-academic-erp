<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Services\Import\TemplateBuilder;
use App\Services\Import\TemplateSpec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** contracts/routes.md "templates": the list of the three templates and the live xlsx download (instructions + code sheets). */
class TemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $items = array_map(fn (string $type) => [
            'type' => $type, 'label' => TemplateSpec::LABELS[$type] ?? $type, 'version' => (int) config('import.template_version', 1),
            'columns' => TemplateSpec::headers($type), 'required_columns' => TemplateSpec::required($type),
        ], (array) config('import.template_types', []));

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم جلب قوالب الاستيراد.', 'data' => ['items' => $items]]);
    }

    public function download(TemplateBuilder $builder, string $type): Response|JsonResponse
    {
        if (! in_array($type, (array) config('import.template_types', []), true)) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'NOT_FOUND', 'message' => 'نوع القالب غير معروف.'], 404);
        }

        return response($builder->build($type), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $builder->fileName($type) . '"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
