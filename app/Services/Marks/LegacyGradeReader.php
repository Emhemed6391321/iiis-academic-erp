<?php

namespace App\Services\Marks;

use App\Models\Marks\AcademicYearGradeSystem;
use Illuminate\Support\Facades\DB;

/**
 * Feature 004 / US9 / FR-032: read-only view of the legacy grade tables (grade_batches, student_grades). It issues
 * SELECT statements only and maps columns per data-model "Legacy mapping"; derived legacy columns (total_grade,
 * letter_grade, status, every *_total) are never selected, so they cannot reach a response.
 */
class LegacyGradeReader
{
    public const SYSTEM_LABELS = [
        AcademicYearGradeSystem::LEGACY => 'النظام القديم (للقراءة فقط)',
        AcademicYearGradeSystem::MARKS => 'نظام رصد الدرجات الجديد',
    ];

    public const UNDEFINED_PERIOD = 'غير محدد';

    /** Raw legacy column => [component, term or null]. Only raw (typed-in) values; nothing derived. */
    public const COLUMN_MAP = [
        'coursework_grade' => ['COURSEWORK', null],
        'semester_work_total' => ['COURSEWORK', null],
        'final_exam_grade' => ['EXAM', null],
        'semester_final_exam' => ['EXAM', 'S1'],
        'second_semester_final_exam' => ['EXAM', 'S2'],
        'period1_activities' => ['PERIOD', 'P1'],
        'period1_written' => ['PERIOD', 'P1'],
        'period1_exam' => ['PERIOD', 'P1'],
        'period2_activities' => ['PERIOD', 'P2'],
        'period2_written' => ['PERIOD', 'P2'],
        'period2_exam' => ['PERIOD', 'P2'],
        'year_end_exam' => ['DIPLOMA_EXAM', null],
        'second_round_grade' => ['EXAM', 'SECOND_ROUND'],
    ];

    private const BATCH_STATUS = [
        'DRAFT' => 'draft', 'SUBMITTED_TO_HQ' => 'branch_approved', 'HQ_REJECTED' => 'returned',
        'HQ_APPROVED' => 'central_approved', 'FINAL_ARCHIVED' => 'central_approved',
    ];

    /** The system that owns a year; a year with no stored decision belongs to the new system (as the backfill does). */
    public function systemOf(int $yearId): string
    {
        $system = DB::table('academic_year_grade_systems')->where('academic_year_id', $yearId)->value('system');

        return $system === AcademicYearGradeSystem::LEGACY ? AcademicYearGradeSystem::LEGACY : AcademicYearGradeSystem::MARKS;
    }

    public function yearExists(int $yearId): bool
    {
        return DB::table('academic_years')->where('id', $yearId)->exists();
    }

