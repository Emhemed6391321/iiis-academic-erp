<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Services\Teachers\SubstitutionService;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The attendance, substitutions and reserve roster pages and their printed sheets. */
class DailyPagesController extends Controller
{
    /** The one-letter marks of the month sheet, one per attendance status. */
    private const MARKS = ['PRESENT' => 'ح', 'LATE' => 'ت', 'ABSENT' => 'غ', 'EXCUSED' => 'ع', 'LEAVE' => 'ج', 'MISSION' => 'م'];

    public function __construct(private readonly SubstitutionService $service) {}

    public function attendance(Request $request): View
    {
        return $this->page($request, 'teachers.attendance', ['marks' => self::MARKS]);
    }

    public function substitutions(Request $request): View
    {
        return $this->page($request, 'teachers.substitutions');
    }

    public function reserves(Request $request): View
    {
        return $this->page($request, 'teachers.reserves');
    }

    public function printAttendance(Request $request): View
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']], [], ['month' => 'الشهر']);
        $branchId = $this->printBranch($request);
        $month = $data['month'] ?? now()->format('Y-m');

        return view('teachers.print.attendance', [
            'p' => TeacherSheet::payload($request->user(), 'كشف حضور المعلمين', $branchId,
                $this->service->attendanceMonth($branchId, $month) + ['marks' => self::MARKS, 'month' => $month], true),
        ]);
    }

    public function printSubstitutions(Request $request): View
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']], [], ['date' => 'التاريخ']);
        $branchId = $this->printBranch($request);
        $date = $data['date'] ?? now()->toDateString();

        return view('teachers.print.substitutions', [
            'p' => TeacherSheet::payload($request->user(), 'كشف حصص الاحتياط', $branchId,
                $this->service->substitutionDay($branchId, $date) + ['date' => $date], true),
        ]);
    }

    public function printReserves(Request $request): View
    {
        $data = $request->validate(['year_id' => ['nullable', 'integer']], [], ['year_id' => 'العام الدراسي']);
        $branchId = $this->printBranch($request);
        abort_if(filled($data['year_id'] ?? null) && ! AcademicYear::query()->whereKey($data['year_id'])->exists(), 404);
        $year = TeacherAccess::year($data['year_id'] ?? null);

        return view('teachers.print.reserves', [
            'p' => TeacherSheet::payload($request->user(), 'جدول الاحتياط الأسبوعي', $branchId,
                $this->service->reserves($branchId, $year, $request->user()) + ['year' => $year->name], true),
        ]);
    }

    /** The filters a page starts with; a central user chooses the branch on the page. */
    private function page(Request $request, string $view, array $data = []): View
    {
        $filters = $request->validate(['branch_id' => ['nullable', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d']], [], ['branch_id' => 'الفرع', 'date' => 'التاريخ']);
        $branches = TeacherAccess::branches($request->user());
        $branchId = TeacherAccess::branchFilter($request->user(), $filters['branch_id'] ?? null);

        return view($view, $data + [
            'branches' => $branches,
            'branchId' => $branches->contains('id', $branchId) ? $branchId : null,
            'date' => $filters['date'] ?? now()->toDateString(),
        ]);
    }

    /** A sheet is always of one branch. */
    private function printBranch(Request $request): int
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer']], [], ['branch_id' => 'الفرع']);
        $branchId = TeacherAccess::branchFilter($request->user(), $data['branch_id'] ?? null);
        abort_unless(TeacherAccess::branches($request->user())->contains('id', $branchId), 404);

        return $branchId;
    }
}
