<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 2.4-2.6 and 2.9: versioned rule sets (one set per academic year, many versions, rules per
 * level / subject / enrollment type). Structure only. Statuses are plain strings validated in PHP (constitution VIII),
 * every foreign key to an academic record is RESTRICT, and nothing is dropped by a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rule_sets')) {
            Schema::create('rule_sets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('academic_year_id')->unique('uq_rule_sets_year')->constrained('academic_years')->restrictOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rule_set_versions')) {
            Schema::create('rule_set_versions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('rule_set_id')->constrained('rule_sets')->restrictOnDelete();
                $table->unsignedSmallInteger('version_no');
                $table->string('status', 10)->default('DRAFT');
                $table->json('policy');
                $table->unsignedSmallInteger('policy_schema_version')->default(1);
                $table->json('snapshot')->nullable();
                $table->string('content_hash', 64)->nullable();
                $table->unsignedInteger('row_version')->default(1);
                $table->foreignId('copied_from_version_id')->nullable()->constrained('rule_set_versions')->restrictOnDelete();
                $table->text('change_reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('frozen_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('published_at')->nullable();
                $table->dateTime('frozen_at')->nullable();
                $table->dateTime('superseded_at')->nullable();
                $table->dateTime('first_used_at')->nullable();
                $table->string('freeze_ref', 60)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['rule_set_id', 'version_no'], 'uq_rule_set_versions_no');
                $table->index(['rule_set_id', 'status'], 'idx_rule_set_versions_status');
            });
        }

        if (! Schema::hasTable('subject_rules')) {
            Schema::create('subject_rules', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('rule_set_version_id')->constrained('rule_set_versions')->restrictOnDelete();
                $table->foreignId('study_year_id')->constrained('study_years')->restrictOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->string('enrollment_type', 10);
                $table->decimal('max_mark', 7, 2);
                $table->decimal('min_mark', 7, 2);
                $table->decimal('max_coursework', 7, 2);
                $table->decimal('max_exam', 7, 2);
                $table->string('exam_min_mode', 10)->default('NONE');
                $table->unsignedSmallInteger('exam_min_percent_bp')->nullable();
                $table->string('exam_min_rounding', 10)->nullable();
                $table->decimal('exam_min_value', 7, 2)->nullable();
                $table->boolean('require_total_min')->default(true);
                $table->boolean('require_exam_min')->default(false);
                $table->decimal('raise_points', 5, 2)->nullable();
                $table->string('raise_scope', 30)->default('NONE');
                $table->boolean('raise_in_second_round')->default(false);
                $table->decimal('second_round_max_exam', 7, 2)->nullable();
                $table->boolean('is_exemptible')->default(false);
                $table->string('term_scheme', 10)->default('SINGLE');
                $table->string('combine_method', 15)->default('SUM_TERMS');
                $table->json('terms');
                $table->unsignedInteger('row_version')->default(1);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['rule_set_version_id', 'study_year_id', 'subject_id', 'enrollment_type'], 'uq_subject_rules_key');
                $table->index(['rule_set_version_id', 'study_year_id'], 'idx_subject_rules_level');
                $table->index('subject_id', 'idx_subject_rules_subject');
            });
        }

        if (! Schema::hasTable('rule_simulation_cases')) {
            Schema::create('rule_simulation_cases', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 150)->unique('uq_rule_simulation_cases_name');
                $table->foreignId('study_year_id')->constrained('study_years')->restrictOnDelete();
                $table->string('enrollment_type', 10);
                $table->string('round', 10);
                $table->json('marks');
                $table->json('flags')->nullable();
                $table->json('expected')->nullable();
                $table->boolean('is_golden')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Additive migration: rollbacks never drop rule sets, versions or rules (academic records, constitution I).
    }
};
