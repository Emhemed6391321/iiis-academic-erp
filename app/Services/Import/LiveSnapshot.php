<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Count and sha256 of the VISIBLE rows (import_voided_at is null) of the live tables an import touches. Taken before a rehearsal and
 * compared after a full rollback: they must be identical (SC-009). Rows are streamed by id in pages (no table is held in memory) and
 * `updated_at` is left out of the hash on purpose: restoring an overwritten field is exact, but the row's touch time moves.
 */
class LiveSnapshot
{
    public const TABLES = ['students', 'legacy_study_numbers', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'];

    /** @return array<string, array{count: int, sha256: string}|null> */
    public function take(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $out[$table] = null;

                continue;
            }
            $ctx = hash_init('sha256');
            $count = 0;
            $last = 0;
            $voidable = Schema::hasColumn($table, 'import_voided_at');
            while (true) {
                $q = DB::table($table)->where('id', '>', $last)->orderBy('id')->limit(2000);
                if ($voidable) {
                    $q->whereNull('import_voided_at');
                }
                $page = $q->get();
                if ($page->isEmpty()) {
                    break;
                }
                foreach ($page as $row) {
                    $last = (int) $row->id;
                    $data = (array) $row;
                    unset($data['updated_at']);
                    hash_update($ctx, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n");
                    $count++;
                }
            }
            $out[$table] = ['count' => $count, 'sha256' => hash_final($ctx)];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return string[] tables that differ
     */
    public function differences(array $before, array $after): array
    {
        $changed = [];
        foreach ($before as $table => $snapshot) {
            if (($after[$table] ?? null) !== $snapshot) {
                $changed[] = $table;
            }
        }

        return $changed;
    }
}
