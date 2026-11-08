<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Api\Results\RoundAssignmentController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Results\RoundAssignment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «الدور الثاني والامتحان الخاص»: the proposed and confirmed round assignments of a year. The rows come from the JSON controller
 * (same permission, same branch scope), so the page can never show what the API would refuse; the buttons call the same API.
 */
class RoundsPageController extends Controller
{
    public function __construct(private readonly RoundAssignmentController $api) {}

    public function index(Request $request): View
    {
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $yearId = (int) ($request->query('year') ?: ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id ?? 0));
        $round = in_array($request->query('round'), RoundAssignment::ROUNDS, true) ? $request->query('round') : null;
        $rows = [];
        if ($yearId > 0 && $years->contains('id', $yearId)) {
            $request->merge(['year' => $yearId, 'round' => $round]);
            $rows = $this->api->index($request)->getData(true)['data']['rows'];
        }

        return view('results.rounds', [
            'years' => $years,
            'yearId' => $yearId,
            'roundFilter' => $round,
            'rows' => $rows,
            'pending' => count(array_filter($rows, fn (array $r) => $r['status'] === RoundAssignment::STATUS_PROPOSED)),
            'branchId' => $request->query('branch'),
        ]);
    }
}
