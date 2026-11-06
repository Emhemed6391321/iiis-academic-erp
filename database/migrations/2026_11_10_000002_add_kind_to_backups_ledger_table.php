<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * backups_ledger.kind: 'PREDEPLOY' for deploy snapshots, NULL for scheduled/manual/emergency rows.
 * The enum-check columns (type, status) are intentionally not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backups_ledger')) {
            return;
        }

        if (! Schema::hasColumn('backups_ledger', 'kind')) {
            Schema::table('backups_ledger', function (Blueprint $table) {
                $table->string('kind', 20)->nullable();
            });
        }

        if (! Schema::hasIndex('backups_ledger', 'idx_backups_ledger_kind')) {
            Schema::table('backups_ledger', function (Blueprint $table) {
                $table->index('kind', 'idx_backups_ledger_kind');
            });
        }
    }

    public function down(): void
    {
        // Not reverted (ledger data).
    }
};
