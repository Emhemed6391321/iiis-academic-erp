<?php

namespace App\Services\Reports;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Models\AggregateSlice;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds ONE slice (year, branch, level, round) of derived report aggregates from ResultsReadModel and nothing else
 * (INTEGRATION 2: "passed" and "approved" are derived once, by 005). One grouping pass over the slice, a second pass over the
 * subject lines only when the source changed; upsert in batches; keys that disappeared are ZEROED, never deleted (Constitution I).
 * Background context: the aggregate tables are written through the query builder, so no branch scope can hide rows.
 * No SQLite-specific SQL (portable upsert; CASE-free).
 */
class AggregateBuilder
{
    public function __construct(private readonly ResultsReadModel $results) {}

    public function rebuild(int $yearId, int $branchId, int $levelId, string $round, ?int $by = null, bool $force = false): AggregateSlice
    {
        $slice = $this->sliceRow($yearId, $branchId, $levelId, $round);

        [$groups, $rows, $meta] = $this->studentPass($yearId, $branchId, $levelId, $round);
        $fingerprint = hash('sha256', json_encode([$meta['count'], $meta['max_updated_at'], $meta['approval'], $groups]));

        if (! $force && $slice->source_fingerprint === $fingerprint) {
            if ($slice->status !== AggregateSlice::STATUS_OK) { // a marker only: the data is current, no new generation
                $slice->forceFill(['status' => AggregateSlice::STATUS_OK, 'error' => null, 'built_at' => now()])->save();
            }

            return $slice;
        }

        [$subjectGroups, $partial] = $this->subjectPass($rows, $round);

        return DB::transaction(function () use ($slice, $groups, $subjectGroups, $meta, $fingerprint, $partial, $by) {
            $this->writeStudentRows($slice, $meta['approval'], $groups);
            $this->writeSubjectRows($slice, $meta['approval'], $subjectGroups);
            $slice->forceFill([
                'approval_state' => $meta['approval'], 'generation' => $slice->generation + 1, 'source_fingerprint' => $fingerprint,
                'is_partial' => $partial, 'built_at' => now(), 'built_by' => $by, 'status' => AggregateSlice::STATUS_OK, 'error' => null,
            ])->save();

            return $slice;
        });
    }

    /**
     * A live recount (no write) for `reports:verify-aggregates`.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>, 2: string} student groups, subject groups, approval state
     */
    public function live(int $yearId, int $branchId, int $levelId, string $round): array
    {
        [$groups, $rows, $meta] = $this->studentPass($yearId, $branchId, $levelId, $round);
        [$subjectGroups] = $this->subjectPass($rows, $round);

        return [$groups, $subjectGroups, $meta['approval']];
    }

    public function markFailed(int $yearId, int $branchId, int $levelId, string $round, string $error): void
    {
        $this->sliceRow($yearId, $branchId, $levelId, $round)->forceFill([
            'status' => AggregateSlice::STATUS_FAILED, 'error' => mb_substr($error, 0, 2000),
        ])->save();
    }

    private function sliceRow(int $yearId, int $branchId, int $levelId, string $round): AggregateSlice
    {
        return AggregateSlice::withoutGlobalScopes()->firstOrCreate(
            ['academic_year_id' => $yearId, 'branch_id' => $branchId, 'study_level_id' => $levelId, 'round' => $round],
            ['approval_state' => AggregateSlice::NONE, 'generation' => 0, 'status' => AggregateSlice::STATUS_STALE],
        )->refresh();
    }

