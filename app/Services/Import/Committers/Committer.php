<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use App\Services\Import\ImportExecutor;
use App\Services\Import\ImportLookups;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Shared machinery of the committers. A committer receives the staged rows of ONE chunk (it already runs inside the chunk's
 * transaction) and returns what it did:
 *   live    row id => id of the live record (or the one it linked to)
 *   created ids of the live records created now, in creation order (the chunk audit hashes them)
 *   failed  row id => Arabic reason (the row is marked failed; the rest of the chunk is unaffected)
 *   notes   row id => [code, message] non-blocking findings to record
 *
 * Idempotency: every live record carries import_row_id (unique). A row whose live record already exists is recognised by it
 * and is never inserted again. A bulk insert that hits a unique key is retried row by row, each inside its own savepoint, so
 * only the offending row fails.
 */
abstract class Committer
{
    public function __construct(protected readonly ImportLookups $lookups) {}

    /**
     * @param  array<int, object>  $rows  import_rows lines of this chunk
     * @return array{live: array<int, ?int>, created: int[], failed: array<int, string>, notes: array<int, array{0: string, 1: string}>}
     */
    abstract public function commit(ImportBatch $batch, array $rows): array;

    /** @return array{live: array<int, ?int>, created: int[], failed: array<int, string>, notes: array<int, array{0: string, 1: string}>} */
    protected function result(): array
    {
        return ['live' => [], 'created' => [], 'failed' => [], 'notes' => []];
    }

    /** @return array<int, int> import_row_id => live id for records that already exist (any voided state) */
    protected function existing(string $table, array $rowIds): array
    {
        $out = [];
        foreach (array_chunk($rowIds, 500) as $part) {
            foreach (DB::table($table)->whereIn('import_row_id', $part)->get(['id', 'import_row_id']) as $r) {
                $out[(int) $r->import_row_id] = (int) $r->id;
            }
        }

        return $out;
    }

    /**
     * Inserts records keyed by import row id. Returns [rowId => failure message] for the rows that could not be inserted.
     *
     * @param  array<int, array<string, mixed>>  $records  rowId => record
     * @return array<int, string>
     */
    protected function insertRecords(string $table, array $records): array
    {
        if ($records === []) {
            return [];
        }
        $columns = max(1, count(reset($records)));
        $per = max(1, intdiv((int) config('import.max_sql_variables', 30000), $columns));
        $failed = [];
        foreach (array_chunk($records, $per, true) as $part) {
            try {
                DB::transaction(fn () => DB::table($table)->insert(array_values($part)));
            } catch (UniqueConstraintViolationException) {
                foreach ($part as $rowId => $record) {
                    try {
                        DB::transaction(fn () => DB::table($table)->insert($record));
                    } catch (UniqueConstraintViolationException $e) {
                        $failed[$rowId] = $this->conflictMessage($e);
                    }
                }
            }
        }

        return $failed;
    }

    protected function conflictMessage(Throwable $e): string
    {
        $msg = $e->getMessage();
        if (preg_match('/UNIQUE constraint failed: ([\w\.,\s]+)/', $msg, $m) === 1) {
            return 'تعارض مع سجل موجود في النظام (مفتاح فريد: ' . trim($m[1]) . ').';
        }

        return 'تعارض مع سجل موجود في النظام (قيد فريد).';
    }

    /** Test seam: lets a test interrupt the chunk after a row is handled ("kill"); a no-op in production. */
    protected function afterRow(ImportBatch $batch, string $phase): void
    {
        if (ImportExecutor::$afterRowHook !== null) {
            (ImportExecutor::$afterRowHook)($batch, $phase);
        }
    }
}