    /** @return list<array<string, mixed>> */
    public function years(?int $branchId, array $sectionIds = []): array
    {
        $systems = DB::table('academic_year_grade_systems')->pluck('system', 'academic_year_id');
        $counts = DB::table('grade_batches')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            // a section user counts only the batches that hold a grade of a student of their sections
            ->when($sectionIds !== [], fn ($q) => $q->whereExists(fn ($e) => $this->mineOnly($e->select(DB::raw(1))->from('student_grades as g')->whereColumn('g.grade_batch_id', 'grade_batches.id'), $sectionIds, 'grade_batches.academic_year_id')))
            ->selectRaw('academic_year_id, COUNT(*) as c')->groupBy('academic_year_id')->pluck('c', 'academic_year_id');

        $out = [];
        foreach (DB::table('academic_years')->orderByDesc('id')->get(['id', 'code', 'name']) as $year) {
            $system = ($systems[$year->id] ?? null) === AcademicYearGradeSystem::LEGACY ? AcademicYearGradeSystem::LEGACY : AcademicYearGradeSystem::MARKS;
            $out[] = [
                'academic_year_id' => (int) $year->id, 'code' => $year->code, 'name' => $year->name,
                'system' => $system, 'system_label' => self::SYSTEM_LABELS[$system],
                'read_only' => $system === AcademicYearGradeSystem::LEGACY,
                'legacy_batches' => (int) ($counts[$year->id] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * One page of legacy grade rows for a year, newest batch first. $branchId null means every branch (HQ only).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function grades(int $yearId, ?int $branchId, int $page, int $perPage, array $sectionIds = [], ?string $search = null): array
    {
        $base = DB::table('student_grades as g')
            ->join('grade_batches as b', 'b.id', '=', 'g.grade_batch_id')
            ->where('b.academic_year_id', $yearId)
            ->when($branchId !== null, fn ($q) => $q->where('b.branch_id', $branchId));
        if (\App\Support\StudentSearch::words($search) !== []) {
            // the student's name or number (every word), or the course name, over the whole year
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $search)) . '%';
            $base->where(fn ($w) => $w
                ->whereIn('g.student_id', \App\Support\StudentSearch::apply(DB::table('students'), $search)->select('id'))
                ->orWhereIn('g.course_id', DB::table('courses')->where('name', 'like', $like)->select('id')));
        }
        if ($sectionIds !== []) {
            $this->mineOnly($base, $sectionIds, 'b.academic_year_id');
        }
        $total = (clone $base)->count('g.id');

        $columns = array_map(fn ($c) => "g.{$c}", array_keys(self::COLUMN_MAP));
        $rows = $base
            ->leftJoin('students as s', 's.id', '=', 'g.student_id')
            ->leftJoin('courses as c', 'c.id', '=', 'g.course_id')
            ->orderBy('b.id', 'desc')->orderBy('g.id')
            ->forPage($page, $perPage)
            ->get(array_merge([
                'g.id as grade_id', 'g.grade_batch_id', 'g.student_id', 'g.course_id',
                'b.branch_id', 'b.study_year_id', 'b.semester', 'b.exam_type', 'b.status as batch_status',
                's.first_name', 's.father_name', 's.grandfather_name', 's.family_name', 'c.name as course_name',
            ], $columns));

        return ['rows' => $rows->map(fn ($r) => $this->mapRow($r))->all(), 'total' => $total];
    }

    /** Keeps the grade rows (alias g) whose student is enrolled, in that batch's year, in one of the given sections. */
    private function mineOnly($query, array $sectionIds, string $yearColumn)
    {
        return $query->whereExists(fn ($e) => $e->select(DB::raw(1))->from('student_enrollments as se')
            ->whereColumn('se.student_id', 'g.student_id')->whereColumn('se.academic_year_id', $yearColumn)
            ->whereNull('se.voided_at')->whereNull('se.import_voided_at')->whereIn('se.department_id', $sectionIds));
    }

    /** @return array<string, mixed> */
    private function mapRow(object $r): array
    {
        $marks = [];
        foreach (self::COLUMN_MAP as $column => [$component, $term]) {
            if ($r->{$column} === null) {
                continue;
            }
            $marks[] = [
                'source_column' => $column, 'component' => $component,
                'period' => $term ?? self::UNDEFINED_PERIOD, 'value' => (float) $r->{$column},
            ];
        }

        return [
            'grade_id' => (int) $r->grade_id, 'batch_id' => (int) $r->grade_batch_id, 'branch_id' => (int) $r->branch_id,
            'study_year_id' => (int) $r->study_year_id,
            'student_id' => (int) $r->student_id,
            'student_name' => trim(implode(' ', array_filter([$r->first_name, $r->father_name, $r->grandfather_name, $r->family_name]))),
            'course_id' => (int) $r->course_id, 'course_name' => $r->course_name,
            'term' => 'S' . (int) $r->semester, 'period_kind' => self::UNDEFINED_PERIOD,
            'round' => $r->exam_type === 'SECOND_ROUND' ? 'SECOND' : 'FIRST',
            'batch_status' => self::BATCH_STATUS[$r->batch_status] ?? $r->batch_status,
            'marks' => $marks,
        ];
    }
}
