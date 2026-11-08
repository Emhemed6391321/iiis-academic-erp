<?php

namespace App\Services\Reports;

use App\Models\AggregateSlice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares stored aggregates with a live recount through ResultsReadModel (research R1). A difference is logged, the slice is
 * marked STALE (the scheduled rebuild repairs it) and counted. Read-only on results; the only write is the STALE marker.
 */
class AggregateVerifier
{
    public function __construct(private readonly AggregateBuilder $builder) {}

    /** @return array{checked: int, different: int, failed: int} */
    public function verify(?int $sample = null): array
    {
        $query = AggregateSlice::withoutGlobalScopes()->where('status', AggregateSlice::STATUS_OK)->where('approval_state', '!=', AggregateSlice::NONE);
        $slices = $sample === null ? $query->orderBy('id')->get() : $query->inRandomOrder()->limit($sample)->get();
        $different = $failed = 0;

        foreach ($slices as $slice) {
            try {
                $problems = $this->differences($slice);
            } catch (Throwable $e) {
                $failed++;
                Log::warning("reports: تعذّر التحقق من الشريحة {$slice->id}: " . $e->getMessage());

                continue;
            }
            if ($problems !== []) {
                $different++;
                Log::warning("reports: المجاميع المخزنة تخالف العدّ الحي في الشريحة {$slice->id}: " . implode(' | ', array_slice($problems, 0, 5)));
                $slice->forceFill(['status' => AggregateSlice::STATUS_STALE, 'error' => mb_substr('اختلاف في التحقق: ' . implode(' | ', array_slice($problems, 0, 5)), 0, 2000)])->save();
            }
        }

        return ['checked' => $slices->count(), 'different' => $different, 'failed' => $failed];
    }

    /** @return list<string> */
    public function differences(AggregateSlice $slice): array
    {
        [$groups, $subjectGroups, $approval] = $this->builder->live((int) $slice->academic_year_id, (int) $slice->branch_id, (int) $slice->study_level_id, $slice->round);
        $problems = [];
        if ($approval !== $slice->approval_state) {
            $problems[] = "approval {$slice->approval_state} != {$approval}";
        }

        $stored = [];
        foreach (DB::table('result_aggregates')->where('slice_id', $slice->id)->where('students_count', '>', 0)->get() as $r) {
            $stored[implode('|', [$r->gender, $r->enrollment_type, $r->is_blind ? 1 : 0, $r->band_code, $r->outcome])] = [(int) $r->students_count, round((float) $r->sum_percentage, 2)];
        }
        $expected = [];
        foreach ($groups as $key => $g) {
            $expected[$key] = [(int) $g['count'], round((float) $g['pct'], 2)];
        }
        $problems = [...$problems, ...$this->compare('طلاب', $expected, $stored)];

        $storedSubjects = [];
        foreach (DB::table('subject_result_aggregates')->where('slice_id', $slice->id)->where('entered_count', '>', 0)->get() as $r) {
            $storedSubjects["{$r->subject_id}|{$r->gender}|{$r->enrollment_type}"] = [(int) $r->entered_count, (int) $r->passed_count, (int) $r->failed_count, (int) $r->absent_count, (int) $r->absent_excused_count];
        }
        $expectedSubjects = [];
        foreach ($subjectGroups as $key => $g) {
            $expectedSubjects[$key] = [(int) $g['entered'], (int) $g['passed'], (int) $g['failed'], (int) $g['absent'], (int) $g['excused']];
        }

        return [...$problems, ...$this->compare('مقررات', $expectedSubjects, $storedSubjects)];
    }

    /**
     * @param  array<string, array<int, int|float>>  $expected
     * @param  array<string, array<int, int|float>>  $stored
     * @return list<string>
     */
    private function compare(string $what, array $expected, array $stored): array
    {
        $out = [];
        foreach ($expected + $stored as $key => $_) {
            $a = $expected[$key] ?? null;
            $b = $stored[$key] ?? null;
            if ($a === null || $b === null || count(array_filter(array_map(fn ($x, $y) => abs($x - $y) > 0.011, $a, $b))) > 0) {
                $out[] = "{$what} {$key}: " . json_encode($a) . ' vs ' . json_encode($b);
            }
        }

        return $out;
    }
}
