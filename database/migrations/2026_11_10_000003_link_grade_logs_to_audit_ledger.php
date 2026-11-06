<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * grade_logs.audit_entry_id links each forensic grade log to its mirrored ledger row (no FK: both tables are
 * append-only), and grade_logs becomes append-only at database level.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('grade_logs')) {
            return;
        }

        if (! Schema::hasColumn('grade_logs', 'audit_entry_id')) {
            Schema::table('grade_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('audit_entry_id')->nullable();
            });
        }

        if (! Schema::hasIndex('grade_logs', 'idx_grade_logs_audit_entry')) {
            Schema::table('grade_logs', function (Blueprint $table) {
                $table->index('audit_entry_id', 'idx_grade_logs_audit_entry');
            });
        }

        app(AppendOnlyGuard::class)->install(['grade_logs']);
    }

    public function down(): void
    {
        // Security objects are never removed by a rollback.
    }
};
