<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مسودات التسجيل (002): جدولان جديدان فقط، لا يمسّان أي جدول قائم. آمن للتكرار.
 * لا مفتاح أجنبي على branch_id/created_by (سابقة branch_notices): الفروع لا تُحذف (حماية 001).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('registration_drafts')) {
            Schema::create('registration_drafts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedBigInteger('created_by')->index();
                $table->string('status', 20)->default('DRAFT');
                $table->unsignedTinyInteger('current_step')->default(1);
                $table->string('title', 150)->nullable();
                $table->text('payload');
                $table->string('identity_key', 100)->nullable()->index();
                $table->unsignedBigInteger('student_id')->nullable();
                $table->timestamp('last_saved_at')->nullable();
                $table->timestamps();

                $table->index(['branch_id', 'status'], 'idx_reg_drafts_branch_status');
                $table->index(['created_by', 'status'], 'idx_reg_drafts_creator_status');
            });
        }

        if (! Schema::hasTable('registration_draft_files')) {
            Schema::create('registration_draft_files', function (Blueprint $table) {
                $table->id();
                $table->foreignId('draft_id')->constrained('registration_drafts')->restrictOnDelete();
                $table->string('slot', 40);
                $table->string('label', 150)->nullable();
                $table->string('original_name', 255);
                $table->string('vault_path', 255);
                $table->string('mime_type', 80);
                $table->unsignedBigInteger('file_size');
                $table->string('file_hash', 64);
                $table->unsignedBigInteger('uploaded_by');
                $table->timestamps();

                $table->index(['draft_id', 'slot'], 'idx_reg_draft_files_slot');
            });
        }
    }

    public function down(): void
    {
        // Additive release: tables holding user data are never dropped by a rollback.
    }
};
