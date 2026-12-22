<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Marks\SeatNumber;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Documents\OperationalSheetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** K-1: print-only operational sheets (seat-numbers list, mark sheet). They answer a ready-to-print Arabic page and never archive anything. */
class OperationalSheetController extends Controller
{
    public function __construct(private readonly OperationalSheetService $sheets) {}

    public function seatNumbers(Request $request): Response|JsonResponse
    {
        $data = $request->validate([
            'year' => 'required|integer|exists:academic_years,id',
            'level' => 'required|integer|exists:study_years,id',
            'branch_id' => 'nullable|integer',
            'scope' => 'nullable|string|in:BRANCH,CENTRAL',
        ]);

        try {
            $payload = $this->sheets->seatNumbers($request->user(), (int) $data['year'], (int) $data['level'], isset($data['branch_id']) ? (int) $data['branch_id'] : null, $data['scope'] ?? SeatNumber::SCOPE_BRANCH);
        } catch (DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return $this->page('documents.seat_numbers_list', $payload);
    }

    public function markSheet(Request $request, int $id): Response|JsonResponse
    {
        try {
            $payload = $this->sheets->markSheet($request->user(), $id);
        } catch (DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return $this->page('documents.mark_sheet', $payload);
    }

    public function studentNames(Request $request): Response|JsonResponse
    {
        $data = $request->validate([
            'year' => 'required|integer|exists:academic_years,id',
            'level' => 'required|integer|exists:study_years,id',
            'branch_id' => 'nullable|integer',
        ]);

        return $this->render('documents.student_names_list', fn () => $this->sheets->studentNames($request->user(), (int) $data['year'], (int) $data['level'], isset($data['branch_id']) ? (int) $data['branch_id'] : null));
    }

    public function termMarks(Request $request): Response|JsonResponse
    {
        $data = $request->validate([
            'year' => 'required|integer|exists:academic_years,id',
            'level' => 'required|integer|exists:study_years,id',
            'branch_id' => 'nullable|integer',
            'sheet' => 'required|string|in:' . implode(',', array_keys(OperationalSheetService::TERM_SHEETS)),
        ]);

        $view = isset(OperationalSheetService::YEAR_SHEETS[$data['sheet']]) ? 'documents.year_results_sheet' : 'documents.term_marks_list';

        return $this->render($view, fn () => $this->sheets->termMarks($request->user(), (int) $data['year'], (int) $data['level'], isset($data['branch_id']) ? (int) $data['branch_id'] : null, $data['sheet']));
    }

    public function rollCall(Request $request, int $id): Response|JsonResponse
    {
        return $this->render('documents.roll_call', fn () => $this->sheets->rollCall($request->user(), $id));
    }

    public function courseworkDetail(Request $request, int $id): Response|JsonResponse
    {
        return $this->render('documents.coursework_detail', fn () => $this->sheets->courseworkDetail($request->user(), $id));
    }

    private function render(string $view, \Closure $build): Response|JsonResponse
    {
        try {
            $payload = $build();
        } catch (DocumentActionRefused $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }

        return $this->page($view, $payload);
    }

    private function page(string $view, array $payload): Response
    {
        return response(view($view, ['p' => $payload])->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
