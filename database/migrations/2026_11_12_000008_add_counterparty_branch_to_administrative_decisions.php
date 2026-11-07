<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R-5 (client decision, INTEGRATION.md section 12): a TRANSFER decision is visible to the RECEIVING branch as well as the
 * sending branch. The receiving branch is stored on the decision (counterparty_branch_id); branch_id stays the owner.
 * Additive: one nullable column and an index. Legacy TRANSFER decisions are back-filled from their transfer; no row is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('administrative_decisions')) {
            return;
        }

        if (! Schema::hasColumn('administrative_decisions', 'counterparty_branch_id')) {
            Schema::table('administrative_decisions', function (Blueprint $table) {
                $table->unsignedBigInteger('counterparty_branch_id')->nullable();
                $table->index('counterparty_branch_id', 'idx_admdec_counterparty_branch_id');
            });
        }

        if (! Schema::hasTable('student_transfers') || ! Schema::hasTable('administrative_requests')) {
            return;
        }

        // Back-fill legacy TRANSFER decisions. The append-only triggers are lifted only for this UPDATE and restored after it.
        $guard = app(AppendOnlyGuard::class);
        $wasInstalled = $guard->supported() && $guard->isInstalled('administrative_decisions');
        if ($wasInstalled) {
            $guard->remove(['administrative_decisions']);
        }
        try {
            DB::table('administrative_decisions')->where('decision_type', 'TRANSFER')->whereNull('counterparty_branch_id')
                ->orderBy('id')->chunkById(200, function ($rows) {
                    foreach ($rows as $row) {
                        $transferId = DB::table('administrative_requests')
                            ->where('id', $row->request_id)->where('source_type', 'student_transfers')->value('source_id');
                        $toBranch = $transferId ? DB::table('student_transfers')->where('id', $transferId)->value('to_branch_id') : null;
                        if ($toBranch) {
                            DB::table('administrative_decisions')->where('id', $row->id)->update(['counterparty_branch_id' => $toBranch]);
                        }
                    }
                });
        } finally {
            if ($wasInstalled) {
                $guard->install(['administrative_decisions']);
            }
        }
    }

    public function down(): void
    {
        // Additive release: never dropped by a rollback (decisions are numbered records).
    }
};
