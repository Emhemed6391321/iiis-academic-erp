<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 T069: batch issuing requests (up to documents.batch_max students of one type). Additive and guarded; restrictive foreign
 * keys; the status is a plain string validated in PHP. Processed by `documents:process-batch` (scheduler) or GenerateIssuedDocumentJob
 * dispatchSync: no queue worker is ever required. down() refuses once rows exist (an issued document may be listed in `results`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('document_batches')) {
            return;
        }
        Schema::create('document_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 12)->default('PENDING'); // PENDING | PROCESSING | DONE
            $table->unsignedInteger('total');
            $table->unsignedInteger('done')->default(0);
            $table->json('request');   // student_ids, round, params
            $table->json('results')->nullable();  // [{student_id, document_id, serial_label}]
            $table->json('failures')->nullable(); // [{student_id, gate, message}]
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id'], 'idx_doc_batch_status');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('document_batches') && DB::table('document_batches')->exists()) {
            throw new RuntimeException('لا يمكن التراجع: الجدول document_batches يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.');
        }
        Schema::dropIfExists('document_batches');
    }
};
