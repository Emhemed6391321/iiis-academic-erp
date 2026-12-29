<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Marks\ExamHall;
use App\Models\Marks\ExamSeating;
use App\Models\Marks\SeatNumber;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\AbsenceCalculationEngineService;
use App\Services\AdminSettingsService;
use App\Services\Marks\ExamControlService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the QR of a seat card opens (feature 011), without a login: the invigilator compares it with the card. Only a signed link is
 * answered, and it shows no more than the card itself. A card that no longer holds says so without the reason.
 */
class ExamCardController extends Controller
{
    public function show(Request $request, int $seating): Response
    {
        $card = $request->hasValidSignature(false) ? $this->card($seating) : null;

        return response()->view('card_check', [
            'title' => 'التحقق من بطاقة جلوس', 'card' => $card, 'instituteName' => AdminSettingsService::getInstituteProfile()['institute_name'],
            'match' => 'طابق الاسم والقاعة مع البطاقة ومع هوية الطالب.', 'refused' => 'راجع لجنة الامتحان للتأكد من مكان الطالب.',
        ], $card ? 200 : 404)
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @return ?array<string, mixed> null = the card is not valid now */
    private function card(int $id): ?array
    {
        $row = ExamSeating::withoutGlobalScopes()->whereNotNull('exam_hall_id')->find($id);
        $enrollment = $row ? StudentEnrollment::withoutGlobalScopes()->importVisible()->active()->where('branch_id', $row->branch_id)->find($row->enrollment_id) : null;
        $student = $enrollment ? Student::withoutGlobalScopes()->find($enrollment->student_id) : null;
        $season = ExamControlService::SEASONS[$row?->season] ?? null;
        $seat = $student && $season ? SeatNumber::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('scope', $season['scope'])->value('seat_number') : null;
        if ($seat === null || (app(AbsenceCalculationEngineService::class)->evaluateStudents([$student], $row->academic_year_id)[$student->id]['is_deprived'] ?? false)) {
            return null;
        }

        return [
            'اسم الطالب' => $student->full_name,
            'رقم الجلوس' => $seat,
            'السنة الدراسية' => StudyYear::find($enrollment->study_year_id)?->name,
            'الفرع' => Branch::withoutGlobalScopes()->find($row->branch_id)?->name,
            'القاعة' => ExamHall::withoutGlobalScopes()->find($row->exam_hall_id)?->name,
            'رقم المكان' => $row->place,
            'الامتحان' => $season['label'],
            'العام الدراسي' => AcademicYear::find($row->academic_year_id)?->name,
        ];
    }
}
