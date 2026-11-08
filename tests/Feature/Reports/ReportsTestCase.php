<?php

namespace Tests\Feature\Reports;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/**
 * Feature 008 fixtures: results are written straight into enrollment_results / subject_results / result_releases (the
 * tables 005 owns), because reports only ever READ them (through ResultsReadModel). No rule engine is involved.
 */
abstract class ReportsTestCase extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected int $yearId;
    protected int $year2Id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $lifecycle = app(AcademicYearLifecycleService::class);
        $this->yearId = $lifecycle->create(['code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30'])->id;
        $this->year2Id = $lifecycle->create(['code' => '2032-2033', 'name' => 'عام 2032-2033', 'start_date' => '2032-09-01', 'end_date' => '2033-06-30'])->id;
        FeatureSwitch::set('reports_statistics', true);
    }

    protected function closeModule(): void
    {
        FeatureSwitch::set('reports_statistics', false);
    }

    /** @return int[] */
    protected function subjectIds(int $n = 3): array
    {
        return Subject::query()->orderBy('id')->limit($n)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    protected function release(Branch|int $branch, string $state, string $round = 'FIRST', ?int $yearId = null): ResultRelease
    {
        return ResultRelease::withoutGlobalScopes()->updateOrCreate(
            ['branch_id' => $branch instanceof Branch ? $branch->id : $branch, 'academic_year_id' => $yearId ?? $this->yearId, 'round' => $round],
            ['state' => $state],
        );
    }

    /**
     * One student, enrollment, enrollment_results row (and optional subject_results rows).
     *
     * Options: year, level (1..3), gender, type, blind, stat (PASSED|FAILED|ABSENT|ABSENT_EXCUSED|PENDING|TRANSFERRED),
     * pct, exam_total, band, round, source, subjects [subjectId => PASS|FAIL|ABSENT|EXCUSED|EXEMPT], name.
     *
     * @param  array<string, mixed>  $o
     */
    protected function makeResult(Branch $branch, array $o = []): StudentEnrollment
    {
        $yearId = $o['year'] ?? $this->yearId;
        $round = $o['round'] ?? 'FIRST';
        $type = $o['type'] ?? 'REGULAR';
        $stat = $o['stat'] ?? 'PASSED';
        $student = $this->enrollStudent($branch, array_filter([
            'gender' => $o['gender'] ?? 'MALE',
            'study_type' => $type === 'INTISAB' ? 'INTISAB' : 'REGULAR',
            'first_name' => $o['name'] ?? null,
            'has_disability' => ! empty($o['blind']) ? true : null,
            'disability_type' => ! empty($o['blind']) ? 'بصرية' : null,
        ], fn ($v) => $v !== null));
        $enrollment = app(EnrollmentLedger::class)->create([
            'student_id' => $student->id, 'academic_year_id' => $yearId, 'study_year_id' => $this->level($o['level'] ?? 1)->id,
            'branch_id' => $branch->id, 'enrollment_type' => $type, 'source' => 'MANUAL', 'department_id' => $student->department_id,
        ]);
        if ($stat === 'TRANSFERRED') {
            DB::table('student_enrollments')->where('id', $enrollment->id)->update(['annual_status' => 'TRANSFERRED']);
        }

        $outcome = match ($stat) {
            'PASSED' => 'PROMOTED', 'FAILED', 'ABSENT', 'ABSENT_EXCUSED', 'TRANSFERRED' => 'FAILED', default => 'SECOND_ROUND',
        };
        $detail = ['exam_total' => $o['exam_total'] ?? 100.0, 'all_absent' => match ($stat) { 'ABSENT' => 'UNEXCUSED', 'ABSENT_EXCUSED' => 'EXCUSED', default => null }];
        $now = now();
        DB::table('enrollment_results')->insert([
            'branch_id' => $branch->id, 'academic_year_id' => $yearId, 'enrollment_id' => $enrollment->id, 'round' => $round,
            'source' => $o['source'] ?? 'COMPUTED', 'state' => 'APPROVED', 'outcome' => $outcome,
            'percentage' => $o['pct'] ?? 70.0, 'grade_band' => $o['band'] ?? 'GOOD', 'detail' => json_encode($detail),
            'created_at' => $now, 'updated_at' => $o['updated_at'] ?? $now,
        ]);
        foreach (($o['subjects'] ?? []) as $subjectId => $status) {
            DB::table('subject_results')->insert([
                'branch_id' => $branch->id, 'enrollment_id' => $enrollment->id, 'subject_id' => $subjectId, 'round' => $round,
                'source' => $o['source'] ?? 'COMPUTED', 'state' => 'APPROVED',
                'outcome' => $status === 'EXCUSED' ? 'ABSENT' : $status,
                'detail' => json_encode(['percentage' => $o['subject_pct'] ?? 60.0, 'reason_codes' => $status === 'EXCUSED' ? ['ABSENT_EXCUSED'] : []]),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
    }

    /** Branch-level scenario: $n passed + $f failed in one branch and a release in the given state. */
    protected function cohort(Branch $branch, int $passed, int $failed, string $state, array $extra = []): void
    {
        for ($i = 0; $i < $passed; $i++) {
            $this->makeResult($branch, ['stat' => 'PASSED'] + $extra);
        }
        for ($i = 0; $i < $failed; $i++) {
            $this->makeResult($branch, ['stat' => 'FAILED', 'pct' => 30.0] + $extra);
        }
        $this->release($branch, $state, $extra['round'] ?? 'FIRST', $extra['year'] ?? null);
    }

    protected function rebuildAll(): void
    {
        app(\App\Services\Reports\AggregateRebuilder::class)->rebuildAll();
    }

    protected function hq(): User
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    protected function year(int $id): AcademicYear
    {
        return AcademicYear::findOrFail($id);
    }
}