    /**
     * @return array{0: array<string, array<string, mixed>>, 1: list<array{0: int, 1: string, 2: string, 3: string}>, 2: array{count: int, max_updated_at: ?string, approval: string}}
     */
    private function studentPass(int $yearId, int $branchId, int $levelId, string $round): array
    {
        $groups = [];
        $rows = [];
        $count = 0;
        $max = null;
        $preliminary = false;
        $any = false;

        /** @var ResultRow $row */
        foreach ($this->results->slice($yearId, $branchId, $levelId, $round) as $row) {
            $any = true;
            $count++;
            $updated = $row->updated_at === null ? null : (string) (is_object($row->updated_at) && method_exists($row->updated_at, 'format') ? $row->updated_at->format('Y-m-d H:i:s') : $row->updated_at);
            if ($updated !== null && ($max === null || strcmp($updated, $max) > 0)) {
                $max = $updated;
            }
            $preliminary = $preliminary || $row->approval_state !== AggregateSlice::APPROVED;
            $gender = self::gender($row->gender);
            $key = implode('|', [$gender, $row->enrollment_type, $row->is_blind ? 1 : 0, $row->band_code ?? 'NONE', $row->stat_outcome]);
            $g = $groups[$key] ?? ['gender' => $gender, 'enrollment_type' => $row->enrollment_type, 'is_blind' => $row->is_blind, 'band_code' => $row->band_code ?? 'NONE', 'outcome' => $row->stat_outcome, 'count' => 0, 'pct' => 0.0, 'exam' => 0.0];
            $g['count']++;
            $g['pct'] += (float) ($row->percentage ?? 0);
            $g['exam'] += (float) ($row->exam_total ?? 0);
            $groups[$key] = $g;
            $rows[] = [$row->enrollment_id, $gender, $row->enrollment_type, $row->source];
        }
        ksort($groups);
        foreach ($groups as &$g) {
            $g['pct'] = round($g['pct'], 4);
            $g['exam'] = round($g['exam'], 2);
        }
        unset($g);

        return [$groups, $rows, ['count' => $count, 'max_updated_at' => $max, 'approval' => ! $any ? AggregateSlice::NONE : ($preliminary ? AggregateSlice::PRELIMINARY : AggregateSlice::APPROVED)]];
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3: string}>  $rows
     * @return array{0: array<string, array<string, mixed>>, 1: bool}
     */
    private function subjectPass(array $rows, string $round): array
    {
        $groups = [];
        $partial = false;
        foreach ($rows as [$enrollmentId, $gender, $type, $source]) {
            $lines = 0;
            foreach ($this->results->subjectRows($enrollmentId, $round) as $line) {
                $lines++;
                $outcome = (string) ($line['outcome'] ?? '');
                if (! in_array($outcome, ['PASS', 'FAIL', 'ABSENT'], true)) {
                    continue; // exempt (blind / intisab) and undecided lines are not "entered"
                }
                $subjectId = (int) $line['subject_id'];
                $key = "{$subjectId}|{$gender}|{$type}";
                $g = $groups[$key] ?? ['subject_id' => $subjectId, 'gender' => $gender, 'enrollment_type' => $type, 'entered' => 0, 'passed' => 0, 'failed' => 0, 'absent' => 0, 'excused' => 0, 'pct' => 0.0];
                $g['entered']++;
                if ($outcome === 'PASS') {
                    $g['passed']++;
                } elseif ($outcome === 'FAIL') {
                    $g['failed']++;
                } elseif (in_array('ABSENT_EXCUSED', (array) (($line['detail'] ?? [])['reason_codes'] ?? []), true)) {
                    $g['excused']++;
                } else {
                    $g['absent']++;
                }
                if ($outcome !== 'ABSENT') {
                    $g['pct'] += (float) (($line['detail'] ?? [])['percentage'] ?? 0);
                }
                $groups[$key] = $g;
            }
            if ($lines === 0 && $source === 'IMPORTED_OFFICIAL') {
                $partial = true; // an imported official result without its subject lines: the subject reports cover it only partly
            }
        }
        ksort($groups);

        return [$groups, $partial];
    }

