<?php

namespace App\Services\Reports\Queries;

use App\Models\User;
use App\Support\AcademicLabels;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;

/**
 * US6: every zero in a branch's mark sheets. A real recorded value of 0 is told apart from an absence (excused / unexcused) with an
 * explicit flag, because the two mean different things to the examiner. One branch + year per run; it lists students, so any
 * export or print is a named-list audit event.
 */
class ZeroMarksReport implements ReportQuery
{
    private const KIND = ['VALUE' => 'درجة صفرية مرصودة', 'ABSENT_EXCUSED' => 'غياب بعذر', 'ABSENT_UNEXCUSED' => 'غياب بدون عذر'];

    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $this->marks->requireBranch($filters, $user);
        $kind = $filters['kind'] ?? 'all';
        $q = $this->marks->marks($filters, $user);
        $q->where(function ($w) use ($kind): void {
            $zero = fn ($x) => $x->where('marks.entry_status', 'VALUE')->where('marks.raw_value', 0);
            match ($kind) {
                'zero' => $zero($w),
                'absent_excused' => $w->where('marks.entry_status', 'ABSENT_EXCUSED'),
                'absent_unexcused' => $w->where('marks.entry_status', 'ABSENT_UNEXCUSED'),
                default => $w->where(fn ($z) => $zero($z))->orWhereIn('marks.entry_status', MarksSource::ABSENT),
            };
        });

        [$page, $per, $offset] = $this->marks->paging($filters);
        $total = (clone $q)->count();
        $raw = $q->orderBy('mark_sheets.subject_id')->orderBy('marks.enrollment_id')->orderBy('marks.id')->offset($offset)->limit($per)
            ->get(['marks.enrollment_id', 'marks.entry_status', 'mark_sheets.subject_id', 'mark_sheets.period_key', 'mark_sheets.component']);

        $year = (int) $filters['academic_year_id'];
        $people = $this->marks->people($raw->pluck('enrollment_id')->all());
        $subjects = $this->marks->subjectNames($year);
        $periods = $this->marks->periodTitles($year);
        $rows = $raw->map(fn ($r, $i) => [
            'serial' => $offset + $i + 1, 'student_name' => $people[$r->enrollment_id]['name'] ?? null, 'academic_number' => $people[$r->enrollment_id]['academic_number'] ?? null,
            'subject' => $subjects[$r->subject_id] ?? '-', 'period' => $periods[$r->period_key] ?? AcademicLabels::period($r->period_key), 'kind' => self::KIND[$r->entry_status] ?? '-', 'is_absence' => $r->entry_status !== 'VALUE',
        ])->all();

        return new ReportResult('admin.zeros', 'تقرير الدرجات الصفرية', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'subject', 'label' => 'المقرر'], ['key' => 'period', 'label' => 'الفترة'], ['key' => 'kind', 'label' => 'النوع'],
        ], $rows, ['count' => $total], $this->marks->meta($filters, ['notes' => ['تُميَّز الدرجة الصفرية المرصودة عن الغياب (بعذر أو بدون عذر).']]), $this->marks->pagination($page, $per, $total));
    }
}
