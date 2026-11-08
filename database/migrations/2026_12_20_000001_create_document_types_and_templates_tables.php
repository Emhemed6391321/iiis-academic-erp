<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 / data-model: the reference table of official document types and their versioned templates.
 * Additive and guarded; restrictive foreign keys; statuses are plain strings validated in PHP; down() refuses when rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            Schema::create('document_types', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('serial_prefix', 8)->unique();
                $table->string('name_ar', 120);
                $table->string('scope', 10); // BRANCH | CENTRAL
                $table->string('signatory_document_code', 60);
                $table->boolean('requires_results_approval')->default(false);
                $table->boolean('requires_central_approval')->default(false);
                $table->json('requires_signatories');
                $table->string('template_view', 80);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('document_templates')) {
            Schema::create('document_templates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();
                $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->restrictOnDelete(); // null = the type default
                $table->unsignedInteger('version');
                $table->string('status', 12)->default('DRAFT'); // DRAFT | PUBLISHED | RETIRED
                $table->json('config');
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('published_at')->nullable();
                $table->timestamps();

                $table->unique(['document_type_id', 'academic_year_id', 'version'], 'uq_doc_template_version');
            });
        }
    }

    public function down(): void
    {
        foreach (['document_templates', 'document_types'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        Schema::dropIfExists('document_templates');
        Schema::dropIfExists('document_types');
    }
};
