<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentVerification;
use App\Services\Qr\LocalQrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/** Local QR endpoints (feature 001 US5, contracts/http-endpoints.md section 3). Nothing is fetched from a third party. */
class QrController extends Controller
{
    public function __construct(private readonly LocalQrService $qr)
    {
    }

    /** GET /api/v1/qr/document/{uuid}.svg - authenticated, branch scoped. */
    public function document(Request $request, string $uuid): Response|JsonResponse
    {
        $doc = DocumentVerification::where('document_uuid', $uuid)->first();
        $user = $request->user();
        if (! $doc || ! $user || (! $user->hasGlobalAccessScope() && (int) $doc->branch_id !== (int) $user->branch_id)) {
            return response()->json(['success' => false, 'message' => 'الوثيقة غير موجودة.'], 404);
        }

        return $this->render(route('document.verify', ['uuid' => $doc->document_uuid]), 'private, max-age=300');
    }

    /** GET /qr/verify-home.svg - public. */
    public function verifyHome(): Response|JsonResponse
    {
        return $this->render(url('/verify'), 'public, max-age=3600');
    }

    /** GET /verify/{uuid}/qr.svg - public, only for a known document uuid. */
    public function publicDocument(string $uuid): Response|JsonResponse
    {
        if (! DocumentVerification::where('document_uuid', $uuid)->exists()) {
            return response()->json(['success' => false, 'message' => 'غير موجود.'], 404);
        }

        return $this->render(route('document.verify', ['uuid' => $uuid]), 'public, max-age=300');
    }

    private function render(string $payload, string $cacheControl): Response|JsonResponse
    {
        try {
            $svg = $this->qr->svg($payload);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'code' => $e->getMessage(), 'message' => 'خدمة رمز QR غير متاحة حالياً.'], $e->getCode() ?: 503);
        }

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
