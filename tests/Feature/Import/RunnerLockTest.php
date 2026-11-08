<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use App\Services\Import\ImportLockTakenException;
use App\Services\Import\ImportRunner;
use App\Services\Import\RunnerLock;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AcademicTestCase;

/** T009 / T018: compare-and-set runner lock with heartbeat, resumable slices, adaptive chunk size. */
class RunnerLockTest extends AcademicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['import.sleep_ms_between_chunks' => 0]);
        $this->actingAs($this->userWithRole('hq_it_office'));
    }

    private function batch(string $phase = 'students'): ImportBatch
    {
        return ImportBatch::createWithNumber(['template_type' => 'students', 'status' => 'validated', 'phase' => $phase, 'rows_total' => 10]);
    }

    public function test_only_one_holder_gets_the_lock(): void
    {
        $lock = app(RunnerLock::class);
        $token = $lock->acquire(1, 'artisan:111');

        $this->assertNotNull($token);
        $this->assertNull($lock->acquire(2, 'http:7'), 'second runner is refused');
        $this->assertSame(1, DB::table('import_runtime_locks')->count());
        $this->assertSame('artisan:111', DB::table('import_runtime_locks')->value('holder'));
    }

    public function test_release_frees_the_lock_and_a_stale_token_cannot_release_another_holders_lock(): void
    {
        $lock = app(RunnerLock::class);
        $first = $lock->acquire(1, 'a');
        $lock->release($first);
        $second = $lock->acquire(1, 'b');
        $this->assertNotNull($second);

        $lock->release($first);
        $this->assertSame('b', DB::table('import_runtime_locks')->value('holder'), 'old token does not release the new lock');
    }

    public function test_a_dead_heartbeat_is_reclaimable_and_a_live_one_is_not(): void
    {
        $lock = app(RunnerLock::class);
        $old = $lock->acquire(1, 'a');
        $this->assertNull($lock->acquire(1, 'b'));

        DB::table('import_runtime_locks')->update(['heartbeat_at' => now()->subSeconds(config('import.heartbeat_dead_seconds') + 5)]);
        $taken = $lock->acquire(1, 'b');
        $this->assertNotNull($taken);
        $this->assertFalse($lock->heartbeat($old), 'the previous holder lost the lock');
        $this->assertTrue($lock->heartbeat($taken));
    }

    public function test_run_slice_throws_lock_taken_with_exit_code_3_and_http_409(): void
    {
        app(RunnerLock::class)->acquire(99, 'someone-else');

        try {
            app(ImportRunner::class)->runSlice($this->batch(), 5);
            $this->fail('lock taken');
        } catch (ImportLockTakenException $e) {
            $this->assertSame(3, $e->exitCode);
            $this->assertSame(409, $e->httpStatus);
        }
    }

    public function test_the_lock_is_released_after_a_slice_and_after_an_exception(): void
    {
        $runner = app(ImportRunner::class);
        $runner->registerPhase('students', fn (ImportBatch $b, int $chunk) => ['processed' => 0, 'done' => true, 'cursor' => null]);
        $runner->runSlice($this->batch(), 5);
        $this->assertSame(0, DB::table('import_runtime_locks')->count());

        $boom = $this->batch();
        $runner->registerPhase('students', function (): never {
            throw new RuntimeException('boom');
        });
        try {
            $runner->runSlice($boom, 5);
            $this->fail('exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame(0, DB::table('import_runtime_locks')->count(), 'released on exception');
    }

    public function test_a_slice_runs_chunks_until_the_phase_is_done_and_persists_the_cursor(): void
    {
        $batch = $this->batch();
        $runner = app(ImportRunner::class);
        $calls = [];
        $runner->registerPhase('students', function (ImportBatch $b, int $chunk) use (&$calls) {
            $calls[] = [$b->cursor_row_id, $chunk];
            $cursor = (int) $b->cursor_row_id + 4;

            return ['processed' => 4, 'done' => $cursor >= 10, 'cursor' => $cursor];
        });

        $result = $runner->runSlice($batch, 5);

        $this->assertSame([null, 4, 8], array_column($calls, 0), 'resumes from the stored cursor');
        $this->assertSame(500, $calls[0][1], 'starts at the default chunk size');
        $this->assertGreaterThan(500, $calls[2][1], 'fast chunks (< 100 ms) double the size');
        $this->assertSame(12, $result->processed);
        $this->assertTrue($result->phaseDone);
        $fresh = $batch->fresh();
        $this->assertSame(12, (int) $fresh->committed_count);
        $this->assertSame(12, (int) $fresh->cursor_row_id);
    }

    public function test_a_batch_without_a_registered_phase_handler_is_left_untouched(): void
    {
        $batch = $this->batch('marks');
        $result = app(ImportRunner::class)->runSlice($batch, 5);

        $this->assertSame(0, $result->processed);
        $this->assertSame('no_handler', $result->reason);
        $this->assertSame(0, (int) $batch->fresh()->committed_count);
    }

    public function test_the_chunk_size_doubles_when_fast_halves_when_slow_and_stays_in_bounds(): void
    {
        $this->assertSame(1000, ImportRunner::nextChunkSize(500, 50));
        $this->assertSame(250, ImportRunner::nextChunkSize(500, 450));
        $this->assertSame(500, ImportRunner::nextChunkSize(500, 200));
        $this->assertSame(2000, ImportRunner::nextChunkSize(1500, 10));
        $this->assertSame(100, ImportRunner::nextChunkSize(150, 900));
    }

    public function test_batch_numbers_follow_imp_year_sequence_and_the_state_machine_is_enforced(): void
    {
        $a = $this->batch();
        $b = $this->batch();
        $this->assertMatchesRegularExpression('/^IMP-\d{4}-0001$/', $a->public_no);
        $this->assertMatchesRegularExpression('/^IMP-\d{4}-0002$/', $b->public_no);

        $a->transitionTo('needs_review');
        $a->transitionTo('approved');
        $a->transitionTo('executing');
        $a->transitionTo('failed');
        $a->transitionTo('executing');
        $a->transitionTo('executed');
        $a->transitionTo('rolling_back');
        $a->transitionTo('rolled_back');

        $this->expectException(\LogicException::class);
        $b->transitionTo('executed');
    }

    public function test_a_batch_can_be_rejected_before_approval_but_not_after(): void
    {
        $ok = $this->batch();
        $ok->transitionTo('rejected');
        $this->assertSame('rejected', $ok->fresh()->status);

        $approved = $this->batch();
        $approved->transitionTo('approved');
        $this->expectException(\LogicException::class);
        $approved->transitionTo('rejected');
    }
}
