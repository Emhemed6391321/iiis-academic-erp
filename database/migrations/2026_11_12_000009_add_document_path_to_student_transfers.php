<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Workflow centre review 2026-11-10: a transfer request keeps the attachment filed with it (it was uploaded and then lost). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_transfers') && ! Schema::hasColumn('student_transfers', 'document_path')) {
            Schema::table('student_transfers', fn (Blueprint $table) => $table->string('document_path', 255)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('student_transfers', 'document_path')) {
            Schema::table('student_transfers', fn (Blueprint $table) => $table->dropColumn('document_path'));
        }
    }
};
