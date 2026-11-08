<?php

namespace App\Services\Import;

use App\Events\HistoricalImportExecuted;
use App\Models\Import\ImportBatch;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whole-batch logical rollback (US11, FR-032). NOTHING is deleted: every record the batch created gets import_voided_at (the
 * NotVoided scope then hides it), in the reverse order of creation, in chunks that each run in ONE transaction together with their
 * audit entry. Fields a reviewer overwrote on a pre-existing student are restored exactly from import_field_changes, but only
 * while the live value is still the imported one; a value changed since is left alone and flagged revert_conflict.
 *
 * Stateless resume: the remaining work is always "rows of this batch that are not voided yet", so a killed run is simply
 * started again. The batch stays `rolling_back` while work remains; a second rollback of a rolled-back batch changes nothing.
 * Academic numbers of voided students stay on their rows (voided, not erased), so the generator never hands them out again.
 */
class BatchRollbackService
{
    /** Test seam: called inside a chunk after it voided its rows, with the phase name; a test throws to simulate a kill. */
    public static ?Closure $afterChunkHook = null;

    /** template type => ordered stages: phase => tables (reverse order of creation). */
    public const STAGES = [
        'students' => ['legacy' => ['legacy_study_numbers'], 'students' => ['students']],
        'enrollments' => ['results' => ['subject_results', 'enrollment_results'], 'enrollments' => ['student_enrollments']],
        'marks' => ['results' => ['subject_results', 'enrollment_results'], 'marks' => ['marks', 'mark_sheets']], // results: COMPUTED rows a computed-mode year stored
    ];

    public function __construct(
        private readonly RollbackUsageDetector $usage,
        private readonly ImportAuditor $auditor,
        private readonly RunnerLock $lock,
    ) {}

    // ---- start / resume -----------------------------------------------------------------------------------------

    /**
     * @return string started|resumed|already
     * @throws ImportException
     */
    public function begin(ImportBatch $batch, ?User $actor, string $reason): string
    {
        $batch->refresh();
        if ($batch->status === 'rolled_back') {
            return 'already';
        }
        if ($batch->status === 'rolling_back') {
            return 'resumed';
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ImportException('REASON_REQUIRED', 'سبب التراجع مطلوب (5 أحرف على الأقل).');
        }
        if (! in_array($batch->status, ['executed', 'failed'], true) || $batch->started_at === null) {
            throw new ImportException('BATCH_STATE', 'لا يُتراجع إلا عن دفعة نُفّذت أو توقف تنفيذها (الحالة الحالية: ' . (BatchPresenter::STATUS_LABELS[$batch->status] ?? $batch->status) . ').', 409);
        }
        $usages = $this->usage->usages($batch);
        if ($usages !== []) {
            throw new ImportException('ROLLBACK_BLOCKED', 'لا يمكن التراجع: سجلات هذه الدفعة استُعملت في عمليات لاحقة.', 422, [], ['usages' => $usages]);
        }

        $first = array_key_first(self::STAGES[$batch->template_type]);
        $old = $batch->status;
        DB::transaction(function () use ($batch, $actor, $reason, $first, $old): void {
            $batch->forceFill(['phase' => $first, 'cursor_row_id' => 0, 'rolled_back_by' => $actor?->id, 'rolled_back_reason' => $reason, 'last_error' => null, 'failed_phase' => null]);
            $batch->transitionTo('rolling_back');
            $this->auditor->batchEvent('IMPORT_ROLLBACK_STARTED', $batch, ['committed_count' => (int) $batch->committed_count], $reason, $actor?->id, $old);
        });

        return 'started';
    }

    // ---- run ----------------------------------------------------------------------------------------------------

    /**
     * Voids chunks until the batch is rolled back or the time budget is spent.
     *
     * @throws ImportLockTakenException
     */
    public function advance(ImportBatch $batch, int $budgetSec, int $chunk = 500): ImportBatch
    {
        $holder = app()->runningInConsole() ? 'artisan:' . getmypid() : 'http:' . (auth()->id() ?? 0);
        $token = $this->lock->acquire($batch->id, $holder);
        if ($token === null) {
            throw new ImportLockTakenException($this->lock->holder());
        }
        try {
            $deadline = microtime(true) + max(1, $budgetSec);
            $summary = null;
            do {
                $batch->refresh();
                if ($batch->status !== 'rolling_back') {
                    break;
                }
                $summary ??= $this->summary($batch);
                try {
                    $finished = DB::transaction(fn () => $this->step($batch, max(1, $chunk)));
                } catch (Throwable $e) {
                    $batch->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                    try {
                        $this->auditor->chunkFailed($batch, (string) $batch->phase, 0, 0, $e->getMessage());
                    } catch (Throwable $audit) {
                        Log::error('import rollback failure could not be audited: ' . $audit->getMessage());
                    }
                    throw $e;
                }
                if (! $this->lock->heartbeat($token)) {
                    throw new ImportLockTakenException($this->lock->holder());
                }
                if ($finished) {
                    Event::dispatch(new HistoricalImportExecuted($batch->id, $summary['academic_year_ids'], $summary['branch_ids']));

                    break;
                }
            } while (microtime(true) < $deadline);
        } finally {
            $this->lock->release($token);
        }

        return $batch->refresh();
    }

