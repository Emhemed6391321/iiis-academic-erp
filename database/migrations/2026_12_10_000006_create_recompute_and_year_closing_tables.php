<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 005 / data-model: recompute runs (Q-003b: previewed and approved before anything changes) and the append-only
 * year closing events. The only place with trigger DDL is AppendOnlyGuard (registered in AppServiceProvider).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('result_recompute_runs')) {
            Schema::create('result_recompute_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('trigger', 24); // RULE_VERSION_CHANGED | MANUAL | CORRECTION
                $table->json('scope')->nullable();
                $table->foreignId('from_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->foreignId('to_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->string('status', 12)->default('PREVIEWED'); // PREVIEWED | APPROVED | APPLIED | CANCELLED
                $table->json('preview_json')->nullable();
                $table->unsignedInteger('affected_count')->default(0);
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('administrative_decision_id')->nullable()->constrained('administrative_decisions')->restrictOnDelete();
                $table->dateTime('applied_at')->nullable();
                $table->timestamps();

                $table->index(['academic_year_id', 'status'], 'idx_recompute_year_status');
            });
        }

        if (! Schema::hasTable('year_closing_events')) {
            Schema::create('year_closing_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('action', 8); // CLOSE | REOPEN
                $table->string('basis', 20); // ALL_ROLLED | CENTRAL_DECISION
                $table->foreignId('administrative_decision_id')->nullable()->constrained('administrative_decisions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->dateTime('created_at');

                $table->index(['academic_year_id', 'created_at'], 'idx_year_closing_year');
            });
        }

        app(AppendOnlyGuard::class)->install(['year_closing_events']);
    }

    public function down(): void
    {
        foreach (['year_closing_events', 'result_recompute_runs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        app(AppendOnlyGuard::class)->remove(['year_closing_events']);
        Schema::dropIfExists('year_closing_events');
        Schema::dropIfExists('result_recompute_runs');
    }
};
