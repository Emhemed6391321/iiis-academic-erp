<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Exceptions\Results\GateDenied;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultHistoryReader;
use App\Services\Results\ResultLabels;
use App\Services\Results\TargetYearPolicy;

/**
 * Students who exhausted the tolerated failed years (letter of 8 Nov): the year's own result is a failed year and the failed years in
 * a row reach the year policy's repeat.max_consecutive_by_type for the enrollment type, the same test the exceptional-year request
 * uses (EnrollmentChangeService). The limit lives in the rule editor of each year; no limit set = nobody is listed, and a note says so.
 * A named list built on results, so it waits for the central approval like the failed list.
 */
class ExhaustedYearsReport implements ReportQuery
{
    /** Stored outcomes of a failed year (the results model's REPEAT and FAILED). */
    private const FAILED_YEAR = ['REPEAT', 'FAILED'];

    public function __construct(
        private readonly ResultsReadModel $results,
        private readonly MarksSource $marks,
        private readonly ResultGate $gate,
        private readonly ResultHistoryReader $history,
        private readonly TargetYearPolicy $policies,
    ) {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = (int) ($filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.'));
        $branch = $this->marks->requireBranch($filters, $user);
        try {
            $this->gate->assert($branch, $year, 'FIRST', ResultGate::PASS_FAIL_LISTS);
        } catch (GateDenied) {
            throw ReportException::notCentrallyApproved();
        }

        // a candidate has a failed verdict from a centrally approved round (any of them); the exact own result is read below
        $candidates = [];
        $level = ($filters['study_level_id'] ?? null) !== null ? (int) $filters['study_level_id'] : null;
        foreach (['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'] as $round) {
            foreach ($this->results->slice($year, $branch, $level, $round) as $row) {
                // an absentee's row may still await a later round, so the stored verdict itself is read
                if ($row->approval_state === 'APPROVED' && in_array($row->stat_outcome, ['FAILED', 'ABSENT', 'ABSENT_EXCUSED'], true)
                    && in_array($this->results->forDocument($row->enrollment_id, $round)->outcome, self::FAILED_YEAR, true)) {
                    $candidates[] = $row->enrollment_id;
                }
            }
        }

        $q = StudentEnrollment::query()->where('academic_year_id', $year)->where('branch_id', $branch)
            ->when(($filters['study_level_id'] ?? null) !== null, fn ($w) => $w->where('study_year_id', (int) $filters['study_level_id']))
            ->when(($filters['enrollment_type'] ?? null) !== null, fn ($w) => $w->where('enrollment_type', $filters['enrollment_type']))
            ->whereIn('id', $candidates);
        $sections = $user->sectionIds();
        if ($sections !== []) {
            $q->whereIn('department_id', $sections);
        }

        $policy = $this->policies->forYear($year);
        $notes = [];
        $found = [];
        foreach ($q->orderBy('study_year_id')->orderBy('id')->get() as $e) {
            $max = $policy?->maxConsecutiveFails((string) $e->enrollment_type);
            if ($max === null) {
                $notes[$e->enrollment_type] = 'لم يُضبط في قواعد هذا العام عدد سنوات الرسوب المسموحة لصفة القيد «' . ResultLabels::enrollmentType($e->enrollment_type) . '»، فلا يظهر طلابها في الكشف.';

                continue;
            }
            $outcome = $this->history->ownResult($e)?->outcome;
            if (! in_array($outcome, self::FAILED_YEAR, true)) {
                continue;
            }
            $fails = $this->history->consecutiveFails($e, $outcome);
            if ($fails >= $max) {
                $found[] = [$e, $fails, $max];
            }
        }

        $total = count($found);
        [$page, $per, $offset] = $this->marks->paging($filters);
        $slice = array_slice($found, $offset, $per);
        $ids = array_map(fn ($f) => (int) $f[0]->id, $slice);
        $people = $this->marks->people($ids);
        $levels = StudyYear::query()->pluck('name', 'id')->all();
        // a later exceptional-year enrollment of the same student means the exception was granted
        $granted = StudentEnrollment::query()->where('is_exceptional_year', true)
            ->whereIn('student_id', array_map(fn ($f) => (int) $f[0]->student_id, $slice))->get(['id', 'student_id']);

        $rows = [];
        foreach ($slice as $i => [$e, $fails, $max]) {
            $rows[] = [
                'serial' => $offset + $i + 1, 'student_name' => $people[$e->id]['name'] ?? null, 'academic_number' => $people[$e->id]['academic_number'] ?? null,
                'level' => $levels[$e->study_year_id] ?? '-', 'enrollment_type' => ResultLabels::enrollmentType($e->enrollment_type),
                'failed_years' => $fails, 'allowed' => $max,
                'exceptional' => $granted->contains(fn ($g) => (int) $g->student_id === (int) $e->student_id && $g->id > $e->id) ? 'نعم' : 'لا',
            ];
        }

        return new ReportResult('lists.exhausted-years', 'الطلبة المستنفذون للسنوات الدراسية', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'level', 'label' => 'المستوى'], ['key' => 'enrollment_type', 'label' => 'صفة القيد'],
            ['key' => 'failed_years', 'label' => 'سنوات الرسوب المتتالية', 'type' => 'int'], ['key' => 'allowed', 'label' => 'المسموح', 'type' => 'int'],
            ['key' => 'exceptional', 'label' => 'أُعطي سنة استثنائية'],
        ], $rows, ['count' => $total], $this->marks->meta($filters, ['notes' => array_values($notes)]), $this->marks->pagination($page, $per, $total));
    }
}
