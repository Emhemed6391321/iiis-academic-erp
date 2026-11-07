<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003: one review queue for every uncertain academic value (year labels, course-subject links,
 * branch exam codes, backfill exceptions, seed assumptions, window key conflicts). Additive and guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academic_review_items')) {
            return;
        }

        Schema::create('academic_review_items', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->string('entity_type', 40)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('detail')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['kind', 'resolved_at'], 'idx_academic_review_kind_resolved');
            $table->index(['entity_type', 'entity_id'], 'idx_academic_review_entity');
        });
    }

    public function down(): void
    {
        // Review items are never dropped by a rollback: they hold the open questions for the office.
    }
};
