<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Protected audit ledger (feature 001): the seven mandatory audit fields become real, queryable columns,
 * a unique chain_seq prevents hash-chain forks, and append-only triggers are installed last.
 * Additive and idempotent. No FK on approver_id on purpose (SET NULL would mutate a hashed column).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('system_audit_trails')) {
            return;
        }

        Schema::table('system_audit_trails', function (Blueprint $table) {
            if (! Schema::hasColumn('system_audit_trails', 'chain_version')) {
                $table->unsignedTinyInteger('chain_version')->default(1);
            }
            if (! Schema::hasColumn('system_audit_trails', 'chain_seq')) {
                $table->unsignedBigInteger('chain_seq')->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'entity_type')) {
                $table->string('entity_type', 100)->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'entity_id')) {
                $table->string('entity_id', 64)->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'old_values')) {
                $table->text('old_values')->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'new_values')) {
                $table->text('new_values')->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'reason')) {
                $table->text('reason')->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'request_no')) {
                $table->string('request_no', 40)->nullable();
            }
            if (! Schema::hasColumn('system_audit_trails', 'approver_id')) {
                $table->unsignedBigInteger('approver_id')->nullable();
            }
        });

        Schema::table('system_audit_trails', function (Blueprint $table) {
            if (! Schema::hasIndex('system_audit_trails', 'uq_audit_chain_seq')) {
                $table->unique('chain_seq', 'uq_audit_chain_seq');
            }
            if (! Schema::hasIndex('system_audit_trails', 'idx_audit_entity')) {
                $table->index(['entity_type', 'entity_id'], 'idx_audit_entity');
            }
            if (! Schema::hasIndex('system_audit_trails', 'idx_audit_request_no')) {
                $table->index('request_no', 'idx_audit_request_no');
            }
            if (! Schema::hasIndex('system_audit_trails', 'idx_audit_approver')) {
                $table->index('approver_id', 'idx_audit_approver');
            }
        });

        // Triggers last: the only place with trigger DDL is AppendOnlyGuard.
        app(AppendOnlyGuard::class)->install(['system_audit_trails']);
    }

    public function down(): void
    {
        // Security objects are never removed by a rollback.
    }
};
