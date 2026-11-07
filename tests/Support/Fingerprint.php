<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 T005: ordered-dump SHA-256 of the tables a results/rollover operation must never touch by accident
 * (SC-011). Rows are sorted by their JSON form so the hash does not depend on physical order. A missing table is null.
 */
final class Fingerprint
{
    public const TABLES = [
        'students', 'student_enrollments', 'grade_batches', 'student_grades',
        'administrative_requests', 'administrative_decisions', 'system_audit_trails',
    ];

    /**
     * @param  string[]|null  $tables  defaults to TABLES
     * @return array<string, array{count: int, sha256: string}|null>
     */
    public static function take(?array $tables = null): array
    {
        $out = [];
        foreach ($tables ?? self::TABLES as $table) {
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
     * @return string[] tables whose fingerprint differs
     */
    public static function diff(array $before, array $after): array
    {
        $changed = [];
        foreach ($before as $table => $fingerprint) {
            if (($after[$table] ?? null) !== $fingerprint) {
                $changed[] = $table;
            }
        }

        return $changed;
    }
}
