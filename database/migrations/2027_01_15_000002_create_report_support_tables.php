<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 008: report settings (editable operational limits; the top-N is NOT here, it is year policy), the append-only run
 * log of exports and named lists, and the branch periodic report. Additive, repeat-safe, restrict-on-delete foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_settings')) {
            Schema::create('report_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 60);
                $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->restrictOnDelete();
                $table->json('value');
                $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['key', 'academic_year_id'], 'uk_report_setting');
            });
        }

        if (! Schema::hasTable('report_runs')) {
            Schema::create('report_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('report_code', 60);
                $table->json('filters')->nullable();
                $table->string('format', 8); // screen | xlsx | pdf
                $table->unsignedInteger('row_count')->default(0);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->boolean('is_named_list')->default(false);
                $table->unsignedBigInteger('audit_entry_id')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['user_id', 'created_at'], 'idx_report_run_user');
                $table->index(['report_code', 'created_at'], 'idx_report_run_code');
            });
        }

        if (! Schema::hasTable('periodic_branch_reports')) {
            Schema::create('periodic_branch_reports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->date('actual_start_date')->nullable();
                $table->json('partial_exams')->nullable();
                $table->unsignedInteger('final_exam_entrants')->nullable();
                $table->json('classes_per_stage')->nullable();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('submitted_at')->nullable();
                $table->timestamps();

                $table->unique(['branch_id', 'academic_year_id'], 'uk_periodic_report');
            });
        }

        // default settings, inserted only when missing (an edited value is never overwritten)
        $now = now();
        foreach (['outlier_threshold' => config('reports.outlier_threshold'), 'export_row_cap' => config('reports.export_row_cap'), 'periodic_due_days' => config('reports.periodic_due_days')] as $key => $value) {
            if (! DB::table('report_settings')->where('key', $key)->whereNull('academic_year_id')->exists()) {
                DB::table('report_settings')->insert(['key' => $key, 'academic_year_id' => null, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        foreach (['periodic_branch_reports', 'report_runs', 'report_settings'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('periodic_branch_reports');
        Schema::dropIfExists('report_runs');
        Schema::dropIfExists('report_settings');
    }
};