    /** @param  array<string, array<string, mixed>>  $groups */
    private function writeStudentRows(AggregateSlice $slice, string $approval, array $groups): void
    {
        $now = now();
        $existing = DB::table('result_aggregates')->where('slice_id', $slice->id)->get(['id', 'gender', 'enrollment_type', 'is_blind', 'band_code', 'outcome', 'students_count']);
        $stale = [];
        foreach ($existing as $e) {
            $key = implode('|', [$e->gender, $e->enrollment_type, $e->is_blind ? 1 : 0, $e->band_code, $e->outcome]);
            if (! isset($groups[$key]) && (int) $e->students_count > 0) {
                $stale[] = $e->id;
            }
        }
        foreach (array_chunk($stale, 400) as $ids) { // zero, never delete (derived rows stay)
            DB::table('result_aggregates')->whereIn('id', $ids)->update(['students_count' => 0, 'sum_percentage' => 0, 'sum_exam_total' => 0, 'approval_state' => $approval, 'updated_at' => $now]);
        }

        $values = [];
        foreach ($groups as $g) {
            $values[] = [
                'slice_id' => $slice->id, 'academic_year_id' => $slice->academic_year_id, 'branch_id' => $slice->branch_id, 'study_level_id' => $slice->study_level_id,
                'round' => $slice->round, 'approval_state' => $approval, 'gender' => $g['gender'], 'enrollment_type' => $g['enrollment_type'], 'is_blind' => $g['is_blind'],
                'band_code' => $g['band_code'], 'outcome' => $g['outcome'], 'students_count' => $g['count'], 'sum_percentage' => $g['pct'], 'sum_exam_total' => $g['exam'],
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($values, (int) config('reports.rebuild_batch', 500)) as $batch) {
            DB::table('result_aggregates')->upsert($batch, ['slice_id', 'gender', 'enrollment_type', 'is_blind', 'band_code', 'outcome'], ['academic_year_id', 'branch_id', 'study_level_id', 'round', 'approval_state', 'students_count', 'sum_percentage', 'sum_exam_total', 'updated_at']);
        }
    }

    /** @param  array<string, array<string, mixed>>  $groups */
    private function writeSubjectRows(AggregateSlice $slice, string $approval, array $groups): void
    {
        $now = now();
        $existing = DB::table('subject_result_aggregates')->where('slice_id', $slice->id)->get(['id', 'subject_id', 'gender', 'enrollment_type', 'entered_count']);
        $stale = [];
        foreach ($existing as $e) {
            if (! isset($groups["{$e->subject_id}|{$e->gender}|{$e->enrollment_type}"]) && (int) $e->entered_count > 0) {
                $stale[] = $e->id;
            }
        }
        foreach (array_chunk($stale, 400) as $ids) {
            DB::table('subject_result_aggregates')->whereIn('id', $ids)->update([
                'entered_count' => 0, 'passed_count' => 0, 'failed_count' => 0, 'absent_count' => 0, 'absent_excused_count' => 0, 'sum_mark_pct' => 0,
                'approval_state' => $approval, 'updated_at' => $now,
            ]);
        }

        $values = [];
        foreach ($groups as $g) {
            $values[] = [
                'slice_id' => $slice->id, 'academic_year_id' => $slice->academic_year_id, 'branch_id' => $slice->branch_id, 'study_level_id' => $slice->study_level_id,
                'round' => $slice->round, 'approval_state' => $approval, 'subject_id' => $g['subject_id'], 'gender' => $g['gender'], 'enrollment_type' => $g['enrollment_type'],
                'entered_count' => $g['entered'], 'passed_count' => $g['passed'], 'failed_count' => $g['failed'], 'absent_count' => $g['absent'],
                'absent_excused_count' => $g['excused'], 'sum_mark_pct' => round($g['pct'], 4), 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($values, (int) config('reports.rebuild_batch', 500)) as $batch) {
            DB::table('subject_result_aggregates')->upsert($batch, ['slice_id', 'subject_id', 'gender', 'enrollment_type'], ['academic_year_id', 'branch_id', 'study_level_id', 'round', 'approval_state', 'entered_count', 'passed_count', 'failed_count', 'absent_count', 'absent_excused_count', 'sum_mark_pct', 'updated_at']);
        }
    }

    public static function gender(?string $gender): string
    {
        return in_array($gender, ['MALE', 'FEMALE'], true) ? $gender : 'UNKNOWN';
    }
}
