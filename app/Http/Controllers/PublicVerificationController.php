<?php

namespace App\Http\Controllers;

use App\Services\DocumentLedgerService;
use App\Services\Documents\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

class PublicVerificationController extends Controller
{
    /** Shown for an unknown, voided or malformed code: the same words and shape whatever the reason, so nothing leaks. */
    private const NOT_FOUND_MESSAGE = 'لم يتم العثور على أي وثيقة مطابقة لهذا الرمز في السجل العام للمعهد.';

    /**
     * Public verification endpoint for official institute documents (no login).
     * Lookup order (feature 006): the new archive `issued_documents` first, then the legacy `document_verifications`.
     */
    public function show(string $uuid, Request $request, DocumentLedgerService $ledgerService, VerificationService $verification): BaseResponse
    {
        $json = $request->wantsJson() || $request->is('api/*');

        $found = $verification->lookup($uuid);
        if ($found !== null) {
            return $this->noCache($json ? $this->newJson($found) : $this->newView($found, $verification->reportCard($uuid)));
        }

        $result = $ledgerService->verifyDocument($uuid);
        if (! $result['exists']) {
            Log::info('document verification: unknown code', ['ip' => $request->ip()]); // normal log, never the protected audit
            $result['message'] = self::NOT_FOUND_MESSAGE;
        }

        if ($json) {
            return $this->noCache(response()->json(['success' => $result['is_valid'], 'data' => $result], $result['exists'] ? 200 : 404));
        }

        return $this->noCache(response()->view('verify_document', [
            'uuid' => $uuid,
            'result' => $result,
            'instituteName' => \App\Services\AdminSettingsService::getInstituteProfile()['institute_name'],
        ])); // the legacy page keeps answering 200 for an unknown code (existing behaviour, covered by older tests)
    }

    /** @param  array{exists: true, status: string, is_valid: bool, document: array<string, mixed>|null}  $found */
    private function newJson(array $found): JsonResponse
    {
        return response()->json(['success' => $found['is_valid'], 'data' => $found]);
    }

    /** @param  array{exists: true, status: string, is_valid: bool, document: array<string, mixed>|null}  $found */
    private function newView(array $found, ?array $card = null): Response
    {
        return response()->view('documents.verify', [
            'found' => $found,
            'card' => $card,
            'instituteName' => \App\Services\AdminSettingsService::getInstituteProfile()['institute_name'],
        ]);
    }

    /** A verdict changes the moment a document is revoked, and a search engine must never index it. */
    private function noCache(BaseResponse $response): BaseResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
