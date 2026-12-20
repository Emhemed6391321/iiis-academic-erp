<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Staging pipeline = the four staging phases plugged into the ImportRunner:
 *   convert -> parse -> validate -> completeness   (uploaded -> parsing -> parsed -> validating -> validated | needs_review)
 * Every phase works from a cursor stored on the batch, so any run (HTTP slice, `import:run`) can stop at any moment and
 * be repeated. NOTHING here writes to students, enrollments, marks, results or any other live table; the only tables
 * written are import_batches, import_rows, import_issues and the scratch import_row_keys.
 */
class StagingPipeline
{
    /** Statuses in which a staging run still has work to do. */
    public const ACTIVE = ['uploaded', 'parsing', 'parsed', 'validating'];

    public function __construct(
        private readonly ImportRunner $runner,
        private readonly StagingParser $parser,
        private readonly RowValidator $validator,
        private readonly ImportAuditor $auditor,
    ) {
        $runner->registerPhase('convert', fn (ImportBatch $b, int $n) => $this->parser->convert($b, $n), false);
        $runner->registerPhase('parse', fn (ImportBatch $b, int $n) => $this->parser->parse($b, $n));
        $runner->registerPhase('validate', fn (ImportBatch $b, int $n) => $this->validate($b, $n));
        $runner->registerPhase('completeness', fn (ImportBatch $b, int $n) => $this->completeness($b, $n));
    }

    public function runner(): ImportRunner
    {
        return $this->runner;
    }

