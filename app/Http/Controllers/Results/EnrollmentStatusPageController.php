<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Services\Enrollment\EnrollmentStatusService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** «الحالة السنوية»: search a student, see the status of each year and change it with a written reason through /api/v1/enrollment-status. */
class EnrollmentStatusPageController extends Controller
{
    public function index(Request $request): View
    {
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $picked = $years->firstWhere('id', (int) $request->query('year')) ?? $years->firstWhere('is_current', true) ?? $years->first();

        return view('results.enrollment-status', [
            'years' => $years, 'yearId' => $picked?->id,
            'targets' => EnrollmentStatusService::targets(),
        ]);
    }
}