    /** One transaction: voids one chunk (or moves on / finishes). @return bool true when the whole rollback is finished */
    private function step(ImportBatch $batch, int $chunk): bool
    {
        $stages = self::STAGES[$batch->template_type];
        $phases = array_keys($stages);
        $phase = in_array($batch->phase, $phases, true) ? $batch->phase : $phases[0];

        if ($phase === 'students' && $this->revertFieldChanges($batch, $chunk)) {
            return false; // a chunk of field restorations was done
        }
        foreach ($stages[$phase] as $table) {
            $ids = $this->remaining($batch, $table)->orderBy('id')->limit($chunk)->pluck('id')->map(fn ($v) => (int) $v)->all();
            if ($ids === []) {
                continue;
            }
            $now = now()->toDateTimeString();
            DB::table($table)->whereIn('id', $ids)->update(['import_voided_at' => $now]);
            $batch->forceFill(['phase' => $phase, 'cursor_row_id' => end($ids)])->save();
            $this->auditor->batchEvent('IMPORT_ROLLBACK_CHUNK', $batch, ['phase' => $phase, 'table' => $table, 'count' => count($ids), 'ids_sha256' => ImportAuditor::idsHash($ids)]);
            if (self::$afterChunkHook !== null) {
                (self::$afterChunkHook)($phase, $table);
            }

            return false;
        }

        $next = $phases[array_search($phase, $phases, true) + 1] ?? null;
        if ($next !== null) {
            $batch->forceFill(['phase' => $next, 'cursor_row_id' => 0])->save();

            return false;
        }

        $now = now();
        DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'committed')->update(['status' => 'voided', 'updated_at' => $now->toDateTimeString()]);
        $reason = (string) $batch->rolled_back_reason;
        $batch->forceFill(['phase' => 'done', 'rolled_back_at' => $now, 'last_error' => null]);
        $batch->transitionTo('rolled_back');
        $this->auditor->batchEvent('IMPORT_ROLLED_BACK', $batch, ['committed_count' => (int) $batch->committed_count], $reason, $batch->rolled_back_by, 'rolling_back');

        return true;
    }

    /** rows of the batch not voided yet; a sheet is voided only when no live mark (of any batch) remains in it */
    private function remaining(ImportBatch $batch, string $table): \Illuminate\Database\Query\Builder
    {
        $q = DB::table($table)->where('import_batch_id', $batch->id)->whereNull('import_voided_at');
        if ($table === 'mark_sheets') {
            $q->whereNotExists(fn ($m) => $m->from('marks')->whereColumn('marks.mark_sheet_id', 'mark_sheets.id')->whereNull('marks.import_voided_at'));
        }

        return $q;
    }

    /** Restores overwritten fields of pre-existing students. @return bool whether any change was looked at in this chunk */
    private function revertFieldChanges(ImportBatch $batch, int $chunk): bool
    {
        $changes = DB::table('import_field_changes')->where('import_batch_id', $batch->id)->whereNull('reverted_at')->where('revert_conflict', false)->orderBy('id')->limit($chunk)->get();
        if ($changes->isEmpty()) {
            return false;
        }
        $diff = app(FieldDiffService::class);
        $now = now()->toDateTimeString();
        $reverted = [];
        foreach ($changes as $change) {
            $live = DB::table('students')->where('id', $change->student_id)->first();
            if ($live === null || ! isset(FieldDiffService::OVERWRITABLE[$change->field])) {
                DB::table('import_field_changes')->where('id', $change->id)->update(['revert_conflict' => true, 'updated_at' => $now]);

                continue;
            }
            $current = $diff->liveValue($live, $change->field);
            if ($current === $change->new_value) {
                DB::table('students')->where('id', $change->student_id)->update([$change->field => $change->old_value, 'updated_at' => $now]);
                DB::table('import_field_changes')->where('id', $change->id)->update(['reverted_at' => $now, 'updated_at' => $now]);
                $reverted[] = (int) $change->id;
            } elseif ($current === $change->old_value) {
                DB::table('import_field_changes')->where('id', $change->id)->update(['reverted_at' => $now, 'updated_at' => $now]); // was never applied
            } else {
                DB::table('import_field_changes')->where('id', $change->id)->update(['revert_conflict' => true, 'updated_at' => $now]);
            }
        }
        $this->auditor->batchEvent('IMPORT_ROLLBACK_CHUNK', $batch, ['phase' => 'students', 'table' => 'import_field_changes', 'count' => count($reverted), 'ids_sha256' => ImportAuditor::idsHash($reverted)]);
        if (self::$afterChunkHook !== null) {
            (self::$afterChunkHook)('students', 'import_field_changes');
        }

        return true;
    }

    /** @return array{academic_year_ids: int[], branch_ids: int[]} the years and institutes the batch touched (read before anything is voided) */
    private function summary(ImportBatch $batch): array
    {
        $years = [];
        $branches = [];
        foreach (['student_enrollments', 'mark_sheets', 'enrollment_results'] as $table) {
            foreach (DB::table($table)->where('import_batch_id', $batch->id)->distinct()->get(['academic_year_id', 'branch_id']) as $r) {
                $years[(int) $r->academic_year_id] = true;
                $branches[(int) $r->branch_id] = true;
            }
        }
        $y = array_keys($years);
        $b = array_keys($branches);
        sort($y);
        sort($b);

        return ['academic_year_ids' => $y, 'branch_ids' => $b];
    }
}
