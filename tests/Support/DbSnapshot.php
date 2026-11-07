<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Row count and SHA-256 of the ordered rows per table (SC-006/SC-008 and the rehearsal command).
 * A missing table is recorded as null so that "created by the migration" shows up as a difference.
 */
final class DbSnapshot
{
    /**
     * @param  string[]  $tables
     * @return array<string, array{count: int, sha256: string}|null>
     */
    public static function capture(array $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                $out[$table] = null;

                continue;
            }
            $rows = [];
            foreach (DB::table($table)->get() as $row) {
                $rows[] = json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
            sort($rows, SORT_STRING);
            $out[$table] = ['count' => count($rows), 'sha256' => hash('sha256', implode("\n", $rows))];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return string[] tables whose snapshot differs
     */
    public static function changed(array $before, array $after): array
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
