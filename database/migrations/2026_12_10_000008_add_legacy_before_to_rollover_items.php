<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 US7: remembers what the two legacy student columns (current_study_year_id, enrolled_academic_year_id) held BEFORE a
 * rollover item moved them (003's ledger keeps them in step with the newest ENROLLED enrollment behind academic.enrollment_ledger_on_promotion),
 * so a revert can put the student record back exactly. Additive, nullable, guarded: nothing existing is touched, a second run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rollover_items') || Schema::hasColumn('rollover_items', 'legacy_before')) {
            return;
        }
        Schema::table('rollover_items', function (Blueprint $table): void {
            $table->json('legacy_before')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('rollover_items') || ! Schema::hasColumn('rollover_items', 'legacy_before')) {
            return;
        }
        if (DB::table('rollover_items')->whereNotNull('legacy_before')->exists()) {
            throw new RuntimeException('لا يمكن التراجع: عمود legacy_before يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.');
        }
        Schema::table('rollover_items', function (Blueprint $table): void {
            $table->dropColumn('legacy_before');
        });
    }
};
