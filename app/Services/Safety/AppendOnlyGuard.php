<?php

namespace App\Services\Safety;

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY place that holds database-level append-only (trigger) DDL.
 *
 * SQLite (current production driver): BEFORE UPDATE / BEFORE DELETE triggers that RAISE(ABORT).
 *
 * PostgreSQL equivalent (documented, NOT executed - Constitution VIII exception, see plan Complexity Tracking):
 *   CREATE FUNCTION forbid_mutation() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION 'APPEND_ONLY'; END; $$ LANGUAGE plpgsql;
 *   CREATE TRIGGER trg_audit_append_only BEFORE UPDATE OR DELETE ON system_audit_trails
 *     FOR EACH ROW EXECUTE FUNCTION forbid_mutation();
 *   (plus REVOKE UPDATE, DELETE ON the table from the application role).
 * Other drivers: install()/remove() are no-ops; protection falls back to the model/builder layers.
 */
class AppendOnlyGuard
{
    /**
     * table => [trigger prefix, WHEN clause for the UPDATE trigger (null = never allowed)].
     * system_audit_trails keeps ONE legitimate mutation: promoting an offline-staged row to the canonical chain.
     */
    public const PROTECTED = [
        'system_audit_trails' => [
            'prefix' => 'trg_audit',
            'update_when' => 'NOT (OLD.is_offline_staged = 1 AND NEW.is_offline_staged = 0)',
            'message' => 'AUDIT_APPEND_ONLY',
        ],
        'grade_logs' => [
            'prefix' => 'trg_gradelog',
            'update_when' => null,
            'message' => 'GRADE_LOG_APPEND_ONLY',
        ],
    ];

    /** @var array<string, array{prefix:string, update_when:?string, message:string}> tables registered by later features */
    protected static array $extra = [];

    /** Register another append-only table (used by 002-006 event/decision tables). */
    public static function register(string $table, string $prefix, ?string $updateWhen = null, ?string $message = null): void
    {
        static::$extra[$table] = [
            'prefix' => $prefix,
            'update_when' => $updateWhen,
            'message' => $message ?? strtoupper($prefix) . '_APPEND_ONLY',
        ];
    }

    public function supported(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }

    /**
     * @param  string[]|null  $tables  null = every protected table that exists
     */
    public function install(?array $tables = null): void
    {
        if (! $this->supported()) {
            return;
        }

        foreach ($this->definitions($tables) as $table => $def) {
            if (! $this->tableExists($table)) {
                continue;
            }
            $p = $def['prefix'];
            $msg = $def['message'];
            DB::unprepared("CREATE TRIGGER IF NOT EXISTS {$p}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$msg}'); END;");
            $when = $def['update_when'] ? "WHEN {$def['update_when']} " : '';
            DB::unprepared("CREATE TRIGGER IF NOT EXISTS {$p}_no_update BEFORE UPDATE ON {$table} {$when}BEGIN SELECT RAISE(ABORT, '{$msg}'); END;");
        }
    }

    /**
     * @param  string[]|null  $tables
     */
    public function remove(?array $tables = null): void
    {
        if (! $this->supported()) {
            return;
        }

        foreach ($this->definitions($tables) as $table => $def) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$def['prefix']}_no_delete");
            DB::unprepared("DROP TRIGGER IF EXISTS {$def['prefix']}_no_update");
        }
    }

    public function isInstalled(string $table): bool
    {
        if (! $this->supported()) {
            return false;
        }
        $def = $this->definitions([$table])[$table] ?? null;
        if (! $def) {
            return false;
        }

        return DB::table('sqlite_master')
            ->where('type', 'trigger')
            ->whereIn('name', [$def['prefix'] . '_no_delete', $def['prefix'] . '_no_update'])
            ->count() === 2;
    }

    /**
     * Run a destructive maintenance closure with the triggers dropped, re-installing them in `finally`.
     * A CRITICAL ledger row is written BEFORE the triggers are dropped.
     *
     * @param  string[]|null  $tables
     */
    public function suspended(Closure $callback, string $reason = 'maintenance', ?array $tables = null): mixed
    {
        $tables = $tables ?? array_keys($this->definitions(null));

        app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'APPEND_ONLY_SUSPENDED',
            entityType: 'append_only_guard',
            entityId: implode(',', $tables),
            reason: $reason,
            description: 'تعليق مؤقت لحماية السجلات (للقراءة فقط) أثناء عملية صيانة: ' . $reason,
            payload: ['severity' => 'CRITICAL', 'tables' => $tables],
        ), allowSystemActor: true);

        $this->remove($tables);
        try {
            return $callback();
        } finally {
            $this->install($tables);
        }
    }

    /**
     * @param  string[]|null  $tables
     * @return array<string, array{prefix:string, update_when:?string, message:string}>
     */
    protected function definitions(?array $tables): array
    {
        $all = self::PROTECTED + static::$extra;

        return $tables === null ? $all : array_intersect_key($all, array_flip($tables));
    }

    protected function tableExists(string $table): bool
    {
        return DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->exists();
    }
}
