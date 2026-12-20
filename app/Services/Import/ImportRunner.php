<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use App\Support\Database\WalCheckpoint;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Skeleton of the resumable import executor shared by `import:run` and the small-batch HTTP slice.
 *
 *  - one runner at a time (RunnerLock compare-and-set + heartbeat; a second one gets ImportLockTakenException);
 *  - a slice works on the batch's CURRENT phase from the stored cursor, in chunks that each run in ONE transaction
 *    together with their audit entry (a failed audit write rolls the chunk back);
 *  - chunk size adapts: doubled when a chunk took < 100 ms, halved above 400 ms, always within [chunk_min, chunk_max];
 *  - phases are plugged in by later stories with registerPhase(); a phase handler is
 *    fn(ImportBatch $batch, int $chunkSize): array{processed:int, done:bool, cursor:?int, first_row_no?:int, last_row_no?:int, ids?:int[]}
 *    and reads its resume point from $batch->cursor_row_id; moving to the NEXT phase is the handler's/story's decision.
 */
class ImportRunner
{
    /** @var array<string, Closure> */
    private array $phases = [];

    public function __construct(private readonly RunnerLock $lock, private readonly ImportAuditor $auditor) {}

    /** @var string[] phases whose handler is NOT wrapped in the runner's transaction */
    private array $plainPhases = [];

    public function registerPhase(string $phase, Closure $handler, bool $transactional = true): void
    {
        $this->phases[$phase] = $handler;
        $this->plainPhases = array_values(array_diff($this->plainPhases, [$phase]));
        if (! $transactional) {
            $this->plainPhases[] = $phase;
        }
    }

    public function hasPhase(string $phase): bool
    {
        return isset($this->phases[$phase]);
    }

    public static function nextChunkSize(int $current, int $elapsedMs): int
    {
        $min = (int) config('import.chunk_min', 100);
        $max = (int) config('import.chunk_max', 2000);
        $next = match (true) {
            $elapsedMs < (int) config('import.chunk_fast_ms', 100) => $current * 2,
            $elapsedMs > (int) config('import.chunk_slow_ms', 400) => intdiv($current, 2),
            default => $current,
        };

        return max($min, min($max, $next));
    }

    public function runSlice(ImportBatch $batch, int $budgetSec): SliceResult
    {
        $holder = app()->runningInConsole() ? 'artisan:' . getmypid() : 'http:' . (Auth::id() ?? 0);
        $token = $this->lock->acquire($batch->id, $holder);
        if ($token === null) {
            throw new ImportLockTakenException($this->lock->holder());
        }

        try {
            $phase = (string) $batch->phase;
            $handler = $this->phases[$phase] ?? null;
            if ($handler === null) {
                return new SliceResult(reason: 'no_handler');
            }

            $chunk = (int) config($phase === 'marks' ? 'import.chunk_marks' : 'import.chunk_default', 500);
            $deadline = microtime(true) + max(1, $budgetSec);
            $processed = 0;
            $chunks = 0;
            $done = false;

            do {
                $startedAt = microtime(true);
                $work = function () use ($batch, $handler, $chunk, $phase) {
                    $r = $handler($batch, $chunk);
                    $count = (int) ($r['processed'] ?? 0);
                    // Staging phases (convert/parse/validate) write no live record, so they return audit=false; the
                    // batch-level events (uploaded, validated) are written by the phase itself.
                    if ($count > 0 && ($r['audit'] ?? true)) {
                        $this->auditor->chunkCommitted($batch, $phase, (int) ($r['first_row_no'] ?? 0), (int) ($r['last_row_no'] ?? 0), array_values($r['ids'] ?? []));
                        if ($r['main'] ?? true) { // later phases revisit the same rows
                            $batch->committed_count = (int) $batch->committed_count + $count;
                        }
                    }
                    $batch->cursor_row_id = $r['cursor'] ?? $batch->cursor_row_id;
                    $batch->save();

                    return $r;
                };
                // A plain phase manages its own transactions (a long file conversion must not hold the write lock).
                $outcome = in_array($phase, $this->plainPhases, true) ? $work() : DB::transaction($work);

                $processed += (int) ($outcome['processed'] ?? 0);
                $chunks++;
                $done = (bool) ($outcome['done'] ?? false);
                $chunk = self::nextChunkSize($chunk, (int) round((microtime(true) - $startedAt) * 1000));

                if (! $this->lock->heartbeat($token)) {
                    throw new ImportLockTakenException($this->lock->holder()); // reclaimed while we ran: stop at the chunk boundary
                }
                $this->checkpointWal($chunks);
                if (! $done && microtime(true) < $deadline && (int) config('import.sleep_ms_between_chunks', 50) > 0) {
                    usleep((int) config('import.sleep_ms_between_chunks', 50) * 1000);
                }
            } while (! $done && microtime(true) < $deadline);

            return new SliceResult($processed, $done, $done ? 'done' : 'budget', $chunks, $chunk);
        } finally {
            $this->lock->release($token);
        }
    }

    /** Keeps the WAL file from growing during a long import (no-op on other drivers). */
    private function checkpointWal(int $chunks): void
    {
        $every = (int) config('import.wal_checkpoint_every_chunks', 50);
        if ($every > 0 && $chunks % $every === 0) {
            WalCheckpoint::passive();
        }
    }
}
