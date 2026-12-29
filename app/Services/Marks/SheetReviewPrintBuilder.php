<?php

namespace App\Services\Marks;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Support\InstituteClock;

/**
 * Payload of the printable review sheet (FR-011): who/what/when of the sheet, the roster with RAW values only
 * (a number, «غ» for absence, «غش» for cheating) and the signature block. Nothing computed is printed. The printed
 * signatory titles/names come from the server-side official-signatories directory (AdminSettingsService::getSignatoriesFor),
 * never from the admin-only settings endpoint, so a branch user can print them.
 */
class SheetReviewPrintBuilder
{
    public const DOCUMENT_CODE = 'grade_review_sheet';

    public const PERIODS = [
        'S1_COURSEWORK' => 'أعمال الفصل الأول', 'S1_EXAM' => 'امتحان الفصل الأول', 'S2_COURSEWORK' => 'أعمال الفصل الثاني', 'S2_EXAM' => 'امتحان الفصل الثاني',
        'P1_COURSEWORK' => 'أعمال الفترة الأولى', 'P1_EXAM' => 'امتحان الفترة الأولى', 'P2_COURSEWORK' => 'أعمال الفترة الثانية', 'P2_EXAM' => 'امتحان الفترة الثانية',
        'DIPLOMA_FINAL' => 'امتحان الدبلوم', 'SECOND_ROUND' => 'الدور الثاني',
        'SECOND_ROUND_DIPLOMA' => 'الدور الثاني للدبلوم',
    ];

    public const COMPONENTS = ['COURSEWORK' => 'أعمال السنة', 'EXAM' => 'امتحان', 'PERIOD' => 'أعمال الفترة', 'PERIOD_EXAM' => 'امتحان الفترة', 'DIPLOMA_EXAM' => 'امتحان الدبلوم'];

    public const ROUNDS = ['FIRST' => 'الدور الأول', 'SECOND' => 'الدور الثاني', 'SPECIAL' => 'امتحان خاص', 'SUPPLEMENTARY' => 'امتحان تكميلي'];

    public const STATUSES = ['draft' => 'مسودة (قبل الاعتماد)', 'branch_approved' => 'معتمد من الفرع', 'central_approved' => 'معتمد مركزياً', 'returned' => 'معاد للفرع'];

    public const TYPES = ['REGULAR' => 'طلاب النظام', 'INTISAB' => 'طلاب الانتساب'];

    public const NOTES = [Mark::ABSENT_EXCUSED => 'غائب بعذر', Mark::ABSENT_UNEXCUSED => 'غائب بدون عذر', Mark::CHEATING => 'غش'];

