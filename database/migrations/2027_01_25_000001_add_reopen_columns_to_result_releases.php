<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('result_releases')) {
            return;
        }
        Schema::table('result_releases', function (Blueprint $t) {
            if (! Schema::hasColumn('result_releases', 'reopened_at')) {
                $t->timestamp('reopened_at')->nullable();
            }
            if (! Schema::hasColumn('result_releases', 'reopened_reason')) {
                $t->string('reopened_reason')->nullable();
            }
            if (! Schema::hasColumn('result_releases', 'reopen_count')) {
                $t->unsignedInteger('reopen_count')->default(0);
            }
            if (! Schema::hasColumn('result_releases', 'previous_decision_number')) {
                $t->string('previous_decision_number', 60)->nullable();
            }
        });
    }

    public function down(): void
    {
        // additive only: live data is never dropped
    }
};
