<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 US7: records whether the follow-up enrollment of a rollover item was CREATED by the run or ADOPTED (an existing
 * next-year row, e.g. one created by an applied type change of US6). A revert voids only rows the run created.
 * Additive and guarded: a second run is a no-op. Existing DONE items are backfilled once: a target counts as created by the run
 * unless an APPLIED type-change request names it as its resulting enrollment (the only way a run can adopt a row today).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rollover_items') || Schema::hasColumn('rollover_items', 'target_created_by_run')) {
            return;
        }
        Schema::table('rollover_items', function (Blueprint $table): void {
            $table->boolean('target_created_by_run')->default(false);
        });

        $adopted = Schema::hasTable('enrollment_change_requests')
            ? DB::table('enrollment_change_requests')->where('type', 'TYPE_CHANGE')->where('status', 'APPLIED')->whereNotNull('resulting_enrollment_id')->pluck('resulting_enrollment_id')->map(fn ($v) => (int) $v)->all()
            : [];
        DB::table('rollover_items')->whereNotNull('target_enrollment_id')->orderBy('id')->chunkById(500, function ($items) use ($adopted): void {
            $ids = $items->filter(fn ($i) => ! in_array((int) $i->target_enrollment_id, $adopted, true))->pluck('id')->all();
            if ($ids !== []) {
                DB::table('rollover_items')->whereIn('id', $ids)->update(['target_created_by_run' => true]);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('rollover_items') || ! Schema::hasColumn('rollover_items', 'target_created_by_run')) {
            return;
        }
        Schema::table('rollover_items', function (Blueprint $table): void {
            $table->dropColumn('target_created_by_run');
        });
    }
};
