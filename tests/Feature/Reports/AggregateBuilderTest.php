<?php

namespace Tests\Feature\Reports;

use App\Models\AggregateSlice;
use App\Models\ResultAggregate;
use App\Models\SubjectResultAggregate;
use App\Services\Reports\AggregateBuilder;
use Illuminate\Support\Facades\DB;

/** T006: the builder reads ONLY ResultsReadModel and produces counts that equal a manual count (SC-002). */
class AggregateBuilderTest extends ReportsTestCase
{
    private function build(FakeResultsReadModel $fake, ?int $level = null): AggregateSlice
    {
        return (new AggregateBuilder($fake))->rebuild($this->yearId, $this->branchA->id, $level ?? $this->level(1)->id, 'FIRST');
    }

    private function line(int $subjectId, string $outcome, float $pct = 60.0, bool $excused = false): array
    {
        return ['subject_id' => $subjectId, 'outcome' => $outcome, 'state' => 'COMPUTED', 'source' => 'COMPUTED',
            'detail' => ['percentage' => $pct, 'reason_codes' => $excused ? ['ABSENT_EXCUSED'] : []]];
    }

    /** @return array{0: FakeResultsReadModel, 1: int[]} */
    private function scenario(): array
    {
        [$s1, $s2] = $this->subjectIds(2);
        $y = $this->yearId;
        $b = $this->branchA->id;
        $l = $this->level(1)->id;
        $rows = [
            FakeResultsReadModel::row(1, $y, $b, $l, ['gender' => 'MALE', 'stat' => 'PASSED', 'pct' => 80, 'band' => 'GOOD']),
            FakeResultsReadModel::row(2, $y, $b, $l, ['gender' => 'FEMALE', 'stat' => 'PASSED', 'pct' => 90, 'band' => 'EXCELLENT']),
            FakeResultsReadModel::row(3, $y, $b, $l, ['gender' => 'MALE', 'stat' => 'FAILED', 'pct' => 30, 'band' => 'WEAK']),
            FakeResultsReadModel::row(4, $y, $b, $l, ['gender' => 'MALE', 'stat' => 'ABSENT_EXCUSED', 'pct' => null, 'band' => null]),
            FakeResultsReadModel::row(5, $y, $b, $l, ['gender' => 'FEMALE', 'stat' => 'PASSED', 'type' => 'INTISAB', 'pct' => 70, 'band' => 'GOOD']),
            FakeResultsReadModel::row(6, $y, $b, $l, ['gender' => 'MALE', 'stat' => 'PASSED', 'blind' => true, 'pct' => 75, 'band' => 'GOOD']),
        ];
        $subjects = [
            1 => [$this->line($s1, 'PASS', 80), $this->line($s2, 'PASS', 80)],
            2 => [$this->line($s1, 'PASS', 90), $this->line($s2, 'PASS', 90)],
            3 => [$this->line($s1, 'FAIL', 30), $this->line($s2, 'ABSENT', 0)],
            4 => [$this->line($s1, 'ABSENT', 0, true), $this->line($s2, 'ABSENT', 0, true)],
            5 => [$this->line($s1, 'PASS', 70)],           // intisab: one subject row only
            6 => [$this->line($s1, 'PASS', 75), $this->line($s2, 'EXEMPT', 0)], // blind: exempt subject is not "entered"
        ];

        return [new FakeResultsReadModel($rows, $subjects), [$s1, $s2]];
    }