    /**
     * Runs slices until the batch leaves the staging statuses (or reaches one of $stopAt) or the time budget is spent.
     *
     * @param  string[]  $stopAt
     * @throws ImportLockTakenException when another runner holds the lock
     */
    public function advance(ImportBatch $batch, int $budgetSec, array $stopAt = []): ImportBatch
    {
        $deadline = microtime(true) + max(1, $budgetSec);
        do {
            $batch->refresh();
            if (! in_array($batch->status, self::ACTIVE, true) || in_array($batch->status, $stopAt, true)) {
                break;
            }
            if ($batch->phase === null || ! in_array($batch->phase, ImportBatch::STAGING_PHASES, true)) {
                $batch->phase = 'convert';
                $batch->save();
            }
            try {
                $slice = $this->runner->runSlice($batch, max(1, (int) ceil($deadline - microtime(true))));
            } catch (ImportLockTakenException $e) {
                throw $e;
            } catch (Throwable $e) {
                $batch->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000), 'failed_phase' => in_array($batch->phase, ImportBatch::PHASES, true) ? $batch->phase : null])->save();
                throw $e;
            }
            if ($slice->reason === 'no_handler') {
                break;
            }
        } while (microtime(true) < $deadline);

        return $batch->refresh();
    }

    // ---- validate (pass 1: row level) ------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validate(ImportBatch $batch, int $chunk): array
    {
        if ($batch->status === 'parsed') {
            $batch->transitionTo('validating');
        }
        $cursor = (int) $batch->cursor_row_id;
        $rows = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('id', '>', $cursor)->orderBy('id')->limit($chunk)->get()->all();

        if ($rows === []) {
            DB::table('import_row_keys')->where('import_batch_id', $batch->id)->delete(); // scratch, emptied after validation
            $batch->phase = 'completeness';

            return ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false];
        }

        $r = $this->validator->validateChunk($batch, $rows);
        $this->persist($batch, $r['issues'], $r['valid'], $r['invalid']);
        foreach (array_chunk($r['keys'], 300) as $part) {
            DB::table('import_row_keys')->insert($part);
        }
        foreach ($r['matches'] as $rowId => [$status, $studentId, $planned]) {
            DB::table('import_rows')->where('id', $rowId)->update(['match_status' => $status, 'matched_student_id' => $studentId, 'planned_action' => $planned]);
        }
        $batch->error_count = (int) $batch->error_count + $r['blockers'];
        $batch->warning_count = (int) $batch->warning_count + $r['warnings'];
        $batch->years_json = json_encode(array_values(array_unique(array_merge((array) json_decode((string) $batch->years_json, true), $r['years']))), JSON_UNESCAPED_UNICODE);

        return ['processed' => count($rows), 'done' => false, 'cursor' => (int) end($rows)->id, 'audit' => false];
    }

    // ---- completeness (pass 2: one person at a time) ---------------------------------------------------------

    /** @return array<string, mixed> */
    private function completeness(ImportBatch $batch, int $chunk): array
    {
        $rows = [];
        if ($batch->template_type !== 'students') {
            $cursor = (int) $batch->cursor_row_id;
            // only rows that survived the row-level pass: a row already rejected must not shape its person's year order
            $q = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'valid')->whereNotNull('identity_key');
            if ($cursor > 0) {
                $last = DB::table('import_rows')->where('id', $cursor)->first(['id', 'identity_key']);
                $q->where('identity_key', '>=', $last->identity_key) // lets the index start at the cursor
                    ->where(fn ($w) => $w->where('identity_key', '>', $last->identity_key)->orWhere(fn ($x) => $x->where('identity_key', $last->identity_key)->where('id', '>', $last->id)));
            }
            $rows = $q->orderBy('identity_key')->orderBy('id')->limit($chunk)->get()->all();
            if (count($rows) === $chunk) { // never cut a person's rows in half
                $tail = end($rows);
                $rest = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'valid')->where('identity_key', $tail->identity_key)->where('id', '>', $tail->id)->orderBy('id')->get()->all();
                $rows = array_merge($rows, $rest);
            }
        }

        if ($rows === []) {
            $this->finish($batch);

            return ['processed' => 0, 'done' => true, 'cursor' => 0, 'audit' => false];
        }

        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->identity_key][] = $row;
        }
        $issues = [];
        $invalid = [];
        $blockers = $warnings = 0;
        foreach ($groups as $group) {
            $r = $this->validator->completeness($batch, $group);
            $issues = array_merge($issues, $r['issues']);
            $invalid = array_merge($invalid, $r['invalid']);
            $blockers += $r['blockers'];
            $warnings += $r['warnings'];
        }
        $this->persist($batch, $issues, [], $invalid);
        $batch->error_count = (int) $batch->error_count + $blockers;
        $batch->warning_count = (int) $batch->warning_count + $warnings;

        return ['processed' => count($rows), 'done' => false, 'cursor' => (int) end($rows)->id, 'audit' => false];
    }

    private function finish(ImportBatch $batch): void
    {
        $batch->transitionTo('validated');
        $pending = DB::table('import_rows')->where('import_batch_id', $batch->id)->whereIn('match_status', ['needs_review', 'conflict'])->exists();
        if ($pending) {
            $batch->transitionTo('needs_review');
        }
        $batch->phase = null;
        $batch->cursor_row_id = 0;
        $batch->save();
        $this->auditor->batchEvent('IMPORT_VALIDATED', $batch, [
            'rows' => (int) $batch->rows_total, 'errors' => (int) $batch->error_count, 'warnings' => (int) $batch->warning_count, 'pending_matches' => $pending,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $issues
     * @param  int[]  $valid
     * @param  int[]  $invalid
     */
    private function persist(ImportBatch $batch, array $issues, array $valid, array $invalid): void
    {
        foreach (array_chunk($issues, 100) as $part) {
            DB::table('import_issues')->insert($part);
        }
        $now = now()->toDateTimeString();
        foreach (array_chunk($valid, 500) as $part) {
            DB::table('import_rows')->whereIn('id', $part)->where('status', 'pending')->update(['status' => 'valid', 'updated_at' => $now]);
        }
        foreach (array_chunk($invalid, 500) as $part) {
            DB::table('import_rows')->whereIn('id', $part)->whereIn('status', ['pending', 'valid'])->update(['status' => 'invalid', 'updated_at' => $now]);
        }
    }
}
