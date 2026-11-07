<?php

use App\Services\Academic\SubjectCatalogSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 2.2-2.3 / FR-014..019: subject catalogue tables, then the idempotent seed
 * (36 official subjects, legacy subjects, names per year). Restrict foreign keys only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subjects')) {
            Schema::create('subjects', function (Blueprint $table): void {
                $table->id();
                $table->unsignedSmallInteger('official_code')->nullable()->unique();
                $table->string('internal_code', 40)->unique();
                $table->foreignId('study_year_id')->constrained('study_years')->restrictOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
                $table->string('kind', 10);
                $table->string('default_name', 150);
                $table->foreignId('equivalent_subject_id')->nullable()->constrained('subjects')->restrictOnDelete();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index('kind', 'idx_subjects_kind');
            });
        }

        if (! Schema::hasTable('subject_year_names')) {
            Schema::create('subject_year_names', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('name', 150);
                $table->timestamps();
                $table->unique(['subject_id', 'academic_year_id'], 'uq_subject_year_names');
            });
        }

        app(SubjectCatalogSeeder::class)->run();
    }

    public function down(): void
    {
        // Additive catalogue: never dropped by a rollback (academic history).
    }
};
