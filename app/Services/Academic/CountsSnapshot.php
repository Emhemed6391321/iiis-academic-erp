<?php

namespace App\Services\Academic;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Row count + SHA-256 per table, and the before/after comparison of the migration rehearsal (plan.md step 4, SC-008).
 * Read-only: it only SELECTs. The hash of a table is order independent (sorted per-row hashes) and can be pinned to the
 * columns an earlier snapshot knew, so a migration that only ADDS a column does not read as a data change.
 */
final class CountsSnapshot
{
    /** Tables that may legitimately GROW during the 003 migrations (plan.md step 4 + append-only ledgers). They may never shrink. */
    public const ALLOWED_GROWTH = [
        'academic_years', 'roles', 'permissions', 'role_permissions', 'operational_windows',
        'job_positions', 'migrations', 'system_audit_trails', 'system_central_settings', 'academic_review_items',
    ];

    /**
     * @param  string[]|null  $tables  null = every table (except sqlite internals)
     * @param  array<string, string[]>  $pinColumns  table => columns to hash (from an earlier snapshot)
     * @return array<string, array{count: int, sha256: string, columns: string[]}>
     */
    public function capture(?array $tables = null, array $pinColumns = []): array
    {
        $tables ??= array_values(array_filter(Schema::getTableListing(), fn ($t) => ! str_starts_with($this->bare($t), 'sqlite_')));
        sort($tables);

        $out = [];
        foreach ($tables as $table) {
            $table = $this->bare($table);
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            $hashColumns = isset($pinColumns[$table]) ? array_values(array_intersect($pinColumns[$table], $columns)) : $columns;
            sort($hashColumns);

            $hashes = [];
            $query = DB::table($table);
            if ($hashColumns !== []) {
                $query->select($hashColumns);
            }
            foreach ($query->cursor() as $row) {
                $values = (array) $row;
                ksort($values);
                $hashes[] = hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            }
            sort($hashes, SORT_STRING);
            $out[$table] = ['count' => count($hashes), 'sha256' => hash('sha256', implode("\n", $hashes)), 'columns' => $columns];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $before
     * @param  array<string, array<string, mixed>>  $after
     * @param  string[]  $extraAllowed
     * @return array{failures: array<int, string>, allowed: array<int, string>, new_tables: string[], identical: string[]}
     */
    public function diff(array $before, array $after, array $extraAllowed = []): array
    {
        $allowedGrowth = array_merge(self::ALLOWED_GROWTH, $extraAllowed);
        $failures = [];
        $allowed = [];
        $identical = [];

        foreach ($before as $table => $b) {
            $a = $after[$table] ?? null;
            if ($a === null) {
                $failures[] = "{$table}: الجدول اختفى ({$b['count']} صف قبل).";

                continue;
            }
            if ($a['count'] === $b['count'] && $a['sha256'] === $b['sha256']) {
                $identical[] = $table;

                continue;
            }
            if (in_array($table, $allowedGrowth, true)) {
                if ($a['count'] < $b['count']) {
                    $failures[] = "{$table}: نقص عدد الصفوف ({$b['count']} -> {$a['count']}) وهو جدول يسمح له بالزيادة فقط.";
                } else {
                    $allowed[] = "{$table}: {$b['count']} -> {$a['count']} (مسموح)";
                }

                continue;
            }
            $failures[] = $a['count'] !== $b['count']
                ? "{$table}: تغيّر عدد الصفوف ({$b['count']} -> {$a['count']})."
                : "{$table}: تغيّر محتوى الصفوف (العدد {$b['count']} ثابت، البصمة اختلفت).";
        }

        return [
            'failures' => $failures,
            'allowed' => $allowed,
            'new_tables' => array_values(array_diff(array_keys($after), array_keys($before))),
            'identical' => $identical,
        ];
    }

    private function bare(string $table): string
    {
        return str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
    }
}