    /** @return array<string, mixed> */
    public function build(MarkSheet $sheet, User $printer): array
    {
        $marks = Mark::withoutGlobalScopes()->importVisible()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->orderBy('id')->get();
        $enrollments = StudentEnrollment::withoutGlobalScopes()->importVisible()->whereIn('id', $marks->pluck('enrollment_id'))->get()->keyBy('id');
        $enrollments = SectionScope::onlyMine($enrollments, $printer)->keyBy('id'); // a section user prints only their students
        $marks = $marks->filter(fn (Mark $m) => $enrollments->has($m->enrollment_id))->values();
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $profile = AdminSettingsService::getInstituteProfile();
        $signatories = AdminSettingsService::getSignatoriesFor(self::DOCUMENT_CODE, $sheet->branch_id);

        // regular students first, then انتساب students in a section of their own, each numbered from 1
        $typeOf = fn (Mark $m): string => (string) ($enrollments[$m->enrollment_id]->enrollment_type ?? 'REGULAR') === 'INTISAB' ? 'INTISAB' : 'REGULAR';
        $nameOf = fn (Mark $m): ?string => $students[$enrollments[$m->enrollment_id]->student_id ?? 0]->full_name ?? null;
        $marks = $marks->sort(fn (Mark $a, Mark $b) => ($typeOf($a) === 'INTISAB') <=> ($typeOf($b) === 'INTISAB')
            ?: SeatNumberGenerator::compareNames($nameOf($a), $nameOf($b)) ?: $a->id <=> $b->id)->values();
        $rows = [];
        $seq = ['REGULAR' => 0, 'INTISAB' => 0];
        foreach ($marks as $m) {
            $student = $students[$enrollments[$m->enrollment_id]->student_id ?? 0] ?? null;
            $type = $typeOf($m);
            $rows[] = [
                'index' => ++$seq[$type],
                'enrollment_type' => $type,
                'name' => $student?->full_name,
                'academic_number' => $student?->academic_number,
                'mark' => self::markText($m),
                'status' => $m->entry_status,
                'note' => self::NOTES[$m->entry_status] ?? '',
                'max_value' => $m->max_value !== null ? self::number($m->max_value) : null,
                'is_required' => (bool) $m->is_required,
            ];
        }

        $filled = $marks->where('is_required', true)->where('entry_status', '!=', Mark::EMPTY)->count();
        $sections = [];
        foreach (self::TYPES as $type => $label) {
            $list = array_values(array_filter($rows, fn ($r) => $r['enrollment_type'] === $type));
            if ($list !== []) {
                $sections[] = ['type' => $type, 'label' => $label, 'students' => $list];
            }
        }

        return [
            'institute' => [
                'name' => $profile['institute_name'], 'supervising_body' => $profile['supervising_body'],
                'department_body' => $profile['supervising_department'], 'logo_url' => $profile['logo_url'],
            ],
            'sheet' => [
                'id' => $sheet->id,
                'subject_name' => Subject::find($sheet->subject_id)?->nameIn($sheet->academic_year_id),
                'level_name' => StudyYear::find($sheet->study_level_id)?->name,
                'branch_name' => Branch::withoutGlobalScopes()->find($sheet->branch_id)?->name,
                'academic_year_name' => AcademicYear::find($sheet->academic_year_id)?->name,
                'period_label' => self::PERIODS[$sheet->period_key] ?? '',
                'component_label' => self::COMPONENTS[$sheet->component] ?? '',
                'round_label' => self::ROUNDS[$sheet->round] ?? '',
                'status_label' => self::STATUSES[$sheet->status] ?? '',
                'status' => $sheet->status,
                'teacher_name' => $sheet->teacher_name,
            ],
            'students' => $rows,
            'sections' => $sections, // one section per enrollment type; the print shows a heading only when both exist
            'summary' => ['students' => count($rows), 'required' => $marks->where('is_required', true)->count(), 'filled_required' => $filled],
            'signatures' => [
                'teacher' => ['label' => 'توقيع المدرس', 'name' => $sheet->teacher_name ?? ''],
                'branch_director' => self::slot($signatories['approved_by'] ?? null, 'توقيع المدير'),
                'stamp' => ['label' => 'ختم المعهد'],
            ],
            'printed_at' => InstituteClock::show(now(), 'Y/m/d H:i'),
            'printed_by' => $printer->name,
        ];
    }

    /** What is written in the mark column: the number as typed (no trailing zeros), «غ», «غش» or empty. */
    public static function markText(Mark $m): string
    {
        return match ($m->entry_status) {
            Mark::VALUE => self::number($m->raw_value),
            Mark::ABSENT_EXCUSED, Mark::ABSENT_UNEXCUSED => 'غ',
            Mark::CHEATING => 'غش',
            default => '',
        };
    }

    private static function number(?string $decimal): string
    {
        if ($decimal === null) {
            return '';
        }

        return rtrim(rtrim(number_format((float) $decimal, 2, '.', ''), '0'), '.');
    }

    /** @param  array<string, mixed>|null  $slot  @return array{label: string, title: string, name: string} */
    private static function slot(?array $slot, string $fallbackLabel): array
    {
        return ['label' => $fallbackLabel, 'title' => (string) ($slot['title'] ?? ''), 'name' => (string) ($slot['name'] ?? '')];
    }
}