    public function test_student_level_counts_equal_a_manual_count(): void
    {
        [$fake] = $this->scenario();
        $slice = $this->build($fake);

        $this->assertSame('OK', $slice->status);
        $this->assertSame('APPROVED', $slice->approval_state);
        $by = fn (string $outcome) => (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('outcome', $outcome)->sum('students_count');
        $this->assertSame(4, $by('PASSED'));
        $this->assertSame(1, $by('FAILED'));
        $this->assertSame(1, $by('ABSENT_EXCUSED'), 'excused absence is its own outcome, never failed');
        $this->assertSame(6, (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->sum('students_count'));

        $male = (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('gender', 'MALE')->sum('students_count');
        $female = (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('gender', 'FEMALE')->sum('students_count');
        $this->assertSame([4, 2], [$male, $female]);
        $this->assertSame(1, (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('enrollment_type', 'INTISAB')->sum('students_count'));
        $this->assertSame(1, (int) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('is_blind', true)->sum('students_count'));
        $this->assertEqualsWithDelta(80 + 90 + 30 + 70 + 75, (float) ResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->sum('sum_percentage'), 0.001, 'null percentages add nothing');
    }

    public function test_subject_counts_use_the_actual_subjects_only(): void
    {
        [$fake, [$s1, $s2]] = $this->scenario();
        $slice = $this->build($fake);
        $sum = fn (int $subject, string $col) => (int) SubjectResultAggregate::withoutGlobalScopes()->where('slice_id', $slice->id)->where('subject_id', $subject)->sum($col);

        // subject 1: passed 1,2,5,6 ; failed 3 ; excused 4 -> entered 6
        $this->assertSame([6, 4, 1, 0, 1], [$sum($s1, 'entered_count'), $sum($s1, 'passed_count'), $sum($s1, 'failed_count'), $sum($s1, 'absent_count'), $sum($s1, 'absent_excused_count')]);
        // subject 2: passed 1,2 ; absent (unexcused) 3 ; excused 4 ; intisab has no row ; blind exempt is not entered -> entered 4
        $this->assertSame([4, 2, 0, 1, 1], [$sum($s2, 'entered_count'), $sum($s2, 'passed_count'), $sum($s2, 'failed_count'), $sum($s2, 'absent_count'), $sum($s2, 'absent_excused_count')]);
    }

    public function test_rebuild_is_idempotent_and_skips_when_the_fingerprint_is_unchanged(): void
    {
        [$fake] = $this->scenario();
        $first = $this->build($fake);
        $rows = ResultAggregate::withoutGlobalScopes()->orderBy('id')->get()->toArray();
        $calls = $fake->subjectCalls;

        $second = $this->build($fake);

        $this->assertSame($first->generation, $second->generation, 'same source -> no new generation');
        $this->assertSame($first->source_fingerprint, $second->source_fingerprint);
        $this->assertSame($rows, ResultAggregate::withoutGlobalScopes()->orderBy('id')->get()->toArray());
        $this->assertSame($calls, $fake->subjectCalls, 'unchanged fingerprint avoids the heavy per-enrollment subject pass');
        $this->assertSame(1, AggregateSlice::withoutGlobalScopes()->count());
    }

    public function test_a_changed_source_bumps_the_generation_and_stale_keys_are_zeroed_not_deleted(): void
    {
        [$fake] = $this->scenario();
        $first = $this->build($fake);
        $keysBefore = ResultAggregate::withoutGlobalScopes()->count();

        $log = [];
        DB::listen(function ($q) use (&$log): void {
            $log[] = $q->sql;
        });
        $fake->rows = array_slice($fake->rows, 0, 2); // students 3..6 vanished from the source
        $second = $this->build($fake);

        $this->assertSame([], array_values(array_filter($log, fn ($s) => preg_match('/^\s*delete\b/i', $s) === 1)), 'no DELETE statement');
        $this->assertGreaterThan($first->generation, $second->generation);
        $this->assertSame($keysBefore, ResultAggregate::withoutGlobalScopes()->count(), 'rows stay');
        $this->assertSame(2, (int) ResultAggregate::withoutGlobalScopes()->sum('students_count'));
        $this->assertSame(0, (int) ResultAggregate::withoutGlobalScopes()->where('outcome', 'FAILED')->sum('students_count'));
    }

    public function test_approval_state_follows_the_row_and_preliminary_is_kept_apart(): void
    {
        $y = $this->yearId;
        $b = $this->branchA->id;
        $l = $this->level(1)->id;
        $fake = new FakeResultsReadModel([FakeResultsReadModel::row(1, $y, $b, $l, ['approval' => 'PRELIMINARY'])]);

        $slice = $this->build($fake);

        $this->assertSame('PRELIMINARY', $slice->approval_state);
        $this->assertSame(['PRELIMINARY'], ResultAggregate::withoutGlobalScopes()->pluck('approval_state')->unique()->values()->all());
    }

    public function test_imported_official_results_with_missing_subject_rows_are_flagged_partial(): void
    {
        $y = $this->yearId;
        $b = $this->branchA->id;
        $l = $this->level(1)->id;
        $fake = new FakeResultsReadModel([FakeResultsReadModel::row(1, $y, $b, $l, ['source' => 'IMPORTED_OFFICIAL'])], []);

        $this->assertTrue($this->build($fake)->is_partial);
        $this->assertFalse((new AggregateBuilder(new FakeResultsReadModel([FakeResultsReadModel::row(1, $y, $b, $l, ['round' => 'FIRST'])], [1 => [$this->line($this->subjectIds(1)[0], 'PASS')]])))
            ->rebuild($y, $b, $this->level(2)->id, 'FIRST')->is_partial);
    }

    public function test_an_empty_source_gives_an_empty_slice(): void
    {
        $slice = $this->build(new FakeResultsReadModel());

        $this->assertSame('NONE', $slice->approval_state);
        $this->assertSame('OK', $slice->status);
        $this->assertSame(0, (int) ResultAggregate::withoutGlobalScopes()->sum('students_count'));
    }

    public function test_the_builder_never_writes_outside_the_aggregate_tables(): void
    {
        [$fake] = $this->scenario();
        $writes = [];
        DB::listen(function ($q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\s+(?:or\s+\w+\s+)?(?:into\s+)?["`]?(\w+)/i', $q->sql, $m) === 1) {
                $writes[] = strtolower($m[2]);
            }
        });
        $this->build($fake);

        $this->assertSame([], array_values(array_diff(array_unique($writes), ['aggregate_slices', 'result_aggregates', 'subject_result_aggregates'])));
    }
}
