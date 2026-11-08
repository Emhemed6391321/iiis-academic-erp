<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Import\ImportCodeMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** contracts/routes.md "code-maps". Foundation serves the list; add/edit/deactivate (audited, never DELETE) come with the code-table story. */
class CodeMapController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ImportCodeMap::query()->orderBy('map_type')->orderBy('external_code');
        if ($request->filled('map_type')) {
            $query->where('map_type', (string) $request->query('map_type'));
        }
        $page = $query->paginate(min(500, max(1, (int) $request->query('per_page', 100))));

        return response()->json([
            'success' => true, 'status' => 'success', 'message' => 'تم جلب جداول الرموز.',
            'data' => ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()],
        ]);
    }
}
