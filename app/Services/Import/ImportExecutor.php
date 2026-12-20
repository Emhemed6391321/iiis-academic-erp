<?php

namespace App\Services\Import;

use App\Events\HistoricalImportExecuted;
use App\Models\BackupLedger;
use App\Models\Import\ImportBatch;
use App\Services\Import\Committers\Committer;
use App\Services\Import\Committers\EnrollmentCommitter;
use App\Services\Import\Committers\LegacyNumberCommitter;
use App\Services\Import\Committers\MarkCommitter;
use App\Services\Import\Committers\NumberingCommitter;
use App\Services\Import\Committers\ResultCommitter;
use App\Services\Import\Committers\StudentCommitter;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The execution half of the import: the only code that writes historical data into live tables, and only for an approved
 * batch. It plugs the execution phases into the shared ImportRunner:
 *
 *   students -> legacy                (students file)
 *   enrollments -> results            (enrollments file)
 *   marks                             (marks file)
 *
 * Every chunk is ONE transaction that also stamps the staged rows (status, live table / id), moves the cursor and writes its
 * audit entry, so a chunk is either entirely there or entirely absent. A killed or failed run is resumed from the cursor by
 * the same call; rows already written are recognised by their unique import_row_id and never written twice.
 */
class ImportExecutor
{
    /** Test seam: called after each staged row is handled inside a chunk; a test makes it throw to simulate a kill. */
    public static ?Closure $afterRowHook = null;

    public const PHASES_BY_TYPE = ['students' => ['students', 'legacy'], 'enrollments' => ['enrollments', 'results', 'numbering', 'discrepancy'], 'marks' => ['marks', 'discrepancy']];

    /** phase => staged row type */
    private const ROW_TYPE = ['students' => 'student', 'legacy' => 'student', 'enrollments' => 'enrollment', 'results' => 'enrollment', 'numbering' => 'enrollment', 'marks' => 'mark'];

    /** phases that create the main live record of a staged row (they stamp the row); the others add to it */
    private const MAIN = ['students', 'enrollments', 'marks'];

    private const LIVE_TABLE = ['students' => 'students', 'enrollments' => 'student_enrollments', 'marks' => 'marks'];

