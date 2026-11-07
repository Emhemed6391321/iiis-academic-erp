<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\StudentEnrollment;
use Illuminate\Contracts\View\View;

/** The by-student entry screen. Data is loaded from the JSON API; this only checks the enrollment is visible to the user. */
class ByStudentPageController extends Controller
{
    public function show(int $enrollment): View
    {
        $row = StudentEnrollment::findOrFail($enrollment); // BranchScope: a foreign branch's student is a 404

        return view('marks.by-student', ['enrollmentId' => $row->id]);
    }
}
