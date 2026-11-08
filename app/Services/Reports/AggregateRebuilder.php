<?php

namespace App\Services\Reports;

use App\Models\AggregateSlice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds the slices that exist (a result row per year, branch, level, round; the consolidated FINAL row is never a slice) and
 * (re)builds them one by one. Works with no queue worker: events only mark slices STALE and try one in-process rebuild; the
 * scheduled `reports:rebuild-aggregates --stale` finishes the rest (decision O-1). A slice that fails is left FAILED with its
 * error and NEVER breaks the caller.
 */
class AggregateRebuilder
{
    public function __construct(private readonly AggregateBuilder $builder) {}

    /**
     * @param  ?int[]  $years
     * @param  ?int[]  $branches
     * @param  ?string[]  $rounds
     * @param  ?int[]  $levels
     * @return list<array{0: int, 1: int, 2: int, 3: string}> [year, branch, level, round]
     */
    public function discover(?array $years = null, ?array $branches = null, ?array $rounds = null, ?array $levels = null): array
    {
        // Voided imported rows are NOT filtered here on purpose: a slice that lost rows to a rollback must still be discovered so it is
        // rebuilt (zeroed); the rebuild itself reads through ResultsReadModel, which excludes import_voided_at rows.
        $rows = DB::table('enrollment_results as r')
            ->join('student_enrollments as e', 'e.id', '=', 'r.enrollment_id')
            ->where('r.round', '!=', 'FINAL')
            ->when($years !== null, fn ($q) => $q->whereIn('r.academic_year_id', $years))
            ->when($branches !== null, fn ($q) => $q->whereIn('r.branch_id', $branches))
            ->when($rounds !== null, fn ($q) => $q->whereIn('r.round', $rounds))
            ->when($levels !== null && $levels !== [], fn ($q) => $q->whereIn('e.study_year_id', $levels))
            ->select('r.academic_year_id', 'r.branch_id', 'e.study_year_id as level_id', 'r.round')->distinct()
            ->orderBy('r.academic_year_id')->orderBy('r.branch_id')->orderBy('e.study_year_id')->orderBy('r.round')->get();

        return $rows->map(fn ($r) => [(int) $r->academic_year_id, (int) $r->branch_id, (int) $r->level_id, (string) $r->round])->all();
    }

    /** Marks the slice STALE (creating its row if needed) without reading any result. */
    public function markStale(int $year, int $branch, int $level, string $round): void
    {
        $slice = AggregateSlice::withoutGlobalScopes()->firstOrCreate(
            ['academic_year_id' => $year, 'branch_id' => $branch, 'study_level_id' => $level, 'round' => $round],
            ['approval_state' => AggregateSlice::NONE, 'generation' => 0, 'status' => AggregateSlice::STATUS_STALE],
        );
        if ($slice->status !== AggregateSlice::STATUS_STALE) {
            $slice->forceFill(['status' => AggregateSlice::STATUS_STALE])->save();
        }
    }

    /** Never throws: returns false (slice left FAILED) when the rebuild fails. */
    public function rebuildOne(int $year, int $branch, int $level, string $round, ?int $by = null, bool $force = false): bool
    {
        try {
            $this->builder->rebuild($year, $branch, $level, $round, $by, $force);

            return true;
        } catch (Throwable $e) {
            Log::warning("reports: إعادة بناء الشريحة {$year}/{$branch}/{$level}/{$round} فشلت: " . $e->getMessage());
            try {
                $this->builder->markFailed($year, $branch, $level, $round, $e->getMessage());
            } catch (Throwable) {
                // the marker itself failed: the next scheduled run starts from scratch
            }

            return false;
        }
    }

    /**
     * @param  ?int[]  $years
     * @param  ?int[]  $branches
     * @return array{ok: int, failed: int}
     */
    public function rebuildAll(?array $years = null, ?array $branches = null, ?int $by = null): array
    {
        $ok = $failed = 0;
        foreach ($this->discover($years, $branches) as [$y, $b, $l, $r]) {
            $this->rebuildOne($y, $b, $l, $r, $by, true) ? $ok++ : $failed++;
        }

        return ['ok' => $ok, 'failed' => $failed];
    }

    /** @return array{ok: int, failed: int} STALE and FAILED slices (the failed ones are retried every run) */
    public function rebuildStale(?array $years = null, ?array $branches = null, ?int $by = null): array
    {
        $slices = AggregateSlice::withoutGlobalScopes()->whereIn('status', [AggregateSlice::STATUS_STALE, AggregateSlice::STATUS_FAILED, AggregateSlice::STATUS_BUILDING])
            ->when($years !== null, fn ($q) => $q->whereIn('academic_year_id', $years))
            ->when($branches !== null, fn ($q) => $q->whereIn('branch_id', $branches))
            ->orderBy('id')->get();
        $ok = $failed = 0;
        foreach ($slices as $s) {
            $this->rebuildOne((int) $s->academic_year_id, (int) $s->branch_id, (int) $s->study_level_id, $s->round, $by, true) ? $ok++ : $failed++;
        }

        return ['ok' => $ok, 'failed' => $failed];
    }
}