    public function __construct(
        private readonly ImportRunner $runner,
        private readonly ImportAuditor $auditor,
        private readonly BatchApprovalService $gate,
        private readonly ImportConcurrency $concurrency,
        private readonly StudentCommitter $students,
        private readonly LegacyNumberCommitter $legacy,
        private readonly EnrollmentCommitter $enrollments,
        private readonly ResultCommitter $results,
        private readonly MarkCommitter $marks,
        private readonly NumberingCommitter $numbering,
        private readonly DiscrepancyAnalyzer $analyzer,
    ) {
        foreach (['students', 'legacy', 'enrollments', 'results', 'numbering', 'marks'] as $phase) {
            $runner->registerPhase($phase, fn (ImportBatch $b, int $n) => $this->chunk($phase, $b, $n));
        }
        $runner->registerPhase('discrepancy', fn (ImportBatch $b, int $n) => $this->analyzer->chunk($b, $n));
        $runner->registerPhase('done', fn () => ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false]);
    }

    public function runner(): ImportRunner
    {
        return $this->runner;
    }

    /** @return array<int, string> the execution phases of a batch, in order */
    public static function phasesFor(ImportBatch $batch): array
    {
        return self::PHASES_BY_TYPE[$batch->template_type] ?? [];
    }

    // ---- start / resume ---------------------------------------------------------------------------------------

    /**
     * Moves an approved batch to `executing` (or a failed / interrupted one back to it) after the safety checks.
     *
     * @return string started|resumed|already
     * @throws ImportException
     */
    public function start(ImportBatch $batch): string
    {
        $batch->refresh();
        if ($batch->status === 'executed') {
            return 'already';
        }
        if (! in_array($batch->status, ['approved', 'failed', 'executing'], true) || $batch->approved_by === null) {
            throw new ImportException('BATCH_NOT_APPROVED', 'لا تُنفَّذ إلا دفعة معتمدة (الحالة الحالية: ' . (BatchPresenter::STATUS_LABELS[$batch->status] ?? $batch->status) . ').', 409);
        }
        $first = self::phasesFor($batch)[0] ?? throw new ImportException('BATCH_NOT_APPROVED', 'نوع الدفعة غير قابل للتنفيذ.', 409);

        if ($batch->status === 'approved') {
            $backup = $this->gate->requireBackup(); // the approval may be hours old; the backup must be fresh at the moment of writing
            $this->gate->requireDisk();
            if ($this->concurrency->busyStudents($batch) !== []) {
                throw new ImportException('STUDENT_BUSY', 'دفعة أخرى قيد التنفيذ تمسّ الطالب نفسه؛ انتظر اكتمالها.', 409);
            }
            DB::transaction(function () use ($batch, $backup, $first): void {
                $batch->forceFill(['backup_ledger_id' => $backup['id'], 'started_at' => now(), 'phase' => $first, 'cursor_row_id' => 0, 'last_error' => null, 'failed_phase' => null]);
                $batch->transitionTo('executing');
                $this->auditor->batchEvent('IMPORT_STARTED', $batch, ['backup_ledger_id' => $backup['id'], 'rows' => (int) $batch->rows_total], null, null, 'approved');
            });

            return 'started';
        }

        $stored = $batch->backup_ledger_id === null ? null : BackupLedger::query()->find($batch->backup_ledger_id);
        if ($stored === null || ! ($stored->verifyIntegrity()['valid'] ?? false)) {
            throw new ImportException('BACKUP_REQUIRED', 'النسخة الاحتياطية المرتبطة بالدفعة لم تعد سليمة؛ خذ نسخة موثّقة جديدة قبل الاستئناف.');
        }
        $old = $batch->status;
        DB::transaction(function () use ($batch, $first, $old): void {
            $phase = in_array($batch->failed_phase, self::phasesFor($batch), true) ? $batch->failed_phase : (in_array($batch->phase, self::phasesFor($batch), true) ? $batch->phase : $first);
            $batch->forceFill(['phase' => $phase, 'last_error' => null, 'failed_phase' => null]);
            if ($old === 'failed') {
                $batch->cursor_row_id = 0; // rows that failed are looked at again
                $batch->transitionTo('executing');
            } else {
                $batch->save();
            }
            $this->auditor->batchEvent('IMPORT_STARTED', $batch, ['resume' => true, 'phase' => $phase, 'cursor' => (int) $batch->cursor_row_id], null, null, $old);
        });

        return 'resumed';
    }

    // ---- run --------------------------------------------------------------------------------------------------

    /**
     * Runs slices until the batch is executed, fails, or the time budget is spent.
     *
     * @throws ImportLockTakenException when another run holds the import lock
     */
    public function advance(ImportBatch $batch, int $budgetSec): ImportBatch
    {
        $deadline = microtime(true) + max(1, $budgetSec);
        do {
            $batch->refresh();
            if ($batch->status !== 'executing') {
                break;
            }
            if ($batch->phase === 'done') {
                $this->finalize($batch);

                break;
            }
            try {
                $this->runner->runSlice($batch, max(1, (int) ceil($deadline - microtime(true))));
            } catch (ImportLockTakenException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->fail($batch, $e);
                throw $e;
            }
        } while (microtime(true) < $deadline);

        return $batch->refresh();
    }

    /** A chunk threw: its transaction is already rolled back; record the failure outside it. */
    private function fail(ImportBatch $batch, Throwable $e): void
    {
        $batch->refresh();
        if ($batch->status !== 'executing') {
            return;
        }
        $phase = in_array($batch->phase, ImportBatch::PHASES, true) ? $batch->phase : null;
        $batch->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000), 'failed_phase' => $phase]);
        $batch->transitionTo('failed');
        try {
            $this->auditor->chunkFailed($batch, (string) $phase, 0, 0, $e->getMessage());
        } catch (Throwable $audit) {
            Log::error('import chunk failure could not be audited: ' . $audit->getMessage());
        }
    }

    private function finalize(ImportBatch $batch): void
    {
        $failedRows = (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'failed')->count();
        if ($failedRows > 0) {
            $phases = self::phasesFor($batch);
            $batch->forceFill(['failed_phase' => $phases[0] ?? null, 'last_error' => "تعذّر تنفيذ {$failedRows} صفاً بسبب تعارض مع سجلات موجودة؛ راجع تقرير الأخطاء. ما نُفّذ قبلها سليم ويمكن الاستئناف أو التراجع."]);
            $batch->transitionTo('failed');
            $this->auditor->chunkFailed($batch, (string) ($phases[0] ?? ''), 0, 0, $batch->last_error);

            return;
        }
        $summary = $this->summary($batch);
        DB::transaction(function () use ($batch, $summary): void {
            $batch->forceFill(['phase' => 'done', 'finished_at' => now(), 'last_error' => null, 'failed_phase' => null]);
            $batch->transitionTo('executed');
            $this->auditor->batchEvent('IMPORT_COMPLETED', $batch, $summary + ['committed_count' => (int) $batch->committed_count], null, null, 'executing');
        });
        Event::dispatch(new HistoricalImportExecuted($batch->id, $summary['academic_year_ids'], $summary['branch_ids']));
    }

    /** @return array{academic_year_ids: int[], branch_ids: int[]} */
    private function summary(ImportBatch $batch): array
    {
        $years = [];
        $branches = [];
        foreach (['student_enrollments' => ['academic_year_id', 'branch_id'], 'mark_sheets' => ['academic_year_id', 'branch_id'], 'enrollment_results' => ['academic_year_id', 'branch_id']] as $table => [$y, $b]) {
            foreach (DB::table($table)->where('import_batch_id', $batch->id)->distinct()->get([$y, $b]) as $r) {
                $years[(int) $r->{$y}] = true;
                $branches[(int) $r->{$b}] = true;
            }
        }
        $ids = fn (array $m) => array_keys($m);
        sort($years);

        return ['academic_year_ids' => $ids($years), 'branch_ids' => $ids($branches)];
    }

    // ---- one chunk --------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function chunk(string $phase, ImportBatch $batch, int $size): array
    {
        $cursor = (int) $batch->cursor_row_id;
        $q = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('row_type', self::ROW_TYPE[$phase])->where('id', '>', $cursor);
        match ($phase) {
            'students' => $q->whereIn('status', ['valid', 'failed'])->whereIn('planned_action', ['create', 'link']),
            'enrollments', 'marks' => $q->whereIn('status', ['valid', 'failed']),
            default => $q->where('status', 'committed'),
        };
        $rows = $q->orderBy('id')->limit($size)->get()->all();

        if ($rows === []) {
            $order = self::phasesFor($batch);
            $next = $order[array_search($phase, $order, true) + 1] ?? 'done';
            $batch->phase = $next;

            return ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false]; // the slice ends at a phase change: the runner picks its handler once per slice
        }

        $result = $this->committer($phase)->commit($batch, $rows);
        $this->settle($phase, $batch, $rows, $result);
        $processed = count(array_filter($result['live'], fn ($v, $k) => $v !== null && ! isset($result['failed'][$k]), ARRAY_FILTER_USE_BOTH));

        return [
            'processed' => $processed, 'main' => in_array($phase, self::MAIN, true), 'done' => false, 'cursor' => (int) end($rows)->id,
            'first_row_no' => (int) $rows[0]->file_row_no, 'last_row_no' => (int) end($rows)->file_row_no, 'ids' => $result['created'],
        ];
    }

    private function committer(string $phase): Committer
    {
        return match ($phase) {
            'students' => $this->students, 'legacy' => $this->legacy, 'enrollments' => $this->enrollments, 'results' => $this->results, 'numbering' => $this->numbering, 'marks' => $this->marks,
        };
    }

    /**
     * @param  array<int, object>  $rows
     * @param  array{live: array<int, ?int>, created: int[], failed: array<int, string>, notes: array<int, array{0: string, 1: string}>}  $r
     */
    private function settle(string $phase, ImportBatch $batch, array $rows, array $r): void
    {
        $now = now()->toDateTimeString();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }
        if (in_array($phase, self::MAIN, true)) {
            foreach ($r['live'] as $rowId => $liveId) {
                if (isset($r['failed'][$rowId])) {
                    continue;
                }
                DB::table('import_rows')->where('id', $rowId)->update(['status' => 'committed', 'live_table' => self::LIVE_TABLE[$phase], 'live_id' => $liveId, 'updated_at' => $now]);
                if (($byId[$rowId]->status ?? null) === 'failed') {
                    DB::table('import_issues')->where('import_row_id', $rowId)->whereIn('code', ['E_EXEC_CONFLICT', 'E_DUP_LIVE'])->whereNull('resolved_at')->update(['resolved_at' => $now, 'updated_at' => $now]);
                }
            }
            foreach ($r['failed'] as $rowId => $reason) {
                DB::table('import_rows')->where('id', $rowId)->update(['status' => 'failed', 'updated_at' => $now]);
                $this->issue($batch, $byId[$rowId], $r['notes'][$rowId][0] ?? 'E_EXEC_CONFLICT', $reason, $now);
            }
        }
        foreach ($r['notes'] as $rowId => [$code, $message]) {
            if (! isset($r['failed'][$rowId]) && isset($byId[$rowId])) {
                $this->issue($batch, $byId[$rowId], $code, $message, $now);
            }
        }
    }

    private function issue(ImportBatch $batch, object $row, string $code, string $reason, string $now): void
    {
        if (DB::table('import_issues')->where('import_row_id', $row->id)->where('code', $code)->whereNull('resolved_at')->exists()) {
            return;
        }
        DB::table('import_issues')->insert([
            'import_batch_id' => $batch->id, 'import_row_id' => $row->id, 'column_name' => null, 'code' => $code, 'severity' => ValidationCatalog::severity($code),
            'message_ar' => ValidationCatalog::message((int) $row->file_row_no, null, null, $reason), 'value' => null, 'resolved_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
